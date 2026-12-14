<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostelAllowedVisitor;
use App\Models\HostelRoom;
use App\Models\HostelSetting;
use App\Models\HostelVisitorBlacklist;
use App\Models\HostelVisitorLog;
use App\Models\HostelAllocation;
use App\Models\Student;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Hostel Management', description: 'Hostel buildings, rooms, beds, admission, attendance, visitors, discipline, maintenance, and finance.', weight: 90)]
class HostelVisitorController extends Controller
{
    // ── Visitor Entry Log ─────────────────────────────────────────

    /**
     * Visitor entry — ID verification (blacklist/allowed list),
     * host student কে notification + confirm, badge issue।
     */
    public function storeVisitor(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name_en' => ['required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'nid_number' => ['nullable', 'string', 'max:50'],
            'phone' => ['required', 'string', 'max:20'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'host_student_id' => ['required', 'uuid'],
            'relation' => ['required', 'string', 'max:50'],
            'visit_purpose' => ['required', Rule::in(HostelVisitorLog::VISIT_PURPOSES)],
            'vehicle_number' => ['nullable', 'string', 'max:30'],
            'items_brought' => ['nullable', 'string', 'max:255'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['host_student_id'])->firstOrFail();

        $allocation = HostelAllocation::where('student_id', $student->id)
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->first();

        if (! $allocation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Host student is not an active hostel resident.',
            ], 422);
        }

        // ── ID Verification ──
        $verification = 'unknown';
        $notes = [];

        // Blacklist check
        $blacklisted = HostelVisitorBlacklist::where('tenant_id', $tenant->id)
            ->where('status', HostelVisitorBlacklist::STATUS_ACTIVE)
            ->where(fn ($q) => $q->where('nid_number', $validated['nid_number'] ?? '')->orWhere('phone', $validated['phone']))
            ->first();

        if ($blacklisted) {
            // Security Alert
            return response()->json([
                'status' => 'error',
                'message' => 'BLOCKED: Visitor is blacklisted. Entry denied.',
                'blacklist_reason' => $blacklisted->reason,
            ], 422);
        }

        // Allowed visitor list check — Quick Entry
        $allowed = HostelAllowedVisitor::where('tenant_id', $tenant->id)
            ->where('student_id', $student->id)
            ->where('status', HostelAllowedVisitor::STATUS_ACTIVE)
            ->where(fn ($q) => $q->where('nid_number', $validated['nid_number'] ?? '')->orWhere('phone', $validated['phone']))
            ->first();

        if ($allowed) {
            $verification = 'verified';
            $notes[] = 'Pre-approved visitor — quick entry.';

            // Visiting hours permission check
            $settings = HostelSetting::firstOrCreate(['tenant_id' => $tenant->id]);
            $now = Carbon::now();
            $dayName = strtolower($now->format('l'));

            if ($allowed->permission === 'weekend' && ! in_array($dayName, ['friday', 'saturday'])) {
                $verification = 'unknown';
                $notes[] = 'Weekend-only visitor — visiting outside permission.';
            } elseif ($allowed->permission === 'visiting_hours'
                && ($now->format('H:i') < $settings->visiting_hours_start || $now->format('H:i') > $settings->visiting_hours_end)
                && $validated['visit_purpose'] !== 'emergency') {
                $verification = 'unknown';
                $notes[] = 'Visitor permission is limited to visiting hours.';
            }
        } elseif (! empty($validated['nid_number'])) {
            $verification = 'unknown';
            $notes[] = 'ID valid but not in allowed list — host confirmation required.';
        } else {
            $notes[] = 'No ID provided — entry restricted (emergency only).';
        }

        // Visit duration limit
        $settings = HostelSetting::firstOrCreate(['tenant_id' => $tenant->id]);
        $limitMinutes = in_array($validated['relation'], ['father', 'mother', 'guardian'])
            ? (int) $settings->parent_visit_minutes
            : (int) $settings->normal_visit_minutes;

        $visitor = HostelVisitorLog::create($validated + [
            'tenant_id' => $tenant->id,
            'host_room_id' => $allocation->room_id,
            'entry_time' => now(),
            'expected_exit_time' => now()->addMinutes($limitMinutes),
            'badge_code' => 'HVB-' . now()->format('ymd') . '-' . strtoupper(Str::random(3)),
            'id_verification' => $verification,
            'host_notified' => true,
            'status' => HostelVisitorLog::STATUS_AT_GATE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Visitor registered. Host student notified for confirmation.',
            'verification' => $verification,
            'notes' => $notes,
            'visit_limit_minutes' => $limitMinutes,
            'data' => $visitor,
        ], 201);
    }

    /** Host student confirm/deny — confirm হলে entry allow। */
    public function hostRespond(Request $request, HostelVisitorLog $visitor): JsonResponse
    {
        if ($visitor->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($visitor->status !== HostelVisitorLog::STATUS_AT_GATE) {
            return response()->json([
                'status' => 'error',
                'message' => 'Visitor is not awaiting host confirmation.',
            ], 422);
        }

        $validated = $request->validate([
            'response' => ['required', Rule::in(['confirmed', 'denied'])],
        ]);

        // Response time limit (১০ মিনিট) পার হলে warden decide করবে — এখানে allow mark
        $visitor->update([
            'host_response' => $validated['response'],
            'host_responded_at' => now(),
            'status' => $validated['response'] === 'confirmed'
                ? HostelVisitorLog::STATUS_INSIDE
                : HostelVisitorLog::STATUS_DENIED,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => $validated['response'] === 'confirmed' ? 'Visitor allowed inside.' : 'Entry denied by host student.',
            'data' => $visitor->fresh(),
        ]);
    }

    /** Visitor exit — overstay flag সহ। */
    public function markExit(Request $request, HostelVisitorLog $visitor): JsonResponse
    {
        if ($visitor->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($visitor->status !== HostelVisitorLog::STATUS_INSIDE) {
            return response()->json([
                'status' => 'error',
                'message' => 'Visitor is not inside.',
            ], 422);
        }

        $now = now();
        $isOverstay = $visitor->expected_exit_time && $now->greaterThan(
            $visitor->expected_exit_time->copy()->addMinutes($visitor->extended_minutes)
        );

        $visitor->update([
            'status' => HostelVisitorLog::STATUS_EXITED,
            'actual_exit_time' => $now,
            'is_overstay' => $isOverstay,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => $isOverstay
                ? 'Visitor exited — OVERSTAY logged (visiting privilege may be restricted).'
                : 'Visitor exited.',
            'data' => $visitor->fresh(),
        ]);
    }

    /** Visit duration extension — warden permission + কারণ। */
    public function extendVisit(Request $request, HostelVisitorLog $visitor): JsonResponse
    {
        if ($visitor->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($visitor->status !== HostelVisitorLog::STATUS_INSIDE) {
            return response()->json([
                'status' => 'error',
                'message' => 'Visit extension applies only to visitors currently inside.',
            ], 422);
        }

        $validated = $request->validate([
            'extended_minutes' => ['required', 'integer', 'min:5', 'max:240'],
            'extension_reason' => ['required', 'string', 'max:255'],
        ]);

        $visitor->update([
            'extended_minutes' => $visitor->extended_minutes + $validated['extended_minutes'],
            'extension_reason' => $validated['extension_reason'],
            'extended_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Visit time limit extended by ' . $validated['extended_minutes'] . ' minutes.',
            'data' => $visitor->fresh(),
        ]);
    }

    public function indexVisitors(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $visitors = HostelVisitorLog::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('student_id'), fn ($q, $id) => $q->where('host_student_id', $id))
            ->when($request->query('from') && $request->query('to'), fn ($q) => $q->whereBetween('entry_time', [$request->query('from'), $request->query('to')]))
            ->with(['hostStudent:id,student_id,name_bn,name_en', 'hostRoom:id,room_number'])
            ->orderByDesc('entry_time')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $visitors,
        ]);
    }

    /** এখন ভেতরে আছে এমন visitor + বাকি সময়। */
    public function activeVisitors(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $visitors = HostelVisitorLog::where('tenant_id', $tenant->id)
            ->where('status', HostelVisitorLog::STATUS_INSIDE)
            ->with(['hostStudent:id,student_id,name_bn,name_en', 'hostRoom:id,room_number'])
            ->get()
            ->map(function ($visitor) {
                $limit = $visitor->expected_exit_time?->copy()->addMinutes($visitor->extended_minutes);

                return $visitor->setAttribute('remaining_minutes', $limit ? max((int) now()->diffInMinutes($limit), 0) : null)
                    ->setAttribute('time_limit_warning', $limit !== null && now()->greaterThan($limit));
            });

        return response()->json([
            'status' => 'success',
            'data' => $visitors,
        ]);
    }

    // ── Allowed Visitor List ──────────────────────────────────────

    public function indexAllowedVisitors(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $visitors = HostelAllowedVisitor::where('tenant_id', $tenant->id)
            ->when($request->query('student_id'), fn ($q, $id) => $q->where('student_id', $id))
            ->with('student:id,student_id,name_bn,name_en')
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $visitors,
        ]);
    }

    /** Pre-approved visitor add (parent বা student request + approval সহ)। */
    public function storeAllowedVisitor(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'name' => ['required', 'string', 'max:150'],
            'relation' => ['required', 'string', 'max:50'],
            'nid_number' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:20'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'permission' => ['nullable', Rule::in(HostelAllowedVisitor::PERMISSIONS)],
            'parent_approved' => ['nullable', 'boolean'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        $visitor = HostelAllowedVisitor::create($validated + [
            'tenant_id' => $tenant->id,
            'permission' => $validated['permission'] ?? 'visiting_hours',
            'parent_approved' => (bool) ($validated['parent_approved'] ?? false),
            'added_by' => $request->user()->id,
            'status' => HostelAllowedVisitor::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Allowed visitor saved.',
            'data' => $visitor,
        ], 201);
    }

    public function deleteAllowedVisitor(Request $request, HostelAllowedVisitor $allowedVisitor): JsonResponse
    {
        if ($allowedVisitor->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $allowedVisitor->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Allowed visitor removed.',
        ]);
    }

    // ── Blacklist ─────────────────────────────────────────────────

    public function indexBlacklist(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $blacklist = HostelVisitorBlacklist::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $blacklist,
        ]);
    }

    public function storeBlacklist(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name_en' => ['required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'nid_number' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:20'],
            'reason' => ['required', 'string'],
        ]);

        $entry = HostelVisitorBlacklist::create($validated + [
            'tenant_id' => $tenant->id,
            'added_by' => $request->user()->id,
            'status' => HostelVisitorBlacklist::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Visitor blacklisted. Entry will be denied with security alert.',
            'data' => $entry,
        ], 201);
    }

    /** Blacklist থেকে remove (কারণসহ)। */
    public function removeBlacklist(Request $request, HostelVisitorBlacklist $blacklist): JsonResponse
    {
        if ($blacklist->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'removal_reason' => ['required', 'string', 'max:255'],
        ]);

        $blacklist->update([
            'status' => HostelVisitorBlacklist::STATUS_REMOVED,
            'removed_at' => now(),
            'removal_reason' => $validated['removal_reason'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Visitor removed from blacklist.',
            'data' => $blacklist->fresh(),
        ]);
    }

    // ── Hostel Settings (visiting hours, duration, roll call time) ─

    public function showSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $settings = HostelSetting::firstOrCreate(['tenant_id' => $tenant->id]);

        return response()->json([
            'status' => 'success',
            'data' => $settings,
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'visiting_hours_start' => ['nullable', 'date_format:H:i'],
            'visiting_hours_end' => ['nullable', 'date_format:H:i'],
            'visiting_days' => ['nullable', 'array'],
            'visiting_days.*' => ['string', 'max:20'],
            'normal_visit_minutes' => ['nullable', 'integer', 'min:15', 'max:600'],
            'parent_visit_minutes' => ['nullable', 'integer', 'min:15', 'max:600'],
            'night_roll_call_time' => ['nullable', 'date_format:H:i'],
            'morning_roll_call_time' => ['nullable', 'date_format:H:i'],
        ]);

        $settings = HostelSetting::updateOrCreate(
            ['tenant_id' => $tenant->id],
            $validated + ['created_by' => $request->user()->id]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Hostel settings updated.',
            'data' => $settings,
        ]);
    }
}
