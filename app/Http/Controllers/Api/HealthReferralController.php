<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Models\HealthReferral;
use App\Models\HealthVisit;
use App\Services\Health\HealthReferralService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 1: Referral Management - external doctor/hospital/specialist referrals, one-click emergency referral with ambulance call log, hospital contact auto-dial, immediate parent and principal/admin alerts, referral follow-up records with report uploads, parent follow-up reminders and School Medical Record update.', weight: 119)]
class HealthReferralController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected HealthReferralService $referrals
    ) {
    }

    protected function denyUnlessHealthStaff(Request $request): ?JsonResponse
    {
        if (! $this->canManageHealth($request->user())) {
            return $this->healthError('You are not allowed to access referral management.', 403);
        }

        return null;
    }

    protected function referralValidationRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        $rules = [
            'visit_id' => ['nullable', 'uuid'],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'patient_code' => ['nullable', 'string', 'max:50'],
            'patient_name' => ['nullable', 'string', 'max:150'],
            'referral_date' => ['nullable', 'date'],
            'referral_time' => ['nullable', 'string', 'max:8'],
            'referring_staff_id' => ['nullable', 'uuid'],
            'referring_name' => ['nullable', 'string', 'max:150'],
            'referred_to_type' => [$required, Rule::in(array_keys(HealthReferral::REFERRED_TO_TYPES))],
            'referred_to_name' => [$required, 'string', 'max:200'],
            'specialty' => ['nullable', 'string', 'max:150'],
            'destination_address' => ['nullable', 'string'],
            'referral_reason' => [$required, 'string'],
            'urgency' => ['nullable', Rule::in(array_keys(HealthReferral::URGENCIES))],
            'referral_note' => ['nullable', 'string'],
            'documents_sent' => ['nullable', 'array'],
            'documents_sent.*' => ['nullable', 'string', 'max:100'],
            'transport_arranged' => ['nullable', 'boolean'],
            'accompanied_by' => ['nullable', 'string', 'max:200'],
            'accompanying_staff_id' => ['nullable', 'uuid'],
            'is_emergency' => ['nullable', 'boolean'],
            'call_ambulance' => ['nullable', 'boolean'],
            'ambulance_called' => ['nullable', 'boolean'],
            'ambulance_contact_number' => ['nullable', 'string', 'max:30'],
            'ambulance_call_notes' => ['nullable', 'string'],
            'hospital_contact_name' => ['nullable', 'string', 'max:150'],
            'hospital_contact_phone' => ['nullable', 'string', 'max:30'],
        ];

        return $rules;
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->referrals->meta(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(HealthReferral::STATUSES))],
            'urgency' => ['nullable', Rule::in(array_keys(HealthReferral::URGENCIES))],
            'patient_type' => ['nullable', Rule::in(array_keys(HealthVisit::PATIENT_TYPES))],
            'patient_id' => ['nullable', 'string', 'max:64'],
            'visit_id' => ['nullable', 'uuid'],
            'referred_to_type' => ['nullable', Rule::in(array_keys(HealthReferral::REFERRED_TO_TYPES))],
            'is_emergency' => ['nullable', 'boolean'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->referrals->listReferrals($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate($this->referralValidationRules(true));

        try {
            $data = $this->referrals->createReferral($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Referral created.',
        ], 201);
    }

    public function emergencyStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $rules = $this->referralValidationRules(true);
        $rules['urgency'] = ['nullable', Rule::in(['emergency'])];
        $validated = $request->validate($rules);

        try {
            $data = $this->referrals->createEmergencyReferral($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency referral created and alerts sent.',
        ], 201);
    }

    public function show(Request $request, string $referral): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->referrals->showReferral($request->user()->tenant_id, $referral),
        ]);
    }

    public function update(Request $request, string $referral): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $rules = $this->referralValidationRules(false);
        $rules['status'] = ['sometimes', Rule::in(array_keys(HealthReferral::STATUSES))];
        $validated = $request->validate($rules);

        try {
            $data = $this->referrals->updateReferral($request->user()->tenant_id, $referral, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Referral updated.',
        ]);
    }

    public function ambulanceCall(Request $request, string $referral): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'ambulance_contact_number' => ['nullable', 'string', 'max:30'],
            'ambulance_call_notes' => ['nullable', 'string'],
            'hospital_contact_name' => ['nullable', 'string', 'max:150'],
            'hospital_contact_phone' => ['nullable', 'string', 'max:30'],
            'transport_arranged' => ['nullable', 'boolean'],
        ]);

        try {
            $data = $this->referrals->logAmbulanceCall($request->user()->tenant_id, $referral, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Ambulance call logged.',
        ]);
    }

    public function followupStore(Request $request, string $referral): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'appointment_date' => ['nullable', 'date'],
            'doctor_findings' => ['nullable', 'string'],
            'external_diagnosis' => ['nullable', 'string'],
            'treatment_plan' => ['nullable', 'string'],
            'followup_instructions' => ['nullable', 'string'],
            'next_appointment_date' => ['nullable', 'date', 'after_or_equal:appointment_date'],
            'report_uploads' => ['nullable', 'array'],
            'report_uploads.*' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->referrals->addFollowup($request->user()->tenant_id, $referral, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Referral follow-up recorded.',
        ], 201);
    }

    public function followupRemind(Request $request, string $followup): JsonResponse
    {
        if ($denied = $this->denyUnlessHealthStaff($request)) {
            return $denied;
        }

        try {
            $data = $this->referrals->sendFollowupReminder($request->user()->tenant_id, $followup, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Follow-up reminder sent.',
        ]);
    }
}
