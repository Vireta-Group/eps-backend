<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostelAllocation;
use App\Models\HostelExpense;
use App\Models\HostelRepairCost;
use App\Models\HostelRepairRequest;
use App\Models\HostelRoom;
use App\Models\HostelRoomInspection;
use App\Models\HostelMaintenanceSchedule;
use App\Services\Notifications\NotificationEngine;
use App\Services\Accounting\AccountingExpenseService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Hostel Management', description: 'Hostel buildings, rooms, beds, admission, attendance, visitors, discipline, maintenance, and finance.', weight: 90)]
class HostelMaintenanceController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    // ── Repair Requests ───────────────────────────────────────────

    /** Request submit — tracking number + urgency অনুযায়ী ফলোআপ। */
    public function storeRepairRequest(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'room_id' => ['required', 'uuid'],
            'reported_by_type' => ['nullable', Rule::in(['student', 'warden', 'staff'])],
            'student_id' => ['nullable', 'uuid'],
            'category' => ['required', Rule::in(HostelRepairRequest::CATEGORIES)],
            'custom_category' => ['required_if:category,custom', 'nullable', 'string', 'max:100'],
            'urgency' => ['nullable', Rule::in(HostelRepairRequest::URGENCIES)],
            'description' => ['required', 'string'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'student_available_time' => ['nullable', 'string', 'max:100'],
        ]);

        $room = HostelRoom::where('tenant_id', $tenant->id)->where('id', $validated['room_id'])->firstOrFail();

        $requestModel = HostelRepairRequest::create($validated + [
            'tenant_id' => $tenant->id,
            'reported_by_type' => $validated['reported_by_type'] ?? 'student',
            'urgency' => $validated['urgency'] ?? 'normal',
            'tracking_number' => 'HRP-' . now()->format('ymd') . '-' . strtoupper(Str::random(3)),
            'status' => HostelRepairRequest::STATUS_SUBMITTED,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Repair request submitted. Tracking number: ' . $requestModel->tracking_number,
            'sla' => match ($requestModel->urgency) {
                'emergency' => 'Immediate attention',
                'urgent' => 'Within 24 hours',
                default => 'Within 3-7 days',
            },
            'data' => $requestModel,
        ], 201);
    }

    /** Status flow: assign → in-progress → resolved → closed। */
    public function updateRepairStatus(Request $request, HostelRepairRequest $repairRequest): JsonResponse
    {
        if ($repairRequest->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([
                HostelRepairRequest::STATUS_ASSIGNED, HostelRepairRequest::STATUS_IN_PROGRESS,
                HostelRepairRequest::STATUS_RESOLVED, HostelRepairRequest::STATUS_CLOSED,
            ])],
            'assigned_to' => ['required_if:status,assigned', 'nullable', 'string', 'max:150'],
        ]);

        $updates = ['status' => $validated['status']];

        if ($validated['status'] === HostelRepairRequest::STATUS_ASSIGNED) {
            $updates['assigned_to'] = $validated['assigned_to'] ?? null;
            $updates['assigned_at'] = now();
        }

        if ($validated['status'] === HostelRepairRequest::STATUS_RESOLVED) {
            $updates['resolved_at'] = now();
            $updates['auto_close_at'] = now()->addHours(48); // ৪৮ ঘণ্টা পরে auto close
        }

        if ($validated['status'] === HostelRepairRequest::STATUS_CLOSED) {
            $updates['auto_close_at'] = null;
        }

        $repairRequest->update($updates);

        // Resolved হলে Student কে notification (confirm করার জন্য)
        if ($validated['status'] === HostelRepairRequest::STATUS_RESOLVED && $repairRequest->student_id) {
            $this->notifications->trigger($repairRequest->tenant_id, 'hostel.repair.resolved', [
                'tracking_number' => $repairRequest->tracking_number,
                'room_number' => $repairRequest->room?->room_number,
            ], ['student_ids' => [$repairRequest->student_id]]);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Repair request {$validated['status']}.",
            'data' => $repairRequest->fresh(),
        ]);
    }

    /** Student confirm — resolved solution ঠিক আছে কিনা। */
    public function confirmRepair(Request $request, HostelRepairRequest $repairRequest): JsonResponse
    {
        if ($repairRequest->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($repairRequest->status !== HostelRepairRequest::STATUS_RESOLVED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a resolved request can be confirmed by the student.',
            ], 422);
        }

        $repairRequest->update([
            'student_confirmed' => true,
            'status' => HostelRepairRequest::STATUS_CLOSED,
            'auto_close_at' => null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Repair confirmed and closed.',
            'data' => $repairRequest->fresh(),
        ]);
    }

    public function indexRepairRequests(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $requests = HostelRepairRequest::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('room_id'), fn ($q, $id) => $q->where('room_id', $id))
            ->with(['room:id,room_number,building_id', 'room.building:id,building_name', 'student:id,student_id,name_bn,name_en'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $requests,
        ]);
    }

    // ── Repair Costs ──────────────────────────────────────────────

    /**
     * Repair cost record — expense auto-record;
     * student damage হলে student কে bill (deposit deduct path)।
     */
    public function storeRepairCost(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'repair_request_id' => ['nullable', 'uuid'],
            'room_id' => ['required', 'uuid'],
            'parts' => ['nullable', 'array'],
            'parts.*.name' => ['required_with:parts', 'string', 'max:150'],
            'parts.*.quantity' => ['required_with:parts', 'integer', 'min:1'],
            'parts.*.unit_price' => ['required_with:parts', 'numeric', 'min:0'],
            'labor_cost' => ['nullable', 'numeric', 'min:0'],
            'vendor' => ['nullable', 'string', 'max:150'],
            'invoice_path' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['nullable', 'string', 'max:20'],
            'paid_by' => ['nullable', Rule::in(HostelRepairCost::PAID_BY)],
            'student_id' => ['nullable', 'uuid'],
        ]);

        $room = HostelRoom::where('tenant_id', $tenant->id)->where('id', $validated['room_id'])->firstOrFail();

        $partsCost = collect($validated['parts'] ?? [])->sum(fn ($part) => $part['quantity'] * $part['unit_price']);
        $totalCost = round($partsCost + (float) ($validated['labor_cost'] ?? 0), 2);

        $cost = DB::transaction(function () use ($tenant, $validated, $room, $partsCost, $totalCost, $request) {
            $cost = HostelRepairCost::create($validated + [
                'tenant_id' => $tenant->id,
                'parts_cost' => $partsCost,
                'total_cost' => $totalCost,
                'paid_by' => $validated['paid_by'] ?? 'school',
                'student_billed' => ($validated['paid_by'] ?? 'school') === 'student' && ! empty($validated['student_id']),
                'created_by' => $request->user()->id,
            ]);

            // Hostel expense ledger এ auto-record
            HostelExpense::create([
                'tenant_id' => $tenant->id,
                'expense_type' => 'repair',
                'building_id' => $room->building_id,
                'floor_id' => $room->floor_id,
                'expense_date' => now()->toDateString(),
                'amount' => $totalCost,
                'description' => 'Room repair: ' . $room->room_number . ($validated['vendor'] ? ' (vendor: ' . $validated['vendor'] . ')' : ''),
                'vendor' => $validated['vendor'] ?? null,
                'invoice_path' => $validated['invoice_path'] ?? null,
                'payment_method' => $validated['payment_method'] ?? null,
                'source' => 'auto_repair',
                'source_reference_id' => $cost->id,
                'created_by' => $request->user()->id,
            ]);

            return $cost;
        });

        try {
            app(AccountingExpenseService::class)->safeLinkHostelRepairCost($cost);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Hostel repair accounting link failed', [
                'tenant_id' => $tenant->id,
                'repair_cost_id' => $cost->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Repair cost recorded. Expense auto-added to hostel ledger.'
                . ($cost->student_billed ? ' Student billed (pay না করলে security deposit থেকে deduct হবে).' : ''),
            'data' => $cost,
        ], 201);
    }

    /** Room-wise / building-wise / category-wise repair cost analysis। */
    public function repairCostReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $year = (int) ($request->query('year') ?? now()->year);

        $costs = HostelRepairCost::where('tenant_id', $tenant->id)
            ->whereYear('created_at', $year)
            ->with(['room:id,room_number,building_id,floor_id', 'room.building:id,building_name'])
            ->get();

        $byRoom = $costs->groupBy('room_id')->map(fn ($group) => [
            'room' => $group->first()->room?->only(['room_number']) + ['building' => $group->first()->room?->building?->building_name],
            'total_cost' => round($group->sum('total_cost'), 2),
            'repairs' => $group->count(),
            'high_maintenance' => $group->count() >= 3,
        ])->sortByDesc('total_cost')->values();

        $byBuilding = $costs->groupBy(fn ($c) => $c->room?->building?->building_name ?? 'N/A')
            ->map(fn ($group) => ['building' => $group->first()->room?->building?->building_name ?? 'N/A', 'total_cost' => round($group->sum('total_cost'), 2)])
            ->values();

        $byCategory = HostelRepairRequest::where('tenant_id', $tenant->id)
            ->whereYear('created_at', $year)
            ->selectRaw("COALESCE(custom_category, category) as cat, COUNT(*) as total")
            ->groupBy('cat')
            ->pluck('total', 'cat');

        // Average resolution time (submitted → resolved, hours)
        $avgResolutionHours = HostelRepairRequest::where('tenant_id', $tenant->id)
            ->whereNotNull('resolved_at')
            ->whereYear('created_at', $year)
            ->selectRaw('AVG(EXTRACT(EPOCH FROM (resolved_at - created_at)) / 3600) as avg_hours')
            ->value('avg_hours');

        return response()->json([
            'status' => 'success',
            'data' => [
                'year' => $year,
                'total_cost' => round($costs->sum('total_cost'), 2),
                'monthly' => $costs->groupBy(fn ($c) => $c->created_at->format('m'))
                    ->map(fn ($group) => round($group->sum('total_cost'), 2)),
                'by_room' => $byRoom,
                'by_building' => $byBuilding,
                'by_category' => $byCategory,
                'avg_resolution_hours' => $avgResolutionHours ? round((float) $avgResolutionHours, 1) : null,
                'student_billed_total' => round($costs->where('paid_by', 'student')->sum('total_cost'), 2),
            ],
        ]);
    }

    // ── Preventive Maintenance Schedules ──────────────────────────

    public function indexSchedules(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $schedules = HostelMaintenanceSchedule::where('tenant_id', $tenant->id)
            ->when($request->query('schedule_type'), fn ($q, $s) => $q->where('schedule_type', $s))
            ->with('building:id,building_name')
            ->orderBy('title')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $schedules,
        ]);
    }

    public function storeSchedule(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'building_id' => ['nullable', 'uuid'],
            'schedule_type' => ['required', Rule::in(HostelMaintenanceSchedule::SCHEDULE_TYPES)],
            'title' => ['required', 'string', 'max:150'],
            'checklist' => ['nullable', 'array'],
            'checklist.*.item' => ['required_with:checklist', 'string', 'max:255'],
        ]);

        $schedule = HostelMaintenanceSchedule::create($validated + [
            'tenant_id' => $tenant->id,
            'checklist' => array_map(fn ($item) => ['item' => $item['item'], 'done' => false], $validated['checklist'] ?? []),
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Maintenance schedule created.',
            'data' => $schedule,
        ], 201);
    }

    /** Checklist complete — incomplete থাকলে alert flag। */
    public function completeSchedule(Request $request, HostelMaintenanceSchedule $schedule): JsonResponse
    {
        if ($schedule->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'checklist' => ['required', 'array'],
            'checklist.*.item' => ['required', 'string'],
            'checklist.*.done' => ['required', 'boolean'],
        ]);

        $items = collect($validated['checklist']);
        $completionRate = $items->isEmpty() ? 100 : (int) round($items->where('done', true)->count() / $items->count() * 100);

        $schedule->update([
            'checklist' => $validated['checklist'],
            'completion_rate' => $completionRate,
            'last_completed_date' => now()->toDateString(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => $completionRate === 100
                ? 'Schedule checklist fully completed.'
                : "Checklist incomplete ({$completionRate}%) — alert flagged.",
            'incomplete_alert' => $completionRate < 100,
            'data' => $schedule->fresh(),
        ]);
    }

    // ── Room Inspections (regular / check-in / check-out) ─────────

    public function storeInspection(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'room_id' => ['required', 'uuid'],
            'allocation_id' => ['nullable', 'uuid'],
            'inspection_type' => ['required', Rule::in(HostelRoomInspection::TYPES)],
            'checklist' => ['nullable', 'array'],
            'rating' => ['required', Rule::in(HostelRoomInspection::RATINGS)],
            'notes' => ['nullable', 'string'],
            'damage_items' => ['nullable', 'array'],
            'damage_items.*.item' => ['required_with:damage_items', 'string', 'max:255'],
            'damage_items.*.severity' => ['nullable', 'string', 'max:30'],
            'damage_items.*.liability_amount' => ['nullable', 'numeric', 'min:0'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'inspection_date' => ['required', 'date'],
        ]);

        $room = HostelRoom::where('tenant_id', $tenant->id)->where('id', $validated['room_id'])->firstOrFail();

        $inspection = HostelRoomInspection::create($validated + [
            'tenant_id' => $tenant->id,
            'inspected_by' => $request->user()->id,
            'created_by' => $request->user()->id,
        ]);

        // Room condition sync
        $room->update([
            'room_condition' => match ($validated['rating']) {
                'excellent' => 'excellent',
                'good' => 'good',
                'fair' => 'fair',
                'poor', 'critical' => 'poor',
            },
        ]);

        // Comparison data হলে দেখাও
        $comparison = null;

        if ($validated['inspection_type'] === 'check_out' && $validated['allocation_id']) {
            $checkIn = HostelRoomInspection::where('allocation_id', $validated['allocation_id'])
                ->where('inspection_type', 'check_in')
                ->first();

            $comparison = [
                'check_in_rating' => $checkIn?->rating,
                'check_out_rating' => $validated['rating'],
                'new_damage_items' => $validated['damage_items'] ?? [],
                'student_liability' => round(collect($validated['damage_items'] ?? [])->sum('liability_amount'), 2),
            ];
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Room inspection recorded.',
            'comparison' => $comparison,
            'data' => $inspection,
        ], 201);
    }

    public function indexInspections(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $inspections = HostelRoomInspection::where('tenant_id', $tenant->id)
            ->when($request->query('room_id'), fn ($q, $id) => $q->where('room_id', $id))
            ->when($request->query('inspection_type'), fn ($q, $t) => $q->where('inspection_type', $t))
            ->with(['room:id,room_number', 'allocation:id,student_id,room_id', 'allocation.student:id,name_bn,name_en'])
            ->orderByDesc('inspection_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $inspections,
        ]);
    }

    /** Poor condition room গুলো (escalation দরকার)। */
    public function poorConditionRooms(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $rooms = HostelRoom::where('tenant_id', $tenant->id)
            ->whereIn('room_condition', ['poor', 'under_repair'])
            ->with(['building:id,building_name', 'floor:id,floor_name'])
            ->orderBy('room_number')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $rooms,
        ]);
    }
}
