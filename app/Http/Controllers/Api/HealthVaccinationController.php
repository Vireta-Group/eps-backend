<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthVaccinationCampaign;
use App\Services\Health\HealthVaccinationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 2: Vaccination Management - standard vaccination schedule status per student, vaccination history tracking with provider/place/brand/batch, due and missed dose reminders with parent SMS/push notification, admin verification, coverage/pending/overdue/class-wise reports with CSV and print export, and vaccination/health campaigns with target groups and coverage tracking.', weight: 122)]
class HealthVaccinationController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthVaccinationService $vaccinations
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access vaccination management.', 403);
        }

        return null;
    }

    protected function denyUnlessHealthAdmin(Request $request): ?JsonResponse
    {
        if (! $this->isHealthAdmin($request->user())) {
            return $this->healthError('Only admin can verify vaccination records.', 403);
        }

        return null;
    }

    protected function recordValidationRules(bool $creating = false): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'student_id' => [$required, 'string', 'max:64'],
            'vaccine_name' => ['nullable', 'string', 'max:150', 'required_without:vaccine_code'],
            'vaccine_code' => ['nullable', 'string', 'max:50', 'required_without:vaccine_name'],
            'brand_name' => ['nullable', 'string', 'max:150'],
            'dose_number' => ['nullable', 'string', 'max:30'],
            'vaccination_date' => ['nullable', 'date'],
            'next_due_date' => ['nullable', 'date'],
            'healthcare_provider' => ['nullable', 'string', 'max:150'],
            'given_by_type' => ['nullable', Rule::in(['doctor', 'nurse', 'health_worker', 'other'])],
            'given_by_name' => ['nullable', 'string', 'max:150'],
            'location_type' => ['nullable', Rule::in(['hospital', 'school', 'home', 'clinic', 'other'])],
            'location_name' => ['nullable', 'string', 'max:150'],
            'batch_number' => ['nullable', 'string', 'max:80'],
            'certificate_url' => ['nullable', 'string'],
            'campaign_id' => ['nullable', 'uuid'],
            'notes' => ['nullable', 'string'],
        ];
    }

    protected function campaignValidationRules(bool $creating = false): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:200'],
            'campaign_type' => ['nullable', Rule::in(array_keys(HealthVaccinationCampaign::CAMPAIGN_TYPES))],
            'description' => ['nullable', 'string'],
            'vaccine_names' => ['nullable', 'array'],
            'vaccine_names.*' => ['string', 'max:150'],
            'target_group' => ['nullable', Rule::in(array_keys(HealthVaccinationCampaign::TARGET_GROUPS))],
            'target_class_ids' => ['nullable', 'array'],
            'target_class_ids.*' => ['uuid'],
            'target_gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'target_criteria' => ['nullable', 'array'],
            'start_date' => [$required, 'date'],
            'end_date' => $creating ? ['nullable', 'date', 'after_or_equal:start_date'] : ['nullable', 'date'],
            'venue' => ['nullable', 'string', 'max:200'],
            'organizer_type' => ['nullable', Rule::in(array_keys(HealthVaccinationCampaign::ORGANIZER_TYPES))],
            'organizer_name' => ['nullable', 'string', 'max:150'],
            'service_provider_name' => ['nullable', 'string', 'max:200'],
            'provider_doctor_name' => ['nullable', 'string', 'max:150'],
            'provider_doctor_qualification' => ['nullable', 'string', 'max:150'],
            'required_equipment' => ['nullable', 'array'],
            'required_medicines' => ['nullable', 'array'],
            'consent_required' => ['nullable', 'boolean'],
            'budget_estimate' => ['nullable', 'numeric', 'min:0'],
            'campaign_status' => ['nullable', Rule::in(array_keys(HealthVaccinationCampaign::STATUSES))],
            'verification_status' => ['nullable', Rule::in(array_keys(HealthVaccinationCampaign::VERIFICATION_STATUSES))],
            'notes' => ['nullable', 'string'],
        ];
    }

    protected function reportFilters(Request $request): array
    {
        return $request->validate([
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'student_id' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:150'],
            'vaccine_code' => ['nullable', 'string', 'max:50'],
            'only_active' => ['nullable', 'boolean'],
        ]);
    }

    // ===== Schedule & Student Status =====

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->meta(),
        ]);
    }

    public function schedule(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'standard_schedule' => $this->vaccinations->standardSchedule(),
            ],
        ]);
    }

    public function studentIndex(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->vaccinations->listStudentVaccinations($request->user()->tenant_id, $student);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->recordValidationRules(true));

        try {
            $data = $this->vaccinations->createRecord($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vaccination record created successfully.',
            'data' => $data,
        ], 201);
    }

    public function show(Request $request, string $record): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->showRecord($request->user()->tenant_id, $record),
        ]);
    }

    public function update(Request $request, string $record): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->recordValidationRules());

        try {
            $data = $this->vaccinations->updateRecord($request->user()->tenant_id, $record, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vaccination record updated successfully.',
            'data' => $data,
        ]);
    }

    public function destroy(Request $request, string $record): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vaccination record deleted successfully.',
            'data' => $this->vaccinations->deleteRecord($request->user()->tenant_id, $record),
        ]);
    }

    public function verify(Request $request, string $record): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'verified' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->vaccinations->verifyRecord($request->user()->tenant_id, $record, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => $data['verified'] ? 'Vaccination record verified successfully.' : 'Vaccination verification removed.',
            'data' => $data,
        ]);
    }

    public function remindRecord(Request $request, string $record): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->vaccinations->remindRecord($request->user()->tenant_id, $record, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vaccination reminder sent to guardian.',
            'data' => $data,
        ]);
    }

    public function studentStatus(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->vaccinations->studentStatus($request->user()->tenant_id, $student);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function remindStudent(Request $request, string $student): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->vaccinations->remindStudent($request->user()->tenant_id, $student, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vaccination reminder sent to guardian.',
            'data' => $data,
        ]);
    }

    // ===== Reports =====

    public function coverageReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $filters = $this->reportFilters($request);

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->coverageReport($request->user()->tenant_id, $filters),
        ]);
    }

    public function pendingReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $filters = $this->reportFilters($request);

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->pendingReport($request->user()->tenant_id, $filters),
        ]);
    }

    public function overdueReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $filters = $this->reportFilters($request);

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->overdueReport($request->user()->tenant_id, $filters),
        ]);
    }

    public function byClassReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $filters = $this->reportFilters($request);

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->byClassReport($request->user()->tenant_id, $filters),
        ]);
    }

    public function exportReport(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'report_type' => ['nullable', Rule::in(['coverage', 'pending', 'overdue', 'by_class'])],
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'student_id' => ['nullable', 'string', 'max:64'],
            'search' => ['nullable', 'string', 'max:150'],
            'vaccine_code' => ['nullable', 'string', 'max:50'],
            'only_active' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->exportReport($request->user()->tenant_id, $validated),
        ]);
    }

    // ===== Campaigns =====

    public function campaignsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'campaign_type' => ['nullable', Rule::in(array_keys(HealthVaccinationCampaign::CAMPAIGN_TYPES))],
            'campaign_status' => ['nullable', Rule::in(array_keys(HealthVaccinationCampaign::STATUSES))],
            'search' => ['nullable', 'string', 'max:150'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->listCampaigns($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function campaignStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->campaignValidationRules(true));

        try {
            $data = $this->vaccinations->createCampaign($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vaccination campaign created successfully.',
            'data' => $data,
        ], 201);
    }

    public function campaignShow(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->showCampaign($request->user()->tenant_id, $campaign),
        ]);
    }

    public function campaignUpdate(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->campaignValidationRules());

        try {
            $data = $this->vaccinations->updateCampaign($request->user()->tenant_id, $campaign, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vaccination campaign updated successfully.',
            'data' => $data,
        ]);
    }

    public function campaignDestroy(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->vaccinations->deleteCampaign($request->user()->tenant_id, $campaign);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Vaccination campaign deleted successfully.',
            'data' => $data,
        ]);
    }

    public function campaignCoverage(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->vaccinations->campaignCoverage($request->user()->tenant_id, $campaign),
        ]);
    }
}
