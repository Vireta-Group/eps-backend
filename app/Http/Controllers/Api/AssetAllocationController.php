<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\AssetAllocation;
use App\Services\Asset\AssetAllocationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 2: Asset Allocation - location/person custodian assignment, acknowledgement with digital signature or click, reminders, handover form, conflict check, immutable history and export, allocation reports, QR tracking and location map.', weight: 174)]
class AssetAllocationController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetAllocationService $allocations
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->allocations->meta($request->user()->tenant_id));
    }

    public function recipients(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'type' => ['sometimes', 'nullable', Rule::in(['teacher', 'staff', 'department', 'student'])],
        ]);

        return $this->attempt(fn () => $this->allocations->recipients(
            $request->user()->tenant_id,
            $validated
        ));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'allocation_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::ALLOCATION_TYPES))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::STATUSES))],
            'location_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::LOCATION_TYPES))],
            'person_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::PERSON_TYPES))],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'acknowledgement_status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::ACKNOWLEDGEMENT_STATUSES))],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'overdue' => ['sometimes', 'nullable', 'boolean'],
        ]);

        return $this->attempt(fn () => $this->allocations->index(
            $request->user()->tenant_id,
            $request->only([
                'search', 'allocation_type', 'status', 'location_type', 'person_type',
                'department_id', 'asset_id', 'acknowledgement_status', 'date_from', 'date_to', 'overdue',
            ]),
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'asset_id' => ['required', 'uuid'],
            'allocation_type' => ['required', Rule::in(array_keys(AssetAllocation::ALLOCATION_TYPES))],
            'location_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::LOCATION_TYPES))],
            'location_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'location_floor' => ['sometimes', 'nullable', 'string', 'max:100'],
            'map_position_x' => ['sometimes', 'nullable', 'numeric', 'min:-10000', 'max:10000'],
            'map_position_y' => ['sometimes', 'nullable', 'numeric', 'min:-10000', 'max:10000'],
            'person_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::PERSON_TYPES))],
            'person_id' => ['sometimes', 'nullable', 'uuid'],
            'person_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'recipient_user_id' => ['sometimes', 'nullable', 'uuid'],
            'allocation_date' => ['sometimes', 'nullable', 'date'],
            'expected_return_date' => ['sometimes', 'nullable', 'date'],
            'purpose' => ['required', 'string', 'max:5000'],
            'condition_at_allocation' => ['required', Rule::in(array_keys(AssetAllocation::CONDITIONS))],
            'condition_photos' => ['sometimes', 'nullable'],
            'allocated_by' => ['sometimes', 'nullable', 'uuid'],
            'acknowledgement_required' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->allocations->create(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Asset allocated successfully.', 201);
    }

    public function show(Request $request, string $allocation): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->allocations->show(
            $request->user()->tenant_id,
            $allocation
        ));
    }

    public function acknowledge(Request $request, string $allocation): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->assetError('Unauthenticated.', 401);
        }

        $validated = $request->validate([
            'acknowledgement_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::ACKNOWLEDGEMENT_METHODS))],
            'acknowledgement_signature' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'confirmed_condition' => ['required', Rule::in(array_keys(AssetAllocation::CONDITIONS))],
            'acknowledgement_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->allocations->acknowledge(
            $user->tenant_id,
            $allocation,
            $validated,
            $user,
            $this->canManageAssets($user)
        ), 'Asset allocation acknowledged successfully.');
    }

    public function sendReminder(Request $request, string $allocation): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->allocations->sendReminder(
            $request->user()->tenant_id,
            $allocation,
            $request->user()
        ), 'Acknowledgement reminder sent successfully.');
    }

    public function handoverForm(Request $request, string $allocation): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->allocations->handoverForm(
            $request->user()->tenant_id,
            $allocation,
            $request->user()
        ));
    }

    public function assetHistory(Request $request, string $asset): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->allocations->history(
            $request->user()->tenant_id,
            $asset
        ));
    }

    public function exportHistory(Request $request): Response|JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'allocation_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::ALLOCATION_TYPES))],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::STATUSES))],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        try {
            $export = $this->allocations->exportHistory(
                $request->user()->tenant_id,
                $validated['asset_id'] ?? null,
                $request->only(['allocation_type', 'status', 'date_from', 'date_to', 'search'])
            );
        } catch (\Illuminate\Validation\ValidationException $e) {
            return $this->validationFailure($e);
        }

        return $this->csvResponse($export['filename'], $export['headers'], $export['rows']);
    }

    public function currentReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'allocation_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::ALLOCATION_TYPES))],
            'department_id' => ['sometimes', 'nullable', 'uuid'],
            'location_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::LOCATION_TYPES))],
            'person_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::PERSON_TYPES))],
        ]);

        return $this->attempt(fn () => $this->allocations->currentReport(
            $request->user()->tenant_id,
            $request->only(['search', 'allocation_type', 'department_id', 'location_type', 'person_type'])
        ));
    }

    public function byPersonReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->allocations->byPerson($request->user()->tenant_id));
    }

    public function byDepartmentReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->allocations->byDepartment($request->user()->tenant_id));
    }

    public function byLocationReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->allocations->byLocation($request->user()->tenant_id));
    }

    public function unallocatedReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->allocations->unallocated($request->user()->tenant_id));
    }

    public function longTermReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
        ]);
        $days = isset($validated['days']) && $validated['days'] !== null ? (int) $validated['days'] : 365;

        return $this->attempt(fn () => $this->allocations->longTerm(
            $request->user()->tenant_id,
            $days
        ));
    }

    public function scan(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
        ]);

        return $this->attempt(fn () => $this->allocations->tracking(
            $request->user()->tenant_id,
            $validated
        ));
    }

    public function quickCheck(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'code' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        return $this->attempt(fn () => $this->allocations->quickCheck(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ));
    }

    public function locationMap(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'location_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetAllocation::LOCATION_TYPES))],
            'location_floor' => ['sometimes', 'nullable', 'string', 'max:100'],
            'location_name' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        return $this->attempt(fn () => $this->allocations->locationMap(
            $request->user()->tenant_id,
            $request->only(['location_type', 'location_floor', 'location_name'])
        ));
    }

    protected function csvResponse(string $filename, array $headers, array $rows): Response
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return response('', 500);
        }
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            $cells = [];
            foreach ($row as $value) {
                if ($value === null) {
                    $cells[] = '';
                } elseif (is_scalar($value)) {
                    $cells[] = (string) $value;
                } else {
                    $cells[] = (string) json_encode($value);
                }
            }
            fputcsv($handle, $cells);
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return response($csv === false ? '' : $csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
