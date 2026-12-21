<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\HostelAllocation;
use App\Models\HostelApplication;
use App\Models\HostelBed;
use App\Models\HostelDepositRefund;
use App\Models\HostelRoom;
use App\Models\HostelRoomChange;
use App\Models\HostelRoomInspection;
use App\Models\HostelRoomType;
use App\Models\HostelSecurityDeposit;
use App\Models\Student;
use App\Models\StudentFeeBill;
use App\Models\StudentFeeProfile;
use App\Models\User;
use App\Services\Accounting\AccountingLedgerService;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Hostel Management', description: 'Hostel buildings, rooms, beds, admission, attendance, visitors, discipline, maintenance, and finance.', weight: 90)]
class HostelAdmissionController extends Controller
{
    public function __construct(protected NotificationEngine $notifications, protected AccountingLedgerService $ledger) {}

    // ── Seat Application ──────────────────────────────────────────

    /** Application submit — unique Application ID + admin কে notification। */
    public function storeApplication(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'academic_year_id' => ['nullable', 'uuid'],
            'preferred_building_id' => ['nullable', 'uuid'],
            'room_type_preference_id' => ['nullable', 'uuid'],
            'bed_preference' => ['nullable', Rule::in(HostelApplication::BED_PREFERENCES)],
            'meal_plan_preference' => ['nullable', 'string', 'max:50'],
            'special_requirements' => ['nullable', 'string'],
            'roommate_preference' => ['nullable', 'string', 'max:255'],
            'application_reason' => ['nullable', 'string'],
            'parent_consent_path' => ['nullable', 'string', 'max:255'],
            'emergency_medical' => ['nullable', 'string'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        // Already active resident বা pending application আছে কিনা
        $activeAllocation = HostelAllocation::where('student_id', $student->id)
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->exists();

        if ($activeAllocation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student is already a hostel resident.',
            ], 422);
        }

        $pendingApplication = HostelApplication::where('student_id', $student->id)
            ->whereIn('status', [HostelApplication::STATUS_SUBMITTED, HostelApplication::STATUS_WAITLISTED, HostelApplication::STATUS_APPROVED])
            ->exists();

        if ($pendingApplication) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student already has a pending hostel application.',
            ], 422);
        }

        $application = HostelApplication::create($validated + [
            'tenant_id' => $tenant->id,
            'application_number' => 'HAP-' . now()->format('ymd') . '-' . strtoupper(Str::random(3)),
            'status' => HostelApplication::STATUS_SUBMITTED,
            'created_by' => $request->user()->id,
        ]);

        // Admin কে Notification
        $adminIds = User::where('tenant_id', $tenant->id)
            ->where('user_status', 'active')
            ->where(function ($q) {
                $q->where('user_type', 'tenant_admin')
                    ->orWhereHas('roles', fn ($r) => $r->where('slug', 'warden'));
            })
            ->pluck('id')
            ->all();

        if ($adminIds !== []) {
            $this->notifications->trigger($tenant->id, 'hostel.application.submitted', [
                'student_name' => $student->name_bn ?? $student->name_en,
                'application_number' => $application->application_number,
            ], ['user_ids' => $adminIds]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Hostel seat application submitted. You will be notified after review.',
            'data' => $application,
        ], 201);
    }

    public function indexApplications(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $applications = HostelApplication::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->with([
                'student:id,student_id,name_bn,name_en,is_active',
                'preferredBuilding:id,building_name,building_type',
                'roomTypePreference:id,type_name,monthly_fee',
            ])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $applications,
        ]);
    }

    /**
     * Application review — available room, academic বকেয়া,
     * medical, previous disciplinary record check + approve/reject/waitlist।
     */
    public function reviewApplication(Request $request, HostelApplication $application): JsonResponse
    {
        if ($application->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($application->status !== HostelApplication::STATUS_SUBMITTED && $application->status !== HostelApplication::STATUS_WAITLISTED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a submitted or waitlisted application can be reviewed.',
            ], 422);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject', 'waitlist'])],
            'review_notes' => ['nullable', 'string'],
            'rejection_reason' => ['required_if:action,reject', 'nullable', 'string'],
        ]);

        $student = $application->student;

        // Review checks
        $checks = $this->reviewChecks($application, $student);

        $application->update([
            'status' => match ($validated['action']) {
                'approve' => HostelApplication::STATUS_APPROVED,
                'reject' => HostelApplication::STATUS_REJECTED,
                'waitlist' => HostelApplication::STATUS_WAITLISTED,
            },
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'review_notes' => $validated['review_notes'] ?? null,
            'rejection_reason' => $validated['rejection_reason'] ?? null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Application {$validated['action']}d.",
            'checks' => $checks,
            'data' => $application->fresh(),
        ]);
    }

    /**
     * Seat assign — allocation + room/bed status + deposit +
     * student ও parent কে notification + Fee profile residential।
     */
    public function assignSeat(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'application_id' => ['required', 'uuid'],
            'building_id' => ['required', 'uuid'],
            'floor_id' => ['required', 'uuid'],
            'room_id' => ['required', 'uuid'],
            'bed_id' => ['required', 'uuid'],
            'allocation_date' => ['required', 'date'],
            'expected_vacate_date' => ['nullable', 'date', 'after:allocation_date'],
            'security_deposit_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $application = HostelApplication::where('tenant_id', $tenant->id)
            ->where('id', $validated['application_id'])
            ->firstOrFail();

        if ($application->status !== HostelApplication::STATUS_APPROVED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only an approved application can be assigned a seat.',
            ], 422);
        }

        $result = $this->createAllocation(
            $tenant,
            $application->student_id,
            $validated,
            $request,
            $application
        );

        if (isset($result['error'])) {
            return response()->json($result, 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Seat assigned. Student and parent notified; hostel fee linked.',
            'data' => $result,
        ], 201);
    }

    /** Direct allocation (admission এর সময় — application ছাড়াও)। */
    public function storeAllocation(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'building_id' => ['required', 'uuid'],
            'floor_id' => ['required', 'uuid'],
            'room_id' => ['required', 'uuid'],
            'bed_id' => ['required', 'uuid'],
            'allocation_date' => ['required', 'date'],
            'expected_vacate_date' => ['nullable', 'date', 'after:allocation_date'],
            'allocation_reason' => ['nullable', 'string', 'max:255'],
            'security_deposit_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $result = $this->createAllocation($tenant, $validated['student_id'], $validated, $request);

        if (isset($result['error'])) {
            return response()->json($result, 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Allocation created. Student and parent notified; hostel fee linked.',
            'data' => $result,
        ], 201);
    }

    public function indexAllocations(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $allocations = HostelAllocation::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->query('student_id'), fn ($q, $id) => $q->where('student_id', $id))
            ->with([
                'student:id,student_id,name_bn,name_en,is_active',
                'building:id,building_name,building_code',
                'floor:id,floor_name',
                'room:id,room_number',
                'bed:id,bed_number,bed_type',
            ])
            ->orderByDesc('allocation_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $allocations,
        ]);
    }

    /** Vacate — room/bed free + fee profile day + deposit refund trigger। */
    public function vacateAllocation(Request $request, HostelAllocation $allocation): JsonResponse
    {
        if ($allocation->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($allocation->status !== HostelAllocation::STATUS_ACTIVE) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only an active allocation can be vacated.',
            ], 422);
        }

        $validated = $request->validate([
            'end_reason' => ['required', Rule::in(HostelAllocation::END_REASONS)],
            'end_note' => ['nullable', 'string'],
            'end_date' => ['nullable', 'date'],
        ]);

        DB::transaction(function () use ($allocation, $validated, $request) {
            $allocation->update([
                'status' => HostelAllocation::STATUS_ENDED,
                'end_date' => $validated['end_date'] ?? now()->toDateString(),
                'end_reason' => $validated['end_reason'],
                'end_note' => $validated['end_note'] ?? null,
            ]);

            // Bed + room status sync
            $allocation->bed?->update([
                'status' => HostelBed::STATUS_AVAILABLE,
                'assigned_student_id' => null,
            ]);

            $room = $allocation->room;
            if ($room) {
                $occupancy = max((int) $room->current_occupancy - 1, 0);
                $room->update([
                    'current_occupancy' => $occupancy,
                    'status' => $occupancy === 0 ? HostelRoom::STATUS_AVAILABLE : HostelRoom::STATUS_PARTIALLY_OCCUPIED,
                ]);
            }

            // Transport না নিলে Fee বিল এ আসবে না — residential opt-out
            StudentFeeProfile::updateOrCreate(
                ['student_id' => $allocation->student_id],
                [
                    'tenant_id' => $allocation->tenant_id,
                    'residential_status' => 'day',
                ]
            );
        });

        // Deposit refund pending হিসেবে দেখাও
        $deposit = HostelSecurityDeposit::where('allocation_id', $allocation->id)
            ->where('status', HostelSecurityDeposit::STATUS_PAID)
            ->first();

        return response()->json([
            'status' => 'success',
            'message' => 'Allocation vacated. Room/bed freed; fee profile set to day scholar.',
            'security_deposit' => $deposit ? [
                'deposit_id' => $deposit->id,
                'amount' => $deposit->amount,
                'refund_note' => $validated['end_reason'] === 'expulsion'
                    ? 'Disciplinary removal — partial or no refund per rules.'
                    : 'Normal vacate — full refund (damage deductions at inspection).',
            ] : null,
            'data' => $allocation->fresh(),
        ]);
    }

    // ── Batch Allocation (নতুন Academic Year) ─────────────────────

    /**
     * Bulk allocation preview — returning student priority +
     * class group + preference match + manual override।
     */
    public function batchAllocationPreview(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'academic_year_id' => ['nullable', 'uuid'],
            'building_id' => ['nullable', 'uuid'],
        ]);

        // আবেদনকারী রা (approved বা waitlisted) — returning student আগে
        $applications = HostelApplication::where('tenant_id', $tenant->id)
            ->whereIn('status', [HostelApplication::STATUS_APPROVED, HostelApplication::STATUS_WAITLISTED])
            ->when($validated['building_id'] ?? null, fn ($q, $id) => $q->where(fn ($w) => $w->where('preferred_building_id', $id)->orWhereNull('preferred_building_id')))
            ->with(['student:id,student_id,name_bn,name_en', 'roomTypePreference:id,type_name,max_occupancy', 'student.currentAcademic.schoolClass:id,class_name'])
            ->get();

        // Returning priority: আগে কখনো resident ছিল
        $previousResidents = HostelAllocation::where('tenant_id', $tenant->id)
            ->pluck('student_id')
            ->unique()
            ->flip();

        // Available beds
        $bedsQuery = HostelBed::where('tenant_id', $tenant->id)
            ->where('status', HostelBed::STATUS_AVAILABLE)
            ->whereHas('room', fn ($q) => $q->whereIn('status', [HostelRoom::STATUS_AVAILABLE, HostelRoom::STATUS_PARTIALLY_OCCUPIED])
                ->when($validated['building_id'] ?? null, fn ($w, $id) => $w->where('building_id', $id)))
            ->with(['room:id,building_id,floor_id,room_number,max_capacity,current_occupancy,room_type_id', 'room.roomType:id,type_name,max_occupancy', 'room.building:id,building_name,building_type'])
            ->get();

        // Bed preference matching (bunk preference)
        $matches = [];
        $unmatched = [];

        foreach ($applications as $application) {
            $bed = $bedsQuery->firstWhere('room.room_type_id', $application->room_type_preference_id);

            // Room type match না পেলে যেকোনো available bed
            if (! $bed) {
                $bed = $bedsQuery->first();
            }

            if ($bed) {
                $bedsQuery = $bedsQuery->reject(fn ($b) => $b->id === $bed->id);

                $matches[] = [
                    'application_id' => $application->id,
                    'student' => $application->student?->only(['id', 'name_bn', 'name_en']),
                    'class' => $application->student?->currentAcademic?->schoolClass?->class_name,
                    'returning_student' => $previousResidents->has($application->student_id),
                    'room' => $bed->room?->building?->building_name . ' — Room ' . $bed->room?->room_number,
                    'bed' => $bed->bed_number,
                    'bed_type' => $bed->bed_type,
                    'preference_met' => $bed->room?->room_type_id === $application->room_type_preference_id,
                ];
            } else {
                $unmatched[] = [
                    'application_id' => $application->id,
                    'student' => $application->student?->only(['id', 'name_bn', 'name_en']),
                    'reason' => 'No available bed',
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'preview' => [
                    'matched' => $matches,
                    'unmatched' => $unmatched,
                    'total_applications' => $applications->count(),
                    'available_beds' => $bedsQuery->count(),
                ],
            ],
        ]);
    }

    // ── Security Deposit ──────────────────────────────────────────

    public function indexDeposits(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $deposits = HostelSecurityDeposit::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('student_id'), fn ($q, $id) => $q->where('student_id', $id))
            ->with(['student:id,student_id,name_bn,name_en', 'roomType:id,type_name'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $deposits,
        ]);
    }

    public function payDeposit(Request $request, HostelSecurityDeposit $deposit): JsonResponse
    {
        if ($deposit->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($deposit->status !== HostelSecurityDeposit::STATUS_UNPAID) {
            return response()->json([
                'status' => 'error',
                'message' => 'Deposit is already paid or settled.',
            ], 422);
        }

        $validated = $request->validate([
            'payment_method' => ['required', Rule::in(['cash', 'bank_transfer', 'bkash', 'nagad'])],
        ]);

        $deposit->update([
            'status' => HostelSecurityDeposit::STATUS_PAID,
            'payment_method' => $validated['payment_method'],
            'receipt_number' => 'HSD-' . now()->format('ymd') . '-' . strtoupper(Str::random(3)),
            'paid_at' => now(),
        ]);

        if ($deposit->allocation_id) {
            HostelAllocation::where('id', $deposit->allocation_id)->update(['security_deposit_status' => 'paid']);
        }

        $this->ledger->safeRecordHostelDeposit($deposit->fresh());

        return response()->json([
            'status' => 'success',
            'message' => 'Security deposit paid. Receipt generated.',
            'data' => $deposit->fresh(),
        ]);
    }

    /**
     * Deposit refund — vacate inspection + damage assessment →
     * net refund calculate → admin approve → payment।
     */
    public function requestRefund(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'deposit_id' => ['required', 'uuid'],
            'deductions' => ['nullable', 'array'],
            'deductions.*.reason' => ['required_with:deductions', 'string', 'max:255'],
            'deductions.*.amount' => ['required_with:deductions', 'numeric', 'min:0'],
            'inspection_id' => ['nullable', 'uuid'],
            'reason' => ['nullable', 'string'],
        ]);

        $deposit = HostelSecurityDeposit::where('tenant_id', $tenant->id)
            ->where('id', $validated['deposit_id'])
            ->firstOrFail();

        if ($deposit->status !== HostelSecurityDeposit::STATUS_PAID) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a paid deposit can be refunded.',
            ], 422);
        }

        $existing = HostelDepositRefund::where('deposit_id', $deposit->id)
            ->whereIn('status', [HostelDepositRefund::STATUS_REQUESTED, HostelDepositRefund::STATUS_APPROVED])
            ->exists();

        if ($existing) {
            return response()->json([
                'status' => 'error',
                'message' => 'A refund request already exists for this deposit.',
            ], 422);
        }

        $deductions = collect($validated['deductions'] ?? []);
        $totalDeduction = round($deductions->sum('amount'), 2);
        $net = round((float) $deposit->amount - $totalDeduction, 2);

        $refund = HostelDepositRefund::create([
            'tenant_id' => $tenant->id,
            'deposit_id' => $deposit->id,
            'student_id' => $deposit->student_id,
            'gross_amount' => $deposit->amount,
            'deductions' => $deductions->all(),
            'total_deduction' => $totalDeduction,
            'net_amount' => $net,
            'inspection_id' => $validated['inspection_id'] ?? null,
            'reason' => $validated['reason'] ?? null,
            'status' => HostelDepositRefund::STATUS_REQUESTED,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Refund request created (pending admin approval).',
            'data' => $refund,
        ], 201);
    }

    public function approveRefund(Request $request, HostelDepositRefund $refund): JsonResponse
    {
        if ($refund->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($refund->status !== HostelDepositRefund::STATUS_REQUESTED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a requested refund can be approved/rejected.',
            ], 422);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'rejected_reason' => ['required_if:action,reject', 'nullable', 'string'],
        ]);

        $refund->update([
            'status' => $validated['action'] === 'approve' ? HostelDepositRefund::STATUS_APPROVED : HostelDepositRefund::STATUS_REJECTED,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
            'rejected_reason' => $validated['rejected_reason'] ?? null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Refund {$validated['action']}d.",
            'data' => $refund->fresh(),
        ]);
    }

    public function payRefund(Request $request, HostelDepositRefund $refund): JsonResponse
    {
        if ($refund->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($refund->status !== HostelDepositRefund::STATUS_APPROVED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only an approved refund can be paid.',
            ], 422);
        }

        $validated = $request->validate([
            'payment_method' => ['required', Rule::in(['cash', 'bank_transfer', 'bkash', 'nagad'])],
        ]);

        DB::transaction(function () use ($refund, $validated, $request) {
            $refund->update([
                'status' => HostelDepositRefund::STATUS_PAID,
                'payment_method' => $validated['payment_method'],
                'receipt_number' => 'HRF-' . now()->format('ymd') . '-' . strtoupper(Str::random(3)),
                'paid_at' => now(),
                'paid_by' => $request->user()->id,
            ]);

            // Deposit status sync
            $refund->deposit->update([
                'status' => (float) $refund->net_amount === 0.0
                    ? HostelSecurityDeposit::STATUS_ADJUSTED
                    : HostelSecurityDeposit::STATUS_PARTIALLY_REFUNDED,
            ]);
        });

        $this->ledger->safeRecordHostelDepositRefund($refund->fresh());

        return response()->json([
            'status' => 'success',
            'message' => 'Refund paid. Receipt generated.',
            'data' => $refund->fresh(),
        ]);
    }

    // ── Room Change ───────────────────────────────────────────────

    public function storeRoomChange(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'to_room_id' => ['required', 'uuid'],
            'to_bed_id' => ['required', 'uuid'],
            'reason' => ['required', 'string'],
        ]);

        $allocation = HostelAllocation::where('tenant_id', $tenant->id)
            ->where('student_id', $validated['student_id'])
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->first();

        if (! $allocation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student has no active hostel allocation.',
            ], 422);
        }

        $bed = HostelBed::where('tenant_id', $tenant->id)
            ->where('id', $validated['to_bed_id'])
            ->where('status', HostelBed::STATUS_AVAILABLE)
            ->first();

        if (! $bed || $bed->room_id !== $validated['to_room_id']) {
            return response()->json([
                'status' => 'error',
                'message' => 'Target bed is not available or does not match the room.',
            ], 422);
        }

        $change = HostelRoomChange::create([
            'tenant_id' => $tenant->id,
            'student_id' => $validated['student_id'],
            'from_room_id' => $allocation->room_id,
            'from_bed_id' => $allocation->bed_id,
            'to_room_id' => $validated['to_room_id'],
            'to_bed_id' => $validated['to_bed_id'],
            'reason' => $validated['reason'],
            'requested_by' => $request->user()->id,
            'status' => HostelRoomChange::STATUS_PENDING,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Room change request submitted (pending warden approval).',
            'data' => $change,
        ], 201);
    }

    /** Warden approve — old room remove, new room assign, fee adjustment। */
    public function approveRoomChange(Request $request, HostelRoomChange $change): JsonResponse
    {
        if ($change->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($change->status !== HostelRoomChange::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a pending room change can be reviewed.',
            ], 422);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'rejection_reason' => ['required_if:action,reject', 'nullable', 'string'],
        ]);

        if ($validated['action'] === 'reject') {
            $change->update([
                'status' => HostelRoomChange::STATUS_REJECTED,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'rejection_reason' => $validated['rejection_reason'] ?? null,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Room change rejected.',
                'data' => $change->fresh(),
            ]);
        }

        // Bed এখনো available কিনা
        $bed = HostelBed::find($change->to_bed_id);

        if (! $bed || $bed->status !== HostelBed::STATUS_AVAILABLE) {
            return response()->json([
                'status' => 'error',
                'message' => 'Target bed is no longer available.',
            ], 422);
        }

        $allocation = HostelAllocation::where('student_id', $change->student_id)
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->first();

        if (! $allocation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student no longer has an active allocation.',
            ], 422);
        }

        // Fee adjustment — room type fee আলাদা হলে note
        $oldFee = (float) ($allocation->room?->roomType?->monthly_fee ?? 0);
        $newFee = (float) ($bed->room?->roomType?->monthly_fee ?? 0);
        $feeNote = $oldFee !== $newFee ? "Fee adjustment: ৳{$oldFee} → ৳{$newFee} (monthly)." : null;

        DB::transaction(function () use ($change, $allocation, $bed, $request, $feeNote) {
            // Old room/bed free
            $allocation->bed?->update([
                'status' => HostelBed::STATUS_AVAILABLE,
                'assigned_student_id' => null,
            ]);

            $oldRoom = $allocation->room;
            if ($oldRoom) {
                $oldOccupancy = max((int) $oldRoom->current_occupancy - 1, 0);
                $oldRoom->update([
                    'current_occupancy' => $oldOccupancy,
                    'status' => $oldOccupancy === 0 ? HostelRoom::STATUS_AVAILABLE : HostelRoom::STATUS_PARTIALLY_OCCUPIED,
                ]);
            }

            // Allocation ইতিহাস: old ended (room_change), নতুন create
            $allocation->update([
                'status' => HostelAllocation::STATUS_ENDED,
                'end_date' => now()->toDateString(),
                'end_reason' => 'room_change',
                'end_note' => 'Moved to Room ' . $bed->room?->room_number,
            ]);

            HostelAllocation::create([
                'tenant_id' => $change->tenant_id,
                'student_id' => $change->student_id,
                'building_id' => $bed->room->building_id,
                'floor_id' => $bed->room->floor_id,
                'room_id' => $bed->room_id,
                'bed_id' => $bed->id,
                'allocation_date' => now()->toDateString(),
                'expected_vacate_date' => $allocation->expected_vacate_date,
                'security_deposit_status' => $allocation->security_deposit_status,
                'status' => HostelAllocation::STATUS_ACTIVE,
                'created_by' => $request->user()->id,
            ]);

            $change->update([
                'status' => HostelRoomChange::STATUS_APPROVED,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'effective_date' => now()->toDateString(),
                'fee_adjustment_note' => $feeNote,
            ]);
        });

        // Fee profile room type sync
        StudentFeeProfile::updateOrCreate(
            ['student_id' => $change->student_id],
            [
                'tenant_id' => $change->tenant_id,
                'residential_status' => 'residential',
                'room_type' => $bed->room?->roomType?->type_name,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Room change approved. Student moved.',
            'fee_adjustment' => $feeNote,
            'data' => $change->fresh(),
        ]);
    }

    public function indexRoomChanges(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $changes = HostelRoomChange::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->with([
                'student:id,student_id,name_bn,name_en',
                'fromRoom:id,room_number',
                'toRoom:id,room_number',
                'fromBed:id,bed_number',
                'toBed:id,bed_number',
            ])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $changes,
        ]);
    }

    // ── Internals ─────────────────────────────────────────────────

    /** Allocation create — status sync + deposit + notification + fee link। */
    private function createAllocation($tenant, string $studentId, array $validated, Request $request, ?HostelApplication $application = null): array
    {
        $student = Student::where('tenant_id', $tenant->id)->where('id', $studentId)->firstOrFail();

        $existing = HostelAllocation::where('student_id', $studentId)
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->exists();

        if ($existing) {
            return ['error' => true, 'status' => 'error', 'message' => 'Student already has an active hostel allocation.'];
        }

        // Boys/Girls building conflict check
        $gender = $student->gender;
        $building = \App\Models\HostelBuilding::where('tenant_id', $tenant->id)
            ->where('id', $validated['building_id'])
            ->firstOrFail();

        if (in_array($building->building_type, ['boys_hostel', 'girls_hostel']) && $gender) {
            $expected = $building->building_type === 'boys_hostel' ? 'male' : 'female';

            if ($gender !== $expected) {
                return [
                    'error' => true,
                    'status' => 'error',
                    'message' => "Conflict: {$building->building_name} is a " . str_replace('_', ' ', $building->building_type) . " — student gender does not match.",
                ];
            }
        }

        $bed = HostelBed::where('tenant_id', $tenant->id)
            ->where('id', $validated['bed_id'])
            ->where('status', HostelBed::STATUS_AVAILABLE)
            ->first();

        if (! $bed || $bed->room_id !== $validated['room_id']) {
            return ['error' => true, 'status' => 'error', 'message' => 'Bed is not available or does not match the room.'];
        }

        $allocation = DB::transaction(function () use ($tenant, $validated, $request, $application, $student, $bed) {
            $allocation = HostelAllocation::create([
                'tenant_id' => $tenant->id,
                'student_id' => $student->id,
                'building_id' => $validated['building_id'],
                'floor_id' => $validated['floor_id'],
                'room_id' => $validated['room_id'],
                'bed_id' => $validated['bed_id'],
                'application_id' => $application?->id,
                'allocation_date' => $validated['allocation_date'],
                'expected_vacate_date' => $validated['expected_vacate_date'] ?? null,
                'allocation_reason' => $validated['allocation_reason'] ?? null,
                'security_deposit_status' => 'not_paid',
                'status' => HostelAllocation::STATUS_ACTIVE,
                'created_by' => $request->user()->id,
            ]);

            // Room ও Bed Status Update
            $bed->update([
                'status' => HostelBed::STATUS_OCCUPIED,
                'assigned_student_id' => $student->id,
            ]);

            $room = $bed->room;
            $occupancy = (int) $room->current_occupancy + 1;
            $room->update([
                'current_occupancy' => $occupancy,
                'status' => $occupancy >= $room->max_capacity
                    ? HostelRoom::STATUS_OCCUPIED
                    : HostelRoom::STATUS_PARTIALLY_OCCUPIED,
            ]);

            // Fee Module এ Room Fee Add — residential profile
            StudentFeeProfile::updateOrCreate(
                ['student_id' => $student->id],
                [
                    'tenant_id' => $tenant->id,
                    'residential_status' => 'residential',
                    'room_type' => $room->roomType?->type_name,
                ]
            );

            // Security Deposit Invoice Generate
            $depositAmount = $validated['security_deposit_amount'] ?? $room->roomType?->monthly_fee ?? 0;

            HostelSecurityDeposit::create([
                'tenant_id' => $tenant->id,
                'student_id' => $student->id,
                'allocation_id' => $allocation->id,
                'room_type_id' => $room->room_type_id,
                'amount' => $depositAmount,
                'status' => HostelSecurityDeposit::STATUS_UNPAID,
                'created_by' => $request->user()->id,
            ]);

            if ($application) {
                $application->update(['status' => HostelApplication::STATUS_ASSIGNED]);
            }

            return $allocation;
        });

        // Student ও Parent কে Notification
        $room = $bed->room;

        $this->notifications->trigger($tenant->id, 'hostel.allocation.assigned', [
            'student_name' => $student->name_bn ?? $student->name_en,
            'building_name' => $room->building?->building_name,
            'room_number' => $room->room_number,
            'bed_number' => $bed->bed_number,
            'check_in_date' => $validated['allocation_date'],
            'monthly_fee' => number_format((float) ($room->roomType?->monthly_fee ?? 0), 2),
        ], ['student_ids' => [$student->id]]);

        return [
            'allocation' => $allocation->load(['student:id,name_bn,name_en', 'room:id,room_number', 'bed:id,bed_number']),
            'security_deposit' => HostelSecurityDeposit::where('allocation_id', $allocation->id)->first(),
        ];
    }

    /** Review checks — available room, বকেয়া, medical, disciplinary history। */
    private function reviewChecks(HostelApplication $application, ?Student $student): array
    {
        $availableBeds = HostelBed::where('tenant_id', $application->tenant_id)
            ->where('status', HostelBed::STATUS_AVAILABLE)
            ->count();

        $dueAmount = 0;

        if ($student) {
            $dueAmount = (float) StudentFeeBill::where('student_id', $student->id)
                ->whereIn('status', ['issued', 'partially_paid'])
                ->sum('due_amount');
        }

        $previousViolations = $student
            ? \App\Models\HostelViolation::where('student_id', $student->id)->count()
            : 0;

        return [
            'available_beds' => $availableBeds,
            'fee_due' => round($dueAmount, 2),
            'fee_due_clear' => $dueAmount <= 0,
            'previous_hostel_violations' => $previousViolations,
            'special_requirements' => $application->special_requirements,
            'notes' => $application->special_requirements ? 'Verify medical/dietary requirement feasibility before assigning room.' : null,
        ];
    }
}
