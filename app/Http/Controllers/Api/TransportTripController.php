<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverAttendance;
use App\Models\Student;
use App\Models\StudentTransportAssignment;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportTrip;
use App\Models\TransportTripCancellation;
use App\Models\TripBoarding;
use App\Models\TripLocation;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Transport Management', description: 'Vehicles, drivers, routes, trips, fuel, maintenance, and transport finance.', weight: 80)]
class TransportTripController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    // ── Trip list ─────────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $trips = TransportTrip::where('tenant_id', $tenant->id)
            ->when($request->query('route_id'), fn ($q, $id) => $q->where('route_id', $id))
            ->when($request->query('vehicle_id'), fn ($q, $id) => $q->where('vehicle_id', $id))
            ->when($request->query('driver_id'), fn ($q, $id) => $q->where('driver_id', $id))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('date'), fn ($q, $date) => $q->whereDate('trip_date', $date))
            ->with([
                'route:id,route_name,route_code,direction',
                'vehicle:id,vehicle_name,registration_number',
                'driver:id,name_en,name_bn',
                'helper:id,name_en,name_bn',
            ])
            ->orderByDesc('trip_date')
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $trips,
        ]);
    }

    // ── Trip Start (checklist সহ) ─────────────────────────────────

    /**
     * Trip Start — আগে Checklist:
     * Vehicle Document (expired থাকলে block, Admin Override সহ), Driver License,
     * Fuel Level (minimum এর নিচে warning), Vehicle Condition।
     * Start হলে: Trip code, Start time + GPS, boarding rows (route এর student),
     * driver auto-present, manager notification।
     */
    public function start(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'route_id' => ['required', 'uuid'],
            'vehicle_id' => ['required', 'uuid'],
            'driver_id' => ['nullable', 'uuid'],
            'helper_id' => ['nullable', 'uuid'],
            'trip_type' => ['required', Rule::in(TransportTrip::TRIP_TYPES)],
            'trip_date' => ['required', 'date'],
            'checklist' => ['required', 'array'],
            'checklist.documents_ok' => ['required', 'boolean'],
            'checklist.license_ok' => ['required', 'boolean'],
            'checklist.fuel_level' => ['required', 'string'], // empty|low|ok (নির্ধারিত minimum এর নিচে হলে warning)
            'checklist.condition_ok' => ['required', 'boolean'],
            'override_reason' => ['nullable', 'string', 'required_if:checklist.documents_ok,false'],
            'start_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'start_lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $route = TransportRoute::where('tenant_id', $tenant->id)->where('id', $validated['route_id'])->firstOrFail();
        $vehicle = Vehicle::where('tenant_id', $tenant->id)->where('id', $validated['vehicle_id'])->firstOrFail();
        $driver = null;

        if ($validated['driver_id'] ?? null) {
            $driver = Driver::where('tenant_id', $tenant->id)->where('id', $validated['driver_id'])->firstOrFail();
        }

        $errors = [];
        $warnings = [];

        // ১) Vehicle Document Check — Expired থাকলে Trip Start করা যাবে না (Admin Override সহ)
        if ($vehicle->has_expired_documents) {
            if ($validated['checklist']['documents_ok'] === true || empty($validated['override_reason'])) {
                $errors[] = 'Vehicle has expired documents. Trip start is blocked unless admin override reason is provided (checklist.documents_ok=false + override_reason).';
            } else {
                $warnings[] = 'Admin override active: vehicle has expired documents.';
            }
        }

        // ২) Driver License Check — expired license এ trip নয়
        if ($driver) {
            $license = $driver->licenses()->where('is_current', true)->orderByDesc('expiry_date')->first();

            if (! $license) {
                $errors[] = 'Driver has no current license on record.';
            } elseif ($license->expiry_date->isPast()) {
                $errors[] = "Driver license expired on {$license->expiry_date->format('Y-m-d')} — trip cannot start.";
            }
        }

        // ৩) Fuel Level Check — warning
        if ($validated['checklist']['fuel_level'] === 'low') {
            $warnings[] = 'Fuel level below minimum — refuel recommended.';
        }

        // ৪) Vehicle Condition
        if ($validated['checklist']['condition_ok'] === false) {
            $errors[] = 'Vehicle condition report shows issue — resolve before trip start.';
        }

        // Vehicle status check
        if (in_array($vehicle->status, [Vehicle::STATUS_DISPOSED, Vehicle::STATUS_ON_MAINTENANCE, Vehicle::STATUS_INACTIVE])) {
            $errors[] = "Vehicle status is '{$vehicle->status}' — trip cannot start.";
        }

        if ($errors !== []) {
            return response()->json([
                'status' => 'error',
                'message' => 'Trip start checklist failed.',
                'checklist_errors' => $errors,
                'warnings' => $warnings,
            ], 422);
        }

        // Same vehicle একই সময়ে already in_progress trip আছে কিনা
        $activeTrip = TransportTrip::where('tenant_id', $tenant->id)
            ->where('vehicle_id', $vehicle->id)
            ->where('status', TransportTrip::STATUS_IN_PROGRESS)
            ->exists();

        if ($activeTrip) {
            return response()->json([
                'status' => 'error',
                'message' => 'Vehicle already has an in-progress trip. End it first.',
            ], 422);
        }

        $trip = DB::transaction(function () use ($tenant, $validated, $route, $vehicle, $driver, $request) {
            $trip = TransportTrip::create([
                'tenant_id' => $tenant->id,
                'trip_code' => 'TRP-' . now()->format('ymd') . '-' . strtoupper(Str::random(4)),
                'route_id' => $route->id,
                'vehicle_id' => $vehicle->id,
                'driver_id' => $driver?->id,
                'helper_id' => $validated['helper_id'] ?? null,
                'trip_type' => $validated['trip_type'],
                'trip_date' => $validated['trip_date'],
                'checklist' => $validated['checklist'],
                'override_by' => $vehicle->has_expired_documents ? $request->user()->id : null,
                'override_reason' => $vehicle->has_expired_documents ? ($validated['override_reason'] ?? null) : null,
                'started_at' => now(),
                'start_lat' => $validated['start_lat'] ?? null,
                'start_lng' => $validated['start_lng'] ?? null,
                'status' => TransportTrip::STATUS_IN_PROGRESS,
                'created_by' => $request->user()->id,
            ]);

            // Boarding rows — route এর active student গুলো
            $assignments = StudentTransportAssignment::where('route_id', $route->id)
                ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
                ->get(['id', 'student_id', 'stop_id']);

            foreach ($assignments as $assignment) {
                TripBoarding::firstOrCreate([
                    'trip_id' => $trip->id,
                    'student_id' => $assignment->student_id,
                ], [
                    'tenant_id' => $tenant->id,
                    'stop_id' => $assignment->stop_id,
                    'boarding_status' => TripBoarding::BOARDING_NOT_BOARDED,
                    'created_by' => $request->user()->id,
                ]);
            }

            // Trip Start করলে Driver automatically Present
            if ($driver) {
                $shift = $validated['trip_type'] === 'morning_pickup' ? 'morning' : ($validated['trip_type'] === 'evening_drop' ? 'evening' : 'full_day');

                DriverAttendance::updateOrCreate(
                    [
                        'driver_id' => $driver->id,
                        'attendance_date' => $trip->trip_date->toDateString(),
                        'shift' => $shift,
                    ],
                    [
                        'tenant_id' => $tenant->id,
                        'status' => DriverAttendance::STATUS_PRESENT,
                        'method' => 'auto_trip',
                        'trip_id' => $trip->id,
                        'marked_by' => $request->user()->id,
                    ]
                );
            }

            // Vehicle status On Trip
            $vehicle->update(['status' => Vehicle::STATUS_ON_TRIP]);

            return $trip;
        });

        // Transport Manager কে Notification
        $this->notifyManagers($tenant, 'transport.trip.started', [
            'route_name' => $route->route_name,
            'vehicle_name' => $vehicle->vehicle_name,
            'trip_code' => $trip->trip_code,
            'start_time' => now()->format('H:i'),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Trip started. Boarding list ready.',
            'warnings' => $warnings,
            'data' => $trip->load(['route:id,route_name,route_code', 'vehicle:id,vehicle_name,registration_number', 'driver:id,name_en,name_bn']),
        ], 201);
    }

    // ── Trip End + Report ─────────────────────────────────────────

    public function end(Request $request, TransportTrip $trip): JsonResponse
    {
        if ($trip->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($trip->status !== TransportTrip::STATUS_IN_PROGRESS) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only an in-progress trip can be ended.',
            ], 422);
        }

        $validated = $request->validate([
            'end_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'end_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'total_distance_km' => ['nullable', 'numeric', 'min:0'],
            'report_incident' => ['nullable', 'boolean'],
            'report_delay_reason' => ['nullable', 'string', 'max:255'],
            'report_vehicle_issue' => ['nullable', 'boolean'],
            'report_notes' => ['nullable', 'string'],
        ]);

        $durationMinutes = $trip->started_at ? (int) ceil(now()->diffInMinutes($trip->started_at)) : null;
        $absentCount = $trip->boardings()->where('boarding_status', TripBoarding::BOARDING_NOT_BOARDED)->count();

        $trip->update($validated + [
            'ended_at' => now(),
            'total_distance_km' => $validated['total_distance_km'] ?? $trip->total_distance_km,
            'total_duration_minutes' => $durationMinutes,
            'report_absent_count' => $absentCount,
            'status' => TransportTrip::STATUS_COMPLETED,
        ]);

        // Vehicle status Active (রাস্তায় আছে বা Available)
        $trip->vehicle?->update(['status' => Vehicle::STATUS_ACTIVE]);

        return response()->json([
            'status' => 'success',
            'message' => 'Trip ended. Report submitted for manager review.',
            'data' => $trip->fresh(),
        ]);
    }

    /** Manager review — report submit হলে review করবে। */
    public function review(Request $request, TransportTrip $trip): JsonResponse
    {
        if ($trip->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($trip->status !== TransportTrip::STATUS_COMPLETED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a completed trip report can be reviewed.',
            ], 422);
        }

        $trip->update([
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Trip report reviewed.',
            'data' => $trip->fresh(),
        ]);
    }

    // ── GPS Tracking (live location) ──────────────────────────────

    /** Device location push (প্রতি ১৫-৩০ সেকেন্ডে)। */
    public function recordLocation(Request $request, TransportTrip $trip): JsonResponse
    {
        if ($trip->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'speed_kmh' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($trip->status !== TransportTrip::STATUS_IN_PROGRESS) {
            return response()->json([
                'status' => 'error',
                'message' => 'Location can only be pushed for an in-progress trip.',
            ], 422);
        }

        TripLocation::create([
            'tenant_id' => $trip->tenant_id,
            'trip_id' => $trip->id,
            'vehicle_id' => $trip->vehicle_id,
            'latitude' => $validated['latitude'],
            'longitude' => $validated['longitude'],
            'speed_kmh' => $validated['speed_kmh'] ?? null,
            'recorded_at' => now(),
        ]);

        // "Bus আপনার Stop এর কাছে আসছে" — নির্ধারিত দূরত্বে (২ km)
        $this->notifyApproachingStop($trip, (float) $validated['latitude'], (float) $validated['longitude']);

        return response()->json([
            'status' => 'success',
            'message' => 'Location recorded.',
        ], 201);
    }

    /** Live position + পরের stop দূরত্ব/ETA (Parent App ও Admin Dashboard)। */
    public function livePosition(Request $request, TransportTrip $trip): JsonResponse
    {
        if ($trip->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $last = $trip->locations()->latest('recorded_at')->first();

        if (! $last) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'trip' => $trip->only(['id', 'trip_code', 'status', 'started_at', 'trip_type']),
                    'current_position' => null,
                    'message' => 'No GPS data yet for this trip.',
                ],
            ]);
        }

        $avgSpeed = max($trip->locations()->avg('speed_kmh') ?? 30, 10);
        $speed = ($last->speed_kmh !== null && $last->speed_kmh > 0) ? $last->speed_kmh : $avgSpeed;

        // পরের un-reached stops (এই trip এ এখনো boarded না হওয়া student এর stop গুলো)
        $pendingStopIds = $trip->boardings()
            ->where('boarding_status', TripBoarding::BOARDING_NOT_BOARDED)
            ->pluck('stop_id')
            ->unique();

        $stops = TransportRouteStop::whereIn('id', $pendingStopIds)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->orderBy('sequence_number')
            ->get(['id', 'stop_name', 'sequence_number', 'latitude', 'longitude']);

        $nextStop = null;

        foreach ($stops as $stop) {
            $distance = $this->haversineKm((float) $last->latitude, (float) $last->longitude, (float) $stop->latitude, (float) $stop->longitude);

            $nextStop = [
                'stop_name' => $stop->stop_name,
                'sequence_number' => $stop->sequence_number,
                'distance_km' => round($distance, 2),
                'eta_minutes' => (int) ceil($distance / $speed * 60),
            ];
            break;
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'trip' => $trip->only(['id', 'trip_code', 'status', 'started_at', 'trip_type']),
                'route' => $trip->route?->only(['id', 'route_name', 'route_code']),
                'vehicle' => $trip->vehicle?->only(['id', 'vehicle_name', 'registration_number']),
                'current_position' => [
                    'latitude' => $last->latitude,
                    'longitude' => $last->longitude,
                    'speed_kmh' => $last->speed_kmh,
                    'recorded_at' => $last->recorded_at,
                ],
                'next_stop' => $nextStop,
                'path' => $trip->locations()->latest('recorded_at')->limit(100)->get(['latitude', 'longitude', 'recorded_at'])->reverse()->values(),
            ],
        ]);
    }

    // ── Student Boarding / Deboarding ─────────────────────────────

    /** Stop এ পৌঁছালে সেই Stop এর student list (quick tap/QR/RFID)। */
    public function stopStudents(Request $request, TransportTrip $trip, TransportRouteStop $stop): JsonResponse
    {
        if ($trip->tenant_id !== $request->user()->tenant->id || $stop->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $boardings = $trip->boardings()
            ->where('stop_id', $stop->id)
            ->with('student:id,student_id,name_bn,name_en')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $boardings,
        ]);
    }

    /**
     * Boarding mark — manual/QR/RFID।
     * Real-time parent notification: "আপনার সন্তান [নাম] বাসে উঠেছে। [সময়]"
     */
    public function boardStudent(Request $request, TransportTrip $trip): JsonResponse
    {
        if ($trip->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($trip->status !== TransportTrip::STATUS_IN_PROGRESS) {
            return response()->json([
                'status' => 'error',
                'message' => 'Boarding can only be marked on an in-progress trip.',
            ], 422);
        }

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'method' => ['required', Rule::in(TripBoarding::METHODS)],
        ]);

        $boarding = $trip->boardings()->where('student_id', $validated['student_id'])->first();

        if (! $boarding) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student is not on this trip\'s boarding list.',
            ], 422);
        }

        if ($boarding->boarding_status === TripBoarding::BOARDING_BOARDED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student already boarded at ' . $boarding->boarded_at?->format('H:i') . '.',
            ], 422);
        }

        $boarding->update([
            'boarding_status' => TripBoarding::BOARDING_BOARDED,
            'boarded_at' => now(),
            'board_method' => $validated['method'],
            'not_boarded_reason' => null,
        ]);

        // Parent কে Real-time Notification
        $tenant = $request->user()->tenant;
        $student = $boarding->student;

        $this->notifications->trigger($tenant->id, 'transport.boarding', [
            'student_name' => $student?->name_bn ?? $student?->name_en,
            'time' => now()->format('H:i'),
            'route_name' => $trip->route?->route_name,
        ], ['student_ids' => [$validated['student_id']]]);

        return response()->json([
            'status' => 'success',
            'message' => 'Student boarded. Parent notified.',
            'data' => $boarding->fresh(),
        ]);
    }

    /**
     * Not-boarded mark (কারণ সহ) — parent কে absent notification।
     */
    public function markNotBoarded(Request $request, TransportTrip $trip): JsonResponse
    {
        if ($trip->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $boarding = $trip->boardings()->where('student_id', $validated['student_id'])->first();

        if (! $boarding) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student is not on this trip\'s boarding list.',
            ], 422);
        }

        if ($boarding->boarding_status === TripBoarding::BOARDING_BOARDED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student already boarded — cannot mark not-boarded.',
            ], 422);
        }

        $boarding->update([
            'not_boarded_reason' => $validated['reason'] ?? 'Student absent at stop',
        ]);

        // Absent Mark হলে Parent কে Notification
        $tenant = $request->user()->tenant;
        $student = $boarding->student;

        $this->notifications->trigger($tenant->id, 'transport.student.absent', [
            'student_name' => $student?->name_bn ?? $student?->name_en,
            'route_name' => $trip->route?->route_name,
            'date' => $trip->trip_date->format('Y-m-d'),
            'reason' => $validated['reason'] ?? 'Student did not board',
        ], ['student_ids' => [$validated['student_id']]]);

        return response()->json([
            'status' => 'success',
            'message' => 'Marked not-boarded. Parent notified.',
            'data' => $boarding->fresh(),
        ]);
    }

    /**
     * Deboarding — "আপনার সন্তান [নাম] [Stop নাম] এ নেমেছে। [সময়]"
     * ঠিক stop এ নামেনি (not_dropped) হলে alert।
     */
    public function dropStudent(Request $request, TransportTrip $trip): JsonResponse
    {
        if ($trip->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'drop_stop_id' => ['nullable', 'uuid'],
            'dropped' => ['required', 'boolean'],
        ]);

        $boarding = $trip->boardings()->where('student_id', $validated['student_id'])->first();

        if (! $boarding) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student is not on this trip\'s boarding list.',
            ], 422);
        }

        $boarding->update([
            'drop_status' => $validated['dropped'] ? TripBoarding::DROP_DROPPED : TripBoarding::DROP_NOT_DROPPED,
            'dropped_at' => now(),
            'drop_stop_id' => $validated['drop_stop_id'] ?? $boarding->stop_id,
        ]);

        $tenant = $request->user()->tenant;
        $student = $boarding->student;
        $dropStop = $boarding->dropStop ?? $boarding->stop;

        if ($validated['dropped']) {
            $this->notifications->trigger($tenant->id, 'transport.dropping', [
                'student_name' => $student?->name_bn ?? $student?->name_en,
                'stop_name' => $dropStop?->stop_name,
                'time' => now()->format('H:i'),
            ], ['student_ids' => [$validated['student_id']]]);
        } else {
            // Not Dropped — Alert (admin + parent)
            $this->notifications->trigger($tenant->id, 'bus.alert', [
                'student_name' => $student?->name_bn ?? $student?->name_en,
                'route_name' => $trip->route?->route_name,
                'message' => 'সতর্কতা: সন্তান নির্ধারিত stop এ নামেনি।',
                'school_name' => $tenant?->name_bn ?? $tenant?->name_en,
            ], ['student_ids' => [$validated['student_id']]]);

            $this->notifyManagers($tenant, 'bus.alert', [
                'student_name' => $student?->name_bn ?? $student?->name_en,
                'route_name' => $trip->route?->route_name,
                'message' => 'Student did not drop at designated stop — immediate attention required.',
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $validated['dropped'] ? 'Student dropped. Parent notified.' : 'Not-dropped alert sent (admin + parent).',
            'data' => $boarding->fresh(),
        ]);
    }

    // ── Delay Report & Notification ───────────────────────────────

    /**
     * Delay report — নির্দিষ্ট সময়ের বেশি দেরি হলে parent ও school admin কে
     * notification (কতটুকু delay + updated ETA + কারণ)।
     */
    public function reportDelay(Request $request, TransportTrip $trip): JsonResponse
    {
        if ($trip->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'delay_minutes' => ['required', 'integer', 'min:1'],
            'reason' => ['required', Rule::in(['traffic_jam', 'breakdown', 'accident', 'weather', 'driver_issue', 'road_construction', 'custom'])],
            'custom_reason' => ['required_if:reason,custom', 'nullable', 'string', 'max:255'],
            'updated_eta_minutes' => ['nullable', 'integer', 'min:0'],
        ]);

        $trip->update([
            'report_delay_reason' => $validated['reason'] === 'custom'
                ? ($validated['custom_reason'] ?? 'custom')
                : $validated['reason'],
        ]);

        $tenant = $request->user()->tenant;
        $route = $trip->route;

        // ঐ route এর সব active student এর parent
        $studentIds = StudentTransportAssignment::where('route_id', $trip->route_id)
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->pluck('student_id')
            ->all();

        $reasonLabel = $this->delayReasonLabel($validated['reason'], $validated['custom_reason'] ?? null);

        if ($studentIds !== []) {
            $this->notifications->trigger($tenant->id, 'transport.trip.delay', [
                'route_name' => $route?->route_name,
                'delay_minutes' => (string) $validated['delay_minutes'],
                'reason' => $reasonLabel,
                'eta_minutes' => (string) ($validated['updated_eta_minutes'] ?? $validated['delay_minutes']),
            ], ['student_ids' => $studentIds]);
        }

        // School Admin কে Notification
        $this->notifyManagers($tenant, 'transport.trip.delay', [
            'route_name' => $route?->route_name,
            'trip_code' => $trip->trip_code,
            'delay_minutes' => (string) $validated['delay_minutes'],
            'reason' => $reasonLabel,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Delay reported. Parents and admin notified.',
            'data' => $trip->fresh(),
        ]);
    }

    // ── Trip Cancel (full / partial) ──────────────────────────────

    /**
     * Trip cancel — কারণসহ। Cancel হলে সাথে সাথে সব Parent কে SMS ও App
     * notification + School Admin কে notification (কারণ + পরামর্শ)।
     * Partial: শুধু morning/evening + নির্দিষ্ট route।
     */
    public function cancel(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'route_id' => ['required', 'uuid'],
            'trip_type' => ['required', Rule::in(TransportTripCancellation::TRIP_SCOPES)],
            'cancel_date' => ['required', 'date'],
            'reason_category' => ['required', Rule::in(TransportTripCancellation::REASONS)],
            'reason' => ['required', 'string', 'max:255'],
            'suggestion' => ['nullable', 'string', 'max:255'],
        ]);

        $route = TransportRoute::where('tenant_id', $tenant->id)->where('id', $validated['route_id'])->firstOrFail();

        $studentIds = StudentTransportAssignment::where('route_id', $route->id)
            ->where('status', StudentTransportAssignment::STATUS_ACTIVE)
            ->pluck('student_id')
            ->all();

        $affected = DB::transaction(function () use ($tenant, $validated, $route, $request) {
            // ওই date এর matching planned/in_progress trip গুলো cancel
            $query = TransportTrip::where('tenant_id', $tenant->id)
                ->where('route_id', $route->id)
                ->whereDate('trip_date', $validated['cancel_date'])
                ->whereIn('status', [TransportTrip::STATUS_PLANNED, TransportTrip::STATUS_IN_PROGRESS]);

            if ($validated['trip_type'] !== 'both') {
                $query->where('trip_type', $validated['trip_type']);
            }

            $trips = $query->get();

            foreach ($trips as $trip) {
                if ($trip->status === TransportTrip::STATUS_IN_PROGRESS) {
                    $trip->vehicle?->update(['status' => Vehicle::STATUS_ACTIVE]);
                }

                $trip->update(['status' => TransportTrip::STATUS_CANCELLED]);
            }

            TransportTripCancellation::create([
                'tenant_id' => $tenant->id,
                'route_id' => $route->id,
                'trip_type' => $validated['trip_type'],
                'cancel_date' => $validated['cancel_date'],
                'reason_category' => $validated['reason_category'],
                'reason' => $validated['reason'],
                'suggestion' => $validated['suggestion'] ?? null,
                'affected_students' => 0,
                'cancelled_by' => $request->user()->id,
                'created_by' => $request->user()->id,
            ]);

            return $trips->count();
        });

        // সব Parent কে SMS ও App Notification
        $reasonLabel = $this->cancelReasonLabel($validated['reason_category']);

        if ($studentIds !== []) {
            $this->notifications->trigger($tenant->id, 'transport.trip.cancelled', [
                'route_name' => $route->route_name,
                'date' => $validated['cancel_date'],
                'reason' => $reasonLabel,
                'suggestion' => $validated['suggestion'] ?? 'বিকল্প ব্যবস্থার জন্য স্কুলের সাথে যোগাযোগ করুন।',
            ], ['student_ids' => $studentIds]);
        }

        // School Admin কে Notification
        $this->notifyManagers($tenant, 'transport.trip.cancelled', [
            'route_name' => $route->route_name,
            'date' => $validated['cancel_date'],
            'reason' => $validated['reason'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => "Trip cancelled ({$affected} trips). All parents and admin notified.",
            'data' => [
                'cancelled_trips' => $affected,
                'notified_students' => count($studentIds),
            ],
        ]);
    }

    /** Cancel log — frequent cancel analysis সহ। */
    public function cancellations(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $cancellations = TransportTripCancellation::where('tenant_id', $tenant->id)
            ->when($request->query('route_id'), fn ($q, $id) => $q->where('route_id', $id))
            ->with('route:id,route_name,route_code')
            ->orderByDesc('cancel_date')
            ->limit(200)
            ->get();

        // Frequent Cancel Analysis — কোন route এ বেশি cancel
        $byRoute = TransportTripCancellation::where('tenant_id', $tenant->id)
            ->where('cancel_date', '>=', now()->subMonths(3))
            ->selectRaw('route_id, COUNT(*) as total')
            ->groupBy('route_id')
            ->havingRaw('COUNT(*) >= 3')
            ->with('route:id,route_name,route_code')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'cancellations' => $cancellations,
                'frequent_cancel_routes' => $byRoute,
            ],
        ]);
    }

    // ── Internals ─────────────────────────────────────────────────

    private function notifyManagers($tenant, string $eventKey, array $variables): void
    {
        $adminIds = User::where('tenant_id', $tenant->id)
            ->where('user_status', 'active')
            ->where(function ($q) {
                $q->where('user_type', 'tenant_admin')
                    ->orWhereHas('roles', fn ($r) => $r->where('slug', 'transport_manager'));
            })
            ->pluck('id')
            ->all();

        if ($adminIds === []) {
            return;
        }

        $this->notifications->trigger($tenant->id, $eventKey, $variables, ['user_ids' => $adminIds]);
    }

    /** নির্ধারিত দূরত্বে (২ km) stop এর কাছে এলে parent কে approaching notification। */
    private function notifyApproachingStop(TransportTrip $trip, float $lat, float $lng): void
    {
        $pendingStopIds = $trip->boardings()
            ->where('boarding_status', TripBoarding::BOARDING_NOT_BOARDED)
            ->pluck('stop_id')
            ->unique();

        $stops = TransportRouteStop::whereIn('id', $pendingStopIds)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get(['id', 'stop_name', 'latitude', 'longitude']);

        foreach ($stops as $stop) {
            $distance = $this->haversineKm($lat, $lng, (float) $stop->latitude, (float) $stop->longitude);

            if ($distance <= 2.0) {
                $studentIds = $trip->boardings()
                    ->where('stop_id', $stop->id)
                    ->where('boarding_status', TripBoarding::BOARDING_NOT_BOARDED)
                    ->pluck('student_id')
                    ->all();

                if ($studentIds !== []) {
                    $this->notifications->trigger($trip->tenant_id, 'transport.bus.approaching', [
                        'stop_name' => $stop->stop_name,
                        'route_name' => $trip->route?->route_name,
                        'eta_minutes' => (string) max((int) ceil($distance / 30 * 60), 1),
                    ], ['student_ids' => $studentIds]);
                }
            }
        }
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371.0;

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function delayReasonLabel(string $reason, ?string $custom): string
    {
        return match ($reason) {
            'traffic_jam' => 'Traffic Jam',
            'breakdown' => 'Vehicle Breakdown',
            'accident' => 'Accident',
            'weather' => 'Weather',
            'driver_issue' => 'Driver Issue',
            'road_construction' => 'Road Construction',
            default => $custom ?? 'Custom',
        };
    }

    private function cancelReasonLabel(string $category): string
    {
        return match ($category) {
            'vehicle_breakdown' => 'Vehicle Breakdown',
            'driver_absent' => 'Driver Absent (No Alternative)',
            'weather_emergency' => 'Weather Emergency',
            'school_holiday' => 'School Holiday',
            'security_concern' => 'Security Concern',
            default => 'Custom',
        };
    }
}
