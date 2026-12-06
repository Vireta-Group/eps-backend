<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverLicense;
use App\Models\DriverMedicalCertificate;
use App\Models\Helper;
use App\Models\HelperAssignment;
use App\Models\TransportRoute;
use App\Models\Vehicle;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Transport Management', description: 'Vehicles, drivers, routes, stops, and student transport assignments.', weight: 80)]
class TransportDriverController extends Controller
{
    // ── Driver CRUD ───────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $drivers = Driver::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with(['currentLicense' => fn ($q) => $q->select('id', 'driver_id', 'license_number', 'license_type', 'expiry_date', 'is_current')])
            ->orderBy('name_en')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $drivers,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name_en' => ['required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'date_of_birth' => ['nullable', 'date'],
            'nid_number' => ['nullable', 'string', 'max:50'],
            'phone_primary' => ['required', 'string', 'max:20'],
            'phone_alternative' => ['nullable', 'string', 'max:20'],
            'present_address' => ['nullable', 'string'],
            'permanent_address' => ['nullable', 'string'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'blood_group' => ['nullable', 'string', 'max:10'],
            'employee_id' => ['nullable', 'uuid', 'exists:employees,id'],
            'joining_date' => ['nullable', 'date'],
            'employment_type' => ['required', Rule::in(Driver::EMPLOYMENT_TYPES)],
            'status' => ['nullable', Rule::in([Driver::STATUS_ACTIVE, Driver::STATUS_INACTIVE, Driver::STATUS_SUSPENDED])],
        ]);

        $driver = Driver::create($validated + [
            'tenant_id' => $tenant->id,
            'status' => $validated['status'] ?? Driver::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Driver created.',
            'data' => $driver,
        ], 201);
    }

    public function show(Request $request, Driver $driver): JsonResponse
    {
        if ($driver->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $driver->load([
                'licenses' => fn ($q) => $q->orderByDesc('is_current')->orderByDesc('expiry_date'),
                'medicalCertificates' => fn ($q) => $q->orderByDesc('checkup_date'),
            ]),
        ]);
    }

    public function update(Request $request, Driver $driver): JsonResponse
    {
        if ($driver->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'date_of_birth' => ['nullable', 'date'],
            'nid_number' => ['nullable', 'string', 'max:50'],
            'phone_primary' => ['sometimes', 'required', 'string', 'max:20'],
            'phone_alternative' => ['nullable', 'string', 'max:20'],
            'present_address' => ['nullable', 'string'],
            'permanent_address' => ['nullable', 'string'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'blood_group' => ['nullable', 'string', 'max:10'],
            'employee_id' => ['nullable', 'uuid', 'exists:employees,id'],
            'joining_date' => ['nullable', 'date'],
            'employment_type' => ['sometimes', 'required', Rule::in(Driver::EMPLOYMENT_TYPES)],
            'status' => ['sometimes', 'required', Rule::in([Driver::STATUS_ACTIVE, Driver::STATUS_INACTIVE, Driver::STATUS_SUSPENDED])],
        ]);

        $driver->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Driver updated.',
            'data' => $driver->fresh(),
        ]);
    }

    public function delete(Request $request, Driver $driver): JsonResponse
    {
        if ($driver->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $driver->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Driver deleted.',
        ]);
    }

    // ── License Management (renewal হলে পুরনো row ইতিহাস হয়ে থাকে) ──

    public function indexLicenses(Request $request, Driver $driver): JsonResponse
    {
        if ($driver->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $driver->licenses()->orderByDesc('is_current')->orderByDesc('expiry_date')->get(),
        ]);
    }

    public function storeLicense(Request $request, Driver $driver): JsonResponse
    {
        if ($driver->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'license_number' => ['required', 'string', 'max:50'],
            'license_type' => ['required', Rule::in(DriverLicense::LICENSE_TYPES)],
            'issue_date' => ['required', 'date'],
            'expiry_date' => ['required', 'date', 'after:issue_date'],
            'issuing_authority' => ['nullable', 'string', 'max:150'],
            'document_path' => ['nullable', 'string', 'max:255'],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', 'max:30'],
        ]);

        $exists = DriverLicense::where('tenant_id', $driver->tenant_id)
            ->where('license_number', $validated['license_number'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This license number already exists.',
            ], 422);
        }

        // নতুন license = renewal; আগের current license ইতিহাসে চলে যায়
        $license = DB::transaction(function () use ($driver, $validated, $request) {
            $driver->licenses()->update(['is_current' => false]);

            return $driver->licenses()->create($validated + [
                'tenant_id' => $driver->tenant_id,
                'is_current' => true,
                'created_by' => $request->user()->id,
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Driver license saved (previous license kept as renewal history).',
            'data' => $license,
        ], 201);
    }

    public function updateLicense(Request $request, DriverLicense $license): JsonResponse
    {
        if ($license->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'issue_date' => ['sometimes', 'required', 'date'],
            'expiry_date' => ['sometimes', 'required', 'date', 'after:issue_date'],
            'issuing_authority' => ['nullable', 'string', 'max:150'],
            'document_path' => ['nullable', 'string', 'max:255'],
            'categories' => ['nullable', 'array'],
            'categories.*' => ['string', 'max:30'],
        ]);

        $license->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Driver license updated.',
            'data' => $license->fresh(),
        ]);
    }

    // ── Medical Fitness (annual certificate, fit/unfit) ───────────

    public function indexMedicalCertificates(Request $request, Driver $driver): JsonResponse
    {
        if ($driver->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $driver->medicalCertificates()->orderByDesc('checkup_date')->get(),
        ]);
    }

    public function storeMedicalCertificate(Request $request, Driver $driver): JsonResponse
    {
        if ($driver->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'checkup_date' => ['required', 'date'],
            'expiry_date' => ['nullable', 'date', 'after:checkup_date'],
            'eye_test' => ['nullable', 'string', 'max:50'],
            'blood_pressure' => ['nullable', 'string', 'max:50'],
            'general_health' => ['nullable', 'string', 'max:50'],
            'fit_status' => ['required', Rule::in([DriverMedicalCertificate::FIT, DriverMedicalCertificate::UNFIT])],
            'notes' => ['nullable', 'string'],
            'document_path' => ['nullable', 'string', 'max:255'],
        ]);

        $certificate = $driver->medicalCertificates()->create($validated + [
            'tenant_id' => $driver->tenant_id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Driver medical certificate added.',
            'data' => $certificate,
        ], 201);
    }

    public function updateMedicalCertificate(Request $request, DriverMedicalCertificate $certificate): JsonResponse
    {
        if ($certificate->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'checkup_date' => ['sometimes', 'required', 'date'],
            'expiry_date' => ['nullable', 'date', 'after:checkup_date'],
            'eye_test' => ['nullable', 'string', 'max:50'],
            'blood_pressure' => ['nullable', 'string', 'max:50'],
            'general_health' => ['nullable', 'string', 'max:50'],
            'fit_status' => ['sometimes', 'required', Rule::in([DriverMedicalCertificate::FIT, DriverMedicalCertificate::UNFIT])],
            'notes' => ['nullable', 'string'],
            'document_path' => ['nullable', 'string', 'max:255'],
        ]);

        $certificate->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Driver medical certificate updated.',
            'data' => $certificate->fresh(),
        ]);
    }

    public function deleteMedicalCertificate(Request $request, DriverMedicalCertificate $certificate): JsonResponse
    {
        if ($certificate->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $certificate->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Driver medical certificate deleted.',
        ]);
    }

    // ── Helper / Conductor Management ─────────────────────────────

    public function indexHelpers(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $helpers = Helper::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with([
                'assignedVehicle:id,vehicle_name,registration_number',
                'assignedRoute:id,route_name,route_code',
            ])
            ->orderBy('name_en')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $helpers,
        ]);
    }

    public function storeHelper(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name_en' => ['required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'date_of_birth' => ['nullable', 'date'],
            'nid_number' => ['nullable', 'string', 'max:50'],
            'phone_primary' => ['required', 'string', 'max:20'],
            'phone_alternative' => ['nullable', 'string', 'max:20'],
            'present_address' => ['nullable', 'string'],
            'permanent_address' => ['nullable', 'string'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'blood_group' => ['nullable', 'string', 'max:10'],
            'employee_id' => ['nullable', 'uuid', 'exists:employees,id'],
            'training_certificate_path' => ['nullable', 'string', 'max:255'],
            'joining_date' => ['nullable', 'date'],
            'status' => ['nullable', Rule::in([Helper::STATUS_ACTIVE, Helper::STATUS_INACTIVE])],
        ]);

        $helper = Helper::create($validated + [
            'tenant_id' => $tenant->id,
            'status' => $validated['status'] ?? Helper::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Helper created.',
            'data' => $helper,
        ], 201);
    }

    public function showHelper(Request $request, Helper $helper): JsonResponse
    {
        if ($helper->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $helper->load([
                'assignedVehicle:id,vehicle_name,registration_number',
                'assignedRoute:id,route_name,route_code',
                'assignments' => fn ($q) => $q->orderByDesc('effective_date'),
            ]),
        ]);
    }

    public function updateHelper(Request $request, Helper $helper): JsonResponse
    {
        if ($helper->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'photo_path' => ['nullable', 'string', 'max:255'],
            'date_of_birth' => ['nullable', 'date'],
            'nid_number' => ['nullable', 'string', 'max:50'],
            'phone_primary' => ['sometimes', 'required', 'string', 'max:20'],
            'phone_alternative' => ['nullable', 'string', 'max:20'],
            'present_address' => ['nullable', 'string'],
            'permanent_address' => ['nullable', 'string'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:20'],
            'blood_group' => ['nullable', 'string', 'max:10'],
            'employee_id' => ['nullable', 'uuid', 'exists:employees,id'],
            'training_certificate_path' => ['nullable', 'string', 'max:255'],
            'joining_date' => ['nullable', 'date'],
            'status' => ['sometimes', 'required', Rule::in([Helper::STATUS_ACTIVE, Helper::STATUS_INACTIVE])],
        ]);

        $helper->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Helper updated.',
            'data' => $helper->fresh(),
        ]);
    }

    public function deleteHelper(Request $request, Helper $helper): JsonResponse
    {
        if ($helper->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $helper->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Helper deleted.',
        ]);
    }

    /** Helper কে vehicle বা route এ assign — ইতিহাস রেকর্ড হয়। */
    public function assignHelper(Request $request, Helper $helper): JsonResponse
    {
        if ($helper->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'vehicle_id' => ['nullable', 'uuid', 'exists:vehicles,id'],
            'route_id' => ['nullable', 'uuid', 'exists:transport_routes,id'],
            'effective_date' => ['required', 'date'],
            'note' => ['nullable', 'string'],
        ]);

        if (empty($validated['vehicle_id']) && empty($validated['route_id'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Either vehicle_id or route_id is required.',
            ], 422);
        }

        // tenant ownership check
        if (! empty($validated['vehicle_id'])) {
            Vehicle::where('tenant_id', $helper->tenant_id)->where('id', $validated['vehicle_id'])->firstOrFail();
        }

        if (! empty($validated['route_id'])) {
            TransportRoute::where('tenant_id', $helper->tenant_id)->where('id', $validated['route_id'])->firstOrFail();
        }

        $isChange = $helper->assigned_vehicle_id !== null || $helper->assigned_route_id !== null;

        DB::transaction(function () use ($helper, $validated, $request, $isChange) {
            HelperAssignment::create([
                'tenant_id' => $helper->tenant_id,
                'helper_id' => $helper->id,
                'vehicle_id' => $validated['vehicle_id'] ?? null,
                'route_id' => $validated['route_id'] ?? null,
                'action' => $isChange ? HelperAssignment::ACTION_CHANGE : HelperAssignment::ACTION_ASSIGN,
                'effective_date' => $validated['effective_date'],
                'note' => $validated['note'] ?? null,
                'created_by' => $request->user()->id,
            ]);

            $helper->update([
                'assigned_vehicle_id' => $validated['vehicle_id'] ?? null,
                'assigned_route_id' => $validated['route_id'] ?? null,
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Helper assigned.',
            'data' => $helper->fresh(['assignedVehicle:id,vehicle_name', 'assignedRoute:id,route_name']),
        ]);
    }

    /** Helper assignment ইতিহাস। */
    public function indexHelperAssignments(Request $request, Helper $helper): JsonResponse
    {
        if ($helper->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $helper->assignments()
                ->with(['vehicle:id,vehicle_name,registration_number', 'route:id,route_name,route_code'])
                ->orderByDesc('effective_date')
                ->get(),
        ]);
    }
}
