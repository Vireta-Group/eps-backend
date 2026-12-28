<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Models\Alumni;
use App\Services\Alumni\AlumniProfileService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Alumni Management', description: 'Module 19 Phase 1: Alumni Database - graduate records, profile completion, status, professional profile, career history, location, contact & verification, batches, communications and mass update campaigns.', weight: 140)]
class AlumniController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniProfileService $profiles
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->profiles->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $filters = $request->only([
            'search', 'status', 'graduation_year', 'batch_id', 'profile_completion_label',
            'is_profile_complete', 'badge_awarded', 'contact_verified', 'location_privacy',
            'source', 'employment_status', 'industry',
        ]);

        return $this->attempt(fn () => $this->profiles->index(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function show(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->profiles->show($request->user()->tenant_id, $alumni));
    }

    public function completion(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->profiles->completion($request->user()->tenant_id, $alumni));
    }

    public function recalculation(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->profiles->recalculate(
            $request->user()->tenant_id,
            $alumni,
            $request->user()
        ));
    }

    public function update(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'full_name_en' => ['sometimes', 'required', 'string', 'max:200'],
            'full_name_bn' => ['sometimes', 'nullable', 'string', 'max:200'],
            'date_of_birth' => ['sometimes', 'nullable', 'date'],
            'gender' => ['sometimes', 'nullable', 'string', 'max:20'],
            'blood_group' => ['sometimes', 'nullable', 'string', 'max:20'],
            'photo_url' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'admission_year' => ['sometimes', 'nullable', 'integer', 'between:1900,2200'],
            'graduation_year' => ['sometimes', 'nullable', 'integer', 'between:1900,2200'],
            'last_class_id' => ['sometimes', 'nullable', 'uuid'],
            'last_class_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'last_section_id' => ['sometimes', 'nullable', 'uuid'],
            'last_section_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'final_gpa' => ['sometimes', 'nullable', 'numeric'],
            'final_grade' => ['sometimes', 'nullable', 'string', 'max:30'],
            'result_summary' => ['sometimes', 'nullable', 'string'],
            'awards_achievements' => ['sometimes', 'nullable', 'string'],
            'co_curricular_activities' => ['sometimes', 'nullable', 'string'],
            'location_privacy' => ['sometimes', Rule::in(array_keys(Alumni::PRIVACY_OPTIONS))],
            'deceased_remarks' => ['sometimes', 'nullable', 'string'],
        ]);

        return $this->attempt(fn () => $this->profiles->update(
            $request->user()->tenant_id,
            $alumni,
            $validated,
            $request->user()
        ));
    }

    public function status(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(Alumni::STATUSES))],
            'deceased_at' => ['nullable', 'date'],
            'deceased_remarks' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(fn () => $this->profiles->updateStatus(
            $request->user()->tenant_id,
            $alumni,
            $validated,
            $request->user()
        ));
    }

    public function sendProfileReminder(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'alumni_ids' => ['sometimes', 'array'],
            'alumni_ids.*' => ['uuid'],
            'batch_id' => ['sometimes', 'nullable', 'uuid'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(Alumni::STATUSES))],
        ]);

        return $this->attempt(fn () => $this->profiles->sendProfileReminder(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ));
    }
}
