<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Models\Alumni;
use App\Services\Alumni\AlumniLocationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Alumni Management', description: 'Module 19 Phase 1: Alumni Location Tracking - current residence, abroad primary/secondary locations and location privacy setting.', weight: 143)]
class AlumniLocationController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniLocationService $locations
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->locations->meta($request->user()->tenant_id));
    }

    public function show(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'viewer_scope' => ['sometimes', Rule::in(['admin', 'alumni', 'public'])],
        ]);
        $scope = $validated['viewer_scope'] ?? 'admin';

        return $this->attempt(fn () => $this->locations->show(
            $request->user()->tenant_id,
            $alumni,
            $scope
        ));
    }

    public function update(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'location_privacy' => ['sometimes', Rule::in(array_keys(Alumni::PRIVACY_OPTIONS))],
            'country' => ['sometimes', 'nullable', 'string', 'max:120'],
            'division_state' => ['sometimes', 'nullable', 'string', 'max:120'],
            'city_district' => ['sometimes', 'nullable', 'string', 'max:120'],
            'area' => ['sometimes', 'nullable', 'string', 'max:180'],
            'abroad_country' => ['sometimes', 'nullable', 'string', 'max:120'],
            'abroad_city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'abroad_residing_since' => ['sometimes', 'nullable', 'date'],
            'secondary_abroad_country' => ['sometimes', 'nullable', 'string', 'max:120'],
            'secondary_abroad_city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'secondary_abroad_residing_since' => ['sometimes', 'nullable', 'date'],
            'abroad_locations' => ['sometimes', 'nullable', 'array'],
            'abroad_locations.*.country' => ['nullable', 'string', 'max:120'],
            'abroad_locations.*.division_state' => ['nullable', 'string', 'max:120'],
            'abroad_locations.*.city_district' => ['nullable', 'string', 'max:120'],
            'abroad_locations.*.city' => ['nullable', 'string', 'max:120'],
            'abroad_locations.*.area' => ['nullable', 'string', 'max:180'],
            'abroad_locations.*.residing_since' => ['nullable', 'date'],
            'abroad_locations.*.is_primary' => ['nullable', 'boolean'],
        ]);

        return $this->attempt(fn () => $this->locations->update(
            $request->user()->tenant_id,
            $alumni,
            $validated,
            $request->user()
        ));
    }
}
