<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\Allergy;
use App\Models\StudentHealthProfile;
use App\Services\Health\StudentHealthProfileService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 2: Student Health Profile - complete student health profile with blood group, height/weight with auto BMI, general health status and health category, primary physician, health insurance, organ donor consent, emergency medical information, quick-access emergency summary, QR code generation with login-free emergency page, ID card back print and medical alert bracelet QR format.', weight: 121)]
class StudentHealthProfileController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected StudentHealthProfileService $profiles
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access student health profiles.', 403);
        }

        return null;
    }

    protected function profileValidationRules(bool $creating = true): array
    {
        return [
            'blood_group' => ['nullable', Rule::in(StudentHealthProfile::BLOOD_GROUPS)],
            'height_cm' => ['nullable', 'numeric', 'min:30', 'max:250'],
            'weight_kg' => ['nullable', 'numeric', 'min:1', 'max:300'],
            'general_health_status' => ['nullable', Rule::in(array_keys(StudentHealthProfile::GENERAL_HEALTH_STATUSES))],
            'health_category' => ['nullable', Rule::in(array_keys(StudentHealthProfile::HEALTH_CATEGORIES))],
            'primary_physician_name' => ['nullable', 'string', 'max:150'],
            'primary_physician_phone' => ['nullable', 'string', 'max:30'],
            'primary_physician_specialty' => ['nullable', 'string', 'max:150'],
            'primary_physician_hospital' => ['nullable', 'string', 'max:150'],
            'health_insurance_provider' => ['nullable', 'string', 'max:150'],
            'health_insurance_policy_number' => ['nullable', 'string', 'max:100'],
            'health_insurance_expiry_date' => ['nullable', 'date'],
            'health_insurance_coverage' => ['nullable', 'string'],
            'organ_donor' => ['nullable', 'boolean'],
            'organ_donor_consent_by' => ['nullable', 'string', 'max:150'],
            'emergency_medical_info' => ['nullable', 'string'],
            'preferred_hospital' => ['nullable', 'string', 'max:200'],
            'special_instructions' => ['nullable', 'string'],
            'current_medications' => ['nullable', 'string'],
            'chronic_conditions_summary' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->profiles->meta(),
        ]);
    }

    public function studentsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'student_id' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:150'],
            'health_category' => ['nullable', Rule::in(array_keys(StudentHealthProfile::HEALTH_CATEGORIES))],
            'general_health_status' => ['nullable', Rule::in(array_keys(StudentHealthProfile::GENERAL_HEALTH_STATUSES))],
            'has_profile' => ['nullable', 'boolean'],
            'only_critical' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->profiles->listStudents($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function studentShow(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->profiles->showStudent($request->user()->tenant_id, $student);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function studentUpsert(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->profileValidationRules());

        try {
            $data = $this->profiles->upsertStudent($request->user()->tenant_id, $student, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Student health profile saved successfully.',
            'data' => $data,
        ]);
    }

    public function qrGenerate(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'regenerate' => ['nullable', 'boolean'],
        ]);

        try {
            $data = $this->profiles->generateQr(
                $request->user()->tenant_id,
                $student,
                (bool) ($validated['regenerate'] ?? false),
                $request->user()
            );
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Emergency QR generated successfully.',
            'data' => $data,
        ]);
    }

    public function cardPrint(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->profiles->printCard($request->user()->tenant_id, $student);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }
}
