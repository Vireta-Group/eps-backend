<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\Allergy;
use App\Services\Health\HealthAllergyService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 2: Allergy Management - enriched student allergy records with allergen category and subtype, reaction type and symptoms, required actions (avoid, antihistamine, EpiPen), EpiPen availability and location, last reaction date, supporting document, and critical/severe allergy red-alert list.', weight: 123)]
class HealthAllergyController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthAllergyService $allergies
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access allergy management.', 403);
        }

        return null;
    }

    protected function allergyValidationRules(bool $creating = false): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'allergy_name' => [$required, 'string', 'max:200'],
            'allergy_type' => ['nullable', Rule::in(array_keys(Allergy::ALLERGEN_CATEGORIES))],
            'allergen_category' => ['nullable', Rule::in(array_keys(Allergy::ALLERGEN_CATEGORIES))],
            'allergen_subtype' => ['nullable', 'string', 'max:100'],
            'severity' => ['nullable', Rule::in(['mild', 'moderate', 'severe'])],
            'reaction_type' => ['nullable', Rule::in(array_keys(Allergy::REACTION_TYPES))],
            'reaction' => ['nullable', 'string'],
            'symptoms' => ['nullable', 'string'],
            'actions' => ['nullable', 'array'],
            'actions.*' => ['string', 'max:60'],
            'antihistamine_available' => ['nullable', 'boolean'],
            'epinephrine_required' => ['nullable', 'boolean'],
            'epipen_available' => ['nullable', 'boolean'],
            'epipen_location' => ['nullable', 'string', 'max:150'],
            'last_reaction_date' => ['nullable', 'date'],
            'document_url' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->allergies->meta(),
        ]);
    }

    public function studentIndex(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'allergen_category' => ['nullable', Rule::in(array_keys(Allergy::ALLERGEN_CATEGORIES))],
            'severity' => ['nullable', Rule::in(['mild', 'moderate', 'severe'])],
            'is_active' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        try {
            $data = $this->allergies->listStudentAllergies($request->user()->tenant_id, $student, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function store(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->allergyValidationRules(true));

        try {
            $data = $this->allergies->createAllergy($request->user()->tenant_id, $student, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Allergy record created successfully.',
            'data' => $data,
        ], 201);
    }

    public function show(Request $request, string $allergy): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->allergies->showAllergy($request->user()->tenant_id, $allergy),
        ]);
    }

    public function update(Request $request, string $allergy): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->allergyValidationRules());

        try {
            $data = $this->allergies->updateAllergy($request->user()->tenant_id, $allergy, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Allergy record updated successfully.',
            'data' => $data,
        ]);
    }

    public function destroy(Request $request, string $allergy): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Allergy record deleted successfully.',
            'data' => $this->allergies->deleteAllergy($request->user()->tenant_id, $allergy),
        ]);
    }

    public function criticalList(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'severity' => ['nullable', Rule::in(['mild', 'moderate', 'severe'])],
            'allergen_category' => ['nullable', Rule::in(array_keys(Allergy::ALLERGEN_CATEGORIES))],
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'search' => ['nullable', 'string', 'max:150'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->allergies->criticalList($request->user()->tenant_id, $validated),
        ]);
    }
}
