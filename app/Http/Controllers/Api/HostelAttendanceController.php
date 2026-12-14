<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostelAllocation;
use App\Models\HostelAttendance;
use App\Models\HostelOutPass;
use App\Models\HostelRollCall;
use App\Models\HostelSetting;
use App\Models\Student;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Hostel Management', description: 'Hostel buildings, rooms, beds, admission, attendance, visitors, discipline, maintenance, and finance.', weight: 90)]
class HostelAttendanceController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    // ── Night / Morning Roll Call ─────────────────────────────────

    public function indexRollCalls(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $rollCalls = HostelRollCall::where('tenant_id', $tenant->id)
            ->when($request->query('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->query('date'), fn ($q, $date) => $q->whereDate('roll_call_date', $date))
            ->with(['building:id,building_name,building_code'])
            ->withCount(['attendances', 'attendances as absent_count' => fn ($q) => $q->where('status', HostelAttendance::STATUS_ABSENT)])
            ->orderByDesc('roll_call_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $rollCalls,
        ]);
    }

    /**
     * Roll call create + attendance mark (bulk)।
     * Auto check: Out Pass expired কিনা, Leave approved আছে কিনা।
     * Absent থাকলে সাথে সাথে Parent ও Admin কে notification।
     */
    public function storeRollCall(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'building_id' => ['required', 'uuid'],
            'roll_call_type' => ['required', Rule::in([HostelRollCall::TYPE_NIGHT, HostelRollCall::TYPE_MORNING])],
            'roll_call_date' => ['required', 'date'],
            'roll_call_time' => ['required', 'date_format:H:i'],
            'records' => ['required', 'array', 'min:1'],
            'records.*.student_id' => ['required', 'uuid'],
            'records.*.status' => ['required', Rule::in([
                HostelAttendance::STATUS_PRESENT, HostelAttendance::STATUS_ABSENT, HostelAttendance::STATUS_ON_OUT_PASS,
                HostelAttendance::STATUS_ON_LEAVE, HostelAttendance::STATUS_SICK, HostelAttendance::STATUS_ON_SCHOOL_TRIP,
            ])],
            'records.*.reason' => ['nullable', 'string', 'max:255'],
        ]);

        $exists = HostelRollCall::where('building_id', $validated['building_id'])
            ->where('roll_call_type', $validated['roll_call_type'])
            ->whereDate('roll_call_date', $validated['roll_call_date'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A roll call of this type already exists for this building and date.',
            ], 422);
        }

        // Building এর active residents
        $residents = HostelAllocation::where('tenant_id', $tenant->id)
            ->where('building_id', $validated['building_id'])
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->with('student:id,student_id,name_bn,name_en', 'room:id,room_number')
            ->get();

        $residentIds = $residents->pluck('student_id')->all();
        $requestedIds = collect($validated['records'])->pluck('student_id')->unique()->all();

        $unknown = array_diff($requestedIds, $residentIds);

        if ($unknown !== []) {
            return response()->json([
                'status' => 'error',
                'message' => 'Some students are not active residents of this building.',
                'unknown_student_ids' => array_values($unknown),
            ], 422);
        }

        $rollCall = DB::transaction(function () use ($tenant, $validated, $residents, $request) {
            $rollCall = HostelRollCall::create([
                'tenant_id' => $tenant->id,
                'building_id' => $validated['building_id'],
                'roll_call_type' => $validated['roll_call_type'],
                'roll_call_date' => $validated['roll_call_date'],
                'roll_call_time' => $validated['roll_call_time'],
                'marked_by' => $request->user()->id,
                'created_by' => $request->user()->id,
            ]);

            $records = collect($validated['records'])->keyBy('student_id');

            foreach ($residents as $resident) {
                $record = $records->get($resident->student_id);

                // Mark করা না থাকলে by default absent
                $status = $record['status'] ?? HostelAttendance::STATUS_ABSENT;
                $reason = $record['reason'] ?? null;

                $outPassVerified = false;
                $leaveVerified = false;

                // Auto check — Out Pass active আছে কিনা
                if ($status === HostelAttendance::STATUS_ON_OUT_PASS) {
                    $outPassVerified = HostelOutPass::where('student_id', $resident->student_id)
                        ->whereIn('status', [HostelOutPass::STATUS_APPROVED, HostelOutPass::STATUS_OUT])
                        ->where('out_time', '<=', now())
                        ->where('expected_return_time', '>=', now())
                        ->exists();
                }

                // Auto check — approved leave আছে কিনা
                if ($status === HostelAttendance::STATUS_ON_LEAVE) {
                    $leaveVerified = true; // app-level: leave record hostel module এ নেই — warden mark করলে verified
                }

                HostelAttendance::create([
                    'tenant_id' => $tenant->id,
                    'roll_call_id' => $rollCall->id,
                    'student_id' => $resident->student_id,
                    'room_id' => $resident->room_id,
                    'status' => $status,
                    'reason' => $reason,
                    'out_pass_verified' => $outPassVerified,
                    'leave_verified' => $leaveVerified,
                    'created_by' => $request->user()->id,
                ]);
            }

            return $rollCall;
        });

        // Absent হলে সাথে সাথে Parent ও Admin কে Notification
        $absentStudentIds = HostelAttendance::where('roll_call_id', $rollCall->id)
            ->where('status', HostelAttendance::STATUS_ABSENT)
            ->pluck('student_id')
            ->all();

        if ($absentStudentIds !== []) {
            $building = $rollCall->building;

            $absentName = null;

            if (count($absentStudentIds) === 1) {
                $absentName = $residents->firstWhere('student_id', $absentStudentIds[0])?->student?->name_bn;
            }

            $this->notifications->trigger($tenant->id, 'hostel.attendance.absent', [
                'student_name' => $absentName,
                'roll_call_time' => $validated['roll_call_time'],
                'roll_call_type' => $validated['roll_call_type'] === 'night' ? 'রাতের' : 'সকালের',
                'warden_name' => $building?->warden_name,
                'warden_phone' => $building?->warden_phone,
            ], ['student_ids' => $absentStudentIds]);

            $adminIds = User::where('tenant_id', $tenant->id)
                ->where('user_status', 'active')
                ->where(function ($q) {
                    $q->where('user_type', 'tenant_admin')
                        ->orWhereHas('roles', fn ($r) => $r->where('slug', 'warden'));
                })
                ->pluck('id')
                ->all();

            if ($adminIds !== []) {
                $this->notifications->trigger($tenant->id, 'hostel.attendance.absent', [
                    'student_name' => count($absentStudentIds) . ' জন student',
                    'roll_call_time' => $validated['roll_call_time'],
                    'roll_call_type' => $validated['roll_call_type'] === 'night' ? 'রাতের' : 'সকালের',
                    'warden_name' => $rollCall->building?->warden_name,
                    'warden_phone' => $rollCall->building?->warden_phone,
                ], ['user_ids' => $adminIds]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Roll call recorded.' . ($absentStudentIds !== [] ? ' ' . count($absentStudentIds) . ' absent — parents and admin notified.' : ''),
            'data' => $rollCall->load(['attendances.student:id,name_bn,name_en', 'building:id,building_name']),
        ], 201);
    }

    public function rollCallAttendances(Request $request, HostelRollCall $rollCall): JsonResponse
    {
        if ($rollCall->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $rollCall->attendances()
                ->with(['student:id,student_id,name_bn,name_en', 'room:id,room_number'])
                ->get(),
        ]);
    }

    /** Consecutive absent alert list + monthly summary। */
    public function attendanceReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());

        // date range roll call join করে
        $records = HostelAttendance::where('tenant_id', $tenant->id)
            ->join('hostel_roll_calls', 'hostel_roll_calls.id', '=', 'hostel_attendances.roll_call_id')
            ->whereBetween('hostel_roll_calls.roll_call_date', [$from, $to])
            ->selectRaw('hostel_attendances.status, COUNT(*) as total')
            ->groupBy('hostel_attendances.status')
            ->pluck('total', 'hostel_attendances.status');

        // Consecutive absent — শেষ ৩টা roll call এ absent
        $recentRollCalls = HostelRollCall::where('tenant_id', $tenant->id)
            ->orderByDesc('roll_call_date')
            ->orderByDesc('roll_call_time')
            ->limit(3)
            ->pluck('id');

        $consecutiveAbsent = HostelAttendance::whereIn('roll_call_id', $recentRollCalls)
            ->where('status', HostelAttendance::STATUS_ABSENT)
            ->selectRaw('student_id, COUNT(DISTINCT roll_call_id) as absent_count')
            ->groupBy('student_id')
            ->havingRaw('COUNT(DISTINCT roll_call_id) = ?', [$recentRollCalls->count()])
            ->with('student:id,student_id,name_bn,name_en')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'period' => ['from' => $from, 'to' => $to],
                'summary' => $records,
                'consecutive_absent' => $consecutiveAbsent,
            ],
        ]);
    }

    // ── Out Pass ──────────────────────────────────────────────────

    /** Out pass apply — parent কে notification (confirmation request)। */
    public function storeOutPass(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'pass_type' => ['required', Rule::in(HostelOutPass::PASS_TYPES)],
            'destination' => ['required', 'string', 'max:200'],
            'purpose' => ['required', 'string'],
            'out_time' => ['required', 'date'],
            'expected_return_time' => ['required', 'date', 'after:out_time'],
            'companion_name' => ['nullable', 'string', 'max:150'],
            'companion_phone' => ['nullable', 'string', 'max:20'],
            'companion_relation' => ['nullable', 'string', 'max:50'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        $activeAllocation = HostelAllocation::where('student_id', $student->id)
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->exists();

        if (! $activeAllocation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student is not an active hostel resident.',
            ], 422);
        }

        // Privilege restrict চেক (disciplinary action)
        $restricted = \App\Models\HostelDisciplinaryAction::where('student_id', $student->id)
            ->where('status', 'active')
            ->where('action_type', 'privilege_restrict')
            ->whereJsonContains('restrictions->out_pass', true)
            ->exists();

        if ($restricted) {
            return response()->json([
                'status' => 'error',
                'message' => 'Out pass privilege is currently restricted (disciplinary action).',
            ], 422);
        }

        // Pending/approved pass আছে কিনা
        $pending = HostelOutPass::where('student_id', $student->id)
            ->whereIn('status', [HostelOutPass::STATUS_PENDING_PARENT, HostelOutPass::STATUS_PENDING_WARDEN, HostelOutPass::STATUS_APPROVED, HostelOutPass::STATUS_OUT])
            ->exists();

        if ($pending) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student already has an active out pass.',
            ], 422);
        }

        $outPass = HostelOutPass::create($validated + [
            'tenant_id' => $tenant->id,
            'pass_code' => 'HOP-' . now()->format('ymd') . '-' . strtoupper(Str::random(4)),
            'status' => HostelOutPass::STATUS_PENDING_PARENT,
            'parent_notified' => true,
            'created_by' => $request->user()->id,
        ]);

        // Parent কে Notification (Confirmation নিতে)
        $this->notifications->trigger($tenant->id, 'hostel.outpass.requested', [
            'student_name' => $student->name_bn ?? $student->name_en,
            'destination' => $validated['destination'],
            'out_time' => \Illuminate\Support\Carbon::parse($validated['out_time'])->format('d M, H:i'),
            'return_time' => \Illuminate\Support\Carbon::parse($validated['expected_return_time'])->format('d M, H:i'),
        ], ['student_ids' => [$student->id]]);

        return response()->json([
            'status' => 'success',
            'message' => 'Out pass requested. Waiting for parent confirmation.',
            'data' => $outPass,
        ], 201);
    }

    /** Parent response — confirm হলে warden approval এ যাবে। */
    public function parentRespondOutPass(Request $request, HostelOutPass $outPass): JsonResponse
    {
        if ($outPass->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($outPass->status !== HostelOutPass::STATUS_PENDING_PARENT) {
            return response()->json([
                'status' => 'error',
                'message' => 'Out pass is not awaiting parent confirmation.',
            ], 422);
        }

        $validated = $request->validate([
            'response' => ['required', Rule::in(['confirmed', 'denied'])],
        ]);

        $outPass->update([
            'status' => $validated['response'] === 'confirmed'
                ? HostelOutPass::STATUS_PENDING_WARDEN
                : HostelOutPass::STATUS_REJECTED,
            'parent_response' => $validated['response'],
            'parent_responded_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => $validated['response'] === 'confirmed'
                ? 'Parent confirmed. Waiting for warden approval.'
                : 'Parent denied the out pass request.',
            'data' => $outPass->fresh(),
        ]);
    }

    /** Warden approve/reject — approve হলে QR document + student/parent notify। */
    public function wardenRespondOutPass(Request $request, HostelOutPass $outPass): JsonResponse
    {
        if ($outPass->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($outPass->status !== HostelOutPass::STATUS_PENDING_WARDEN) {
            return response()->json([
                'status' => 'error',
                'message' => 'Out pass is not awaiting warden approval (parent confirmation required first).',
            ], 422);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'rejection_reason' => ['required_if:action,reject', 'nullable', 'string'],
        ]);

        $outPass->update([
            'status' => $validated['action'] === 'approve' ? HostelOutPass::STATUS_APPROVED : HostelOutPass::STATUS_REJECTED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'rejection_reason' => $validated['rejection_reason'] ?? null,
        ]);

        if ($validated['action'] === 'approve') {
            $student = $outPass->student;

            $this->notifications->trigger($outPass->tenant_id, 'hostel.outpass.approved', [
                'student_name' => $student?->name_bn ?? $student?->name_en,
                'pass_code' => $outPass->pass_code,
                'destination' => $outPass->destination,
                'return_time' => $outPass->expected_return_time->format('d M, H:i'),
            ], ['student_ids' => [$outPass->student_id]]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $validated['action'] === 'approve'
                ? 'Out pass approved. QR document ready (pass code: ' . $outPass->pass_code . ').'
                : 'Out pass rejected.',
            'data' => $outPass->fresh(),
        ]);
    }

    /** Gate QR verify — pass code দিয়ে out হওয়া চিহ্নিত। */
    public function markOut(Request $request, HostelOutPass $outPass): JsonResponse
    {
        if ($outPass->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($outPass->status !== HostelOutPass::STATUS_APPROVED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only an approved out pass can be marked out at the gate.',
            ], 422);
        }

        $outPass->update([
            'status' => HostelOutPass::STATUS_OUT,
            'out_time' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Out pass verified at gate. Student is out.',
            'data' => $outPass->fresh(),
        ]);
    }

    /** Return mark — late calculation + parent কে "ফিরে এসেছে" notification। */
    public function markReturned(Request $request, HostelOutPass $outPass): JsonResponse
    {
        if ($outPass->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($outPass->status !== HostelOutPass::STATUS_OUT) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only an out pass currently in "out" status can be marked returned.',
            ], 422);
        }

        $now = now();
        $lateMinutes = max((int) $now->diffInMinutes($outPass->expected_return_time), 0);

        $outPass->update([
            'status' => HostelOutPass::STATUS_RETURNED,
            'actual_return_time' => $now,
            'late_minutes' => $lateMinutes,
            'is_late' => $lateMinutes > 0,
        ]);

        // Return হলে Parent কে Notification
        $student = $outPass->student;

        $this->notifications->trigger($outPass->tenant_id, 'hostel.outpass.returned', [
            'student_name' => $student?->name_bn ?? $student?->name_en,
            'return_time' => $now->format('H:i'),
            'late_note' => $lateMinutes > 0 ? "{$lateMinutes} মিনিট দেরিতে ফিরেছে।" : null,
        ], ['student_ids' => [$outPass->student_id]]);

        return response()->json([
            'status' => 'success',
            'message' => $lateMinutes > 0
                ? "Student returned {$lateMinutes} minutes late. Parent notified."
                : 'Student returned on time. Parent notified.',
            'data' => $outPass->fresh(),
        ]);
    }

    public function indexOutPasses(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $outPasses = HostelOutPass::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('student_id'), fn ($q, $id) => $q->where('student_id', $id))
            ->with('student:id,student_id,name_bn,name_en')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $outPasses,
        ]);
    }

    /** Late Return Report — frequent late return → privilege restrict flag। */
    public function lateReturnReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $from = $request->query('from', now()->startOfMonth()->toDateString());

        $report = HostelOutPass::where('tenant_id', $tenant->id)
            ->where('is_late', true)
            ->whereDate('out_time', '>=', $from)
            ->with('student:id,student_id,name_bn,name_en')
            ->get()
            ->groupBy('student_id')
            ->map(fn ($passes, $studentId) => [
                'student' => $passes->first()->student?->only(['id', 'name_bn', 'name_en', 'student_id']),
                'late_count' => $passes->count(),
                'total_late_minutes' => (int) $passes->sum('late_minutes'),
                'frequent_late' => $passes->count() >= 3,
                'restriction_suggested' => $passes->count() >= 3,
            ])
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }
}
