<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Vehicle;
use App\Models\VehicleDocument;
use App\Models\VehiclePhoto;
use App\Models\VehicleStatusLog;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Transport Management', description: 'Vehicles, drivers, routes, stops, and student transport assignments.', weight: 80)]
class TransportVehicleController extends Controller
{
    // ── Vehicle CRUD ──────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $vehicles = Vehicle::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('type'), fn ($q, $type) => $q->where('vehicle_type', $type))
            ->orderBy('vehicle_name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $vehicles,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'vehicle_name' => ['required', 'string', 'max:100'],
            'vehicle_type' => ['required', Rule::in(Vehicle::VEHICLE_TYPES)],
            'registration_number' => ['required', 'string', 'max:50'],
            'chassis_number' => ['nullable', 'string', 'max:50'],
            'engine_number' => ['nullable', 'string', 'max:50'],
            'manufacturer' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'manufacturing_year' => ['nullable', 'integer', 'min:1950', 'max:2100'],
            'color' => ['nullable', 'string', 'max:50'],
            'fuel_type' => ['required', Rule::in(Vehicle::FUEL_TYPES)],
            'engine_capacity_cc' => ['nullable', 'integer', 'min:0'],
            'seating_capacity' => ['required', 'integer', 'min:0'],
            'student_capacity' => ['required', 'integer', 'min:0'],
            'ownership_type' => ['required', Rule::in(Vehicle::OWNERSHIP_TYPES)],
            'purchase_date' => ['nullable', 'date'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'current_market_value' => ['nullable', 'numeric', 'min:0'],
            'insurance_company' => ['nullable', 'string', 'max:150'],
            'insurance_policy_number' => ['nullable', 'string', 'max:100'],
            'gps_device_id' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([
                Vehicle::STATUS_ACTIVE, Vehicle::STATUS_ON_TRIP, Vehicle::STATUS_ON_MAINTENANCE,
                Vehicle::STATUS_PARKED, Vehicle::STATUS_INACTIVE, Vehicle::STATUS_DISPOSED,
            ])],
        ]);

        $exists = Vehicle::where('tenant_id', $tenant->id)
            ->where('registration_number', $validated['registration_number'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This registration number already exists.',
            ], 422);
        }

        $vehicle = Vehicle::create($validated + [
            'tenant_id' => $tenant->id,
            'status' => $validated['status'] ?? Vehicle::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle created.',
            'data' => $vehicle,
        ], 201);
    }

    public function show(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $vehicle->load([
                'documents',
                'photos',
                'statusLogs' => fn ($q) => $q->orderByDesc('created_at')->limit(20),
            ]),
        ]);
    }

    public function update(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'vehicle_name' => ['sometimes', 'required', 'string', 'max:100'],
            'vehicle_type' => ['sometimes', 'required', Rule::in(Vehicle::VEHICLE_TYPES)],
            'registration_number' => ['sometimes', 'required', 'string', 'max:50'],
            'chassis_number' => ['nullable', 'string', 'max:50'],
            'engine_number' => ['nullable', 'string', 'max:50'],
            'manufacturer' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'manufacturing_year' => ['nullable', 'integer', 'min:1950', 'max:2100'],
            'color' => ['nullable', 'string', 'max:50'],
            'fuel_type' => ['sometimes', 'required', Rule::in(Vehicle::FUEL_TYPES)],
            'engine_capacity_cc' => ['nullable', 'integer', 'min:0'],
            'seating_capacity' => ['sometimes', 'required', 'integer', 'min:0'],
            'student_capacity' => ['sometimes', 'required', 'integer', 'min:0'],
            'ownership_type' => ['sometimes', 'required', Rule::in(Vehicle::OWNERSHIP_TYPES)],
            'purchase_date' => ['nullable', 'date'],
            'purchase_price' => ['nullable', 'numeric', 'min:0'],
            'current_market_value' => ['nullable', 'numeric', 'min:0'],
            'insurance_company' => ['nullable', 'string', 'max:150'],
            'insurance_policy_number' => ['nullable', 'string', 'max:100'],
            'gps_device_id' => ['nullable', 'string', 'max:100'],
        ]);

        if (($validated['registration_number'] ?? null) && $validated['registration_number'] !== $vehicle->registration_number) {
            $exists = Vehicle::where('tenant_id', $vehicle->tenant_id)
                ->where('registration_number', $validated['registration_number'])
                ->where('id', '!=', $vehicle->id)
                ->exists();

            if ($exists) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This registration number already exists.',
                ], 422);
            }
        }

        $vehicle->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle updated.',
            'data' => $vehicle->fresh(),
        ]);
    }

    public function delete(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $vehicle->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle deleted.',
        ]);
    }

    // ── Vehicle Status (ইতিহাস + কারণ সহ) ────────────────────────

    public function changeStatus(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([
                Vehicle::STATUS_ACTIVE, Vehicle::STATUS_ON_TRIP, Vehicle::STATUS_ON_MAINTENANCE,
                Vehicle::STATUS_PARKED, Vehicle::STATUS_INACTIVE, Vehicle::STATUS_DISPOSED,
            ])],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($vehicle, $validated, $request) {
            VehicleStatusLog::create([
                'tenant_id' => $vehicle->tenant_id,
                'vehicle_id' => $vehicle->id,
                'old_status' => $vehicle->status,
                'new_status' => $validated['status'],
                'reason' => $validated['reason'],
                'changed_by' => $request->user()->id,
                'created_by' => $request->user()->id,
            ]);

            $vehicle->update(['status' => $validated['status']]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle status updated.',
            'data' => $vehicle->fresh(),
        ]);
    }

    public function statusLogs(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $vehicle->statusLogs()->orderByDesc('created_at')->get(),
        ]);
    }

    // ── Vehicle Documents (RC, Fitness, Permit, Insurance, Tax, Emission, Custom) ──

    public function indexDocuments(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $vehicle->documents()->orderBy('doc_type')->get(),
        ]);
    }

    public function storeDocument(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'doc_type' => ['required', Rule::in(VehicleDocument::DOC_TYPES)],
            'custom_title' => ['required_if:doc_type,custom', 'nullable', 'string', 'max:150'],
            'issue_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:issue_date'],
            'issuing_authority' => ['nullable', 'string', 'max:150'],
            'permit_area' => ['nullable', 'string', 'max:200'],
            'policy_number' => ['nullable', 'string', 'max:100'],
            'coverage_amount' => ['nullable', 'numeric', 'min:0'],
            'insurance_company' => ['nullable', 'string', 'max:150'],
            'document_path' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ]);

        if ($validated['doc_type'] !== 'custom') {
            $exists = $vehicle->documents()->where('doc_type', $validated['doc_type'])->exists();

            if ($exists) {
                return response()->json([
                    'status' => 'error',
                    'message' => "A {$validated['doc_type']} document already exists for this vehicle. Update it instead.",
                ], 422);
            }
        }

        $document = $vehicle->documents()->create($validated + [
            'tenant_id' => $vehicle->tenant_id,
            'created_by' => $request->user()->id,
        ]);

        // Expired doc থাকলে vehicle auto-flag
        $this->refreshExpiredFlag($vehicle);

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle document added.',
            'data' => $document,
        ], 201);
    }

    public function updateDocument(Request $request, VehicleDocument $document): JsonResponse
    {
        if ($document->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'custom_title' => ['nullable', 'string', 'max:150'],
            'issue_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date', 'after_or_equal:issue_date'],
            'issuing_authority' => ['nullable', 'string', 'max:150'],
            'permit_area' => ['nullable', 'string', 'max:200'],
            'policy_number' => ['nullable', 'string', 'max:100'],
            'coverage_amount' => ['nullable', 'numeric', 'min:0'],
            'insurance_company' => ['nullable', 'string', 'max:150'],
            'document_path' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
        ]);

        $document->update($validated);

        $this->refreshExpiredFlag($document->vehicle);

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle document updated.',
            'data' => $document->fresh(),
        ]);
    }

    public function deleteDocument(Request $request, VehicleDocument $document): JsonResponse
    {
        if ($document->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $vehicle = $document->vehicle;
        $document->delete();
        $this->refreshExpiredFlag($vehicle);

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle document deleted.',
        ]);
    }

    // ── Vehicle Photos ────────────────────────────────────────────

    public function indexPhotos(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $vehicle->photos()->get(),
        ]);
    }

    public function storePhoto(Request $request, Vehicle $vehicle): JsonResponse
    {
        if ($vehicle->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'photo_path' => ['required', 'string', 'max:255'],
            'caption' => ['nullable', 'string', 'max:200'],
        ]);

        $photo = $vehicle->photos()->create($validated + [
            'tenant_id' => $vehicle->tenant_id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle photo added.',
            'data' => $photo,
        ], 201);
    }

    public function deletePhoto(Request $request, VehiclePhoto $photo): JsonResponse
    {
        if ($photo->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $photo->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Vehicle photo deleted.',
        ]);
    }

    // ── Dashboard: fleet status summary + expiring documents ──────

    public function statusSummary(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $summary = Vehicle::where('tenant_id', $tenant->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return response()->json([
            'status' => 'success',
            'data' => [
                'by_status' => $summary,
                'total' => (int) $summary->sum(),
                'expired_documents_flagged' => Vehicle::where('tenant_id', $tenant->id)
                    ->where('has_expired_documents', true)
                    ->count(),
            ],
        ]);
    }

    /** Alert Dashboard — সব expiring document এক জায়গায় (60/30/7/expired bucket)। */
    public function expiringDocuments(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $documents = VehicleDocument::where('tenant_id', $tenant->id)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', now()->addDays(60))
            ->with('vehicle:id,vehicle_name,registration_number,has_expired_documents')
            ->orderBy('expiry_date')
            ->get();

        $buckets = [
            'expired' => [],
            'within_7_days' => [],
            'within_30_days' => [],
            'within_60_days' => [],
        ];

        foreach ($documents as $document) {
            $daysLeft = (int) ceil(now()->startOfDay()->diffInDays($document->expiry_date, false));

            if ($daysLeft < 0) {
                $buckets['expired'][] = $document;
            } elseif ($daysLeft <= 7) {
                $buckets['within_7_days'][] = $document;
            } elseif ($daysLeft <= 30) {
                $buckets['within_30_days'][] = $document;
            } else {
                $buckets['within_60_days'][] = $document;
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'buckets' => $buckets,
                'counts' => [
                    'expired' => count($buckets['expired']),
                    'within_7_days' => count($buckets['within_7_days']),
                    'within_30_days' => count($buckets['within_30_days']),
                    'within_60_days' => count($buckets['within_60_days']),
                ],
            ],
        ]);
    }

    /** Expired document flag refresh — expire হলে vehicle flagged। */
    private function refreshExpiredFlag(Vehicle $vehicle): void
    {
        $hasExpired = $vehicle->documents()
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', now())
            ->exists();

        $vehicle->update(['has_expired_documents' => $hasExpired]);
    }
}
