<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverLicense;
use App\Models\Student;
use App\Models\StudentFeeProfile;
use App\Models\StudentTransportAssignment;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\Vehicle;
use App\Models\VehicleRouteAssignment;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Transport Management', description: 'Vehicles, drivers, routes, stops, and student transport assignments.', weight: 80)]
class TransportAssignmentController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    // ── Vehicle-Route Assignment ──────────────────────────────────

    public function indexVehicleAssignments(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $assignments = VehicleRouteAssignment::where('tenant_id', $tenant->id)
            ->when($request->query('route_id'), fn ($q, $routeId) => $q->where('route_id', $routeId))
            ->when($request->query('vehicle_id'), fn ($q, $vehicleId) => $q->where('vehicle_id', $vehicleId))
            ->when($request->query('driver_id'), fn ($q, $driverId) => $q->where('driver_id', $driverId))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with([
                'route:id,route_name,route_code,direction,status',
                'vehicle:id,vehicle_name,registration_number,student_capacity,status,has_expired_documents',
                'driver:id,name_en,name_bn,status',
                'helper:id,name_en,name_bn',
            ])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $assignments,
        ]);
    }

    public function storeVehicleAssignment(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'route_id' => ['required', 'uuid'],
            'vehicle_id' => ['required', 'uuid'],
            'driver_id' => ['nullable', 'uuid'],
            'helper_id' => ['nullable', 'uuid'],
            'assignment_role' => ['nullable', Rule::in(VehicleRouteAssignment::ROLES)],
            'effective_date' => ['required', 'date'],
        ]);

        $route = TransportRoute::where('tenant_id', $tenant->id)->where('id', $validated['route_id'])->firstOrFail();
        $vehicle = Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();

        if ($vehicle->status === Vehicle::STATUS_DISPOSED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Disposed vehicle cannot be assigned to a route.',
            ], 422);
        }

        $driver = null;

        if (! empty($validated['driver_id'])) {
            $driver = Driver::where('tenant_id', $tenant->id)->where('id', $validated['driver_id'])->firstOrFail();

            // Expired License এ Driver কে Assign করা যাবে না
            $currentLicense = $driver->licenses()->where('is_current', true)->orderByDesc('expiry_date')->first();

            if (! $currentLicense) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Driver has no current license on record. Add a license first.',
                ], 422);
            }

            if ($currentLicense->expiry_date->isPast()) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Driver's license expired on {$currentLicense->expiry_date->format('Y-m-d')}. An expired-license driver cannot be assigned.",
                ], 422);
            }
        }

        // Conflict detection — একই vehicle/driver একই সময়ে দুটো route এ নয়
        $conflict = $this->detectConflict($tenant->id, $route, $validated['vehicle_id'], $validated['driver_id'] ?? null);

        if ($conflict !== null) {
            return response()->json([
                'status' => 'error',
                'message' => 'Assignment conflict detected.',
                'conflict' => $conflict,
                'suggestions' => $this->availableSuggestions($tenant->id, $route),
            ], 422);
        }

        $assignment = VehicleRouteAssignment::create($validated + [
            'tenant_id' => $tenant->id,
            'assignment_role' => $validated['assignment_role'] ?? 'primary',
            'status' => VehicleRouteAssignment::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle assigned to route.',
            'warnings' => $vehicle->has_expired_documents
                ? ['Vehicle has expired documents — trips cannot start until resolved (Admin override possible at trip start).']
                : [],
            'data' => $assignment->load(['route:id,route_name,route_code', 'vehicle:id,vehicle_name,registration_number', 'driver:id,name_en']),
        ], 201);
    }

    /** Assignment শেষ (end_date সহ, ইতিহাস থাকে)। */
    public function endVehicleAssignment(Request $request, VehicleRouteAssignment $assignment): JsonResponse
    {
        if ($assignment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'end_date' => ['required', 'date', 'after_or_equal:' . $assignment->effective_date->format('Y-m-d')],
        ]);

        $assignment->update([
            'status' => VehicleRouteAssignment::STATUS_ENDED,
            'end_date' => $validated['end_date'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle-route assignment ended.',
            'data' => $assignment->fresh(),
        ]);
    }

    /** Emergency Vehicle Swap (কারণসহ) — পুরনোটা swapped, নতুন assignment তৈরি। */
    public function swapVehicle(Request $request, VehicleRouteAssignment $assignment): JsonResponse
    {
        if ($assignment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'new_vehicle_id' => ['required', 'uuid'],
            'reason' => ['required', 'string'],
            'effective_date' => ['required', 'date'],
        ]);

        $tenant = $request->user()->tenant;

        $newVehicle = Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['new_vehicle_id'])->firstOrFail();

        if ($newVehicle->status === Vehicle::STATUS_DISPOSED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Disposed vehicle cannot be swapped in.',
            ], 422);
        }

        $conflict = $this->detectConflict($tenant->id, $assignment->route, $validated['new_vehicle_id'], $assignment->driver_id);

        if ($conflict !== null) {
            return response()->json([
                'status' => 'error',
                'message' => 'Swap conflict detected.',
                'conflict' => $conflict,
            ], 422);
        }

        if ($assignment->status !== VehicleRouteAssignment::STATUS_ACTIVE) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only an active assignment can be swapped.',
            ], 422);
        }

        $newAssignment = DB::transaction(function () use ($assignment, $validated, $request) {
            $assignment->update([
                'status' => VehicleRouteAssignment::STATUS_SWAPPED,
                'end_date' => $validated['effective_date'],
                'swap_reason' => $validated['reason'],
            ]);

            return VehicleRouteAssignment::create([
                'tenant_id' => $assignment->tenant_id,
                'route_id' => $assignment->route_id,
                'vehicle_id' => $validated['new_vehicle_id'],
                'driver_id' => $assignment->driver_id,
                'helper_id' => $assignment->helper_id,
                'assignment_role' => $assignment->assignment_role,
                'effective_date' => $validated['effective_date'],
                'status' => VehicleRouteAssignment::STATUS_ACTIVE,
                'swap_reason' => $validated['reason'],
                'created_by' => $request->user()->id,
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Emergency vehicle swap completed.',
            'data' => $newAssignment->load(['route:id,route_name,route_code', 'vehicle:id,vehicle_name,registration_number']),
        ], 201);
    }

    /** Available Vehicle ও Driver এর Suggestion (conflict-free list)। */
    public function availableForRoute(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'route_id' => ['required', 'uuid'],
        ]);

        $route = TransportRoute::where('tenant_id', $tenant->id)->where('id', $validated['route_id'])->firstOrFail();

        return response()->json([
            'status' => 'success',
            'data' => $this->availableSuggestions($tenant->id, $route),
        ]);
    }

    // ── Student Transport Assignment ──────────────────────────────

    public function indexStudentAssignments(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $assignments = StudentTransportAssignment::where('tenant_id', $tenant->id)
            ->when($request->query('route_id'), fn ($q, $routeId) => $q->where('route_id', $routeId))
            ->when($request->query('stop_id'), fn ($q, $stopId) => $q->where('stop_id', $stopId))
            ->when($request->query('student_id'), fn ($q, $studentId) => $q->where('student_id', $studentId))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with([
                'student:id,student_id,name_bn,name_en,is_active',
                'route:id,route_name,route_code',
                'stop:id,route_id,stop_name,sequence_number',
            ])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $assignments,
        ]);
    }

    /**
     * Student কে route + stop এ assign।
     * Capacity ৮০% → warning, ১০০% → block (admin override সহ), full হলে waitlist।
     * Assignment হলে Fee Module এ transport fee auto add (StudentFeeProfile) + parent/student notification।
     */
    public function storeStudentAssignment(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'route_id' => ['required', 'uuid'],
            'stop_id' => ['required', 'uuid'],
            'direction' => ['nullable', Rule::in(StudentTransportAssignment::DIRECTIONS)],
            'transport_type' => ['nullable', Rule::in(StudentTransportAssignment::TRANSPORT_TYPES)],
            'start_date' => ['required', 'date'],
            'waitlist' => ['nullable', 'boolean'],
            'capacity_override' => ['nullable', 'boolean'],
            'override_reason' => ['required_if:capacity_override,true', 'nullable', 'string'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();
        $route = TransportRoute::where('tenant_id', $tenant->id)->where('id', $validated['route_id'])->firstOrFail();
        $stop = TransportRouteStop::where('tenant_id', $tenant->id)
            ->where('id', $validated['stop_id'])
            ->where('route_id', $route->id)
            ->firstOrFail();

        // Already active/waitlisted assignment থাকলে আগেরটা আগে cancel করতে হবে
        $existing = StudentTransportAssignment::where('student_id', $student->id)
            ->whereIn('status', [StudentTransportAssignment::STATUS_ACTIVE, StudentTransportAssignment::STATUS_WAITLISTED])
            ->exists();

        if ($existing) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student already has an active transport assignment. Cancel it before assigning a new one.',
            ], 422);
        }

        $direction = $validated['direction'] ?? 'both';

        // ── Capacity check (route level: primary vehicle এর student_capacity) ──
        $capacity = $this->routeCapacity($route);
        $warnings = [];

        if ($capacity['assigned'] >= $capacity['capacity'] && $capacity['capacity'] > 0) {
            // ১০০% — block, শুধু Admin Override সহ
            if (! ($validated['capacity_override'] ?? false)) {
                if ($validated['waitlist'] ?? false) {
                    return $this->createWaitlisted($tenant, $student, $route, $stop, $direction, $validated, $request);
                }

                return response()->json([
                    'status' => 'error',
                    'message' => 'Route is at 100% capacity. Provide capacity_override with reason, or set waitlist=true.',
                    'capacity' => $capacity,
                ], 422);
            }
        } elseif ($capacity['capacity'] > 0 && $capacity['assigned'] >= floor($capacity['capacity'] * 0.8)) {
            // ৮০% — সতর্কতার সাথে নতুন Assignment
            $warnings[] = 'Route has reached 80% capacity. New assignment added with caution.';
        }

        // ── Stop capacity check ──
        if ($stop->max_capacity !== null && $stop->max_capacity > 0) {
            $stopAssigned = StudentTransportAssignment::where('stop_id', $stop->id)
                ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
                ->count();

            if ($stopAssigned >= $stop->max_capacity && ! ($validated['capacity_override'] ?? false)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Stop '{$stop->stop_name}' is at 100% capacity ({$stop->max_capacity}). Use capacity_override or choose another stop.",
                ], 422);
            }
        }

        $assignment = StudentTransportAssignment::create([
            'tenant_id' => $tenant->id,
            'student_id' => $student->id,
            'route_id' => $route->id,
            'stop_id' => $stop->id,
            'direction' => $direction,
            'transport_type' => $validated['transport_type'] ?? 'school_bus',
            'start_date' => $validated['start_date'],
            'status' => StudentTransportAssignment::STATUS_ACTIVE,
            'capacity_override' => (bool) ($validated['capacity_override'] ?? false),
            'override_reason' => $validated['override_reason'] ?? null,
            'override_by' => ($validated['capacity_override'] ?? false) ? $request->user()->id : null,
            'created_by' => $request->user()->id,
        ]);

        // Assignment হলে Fee Module এ Transport Fee Auto Add
        $this->syncFeeProfile($student, $route, $stop, $direction, $validated['start_date']);

        // Student ও Parent কে Notification (Route, Stop, Pickup Time সহ)
        $this->notifyAssignment($tenant, $assignment, $route, $stop);

        return response()->json([
            'status' => 'success',
            'message' => 'Student assigned to transport.',
            'warnings' => $warnings,
            'data' => $assignment->load(['student:id,student_id,name_bn,name_en', 'route:id,route_name,route_code', 'stop:id,stop_name,sequence_number,morning_pickup_time']),
        ], 201);
    }

    /** Assignment Change (Effective Date সহ) — আগেরটা ended, নতুনটা active। */
    public function updateStudentAssignment(Request $request, StudentTransportAssignment $assignment): JsonResponse
    {
        if ($assignment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($assignment->status !== StudentTransportAssignment::STATUS_ACTIVE) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only an active assignment can be changed.',
            ], 422);
        }

        $validated = $request->validate([
            'route_id' => ['required', 'uuid'],
            'stop_id' => ['required', 'uuid'],
            'direction' => ['nullable', Rule::in(StudentTransportAssignment::DIRECTIONS)],
            'effective_date' => ['required', 'date'],
        ]);

        $tenant = $request->user()->tenant;

        $route = TransportRoute::where('tenant_id', $tenant->id)->where('id', $validated['route_id'])->firstOrFail();
        $stop = TransportRouteStop::where('tenant_id', $tenant->id)
            ->where('id', $validated['stop_id'])
            ->where('route_id', $route->id)
            ->firstOrFail();

        $direction = $validated['direction'] ?? $assignment->direction;

        // নতুন route/stop এ capacity check
        $capacity = $this->routeCapacity($route);
        $warnings = [];

        if ($route->id !== $assignment->route_id) {
            if ($capacity['capacity'] > 0 && $capacity['assigned'] >= $capacity['capacity']) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Target route is at 100% capacity.',
                    'capacity' => $capacity,
                ], 422);
            }

            if ($capacity['capacity'] > 0 && $capacity['assigned'] >= floor($capacity['capacity'] * 0.8)) {
                $warnings[] = 'Target route has reached 80% capacity.';
            }
        }

        $newAssignment = DB::transaction(function () use ($assignment, $validated, $route, $stop, $direction, $request) {
            $assignment->update([
                'status' => StudentTransportAssignment::STATUS_ENDED,
                'end_date' => $validated['effective_date'],
            ]);

            return StudentTransportAssignment::create([
                'tenant_id' => $assignment->tenant_id,
                'student_id' => $assignment->student_id,
                'route_id' => $route->id,
                'stop_id' => $stop->id,
                'direction' => $direction,
                'transport_type' => $assignment->transport_type,
                'start_date' => $validated['effective_date'],
                'status' => StudentTransportAssignment::STATUS_ACTIVE,
                'created_by' => $request->user()->id,
            ]);
        });

        $this->syncFeeProfile($assignment->student, $route, $stop, $direction, $validated['effective_date']);
        $this->notifyAssignment($tenant, $newAssignment, $route, $stop);

        return response()->json([
            'status' => 'success',
            'message' => 'Student transport assignment changed with effective date. Previous assignment kept in history.',
            'warnings' => $warnings,
            'data' => $newAssignment->load(['student:id,student_id,name_bn,name_en', 'route:id,route_name,route_code', 'stop:id,stop_name,sequence_number,morning_pickup_time']),
        ], 201);
    }

    /** Assignment বাতিল (TC বা অন্য কারণে) — fee opt-out + waitlist auto notify। */
    public function cancelStudentAssignment(Request $request, StudentTransportAssignment $assignment): JsonResponse
    {
        if ($assignment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if (in_array($assignment->status, [StudentTransportAssignment::STATUS_CANCELLED, StudentTransportAssignment::STATUS_ENDED])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Assignment is already cancelled or ended.',
            ], 422);
        }

        $validated = $request->validate([
            'cancel_reason' => ['required', 'string'],
        ]);

        $tenant = $request->user()->tenant;
        $route = $assignment->route;
        $student = $assignment->student;

        $assignment->update([
            'status' => StudentTransportAssignment::STATUS_CANCELLED,
            'end_date' => now()->toDateString(),
            'cancel_reason' => $validated['cancel_reason'],
        ]);

        // Transport না নিলে Fee বিল এ আসবে না
        if ($student) {
            StudentFeeProfile::updateOrCreate(
                ['student_id' => $student->id],
                [
                    'tenant_id' => $tenant->id,
                    'transport_opt_in' => false,
                ]
            );
        }

        // Seat Available হলে Waitlist থেকে Auto Notify (first come first served)
        $notified = $this->notifyNextWaitlisted($tenant, $route);

        return response()->json([
            'status' => 'success',
            'message' => 'Student transport assignment cancelled.',
            'waitlist_notified' => $notified,
            'data' => $assignment->fresh(),
        ]);
    }

    /** Capacity Report — route level + stop level utilization। */
    public function routeCapacityReport(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $capacity = $this->routeCapacity($route);

        $stops = $route->stops()
            ->withCount(['studentAssignments as active_students' => fn ($q) => $q->where('status', StudentTransportAssignment::STATUS_ACTIVE)])
            ->get()
            ->map(function ($stop) {
                $max = (int) ($stop->max_capacity ?? 0);
                $assigned = (int) $stop->active_students;
                $level = $max > 0 ? ($assigned / $max) : 0;

                return [
                    'stop_id' => $stop->id,
                    'stop_name' => $stop->stop_name,
                    'sequence_number' => $stop->sequence_number,
                    'max_capacity' => $max,
                    'assigned' => $assigned,
                    'available' => max($max - $assigned, 0),
                    'utilization_percent' => $max > 0 ? round($level * 100, 1) : null,
                    'warning' => $max > 0 && $level >= 0.8 && $level < 1,
                    'blocked' => $max > 0 && $level >= 1,
                ];
            });

        return response()->json([
            'status' => 'success',
            'data' => [
                'route' => [
                    'route_id' => $route->id,
                    'route_name' => $route->route_name,
                    'route_code' => $route->route_code,
                ],
                'vehicle_capacity' => $capacity,
                'stops' => $stops,
                'waitlisted' => $route->studentAssignments()
                    ->where('status', StudentTransportAssignment::STATUS_WAITLISTED)
                    ->orderBy('waitlist_position')
                    ->count(),
            ],
        ]);
    }

    /** Route ar waitlist (First Come First Served order এ)। */
    public function routeWaitlist(Request $request, TransportRoute $route): JsonResponse
    {
        if ($route->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $route->studentAssignments()
                ->where('status', StudentTransportAssignment::STATUS_WAITLISTED)
                ->with(['student:id,student_id,name_bn,name_en', 'stop:id,stop_name,sequence_number'])
                ->orderBy('waitlist_position')
                ->get(),
        ]);
    }

    // ── Internals ─────────────────────────────────────────────────

    /** Conflict: একই vehicle/driver একই সময়ে (direction overlap) দুটো route এ নয়। */
    private function detectConflict(string $tenantId, TransportRoute $route, string $vehicleId, ?string $driverId): ?array
    {
        $active = VehicleRouteAssignment::where('tenant_id', $tenantId)
            ->where('status', VehicleRouteAssignment::STATUS_ACTIVE)
            ->where(function ($q) use ($vehicleId, $driverId) {
                $q->where('vehicle_id', $vehicleId);

                if ($driverId) {
                    $q->orWhere('driver_id', $driverId);
                }
            })
            ->with(['route:id,route_name,route_code,direction', 'vehicle:id,vehicle_name,registration_number'])
            ->get();

        foreach ($active as $existing) {
            if ($this->directionsOverlap($route->direction, $existing->route->direction)) {
                return [
                    'type' => $existing->vehicle_id === $vehicleId ? 'vehicle' : 'driver',
                    'vehicle' => $existing->vehicle?->vehicle_name . ' (' . $existing->vehicle?->registration_number . ')',
                    'driver' => $driverId,
                    'conflicts_with_route' => $existing->route?->route_name . ' (' . $existing->route?->route_code . ')',
                    'detail' => 'Same ' . ($existing->vehicle_id === $vehicleId ? 'vehicle' : 'driver') . ' is already actively assigned to a route with overlapping direction.',
                ];
            }
        }

        return null;
    }

    private function directionsOverlap(string $a, string $b): bool
    {
        if ($a === 'both' || $b === 'both') {
            return true;
        }

        return $a === $b;
    }

    /** Conflict-free vehicle ও driver suggestion। */
    private function availableSuggestions(string $tenantId, TransportRoute $route): array
    {
        $conflictingVehicleIds = VehicleRouteAssignment::where('tenant_id', $tenantId)
            ->where('status', VehicleRouteAssignment::STATUS_ACTIVE)
            ->whereHas('route', fn ($q) => $q->whereIn('direction', $this->overlappingDirections($route->direction)))
            ->pluck('vehicle_id')
            ->unique();

        $conflictingDriverIds = VehicleRouteAssignment::where('tenant_id', $tenantId)
            ->where('status', VehicleRouteAssignment::STATUS_ACTIVE)
            ->whereNotNull('driver_id')
            ->whereHas('route', fn ($q) => $q->whereIn('direction', $this->overlappingDirections($route->direction)))
            ->pluck('driver_id')
            ->unique();

        $vehicles = Vehicle::where('tenant_id', $tenantId)
            ->whereNotIn('status', [Vehicle::STATUS_DISPOSED, Vehicle::STATUS_INACTIVE])
            ->whereNotIn('id', $conflictingVehicleIds)
            ->get(['id', 'vehicle_name', 'registration_number', 'vehicle_type', 'student_capacity', 'status']);

        $drivers = Driver::where('tenant_id', $tenantId)
            ->where('status', Driver::STATUS_ACTIVE)
            ->whereNotIn('id', $conflictingDriverIds)
            ->whereDoesntHave('licenses', fn ($q) => $q->where('is_current', true)->whereDate('expiry_date', '<', now()))
            ->with(['currentLicense' => fn ($q) => $q->select('id', 'driver_id', 'license_number', 'expiry_date', 'is_current')])
            ->get(['id', 'name_en', 'name_bn', 'phone_primary']);

        return [
            'vehicles' => $vehicles,
            'drivers' => $drivers,
        ];
    }

    private function overlappingDirections(string $direction): array
    {
        return $direction === 'both' ? ['morning', 'evening', 'both'] : [$direction, 'both'];
    }

    /** Route capacity: primary vehicle এর student_capacity vs active assigned। */
    private function routeCapacity(TransportRoute $route): array
    {
        $primaryAssignment = $route->vehicleAssignments()
            ->where('status', VehicleRouteAssignment::STATUS_ACTIVE)
            ->where('assignment_role', 'primary')
            ->with('vehicle:id,vehicle_name,registration_number,student_capacity')
            ->first();

        $vehicleCapacity = $primaryAssignment?->vehicle?->student_capacity ?? 0;
        $assigned = $route->studentAssignments()
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->count();

        $comfortable = (int) floor($vehicleCapacity * 0.8);
        $utilization = $vehicleCapacity > 0 ? round($assigned / $vehicleCapacity * 100, 1) : 0;

        return [
            'vehicle' => $primaryAssignment?->vehicle ? $primaryAssignment->vehicle->vehicle_name . ' (' . $primaryAssignment->vehicle->registration_number . ')' : null,
            'capacity' => (int) $vehicleCapacity,
            'comfortable_capacity' => $comfortable,
            'assigned' => $assigned,
            'available' => max($vehicleCapacity - $assigned, 0),
            'utilization_percent' => $vehicleCapacity > 0 ? $utilization : null,
            'warning' => $vehicleCapacity > 0 && $assigned >= $comfortable && $assigned < $vehicleCapacity,
            'blocked' => $vehicleCapacity > 0 && $assigned >= $vehicleCapacity,
        ];
    }

    /** Waitlist entry (First Come First Served position)। */
    private function createWaitlisted($tenant, Student $student, TransportRoute $route, TransportRouteStop $stop, string $direction, array $validated, Request $request): JsonResponse
    {
        $position = ((int) $route->studentAssignments()
            ->where('status', StudentTransportAssignment::STATUS_WAITLISTED)
            ->max('waitlist_position')) + 1;

        $assignment = StudentTransportAssignment::create([
            'tenant_id' => $tenant->id,
            'student_id' => $student->id,
            'route_id' => $route->id,
            'stop_id' => $stop->id,
            'direction' => $direction,
            'transport_type' => $validated['transport_type'] ?? 'school_bus',
            'start_date' => $validated['start_date'],
            'status' => StudentTransportAssignment::STATUS_WAITLISTED,
            'waitlist_position' => $position,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Route is full — student added to waitlist. You will be notified when a seat becomes available.',
            'data' => $assignment->load(['student:id,student_id,name_bn,name_en', 'route:id,route_name,route_code', 'stop:id,stop_name,sequence_number']),
        ], 201);
    }

    /** Fee Module link — transport fee auto add (StudentFeeProfile fields)। */
    private function syncFeeProfile(Student $student, TransportRoute $route, TransportRouteStop $stop, string $direction, string $effectiveDate): void
    {
        StudentFeeProfile::updateOrCreate(
            ['student_id' => $student->id],
            [
                'tenant_id' => $student->tenant_id,
                'transport_opt_in' => true,
                'transport_route' => $route->route_name,
                'transport_stop' => $stop->stop_name,
                'transport_plan' => $direction === 'both' ? 'two_way' : 'one_way',
                'transport_effective_date' => $effectiveDate,
            ]
        );
    }

    /** Student ও Parent কে Notification (Route, Stop, Pickup Time সহ)। */
    private function notifyAssignment($tenant, StudentTransportAssignment $assignment, TransportRoute $route, TransportRouteStop $stop): void
    {
        $this->notifications->trigger($tenant->id, 'transport.assigned', [
            'student_name' => $assignment->student?->name_bn ?? $assignment->student?->name_en,
            'route_name' => $route->route_name,
            'stop_name' => $stop->stop_name,
            'pickup_time' => $stop->morning_pickup_time?->format('H:i') ?? 'সময় নির্ধারিত নয়',
            'school_name' => $tenant?->name_bn ?? $tenant?->name_en,
        ], ['student_ids' => [$assignment->student_id]]);
    }

    /** Waitlist এর পরের জনকে seat available notify। */
    private function notifyNextWaitlisted($tenant, TransportRoute $route): ?array
    {
        if (! $route) {
            return null;
        }

        $next = $route->studentAssignments()
            ->where('status', StudentTransportAssignment::STATUS_WAITLISTED)
            ->orderBy('waitlist_position')
            ->first();

        if (! $next) {
            return null;
        }

        $result = $this->notifications->trigger($tenant->id, 'bus.alert', [
            'student_name' => $next->student?->name_bn ?? $next->student?->name_en,
            'route_name' => $route->route_name,
            'message' => "Route {$route->route_name} এ seat available হয়েছে। Waitlist position: {$next->waitlist_position}.",
            'school_name' => $tenant?->name_bn ?? $tenant?->name_en,
        ], ['student_ids' => [$next->student_id]]);

        return [
            'student_id' => $next->student_id,
            'waitlist_position' => $next->waitlist_position,
            'queued' => $result['queued'] ?? 0,
        ];
    }
}
