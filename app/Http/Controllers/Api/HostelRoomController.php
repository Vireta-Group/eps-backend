<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostelAllocation;
use App\Models\HostelBed;
use App\Models\HostelBuilding;
use App\Models\HostelFloor;
use App\Models\HostelRoom;
use App\Models\HostelRoomType;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Hostel Management', description: 'Hostel buildings, rooms, beds, admission, attendance, visitors, discipline, maintenance, and finance.', weight: 90)]
class HostelRoomController extends Controller
{
    // ── Buildings ─────────────────────────────────────────────────

    public function indexBuildings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $buildings = HostelBuilding::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->withCount([
                'rooms',
                'allocations as residents_count' => fn ($q) => $q->where('status', HostelAllocation::STATUS_ACTIVE),
            ])
            ->orderBy('building_name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $buildings,
        ]);
    }

    public function storeBuilding(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'building_name' => ['required', 'string', 'max:150'],
            'building_code' => ['required', 'string', 'max:30'],
            'building_type' => ['required', Rule::in(HostelBuilding::BUILDING_TYPES)],
            'total_floors' => ['nullable', 'integer', 'min:0'],
            'construction_year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'total_capacity' => ['nullable', 'integer', 'min:0'],
            'warden_name' => ['nullable', 'string', 'max:150'],
            'warden_phone' => ['nullable', 'string', 'max:20'],
            'location_description' => ['nullable', 'string', 'max:255'],
            'photo_path' => ['nullable', 'string', 'max:255'],
        ]);

        $exists = HostelBuilding::where('tenant_id', $tenant->id)
            ->where('building_code', $validated['building_code'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This building code already exists.',
            ], 422);
        }

        $building = HostelBuilding::create($validated + [
            'tenant_id' => $tenant->id,
            'status' => HostelBuilding::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Hostel building created.',
            'data' => $building,
        ], 201);
    }

    public function updateBuilding(Request $request, HostelBuilding $building): JsonResponse
    {
        if ($building->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'building_name' => ['sometimes', 'required', 'string', 'max:150'],
            'building_code' => ['sometimes', 'required', 'string', 'max:30'],
            'building_type' => ['sometimes', 'required', Rule::in(HostelBuilding::BUILDING_TYPES)],
            'total_floors' => ['nullable', 'integer', 'min:0'],
            'construction_year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'total_capacity' => ['nullable', 'integer', 'min:0'],
            'warden_name' => ['nullable', 'string', 'max:150'],
            'warden_phone' => ['nullable', 'string', 'max:20'],
            'location_description' => ['nullable', 'string', 'max:255'],
            'photo_path' => ['nullable', 'string', 'max:255'],
        ]);

        $building->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Hostel building updated.',
            'data' => $building->fresh(),
        ]);
    }

    /** Building inactive করলে সব Room Inactive হবে; resident থাকলে delete নয়। */
    public function changeBuildingStatus(Request $request, HostelBuilding $building): JsonResponse
    {
        if ($building->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([HostelBuilding::STATUS_ACTIVE, HostelBuilding::STATUS_INACTIVE])],
        ]);

        if ($validated['status'] === HostelBuilding::STATUS_INACTIVE) {
            $residents = HostelAllocation::where('building_id', $building->id)
                ->where('status', HostelAllocation::STATUS_ACTIVE)
                ->count();

            if ($residents > 0) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Building has {$residents} active residents. Vacate them before deactivating.",
                ], 422);
            }
        }

        DB::transaction(function () use ($building, $validated) {
            $building->update(['status' => $validated['status']]);

            if ($validated['status'] === HostelBuilding::STATUS_INACTIVE) {
                HostelRoom::where('building_id', $building->id)
                    ->where('status', '!=', HostelRoom::STATUS_INACTIVE)
                    ->update(['status' => HostelRoom::STATUS_INACTIVE]);
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Building status updated (rooms synced).',
            'data' => $building->fresh(),
        ]);
    }

    public function deleteBuilding(Request $request, HostelBuilding $building): JsonResponse
    {
        if ($building->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $residents = HostelAllocation::where('building_id', $building->id)->count();

        if ($residents > 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Building cannot be deleted — allocation history exists (residents were present).',
            ], 422);
        }

        $building->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Hostel building deleted.',
        ]);
    }

    // ── Floors ────────────────────────────────────────────────────

    public function indexFloors(Request $request, HostelBuilding $building): JsonResponse
    {
        if ($building->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $floors = $building->floors()
            ->withCount(['rooms'])
            ->orderBy('floor_name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $floors,
        ]);
    }

    public function storeFloor(Request $request, HostelBuilding $building): JsonResponse
    {
        if ($building->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'floor_name' => ['required', 'string', 'max:50'],
            'floor_code' => ['nullable', 'string', 'max:20'],
            'supervisor_name' => ['nullable', 'string', 'max:150'],
            'has_common_room' => ['nullable', 'boolean'],
            'bathroom_count' => ['nullable', 'integer', 'min:0'],
            'toilet_count' => ['nullable', 'integer', 'min:0'],
            'total_rooms' => ['nullable', 'integer', 'min:0'],
            'total_capacity' => ['nullable', 'integer', 'min:0'],
        ]);

        $exists = $building->floors()->where('floor_name', $validated['floor_name'])->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This floor already exists in the building.',
            ], 422);
        }

        $floor = $building->floors()->create($validated + [
            'tenant_id' => $building->tenant_id,
            'status' => HostelFloor::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Floor created.',
            'data' => $floor,
        ], 201);
    }

    public function updateFloor(Request $request, HostelFloor $floor): JsonResponse
    {
        if ($floor->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'floor_name' => ['sometimes', 'required', 'string', 'max:50'],
            'floor_code' => ['nullable', 'string', 'max:20'],
            'supervisor_name' => ['nullable', 'string', 'max:150'],
            'has_common_room' => ['nullable', 'boolean'],
            'bathroom_count' => ['nullable', 'integer', 'min:0'],
            'toilet_count' => ['nullable', 'integer', 'min:0'],
            'total_rooms' => ['nullable', 'integer', 'min:0'],
            'total_capacity' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', Rule::in([HostelFloor::STATUS_ACTIVE, HostelFloor::STATUS_INACTIVE])],
        ]);

        $floor->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Floor updated.',
            'data' => $floor->fresh(),
        ]);
    }

    // ── Room Types ────────────────────────────────────────────────

    public function indexRoomTypes(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $types = HostelRoomType::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->withCount(['rooms'])
            ->orderBy('type_name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $types,
        ]);
    }

    public function storeRoomType(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'type_name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'max_occupancy' => ['required', 'integer', 'min:1'],
            'has_attached_bathroom' => ['nullable', 'boolean'],
            'has_ac' => ['nullable', 'boolean'],
            'has_fan' => ['nullable', 'boolean'],
            'study_tables' => ['nullable', 'integer', 'min:0'],
            'wardrobes' => ['nullable', 'integer', 'min:0'],
            'has_balcony' => ['nullable', 'boolean'],
            'has_tv' => ['nullable', 'boolean'],
            'has_wifi' => ['nullable', 'boolean'],
            'custom_amenity' => ['nullable', 'string', 'max:255'],
            'monthly_fee' => ['required', 'numeric', 'min:0'],
        ]);

        $type = HostelRoomType::create($validated + [
            'tenant_id' => $tenant->id,
            'status' => HostelRoomType::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Room type created.',
            'data' => $type,
        ], 201);
    }

    public function updateRoomType(Request $request, HostelRoomType $roomType): JsonResponse
    {
        if ($roomType->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'type_name' => ['sometimes', 'required', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'max_occupancy' => ['sometimes', 'required', 'integer', 'min:1'],
            'has_attached_bathroom' => ['nullable', 'boolean'],
            'has_ac' => ['nullable', 'boolean'],
            'has_fan' => ['nullable', 'boolean'],
            'study_tables' => ['nullable', 'integer', 'min:0'],
            'wardrobes' => ['nullable', 'integer', 'min:0'],
            'has_balcony' => ['nullable', 'boolean'],
            'has_tv' => ['nullable', 'boolean'],
            'has_wifi' => ['nullable', 'boolean'],
            'custom_amenity' => ['nullable', 'string', 'max:255'],
            'monthly_fee' => ['sometimes', 'required', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in([HostelRoomType::STATUS_ACTIVE, HostelRoomType::STATUS_INACTIVE])],
        ]);

        $roomType->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Room type updated.',
            'data' => $roomType->fresh(),
        ]);
    }

    // ── Rooms + Beds ──────────────────────────────────────────────

    public function indexRooms(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $rooms = HostelRoom::where('tenant_id', $tenant->id)
            ->when($request->query('building_id'), fn ($q, $id) => $q->where('building_id', $id))
            ->when($request->query('floor_id'), fn ($q, $id) => $q->where('floor_id', $id))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->with([
                'building:id,building_name,building_code,building_type',
                'floor:id,floor_name',
                'roomType:id,type_name,max_occupancy,monthly_fee',
            ])
            ->withCount(['beds'])
            ->orderBy('room_number')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $rooms,
        ]);
    }

    public function storeRoom(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'building_id' => ['required', 'uuid'],
            'floor_id' => ['required', 'uuid'],
            'room_type_id' => ['nullable', 'uuid'],
            'room_number' => ['required', 'string', 'max:30'],
            'floor_area_sqft' => ['nullable', 'numeric', 'min:0'],
            'max_capacity' => ['required', 'integer', 'min:1'],
            'room_condition' => ['nullable', Rule::in(HostelRoom::CONDITIONS)],
            'last_renovation_date' => ['nullable', 'date'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'beds' => ['nullable', 'array'],
            'beds.*.bed_number' => ['required_with:beds', 'string', 'max:30'],
            'beds.*.bed_type' => ['nullable', Rule::in(HostelBed::BED_TYPES)],
        ]);

        $building = HostelBuilding::where('tenant_id', $tenant->id)->where('id', $validated['building_id'])->firstOrFail();

        if ($building->status !== HostelBuilding::STATUS_ACTIVE) {
            return response()->json([
                'status' => 'error',
                'message' => 'Building is inactive — rooms cannot be added.',
            ], 422);
        }

        $floor = HostelFloor::where('tenant_id', $tenant->id)
            ->where('id', $validated['floor_id'])
            ->where('building_id', $building->id)
            ->firstOrFail();

        if (isset($validated['room_type_id'])) {
            HostelRoomType::where('tenant_id', $tenant->id)->where('id', $validated['room_type_id'])->firstOrFail();
        }

        $exists = HostelRoom::where('building_id', $building->id)
            ->where('room_number', $validated['room_number'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This room number already exists in the building.',
            ], 422);
        }

        $room = DB::transaction(function () use ($tenant, $validated, $request) {
            $room = HostelRoom::create($validated + [
                'tenant_id' => $tenant->id,
                'room_condition' => $validated['room_condition'] ?? 'good',
                'status' => HostelRoom::STATUS_AVAILABLE,
                'created_by' => $request->user()->id,
            ]);

            // Bed তৈরি (দেওয়া থাকলে; না দিলে max_capacity অনুযায়ী)
            $beds = $validated['beds'] ?? collect(range('A', 'Z'))
                ->take($validated['max_capacity'])
                ->map(fn ($letter) => ['bed_number' => 'Room ' . $validated['room_number'] . ' - Bed ' . $letter, 'bed_type' => 'single'])
                ->all();

            foreach ($beds as $bed) {
                HostelBed::create([
                    'tenant_id' => $tenant->id,
                    'room_id' => $room->id,
                    'bed_number' => $bed['bed_number'],
                    'bed_type' => $bed['bed_type'] ?? 'single',
                    'bed_condition' => 'good',
                    'status' => HostelBed::STATUS_AVAILABLE,
                    'created_by' => $request->user()->id,
                ]);
            }

            return $room;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Room created with beds.',
            'data' => $room->load('beds'),
        ], 201);
    }

    public function updateRoom(Request $request, HostelRoom $room): JsonResponse
    {
        if ($room->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'room_type_id' => ['nullable', 'uuid'],
            'floor_area_sqft' => ['nullable', 'numeric', 'min:0'],
            'max_capacity' => ['nullable', 'integer', 'min:1'],
            'room_condition' => ['nullable', Rule::in(HostelRoom::CONDITIONS)],
            'last_renovation_date' => ['nullable', 'date'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in([
                HostelRoom::STATUS_AVAILABLE, HostelRoom::STATUS_OCCUPIED, HostelRoom::STATUS_PARTIALLY_OCCUPIED,
                HostelRoom::STATUS_RESERVED, HostelRoom::STATUS_UNDER_MAINTENANCE, HostelRoom::STATUS_INACTIVE,
            ])],
        ]);

        if (($validated['max_capacity'] ?? null) && $validated['max_capacity'] < $room->current_occupancy) {
            return response()->json([
                'status' => 'error',
                'message' => "Max capacity cannot be below current occupancy ({$room->current_occupancy}).",
            ], 422);
        }

        $room->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Room updated.',
            'data' => $room->fresh(),
        ]);
    }

    public function indexBeds(Request $request, HostelRoom $room): JsonResponse
    {
        if ($room->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $room->beds()->orderBy('bed_number')->get(),
        ]);
    }

    public function storeBed(Request $request, HostelRoom $room): JsonResponse
    {
        if ($room->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'bed_number' => ['required', 'string', 'max:30'],
            'bed_type' => ['nullable', Rule::in(HostelBed::BED_TYPES)],
        ]);

        $exists = $room->beds()->where('bed_number', $validated['bed_number'])->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This bed number already exists in the room.',
            ], 422);
        }

        $bed = $room->beds()->create($validated + [
            'tenant_id' => $room->tenant_id,
            'bed_type' => $validated['bed_type'] ?? 'single',
            'bed_condition' => 'good',
            'status' => HostelBed::STATUS_AVAILABLE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Bed created.',
            'data' => $bed,
        ], 201);
    }

    public function updateBed(Request $request, HostelBed $bed): JsonResponse
    {
        if ($bed->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'bed_type' => ['nullable', Rule::in(HostelBed::BED_TYPES)],
            'bed_condition' => ['nullable', Rule::in(HostelBed::CONDITIONS)],
            'status' => ['nullable', Rule::in([
                HostelBed::STATUS_AVAILABLE, HostelBed::STATUS_OCCUPIED, HostelBed::STATUS_RESERVED, HostelBed::STATUS_UNDER_REPAIR,
            ])],
        ]);

        $bed->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Bed updated.',
            'data' => $bed->fresh(),
        ]);
    }

    // ── Occupancy Report (color-coded dashboard data) ─────────────

    /** Real-time occupancy: building/floor/room level + available seats। */
    public function occupancyReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $buildings = HostelBuilding::where('tenant_id', $tenant->id)
            ->where('status', HostelBuilding::STATUS_ACTIVE)
            ->with(['floors.rooms' => fn ($q) => $q->select('id', 'building_id', 'floor_id', 'room_number', 'max_capacity', 'current_occupancy', 'status', 'room_condition')])
            ->get();

        $report = $buildings->map(function ($building) {
            $rooms = $building->floors->flatMap->rooms;
            $capacity = (int) $rooms->sum('max_capacity');
            $occupied = (int) $rooms->sum('current_occupancy');

            return [
                'building' => $building->only(['id', 'building_name', 'building_code', 'building_type', 'total_capacity', 'warden_name']),
                'capacity' => $capacity,
                'occupied' => $occupied,
                'available' => max($capacity - $occupied, 0),
                'occupancy_percent' => $capacity > 0 ? round($occupied / $capacity * 100, 1) : 0,
                'floors' => $building->floors->map(function ($floor) {
                    $rooms = $floor->rooms;
                    $capacity = (int) $rooms->sum('max_capacity');
                    $occupied = (int) $rooms->sum('current_occupancy');

                    return [
                        'floor' => $floor->only(['id', 'floor_name', 'supervisor_name']),
                        'capacity' => $capacity,
                        'occupied' => $occupied,
                        'occupancy_percent' => $capacity > 0 ? round($occupied / $capacity * 100, 1) : 0,
                        // Color coding: সবুজ available, লাল full, হলুদ partial, ধূসর maintenance
                        'rooms' => $rooms->map(fn ($room) => [
                            'room_id' => $room->id,
                            'room_number' => $room->room_number,
                            'max_capacity' => $room->max_capacity,
                            'current_occupancy' => $room->current_occupancy,
                            'status' => $room->status,
                            'color' => match ($room->status) {
                                HostelRoom::STATUS_UNDER_MAINTENANCE, HostelRoom::STATUS_INACTIVE => 'gray',
                                HostelRoom::STATUS_AVAILABLE, HostelRoom::STATUS_RESERVED => 'green',
                                HostelRoom::STATUS_PARTIALLY_OCCUPIED => 'yellow',
                                HostelRoom::STATUS_OCCUPIED => 'red',
                                default => 'green',
                            },
                        ]),
                    ];
                }),
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    /** Available rooms list (allocation/room change এর জন্য)। */
    public function availableRooms(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $rooms = HostelRoom::where('tenant_id', $tenant->id)
            ->whereIn('status', [HostelRoom::STATUS_AVAILABLE, HostelRoom::STATUS_PARTIALLY_OCCUPIED])
            ->with([
                'building:id,building_name,building_code,building_type',
                'floor:id,floor_name',
                'roomType:id,type_name,max_occupancy,monthly_fee',
                'beds' => fn ($q) => $q->where('status', HostelBed::STATUS_AVAILABLE),
            ])
            ->get()
            ->map(fn ($room) => $room->setAttribute('available_beds_count', $room->beds->count()))
            ->filter(fn ($room) => $room->available_beds_count > 0)
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => $rooms,
        ]);
    }
}
