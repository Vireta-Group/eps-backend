<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniProfileService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 1: Alumni Professional Profile - current job, higher education, skills & expertise, certifications and career history timeline.', weight: 142)]
class AlumniProfessionalController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniProfileService $profiles
    ) {
    }

    public function show(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(function () use ($request, $alumni) {
            $data = $this->profiles->show($request->user()->tenant_id, $alumni);

            return [
                'id' => $data['id'],
                'alumni_id' => $data['alumni_id'],
                'professional' => $data['professional'],
                'skills' => $data['skills'],
                'profile_completion_percent' => $data['profile_completion_percent'],
                'profile_completion_label' => $data['profile_completion_label'],
                'is_profile_complete' => $data['is_profile_complete'],
            ];
        });
    }

    public function update(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'employment_status' => ['sometimes', 'nullable', 'string', 'max:30'],
            'current_organization' => ['sometimes', 'nullable', 'string', 'max:200'],
            'current_designation' => ['sometimes', 'nullable', 'string', 'max:200'],
            'industry' => ['sometimes', 'nullable', 'string', 'max:40'],
            'industry_custom' => ['sometimes', 'nullable', 'string', 'max:150'],
            'department_division' => ['sometimes', 'nullable', 'string', 'max:150'],
            'job_start_date' => ['sometimes', 'nullable', 'date'],
            'work_city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'work_country' => ['sometimes', 'nullable', 'string', 'max:120'],
            'work_email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'linkedin_url' => ['sometimes', 'nullable', 'string', 'max:500'],
            'higher_ed_institution' => ['sometimes', 'nullable', 'string', 'max:200'],
            'higher_ed_program' => ['sometimes', 'nullable', 'string', 'max:200'],
            'higher_ed_degree' => ['sometimes', 'nullable', 'string', 'max:120'],
            'higher_ed_expected_graduation_year' => ['sometimes', 'nullable', 'integer', 'between:1900,2200'],
            'higher_ed_location' => ['sometimes', 'nullable', 'string', 'max:180'],
            'professional_skills' => ['sometimes', 'nullable'],
            'expertise_areas' => ['sometimes', 'nullable'],
            'languages_known' => ['sometimes', 'nullable'],
            'certifications' => ['sometimes', 'nullable'],
            'publications' => ['sometimes', 'nullable'],
            'patents' => ['sometimes', 'nullable'],
        ]);

        return $this->attempt(function () use ($request, $alumni, $validated) {
            $data = $this->profiles->updateProfessional(
                $request->user()->tenant_id,
                $alumni,
                $validated,
                $request->user()
            );

            return [
                'id' => $data['id'],
                'alumni_id' => $data['alumni_id'],
                'professional' => $data['professional'],
                'skills' => $data['skills'],
                'profile_completion_percent' => $data['profile_completion_percent'],
                'profile_completion_label' => $data['profile_completion_label'],
                'is_profile_complete' => $data['is_profile_complete'],
                'badge_awarded' => $data['badge_awarded'],
            ];
        });
    }

    public function careerIndex(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->profiles->careerIndex($request->user()->tenant_id, $alumni));
    }

    public function careerStore(Request $request, string $alumni): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'organization' => ['required', 'string', 'max:200'],
            'designation' => ['required', 'string', 'max:200'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'is_current' => ['sometimes', 'boolean'],
            'location' => ['sometimes', 'nullable', 'string', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string'],
            'display_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        return $this->attempt(fn () => $this->profiles->careerStore(
            $request->user()->tenant_id,
            $alumni,
            $validated,
            $request->user()
        ));
    }

    public function careerUpdate(Request $request, string $alumni, string $career): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'organization' => ['sometimes', 'required', 'string', 'max:200'],
            'designation' => ['sometimes', 'required', 'string', 'max:200'],
            'start_date' => ['sometimes', 'nullable', 'date'],
            'end_date' => ['sometimes', 'nullable', 'date'],
            'is_current' => ['sometimes', 'boolean'],
            'location' => ['sometimes', 'nullable', 'string', 'max:180'],
            'description' => ['sometimes', 'nullable', 'string'],
            'display_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        return $this->attempt(fn () => $this->profiles->careerUpdate(
            $request->user()->tenant_id,
            $alumni,
            $career,
            $validated,
            $request->user()
        ));
    }

    public function careerDelete(Request $request, string $alumni, string $career): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->profiles->careerDelete(
            $request->user()->tenant_id,
            $alumni,
            $career,
            $request->user()
        ), 'Career entry deleted successfully.');
    }
}
