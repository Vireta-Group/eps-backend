<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudentTransportAssignment;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportStopFee;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Transport Management', description: 'Vehicles, drivers, routes, stops, and student transport assignments.', weight: 80)]
class TransportRouteController extends Controller
{
    // ── Route CRUD ────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $routes = TransportRoute::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->withCount([
                'stops',
                'studentAssignments as active_students_count' => fn ($q) => $q->where('status', StudentTransportAssignment::STATUS_ACTIVE),
            ])
            ->orderBy('route_name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $routes,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'route_name' => ['required', 'string', 'max:150'],
            'route_code' => ['required', 'string', 'max:30'],
            'start_point' => ['required', 'string', 'max:200'],
            'end_point' => ['required', 'string', 'max:200'],
            'total_distance_km' => ['nullable', 'numeric', 'min:0'],
            'estimated_duration_minutes' => ['nullable', 'integer', 'min:0'],
            'direction' => ['nullable', Rule::in(TransportRoute::DIRECTIONS)],
            'fee_mode' => ['nullable', Rule::in(TransportRoute::FEE_MODES)],
            'status' => ['nullable', Rule::in([TransportRoute::STATUS_ACTIVE, TransportRoute::STATUS_INACTIVE])],
            'description' => ['nullable', 'string'],
            'map_polyline' => ['nullable', 'string'],
        ]);

        $exists = TransportRoute::where('tenant_id', $tenant->id)
            ->where('route_code', $validated['route_code'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This route code already exists.',
            ], 422);
        }

        $route = TransportRoute::create($validated + [
            'tenant_id' => $tenant->id,
            'direction' => $validated['direction'] ?? 'both',
            'fee_mode' => $validated['fee_mode'] ?? 'custom',
            'status' => $validated['status'] ?? TransportRoute::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Route created.',
            'data' => $route,
        ], 201);
    }

    public function show(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $route->load([
                'stops' => fn ($q) => $q->withCount(['studentAssignments as active_students_count' => fn ($q) => $q->where('status', StudentTransportAssignment::STATUS_ACTIVE)]),
                'stops.fee:route_id,stop_id,one_way_fee,two_way_fee',
            ]),
        ]);
    }

    public function update(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'route_name' => ['sometimes', 'required', 'string', 'max:150'],
            'route_code' => ['sometimes', 'required', 'string', 'max:30'],
            'start_point' => ['sometimes', 'required', 'string', 'max:200'],
            'end_point' => ['sometimes', 'required', 'string', 'max:200'],
            'total_distance_km' => ['nullable', 'numeric', 'min:0'],
            'estimated_duration_minutes' => ['nullable', 'integer', 'min:0'],
            'direction' => ['sometimes', 'required', Rule::in(TransportRoute::DIRECTIONS)],
            'fee_mode' => ['sometimes', 'required', Rule::in(TransportRoute::FEE_MODES)],
            'status' => ['sometimes', 'required', Rule::in([TransportRoute::STATUS_ACTIVE, TransportRoute::STATUS_INACTIVE])],
            'description' => ['nullable', 'string'],
            'map_polyline' => ['nullable', 'string'],
        ]);

        if (($validated['route_code'] ?? null) && $validated['route_code'] !== $route->route_code) {
            $exists = TransportRoute::where('tenant_id', $route->tenant_id)
                ->where('route_code', $validated['route_code'])
                ->where('id', '!=', $route->id)
                ->exists();

            if ($exists) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This route code already exists.',
                ], 422);
            }
        }

        $route->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Route updated.',
            'data' => $route->fresh(),
        ]);
    }

    public function delete(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $activeStudents = $route->studentAssignments()
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->count();

        if ($activeStudents > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Route has {$activeStudents} active student assignments. Cancel them before deleting the route.",
            ], 422);
        }

        $route->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Route deleted.',
        ]);
    }

    // ── Stop Management (GPS, sequence, times, capacity) ──────────

    public function indexStops(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $route->stops()
                ->withCount(['studentAssignments as active_students_count' => fn ($q) => $q->where('status', StudentTransportAssignment::STATUS_ACTIVE)])
                ->get(),
        ]);
    }

    public function storeStop(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'stop_name' => ['required', 'string', 'max:150'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'maps_link' => ['nullable', 'string', 'max:500'],
            'distance_from_school_km' => ['nullable', 'numeric', 'min:0'],
            'sequence_number' => ['nullable', 'integer', 'min:1'],
            'morning_pickup_time' => ['nullable', 'date_format:H:i'],
            'evening_drop_time' => ['nullable', 'date_format:H:i'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'max_capacity' => ['nullable', 'integer', 'min:0'],
        ]);

        $sequence = $validated['sequence_number']
            ?? ((int) $route->stops()->max('sequence_number')) + 1;

        $stop = $route->stops()->create($validated + [
            'tenant_id' => $route->tenant_id,
            'sequence_number' => $sequence,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Stop added to route.',
            'data' => $stop,
        ], 201);
    }

    public function updateStop(Request $request, TransportRouteStop $stop): JsonResponse
    {
        if ($stop->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'stop_name' => ['sometimes', 'required', 'string', 'max:150'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'maps_link' => ['nullable', 'string', 'max:500'],
            'distance_from_school_km' => ['nullable', 'numeric', 'min:0'],
            'sequence_number' => ['nullable', 'integer', 'min:1'],
            'morning_pickup_time' => ['nullable', 'date_format:H:i'],
            'evening_drop_time' => ['nullable', 'date_format:H:i'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'max_capacity' => ['nullable', 'integer', 'min:0'],
        ]);

        $stop->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Stop updated.',
            'data' => $stop->fresh(),
        ]);
    }

    /** Stop remove — Active Route এ careful (assigned student থাকলে block)। */
    public function deleteStop(Request $request, TransportRouteStop $stop): JsonResponse
    {
        if ($stop->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $activeStudents = $stop->studentAssignments()
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->count();

        if ($activeStudents > 0) {
            return response()->json([
                'status' => 'error',
                'message' => "Stop has {$activeStudents} active student assignments. Reassign them before removing the stop.",
            ], 422);
        }

        $stop->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Stop removed from route.',
        ]);
    }

    /** Stop reorder (drag & drop order → sequence re-number)। */
    public function reorderStops(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'stop_ids' => ['required', 'array', 'min:1'],
            'stop_ids.*' => ['uuid'],
        ]);

        $stops = $route->stops()->whereIn('id', $validated['stop_ids'])->get()->keyBy('id');

        if ($stops->count() !== count($validated['stop_ids'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Some stop IDs do not belong to this route.',
            ], 422);
        }

        DB::transaction(function () use ($validated, $stops) {
            foreach (array_values($validated['stop_ids']) as $index => $stopId) {
                $stops[$stopId]->update(['sequence_number' => $index + 1]);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Stops reordered.',
            'data' => $route->fresh('stops')->stops,
        ]);
    }

    // ── Stop Fees (one-way / two-way আলাদা) ───────────────────────

    public function indexStopFees(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $route->stopFees()
                ->with('stop:id,route_id,stop_name,sequence_number')
                ->get(),
        ]);
    }

    /** Bulk fee set — প্রতিটি stop এর one-way/two-way monthly fee। */
    public function storeStopFees(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'fees' => ['required', 'array', 'min:1'],
            'fees.*.stop_id' => ['required', 'uuid'],
            'fees.*.one_way_fee' => ['nullable', 'numeric', 'min:0'],
            'fees.*.two_way_fee' => ['nullable', 'numeric', 'min:0'],
            'effective_date' => ['nullable', 'date'],
        ]);

        $stopIds = collect($validated['fees'])->pluck('stop_id')->unique();
        $validStops = $route->stops()->whereIn('id', $stopIds)->pluck('id');

        if ($validStops->count() !== $stopIds->count()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Some stop IDs do not belong to this route.',
            ], 422);
        }

        $fees = DB::transaction(function () use ($route, $validated, $request) {
            $result = [];

            foreach ($validated['fees'] as $fee) {
                $result[] = TransportStopFee::updateOrCreate(
                    [
                        'tenant_id' => $route->tenant_id,
                        'stop_id' => $fee['stop_id'],
                    ],
                    [
                        'route_id' => $route->id,
                        'one_way_fee' => $fee['one_way_fee'] ?? 0,
                        'two_way_fee' => $fee['two_way_fee'] ?? 0,
                        'effective_date' => $validated['effective_date'] ?? null,
                        'created_by' => $request->user()->id,
                    ]
                );
            }

            return $result;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Stop fees saved.',
            'data' => $fees,
        ]);
    }
}
