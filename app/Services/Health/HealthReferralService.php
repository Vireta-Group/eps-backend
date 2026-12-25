<?php

namespace App\Services\Health;

use App\Models\HealthCheckup;
use App\Models\HealthReferral;
use App\Models\HealthReferralFollowup;
use App\Models\Student;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Health\Concerns\HealthHelpers;
use App\Services\Notifications\NotificationEngine;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;

class HealthReferralService
{
    use HealthHelpers;

    public const DOCUMENT_TYPES = [
        'referral_letter' => 'Referral Letter',
        'x_ray' => 'X-Ray',
        'test_report' => 'Test Report',
        'prescription' => 'Prescription',
        'medical_record' => 'Medical Record',
        'other' => 'Other',
    ];

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(): array
    {
        return [
            'referred_to_types' => HealthReferral::REFERRED_TO_TYPES,
            'urgencies' => HealthReferral::URGENCIES,
            'statuses' => HealthReferral::STATUSES,
            'document_types' => self::DOCUMENT_TYPES,
        ];
    }

    protected function referralPayload(HealthReferral $referral, bool $detail = false): array
    {
        $referral->loadMissing(['visit', 'referringStaff', 'accompanyingStaff', 'followups.recorder', 'creator', 'updater']);
        $data = $referral->toArray();
        $data['patient_type_label'] = \App\Models\HealthVisit::PATIENT_TYPES[$referral->patient_type] ?? $referral->patient_type;
        $data['referred_to_type_label'] = HealthReferral::REFERRED_TO_TYPES[$referral->referred_to_type] ?? $referral->referred_to_type;
        $data['urgency_label'] = HealthReferral::URGENCIES[$referral->urgency] ?? $referral->urgency;
        $data['status_label'] = HealthReferral::STATUSES[$referral->status] ?? $referral->status;
        $data['visit_code'] = $referral->visit?->visit_code;
        $data['referring_staff_name'] = $referral->referring_name ?: $this->healthDisplayName($referral->referringStaff);
        $data['accompanying_staff_name'] = $referral->accompanied_by ?: $this->healthDisplayName($referral->accompanyingStaff);
        $data['documents_sent'] = array_values((array) ($referral->documents_sent ?? []));
        $data['is_emergency'] = (bool) $referral->is_emergency || $referral->urgency === 'emergency';
        $data['is_pending'] = $referral->status === 'pending';
        $data['has_followups'] = $referral->followups->isNotEmpty();
        $data['followups_count'] = $referral->followups->count();
        $data['has_parent_notification'] = ! empty($referral->parent_notification_result);
        $data['has_admin_notification'] = ! empty($referral->admin_notification_result);
        $data['hospital_dial_url'] = $referral->hospital_contact_phone
            ? 'tel:'.preg_replace('/[^0-9+]/', '', (string) $referral->hospital_contact_phone)
            : null;
        $data['ambulance_dial_url'] = $referral->ambulance_contact_number
            ? 'tel:'.preg_replace('/[^0-9+]/', '', (string) $referral->ambulance_contact_number)
            : null;
        $data['created_by_name'] = $this->healthDisplayName($referral->creator);
        $data['updated_by_name'] = $this->healthDisplayName($referral->updater);

        if ($detail) {
            $data['followups'] = $referral->followups
                ->sortByDesc('created_at')
                ->values()
                ->map(fn (HealthReferralFollowup $followup) => $this->followupPayload($followup))
                ->all();
            $data['latest_followup'] = $data['followups'][0] ?? null;
        }

        return $data;
    }

    protected function followupPayload(HealthReferralFollowup $followup): array
    {
        $followup->loadMissing('recorder');
        $data = $followup->toArray();
        $data['recorded_by_name'] = $this->healthDisplayName($followup->recorder);
        $data['report_uploads'] = array_values((array) ($followup->report_uploads ?? []));
        $data['has_report_uploads'] = count($data['report_uploads']) > 0;
        $data['reminder_sent'] = $followup->parent_reminder_sent_at !== null;

        return $data;
    }

    public function listReferrals(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthReferral::where('tenant_id', $tenantId)
            ->with(['visit', 'referringStaff', 'accompanyingStaff', 'followups']);
        foreach (['status', 'urgency', 'patient_type', 'patient_id', 'visit_id', 'referred_to_type'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (array_key_exists('is_emergency', $filters) && $filters['is_emergency'] !== null && $filters['is_emergency'] !== '') {
            $query->where('is_emergency', filter_var($filters['is_emergency'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('referral_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('referral_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('referral_code', 'ilike', '%'.$search.'%')
                    ->orWhere('patient_name', 'ilike', '%'.$search.'%')
                    ->orWhere('referred_to_name', 'ilike', '%'.$search.'%')
                    ->orWhere('specialty', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('referral_date')->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthReferral $referral) => $this->referralPayload($referral));

        return $paginator;
    }

    public function showReferral(string $tenantId, string $id): array
    {
        return $this->referralPayload($this->findHealthReferral($tenantId, $id), true);
    }

    protected function resolveReferralPatient(string $tenantId, array $data): array
    {
        if (! empty($data['visit_id'])) {
            $visit = $this->findHealthVisit($tenantId, $data['visit_id']);

            return [
                'visit_id' => $visit->id,
                'visit' => $visit,
                'patient_type' => $visit->patient_type,
                'patient_id' => $visit->patient_id,
                'patient_name' => $visit->patient_name,
            ];
        }

        $patientType = $data['patient_type'] ?? 'visitor';
        $this->assertPatientType($patientType);
        $identifier = $data['patient_id'] ?? ($data['patient_code'] ?? null);
        if ($identifier) {
            $snapshot = $this->patientSnapshot($tenantId, $patientType, $identifier);

            return [
                'visit_id' => null,
                'visit' => null,
                'patient_type' => $snapshot['patient_type'],
                'patient_id' => $snapshot['patient_id'],
                'patient_name' => $snapshot['patient_name'],
            ];
        }
        if (! empty($data['patient_name'])) {
            return [
                'visit_id' => null,
                'visit' => null,
                'patient_type' => $patientType,
                'patient_id' => null,
                'patient_name' => $data['patient_name'],
            ];
        }

        $this->fail('patient_id', 'Patient or visit is required.');
    }

    protected function referralVariables(HealthReferral $referral, array $resolvedPatient, ?User $referringStaff = null): array
    {
        $tenant = Tenant::find($referral->tenant_id);
        $nurseContact = trim((string) ($referringStaff?->phone ?: ($tenant?->phone ?? '')));
        $referredToLabel = HealthReferral::REFERRED_TO_TYPES[$referral->referred_to_type] ?? $referral->referred_to_type;
        $urgencyLabel = HealthReferral::URGENCIES[$referral->urgency] ?? $referral->urgency;
        $date = $referral->referral_date ? $referral->referral_date->format('d M Y') : now()->format('d M Y');

        return [
            'referral_code' => $referral->referral_code,
            'patient_name' => $referral->patient_name,
            'student_name' => $referral->patient_name,
            'patient_type' => $referral->patient_type,
            'patient_type_label' => \App\Models\HealthVisit::PATIENT_TYPES[$referral->patient_type] ?? $referral->patient_type,
            'referred_to_type' => $referral->referred_to_type,
            'referred_to_type_label' => $referredToLabel,
            'referred_to_name' => $referral->referred_to_name,
            'hospital_name' => $referral->referred_to_name,
            'specialty' => $referral->specialty ?? '',
            'destination_address' => $referral->destination_address ?? '',
            'referral_reason' => $referral->referral_reason,
            'referral_note' => $referral->referral_note ?? '',
            'urgency' => $referral->urgency,
            'urgency_label' => $urgencyLabel,
            'referral_date' => $date,
            'referral_time' => $referral->referral_time ?? '',
            'referring_name' => $referral->referring_name ?? '',
            'nurse_contact' => $nurseContact,
            'contact_number' => $nurseContact,
            'ambulance_contact_number' => $referral->ambulance_contact_number ?? $nurseContact,
            'hospital_contact_name' => $referral->hospital_contact_name ?? '',
            'hospital_contact_phone' => $referral->hospital_contact_phone ?? '',
            'school_name' => $this->healthSchoolName($referral->tenant_id),
            'time' => now()->format('h:i A'),
            'date' => now()->format('d M Y'),
            'message' => 'Your child '.$referral->patient_name.' has been referred to '.$referral->referred_to_name.' ('.$urgencyLabel.').',
        ];
    }

    public function createReferral(string $tenantId, array $data, User $actor): array
    {
        return $this->persistReferral($tenantId, $data, $actor, false);
    }

    public function createEmergencyReferral(string $tenantId, array $data, User $actor): array
    {
        $data['urgency'] = 'emergency';
        $data['is_emergency'] = true;
        $data['transport_arranged'] = array_key_exists('transport_arranged', $data) ? (bool) $data['transport_arranged'] : true;

        return $this->persistReferral($tenantId, $data, $actor, true);
    }

    protected function persistReferral(string $tenantId, array $data, User $actor, bool $forceEmergency): array
    {
        $resolved = $this->resolveReferralPatient($tenantId, $data);

        $urgency = $data['urgency'] ?? 'routine';
        if (! array_key_exists($urgency, HealthReferral::URGENCIES)) {
            $this->fail('urgency', 'Invalid urgency selected.');
        }
        $isEmergency = $forceEmergency || $urgency === 'emergency' || ! empty($data['is_emergency']);
        if ($isEmergency) {
            $urgency = 'emergency';
        }

        $referringStaffId = $data['referring_staff_id'] ?? $actor->id;
        $referringStaff = $this->findTenantUser($tenantId, $referringStaffId, 'referring_staff_id') ?: $actor;
        $referringName = $data['referring_name'] ?? $this->healthDisplayName($referringStaff);

        $accompanyingStaffId = $data['accompanying_staff_id'] ?? null;
        $accompanyingUser = $accompanyingStaffId
            ? $this->findTenantUser($tenantId, $accompanyingStaffId, 'accompanying_staff_id')
            : null;
        $accompaniedBy = $data['accompanied_by'] ?? $this->healthDisplayName($accompanyingUser);

        $ambulanceCalled = $isEmergency && (! empty($data['call_ambulance']) || ! empty($data['ambulance_called']));
        $visit = $resolved['visit'];
        $visitId = $resolved['visit_id'];

        $referral = HealthReferral::create([
            'tenant_id' => $tenantId,
            'visit_id' => $visitId,
            'referral_code' => $this->nextNumber(HealthReferral::class, $tenantId, 'referral_code', 'REF-'),
            'patient_type' => $resolved['patient_type'],
            'patient_id' => $resolved['patient_id'],
            'patient_name' => $resolved['patient_name'],
            'referral_date' => ! empty($data['referral_date'])
                ? Carbon::parse($data['referral_date'])->toDateString()
                : now()->toDateString(),
            'referral_time' => $this->normalizeHealthTime($data['referral_time'] ?? null) ?? now()->format('H:i'),
            'referring_staff_id' => $referringStaff?->id,
            'referring_name' => $referringName,
            'referred_to_type' => $data['referred_to_type'],
            'referred_to_name' => $data['referred_to_name'],
            'specialty' => $data['specialty'] ?? null,
            'destination_address' => $data['destination_address'] ?? null,
            'referral_reason' => $data['referral_reason'],
            'urgency' => $urgency,
            'referral_note' => $data['referral_note'] ?? null,
            'documents_sent' => array_values(array_filter((array) ($data['documents_sent'] ?? []))),
            'transport_arranged' => array_key_exists('transport_arranged', $data)
                ? (bool) $data['transport_arranged']
                : $isEmergency,
            'accompanied_by' => $accompaniedBy,
            'accompanying_staff_id' => $accompanyingStaffId,
            'is_emergency' => $isEmergency,
            'ambulance_called_at' => $ambulanceCalled ? now() : null,
            'ambulance_contact_number' => $data['ambulance_contact_number'] ?? null,
            'ambulance_call_notes' => $data['ambulance_call_notes'] ?? null,
            'hospital_contact_name' => $data['hospital_contact_name'] ?? null,
            'hospital_contact_phone' => $data['hospital_contact_phone'] ?? null,
            'status' => 'pending',
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        if ($isEmergency && $visit && ! in_array($visit->status, ['referred_out', 'emergency_transport'], true)) {
            $visit->status = 'emergency_transport';
            $visit->completed_at = $visit->completed_at ?: now();
            $visit->updated_by = $actor->id;
            $visit->save();
        }

        $variables = $this->referralVariables($referral, $resolved, $referringStaff);
        $parentResult = null;
        $adminResult = null;

        if ($isEmergency) {
            $emergencyVariables = $variables;
            $emergencyVariables['message'] = 'Your child '.$referral->patient_name.' is being taken to '.$referral->referred_to_name.'. Please contact immediately: '.$variables['nurse_contact'];
            if ($resolved['patient_type'] === 'student') {
                $parentResult = $this->notifyStudentFamilyById(
                    $tenantId,
                    $resolved['patient_type'],
                    $resolved['patient_id'],
                    'health.referral.emergency_parent',
                    $emergencyVariables,
                    ['sms', 'email']
                );
            }
            $adminVariables = $emergencyVariables;
            $adminVariables['message'] = 'Emergency referral: '.$referral->patient_name.' is being transported to '.$referral->referred_to_name.' immediately.';
            $adminResult = $this->notifyHealthRoles(
                $tenantId,
                'health.referral.emergency_admin',
                $adminVariables,
                ['principal', 'vice_principal', 'school_admin', 'admin', 'school_nurse', 'nurse', 'medical_officer']
            );
        } else {
            if ($resolved['patient_type'] === 'student') {
                $parentResult = $this->notifyStudentFamilyById(
                    $tenantId,
                    $resolved['patient_type'],
                    $resolved['patient_id'],
                    'health.referral.created',
                    $variables,
                    ['sms']
                );
            }
        }

        $referral->parent_notification_result = $parentResult;
        $referral->admin_notification_result = $adminResult;
        $referral->save();

        return $this->referralPayload($referral->fresh(), true);
    }

    public function updateReferral(string $tenantId, string $id, array $data, User $actor): array
    {
        $referral = $this->findHealthReferral($tenantId, $id);

        foreach ([
            'referred_to_type', 'referred_to_name', 'specialty', 'destination_address',
            'referral_reason', 'referral_note', 'hospital_contact_name', 'hospital_contact_phone',
            'ambulance_contact_number', 'ambulance_call_notes',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $referral->{$field} = $data[$field];
            }
        }
        if (array_key_exists('referral_date', $data) && $data['referral_date']) {
            $referral->referral_date = Carbon::parse($data['referral_date'])->toDateString();
        }
        if (array_key_exists('referral_time', $data)) {
            $referral->referral_time = $this->normalizeHealthTime($data['referral_time']);
        }
        if (array_key_exists('urgency', $data)) {
            if (! array_key_exists($data['urgency'], HealthReferral::URGENCIES)) {
                $this->fail('urgency', 'Invalid urgency selected.');
            }
            $referral->urgency = $data['urgency'];
            if ($data['urgency'] === 'emergency') {
                $referral->is_emergency = true;
            }
        }
        if (array_key_exists('is_emergency', $data)) {
            $referral->is_emergency = (bool) $data['is_emergency'];
        }
        if (array_key_exists('status', $data)) {
            if (! array_key_exists($data['status'], HealthReferral::STATUSES)) {
                $this->fail('status', 'Invalid referral status selected.');
            }
            $referral->status = $data['status'];
        }
        if (array_key_exists('documents_sent', $data)) {
            $referral->documents_sent = array_values(array_filter((array) ($data['documents_sent'] ?? [])));
        }
        if (array_key_exists('transport_arranged', $data)) {
            $referral->transport_arranged = (bool) $data['transport_arranged'];
        }
        if (array_key_exists('accompanying_staff_id', $data)) {
            $staffId = $data['accompanying_staff_id'];
            if ($staffId) {
                $staffUser = $this->findTenantUser($tenantId, $staffId, 'accompanying_staff_id');
                $referral->accompanying_staff_id = $staffId;
                if (! array_key_exists('accompanied_by', $data)) {
                    $referral->accompanied_by = $this->healthDisplayName($staffUser);
                }
            } else {
                $referral->accompanying_staff_id = null;
            }
        }
        if (array_key_exists('accompanied_by', $data)) {
            $referral->accompanied_by = $data['accompanied_by'];
        }
        $referral->updated_by = $actor->id;
        $referral->save();

        return $this->referralPayload($referral->fresh(), true);
    }

    public function logAmbulanceCall(string $tenantId, string $id, array $data, User $actor): array
    {
        $referral = $this->findHealthReferral($tenantId, $id);
        $referral->ambulance_called_at = now();
        if (array_key_exists('ambulance_contact_number', $data)) {
            $referral->ambulance_contact_number = $data['ambulance_contact_number'];
        }
        if (array_key_exists('ambulance_call_notes', $data)) {
            $referral->ambulance_call_notes = $data['ambulance_call_notes'];
        }
        if (array_key_exists('hospital_contact_name', $data)) {
            $referral->hospital_contact_name = $data['hospital_contact_name'];
        }
        if (array_key_exists('hospital_contact_phone', $data)) {
            $referral->hospital_contact_phone = $data['hospital_contact_phone'];
        }
        if (array_key_exists('transport_arranged', $data)) {
            $referral->transport_arranged = (bool) $data['transport_arranged'];
        } else {
            $referral->transport_arranged = true;
        }
        $referral->urgency = 'emergency';
        $referral->is_emergency = true;
        $referral->updated_by = $actor->id;
        $referral->save();

        if ($referral->visit_id) {
            $visit = $referral->visit;
            if ($visit && $visit->status === 'active') {
                $visit->update([
                    'status' => 'emergency_transport',
                    'completed_at' => now(),
                    'updated_by' => $actor->id,
                ]);
            }
        }

        return $this->referralPayload($referral->fresh(), true) + [
            'ambulance_call_logged_at' => $referral->ambulance_called_at?->toIso8601String(),
        ];
    }

    public function addFollowup(string $tenantId, string $referralId, array $data, User $actor): array
    {
        $referral = $this->findHealthReferral($tenantId, $referralId);

        $followup = HealthReferralFollowup::create([
            'tenant_id' => $tenantId,
            'referral_id' => $referral->id,
            'appointment_date' => ! empty($data['appointment_date'])
                ? Carbon::parse($data['appointment_date'])->toDateString()
                : null,
            'doctor_findings' => $data['doctor_findings'] ?? null,
            'external_diagnosis' => $data['external_diagnosis'] ?? null,
            'treatment_plan' => $data['treatment_plan'] ?? null,
            'followup_instructions' => $data['followup_instructions'] ?? null,
            'next_appointment_date' => ! empty($data['next_appointment_date'])
                ? Carbon::parse($data['next_appointment_date'])->toDateString()
                : null,
            'report_uploads' => array_values(array_filter((array) ($data['report_uploads'] ?? []))),
            'recorded_by' => $actor->id,
        ]);

        $referral->status = ! empty($data['next_appointment_date']) ? 'follow_up' : 'completed';
        $referral->updated_by = $actor->id;
        $referral->save();

        $checkup = null;
        if ($referral->patient_type === 'student' && $referral->patient_id) {
            $student = Student::where('tenant_id', $tenantId)->find($referral->patient_id);
            if ($student) {
                $findings = trim(implode("\n", array_filter([
                    $followup->doctor_findings,
                    $followup->external_diagnosis ? 'External Diagnosis: '.$followup->external_diagnosis : null,
                ])));
                $recommendations = trim(implode("\n", array_filter([
                    $followup->treatment_plan,
                    $followup->followup_instructions,
                ])));
                $checkup = HealthCheckup::create([
                    'tenant_id' => $tenantId,
                    'student_id' => $student->id,
                    'checkup_date' => $followup->appointment_date?->format('Y-m-d') ?? now()->toDateString(),
                    'checkup_type' => 'Referral Follow-up',
                    'doctor_name' => $referral->referred_to_name,
                    'findings' => $findings ?: null,
                    'recommendations' => $recommendations ?: null,
                    'follow_up_date' => $followup->next_appointment_date?->format('Y-m-d'),
                    'report_url' => $followup->report_uploads[0] ?? null,
                    'created_by' => $actor->id,
                ]);
            }
        }

        return $this->followupPayload($followup->fresh()) + [
            'referral_status' => $referral->status,
            'referral_status_label' => HealthReferral::STATUSES[$referral->status] ?? $referral->status,
            'school_medical_record_id' => $checkup?->id,
            'referral_code' => $referral->referral_code,
        ];
    }

    public function sendFollowupReminder(string $tenantId, string $followupId, User $actor): array
    {
        $followup = $this->findHealthFollowup($tenantId, $followupId);
        $referral = HealthReferral::where('tenant_id', $tenantId)->find($followup->referral_id);
        if (! $referral) {
            abort(404);
        }
        if ($referral->patient_type !== 'student' || ! $referral->patient_id) {
            $this->fail('referral', 'Follow-up reminder can only be sent to a student parent.');
        }
        $student = Student::where('tenant_id', $tenantId)->find($referral->patient_id);
        if (! $student) {
            $this->fail('referral', 'Student not found for this referral.');
        }

        $variables = $this->referralVariables($referral, [
            'visit_id' => $referral->visit_id,
            'patient_type' => $referral->patient_type,
            'patient_id' => $referral->patient_id,
            'patient_name' => $referral->patient_name,
        ]);
        $variables['appointment_date'] = $followup->appointment_date?->format('d M Y') ?? '';
        $variables['next_appointment_date'] = $followup->next_appointment_date?->format('d M Y') ?? '';
        $variables['doctor_name'] = $referral->referred_to_name;
        $variables['external_diagnosis'] = $followup->external_diagnosis ?? '';
        $variables['followup_instructions'] = $followup->followup_instructions ?? '';
        $variables['message'] = 'Reminder: follow-up appointment on '.($variables['appointment_date'] ?: $variables['date']).' with '.$referral->referred_to_name
            .($variables['next_appointment_date'] ? '. Next appointment: '.$variables['next_appointment_date'] : '').'.';

        $result = $this->notifyStudentFamily($student, 'health.referral.followup_reminder', $variables, ['sms']);
        if (((int) ($result['queued'] ?? 0)) > 0) {
            $followup->parent_reminder_sent_at = now();
        }
        $followup->reminder_result = $result;
        $followup->save();

        return $this->followupPayload($followup->fresh()) + [
            'reminder_result' => $result,
            'referral_code' => $referral->referral_code,
        ];
    }
}
