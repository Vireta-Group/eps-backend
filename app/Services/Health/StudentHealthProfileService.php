<?php

namespace App\Services\Health;

use App\Models\Allergy;
use App\Models\EmergencyContact;
use App\Models\HealthCheckup;
use App\Models\MedicalCondition;
use App\Models\Student;
use App\Models\StudentHealthProfile;
use App\Models\VaccinationRecord;
use App\Services\Health\Concerns\HealthProfileHelpers;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Str;

class StudentHealthProfileService
{
    use HealthProfileHelpers;

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(): array
    {
        return [
            'general_health_statuses' => StudentHealthProfile::GENERAL_HEALTH_STATUSES,
            'health_categories' => StudentHealthProfile::HEALTH_CATEGORIES,
            'blood_groups' => StudentHealthProfile::BLOOD_GROUPS,
            'bmi_categories' => StudentHealthProfile::BMI_CATEGORIES,
            'emergency_access_url' => '/api/public/health/emergency/{token}',
            'qr_format' => [
                'payload_type' => 'student_health_emergency',
                'print_attribute' => 'data-qr-code',
                'bracelet_prefix' => 'MED-ALERT',
            ],
        ];
    }

    public function listStudents(string $tenantId, array $filters = [], int $perPage = 25): array
    {
        $query = Student::where('tenant_id', $tenantId)
            ->with(['healthProfile', 'currentAcademic.schoolClass', 'currentAcademic.schoolSection'])
            ->withCount([
                'allergies as critical_allergies_count' => function ($q) {
                    $q->where('is_active', true)->where(function ($inner) {
                        $inner->where('severity', 'severe')
                            ->orWhere('reaction_type', 'severe')
                            ->orWhere('epinephrine_required', true);
                    });
                },
                'medicalConditions as active_conditions_count' => fn ($q) => $q->where('is_active', true),
                'vaccinationRecords as vaccinations_count',
                'healthCheckups as checkups_count',
            ]);
        $this->applyHealthStudentFilters($query, $filters);
        if (! empty($filters['health_category'])) {
            $category = $filters['health_category'];
            $query->whereHas('healthProfile', fn ($q) => $q->where('health_category', $category));
        }
        if (! empty($filters['general_health_status'])) {
            $status = $filters['general_health_status'];
            $query->whereHas('healthProfile', fn ($q) => $q->where('general_health_status', $status));
        }
        if (($filters['has_profile'] ?? null) !== null) {
            $has = filter_var($filters['has_profile'], FILTER_VALIDATE_BOOLEAN);
            if ($has) {
                $query->whereHas('healthProfile');
            } else {
                $query->whereDoesntHave('healthProfile');
            }
        }
        if (($filters['only_critical'] ?? null) !== null && filter_var($filters['only_critical'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereHas('allergies', function ($q) {
                $q->where('is_active', true)->where(function ($inner) {
                    $inner->where('severity', 'severe')
                        ->orWhere('reaction_type', 'severe')
                        ->orWhere('epinephrine_required', true);
                });
            });
        }
        $paginator = $query->orderBy('name_en')->paginate($perPage);
        $paginator->through(fn (Student $student) => $this->studentProfileListRow($student));

        return $paginator->toArray();
    }

    protected function studentProfileListRow(Student $student): array
    {
        $summary = $this->healthStudentSummary($student);
        $profile = $student->healthProfile;

        return array_merge($summary, [
            'has_profile' => $profile !== null,
            'profile_id' => $profile?->id,
            'blood_group' => $profile?->blood_group ?: $summary['blood_group'],
            'height_cm' => $profile?->height_cm !== null ? (float) $profile->height_cm : null,
            'weight_kg' => $profile?->weight_kg !== null ? (float) $profile->weight_kg : null,
            'bmi' => $profile?->bmi !== null ? (float) $profile->bmi : null,
            'bmi_status' => $profile?->bmi_status,
            'bmi_status_label' => StudentHealthProfile::BMI_CATEGORIES[$profile?->bmi_status] ?? null,
            'general_health_status' => $profile?->general_health_status ?? 'healthy',
            'general_health_status_label' => StudentHealthProfile::GENERAL_HEALTH_STATUSES[$profile?->general_health_status ?? 'healthy'] ?? null,
            'health_category' => $profile?->health_category ?? 'normal',
            'health_category_label' => StudentHealthProfile::HEALTH_CATEGORIES[$profile?->health_category ?? 'normal'] ?? null,
            'organ_donor' => (bool) ($profile?->organ_donor ?? false),
            'qr_generated' => ! empty($profile?->qr_token),
            'critical_allergies_count' => (int) ($student->critical_allergies_count ?? 0),
            'active_conditions_count' => (int) ($student->active_conditions_count ?? 0),
            'vaccinations_count' => (int) ($student->vaccinations_count ?? 0),
            'checkups_count' => (int) ($student->checkups_count ?? 0),
        ]);
    }

    public function showStudent(string $tenantId, ?string $identifier): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $student->load([
            'healthProfile',
            'currentAcademic.schoolClass',
            'currentAcademic.schoolSection',
            'guardians',
            'emergencyContacts',
        ]);
        $profile = $student->healthProfile;

        $allergies = Allergy::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->where('is_active', true)
            ->orderByRaw("case when severity = 'severe' then 0 when reaction_type = 'severe' then 0 else 1 end")
            ->orderBy('allergy_name')
            ->get();
        $conditions = MedicalCondition::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->where('is_active', true)
            ->orderBy('condition_name')
            ->get();
        $vaccinations = VaccinationRecord::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->orderByDesc('vaccination_date')
            ->limit(10)
            ->get();
        $checkups = HealthCheckup::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->orderByDesc('checkup_date')
            ->limit(10)
            ->get();
        $currentMedications = $profile?->current_medications;
        if (! $currentMedications) {
            $medList = $conditions->pluck('medication')->filter()->unique()->values();
            $currentMedications = $medList->isNotEmpty() ? $medList->implode('; ') : null;
        }

        $profileData = $this->profilePayload($student, $profile, $allergies, $conditions, $currentMedications);
        $emergencySummary = $this->emergencySummary($student, $profile, $allergies, $conditions, $currentMedications);

        return [
            'student' => $this->healthStudentSummary($student),
            'profile' => $profileData,
            'primary_physician' => [
                'name' => $profile?->primary_physician_name,
                'phone' => $profile?->primary_physician_phone,
                'specialty' => $profile?->primary_physician_specialty,
                'hospital' => $profile?->primary_physician_hospital,
            ],
            'health_insurance' => [
                'provider' => $profile?->health_insurance_provider,
                'policy_number' => $profile?->health_insurance_policy_number,
                'expiry_date' => $profile?->health_insurance_expiry_date?->format('Y-m-d'),
                'coverage' => $profile?->health_insurance_coverage,
            ],
            'organ_donor' => [
                'is_donor' => (bool) ($profile?->organ_donor ?? false),
                'consent_by' => $profile?->organ_donor_consent_by,
                'consent_at' => $profile?->organ_donor_consent_at?->toIso8601String(),
            ],
            'emergency_summary' => $emergencySummary,
            'qr' => [
                'token' => $profile?->qr_token,
                'url' => $profile?->qr_token ? $this->emergencyUrl($profile->qr_token) : null,
                'generated_at' => $profile?->qr_generated_at?->toIso8601String(),
                'scanned_count' => (int) ($profile?->qr_scanned_count ?? 0),
                'last_scanned_at' => $profile?->last_qr_scanned_at?->toIso8601String(),
                'bracelet_format' => $profile?->qr_token ? $this->braceletFormat($student, $profile, $allergies) : null,
            ],
            'allergies' => $allergies->map(fn (Allergy $allergy) => $this->allergyArray($allergy))->all(),
            'medical_conditions' => $conditions->map(fn (MedicalCondition $condition) => $this->conditionArray($condition))->all(),
            'recent_vaccinations' => $vaccinations->map(fn (VaccinationRecord $v) => $this->vaccinationArray($v))->all(),
            'recent_checkups' => $checkups->map(fn (HealthCheckup $checkup) => $this->checkupArray($checkup))->all(),
            'emergency_contacts' => $student->emergencyContacts->map(fn (EmergencyContact $contact) => [
                'id' => $contact->id,
                'contact_name' => $contact->contact_name,
                'relationship' => $contact->relationship,
                'mobile' => $contact->mobile,
                'alternative_mobile' => $contact->alternative_mobile,
                'is_primary' => (bool) $contact->is_primary,
                'preferred_hospital' => $contact->preferred_hospital,
                'doctor_name' => $contact->doctor_name,
                'doctor_contact' => $contact->doctor_contact,
                'insurance_info' => $contact->insurance_info,
                'special_instructions' => $contact->special_instructions,
            ])->all(),
        ];
    }

    protected function profilePayload(Student $student, ?StudentHealthProfile $profile, $allergies, $conditions, ?string $currentMedications): array
    {
        $height = $profile?->height_cm !== null ? (float) $profile->height_cm : null;
        $weight = $profile?->weight_kg !== null ? (float) $profile->weight_kg : null;
        $bmiCalc = $this->healthBmiPayload($height, $weight, $profile?->bmi !== null ? (float) $profile->bmi : null);
        $bmi = $bmiCalc['bmi'];
        $bmiStatus = $profile?->bmi_status ?: $bmiCalc['bmi_status'];

        return [
            'id' => $profile?->id,
            'student_id' => $student->id,
            'blood_group' => $profile?->blood_group ?: $student->blood_group,
            'height_cm' => $height,
            'weight_kg' => $weight,
            'bmi' => $bmi,
            'bmi_status' => $bmiStatus,
            'bmi_status_label' => StudentHealthProfile::BMI_CATEGORIES[$bmiStatus] ?? null,
            'general_health_status' => $profile?->general_health_status ?? 'healthy',
            'general_health_status_label' => StudentHealthProfile::GENERAL_HEALTH_STATUSES[$profile?->general_health_status ?? 'healthy'] ?? null,
            'health_category' => $profile?->health_category ?? 'normal',
            'health_category_label' => StudentHealthProfile::HEALTH_CATEGORIES[$profile?->health_category ?? 'normal'] ?? null,
            'emergency_medical_info' => $profile?->emergency_medical_info,
            'preferred_hospital' => $profile?->preferred_hospital,
            'special_instructions' => $profile?->special_instructions,
            'current_medications' => $currentMedications,
            'chronic_conditions_summary' => $profile?->chronic_conditions_summary ?: $conditions->pluck('condition_name')->implode(', '),
            'last_measurement_date' => $profile?->last_measurement_date?->format('Y-m-d'),
            'notes' => $profile?->notes,
            'active_allergies_count' => $allergies->count(),
            'critical_allergies_count' => $allergies->filter(fn (Allergy $a) => $this->isCriticalAllergy($a))->count(),
            'active_conditions_count' => $conditions->count(),
        ];
    }

    protected function emergencySummary(Student $student, ?StudentHealthProfile $profile, $allergies, $conditions, ?string $currentMedications): array
    {
        $guardian = $this->primaryGuardian($student);
        $criticalAllergies = $allergies->filter(fn (Allergy $a) => $this->isCriticalAllergy($a))->map(fn (Allergy $a) => [
            'allergy_name' => $a->allergy_name,
            'allergen_category' => $a->allergen_category,
            'severity' => $a->severity,
            'reaction_type' => $a->reaction_type,
            'reaction' => $a->reaction,
            'symptoms' => $a->symptoms,
            'epinephrine_required' => (bool) $a->epinephrine_required,
            'epipen_available' => (bool) $a->epipen_available,
            'epipen_location' => $a->epipen_location,
        ])->values()->all();

        return [
            'blood_group' => $profile?->blood_group ?: $student->blood_group,
            'critical_allergies' => $criticalAllergies,
            'allergies' => $allergies->map(fn (Allergy $a) => [
                'allergy_name' => $a->allergy_name,
                'severity' => $a->severity,
                'reaction_type' => $a->reaction_type,
            ])->values()->all(),
            'current_medications' => $currentMedications,
            'chronic_conditions' => $conditions->map(fn (MedicalCondition $c) => [
                'condition_name' => $c->condition_name,
                'condition_key' => $c->condition_key,
                'severity' => $c->severity,
                'medication' => $c->medication,
                'action_plan' => $c->action_plan ?: $c->management_plan,
            ])->values()->all(),
            'emergency_contact' => $guardian ? [
                'name' => $guardian->name_en ?: $guardian->name_bn,
                'relationship' => $guardian->guardian_type,
                'mobile' => $guardian->mobile,
                'email' => $guardian->email,
            ] : null,
            'preferred_hospital' => $profile?->preferred_hospital,
            'special_instructions' => $profile?->special_instructions,
        ];
    }

    protected function isCriticalAllergy(Allergy $allergy): bool
    {
        return $allergy->severity === 'severe'
            || $allergy->reaction_type === 'severe'
            || (bool) $allergy->epinephrine_required;
    }

    protected function allergyArray(Allergy $allergy): array
    {
        return [
            'id' => $allergy->id,
            'student_id' => $allergy->student_id,
            'allergy_name' => $allergy->allergy_name,
            'allergy_type' => $allergy->allergy_type,
            'allergen_category' => $allergy->allergen_category,
            'allergen_category_label' => Allergy::ALLERGEN_CATEGORIES[$allergy->allergen_category] ?? null,
            'allergen_subtype' => $allergy->allergen_subtype,
            'severity' => $allergy->severity,
            'reaction_type' => $allergy->reaction_type,
            'reaction_type_label' => Allergy::REACTION_TYPES[$allergy->reaction_type] ?? null,
            'reaction' => $allergy->reaction,
            'symptoms' => $allergy->symptoms,
            'actions' => (array) ($allergy->actions ?? []),
            'antihistamine_available' => (bool) $allergy->antihistamine_available,
            'epinephrine_required' => (bool) $allergy->epinephrine_required,
            'epipen_available' => (bool) $allergy->epipen_available,
            'epipen_location' => $allergy->epipen_location,
            'last_reaction_date' => $allergy->last_reaction_date?->format('Y-m-d'),
            'document_url' => $allergy->document_url,
            'notes' => $allergy->notes,
            'is_active' => (bool) $allergy->is_active,
            'is_critical' => $this->isCriticalAllergy($allergy),
        ];
    }

    protected function conditionArray(MedicalCondition $condition): array
    {
        return [
            'id' => $condition->id,
            'student_id' => $condition->student_id,
            'condition_name' => $condition->condition_name,
            'condition_key' => $condition->condition_key,
            'condition_key_label' => MedicalCondition::CONDITION_KEYS[$condition->condition_key] ?? null,
            'condition_type' => $condition->condition_type,
            'severity' => $condition->severity,
            'description' => $condition->description,
            'triggers' => $condition->triggers,
            'management_plan' => $condition->management_plan,
            'action_plan' => $condition->action_plan,
            'action_plan_document_url' => $condition->action_plan_document_url,
            'details' => (array) ($condition->details ?? []),
            'doctor_name' => $condition->doctor_name,
            'doctor_contact' => $condition->doctor_contact,
            'medication' => $condition->medication,
            'share_with_teacher' => (bool) $condition->share_with_teacher,
            'share_with_canteen' => (bool) $condition->share_with_canteen,
            'is_active' => (bool) $condition->is_active,
        ];
    }

    protected function vaccinationArray(VaccinationRecord $record): array
    {
        return [
            'id' => $record->id,
            'student_id' => $record->student_id,
            'vaccine_name' => $record->vaccine_name,
            'vaccine_code' => $record->vaccine_code,
            'brand_name' => $record->brand_name,
            'dose_number' => $record->dose_number,
            'vaccination_date' => $record->vaccination_date?->format('Y-m-d'),
            'next_due_date' => $record->next_due_date?->format('Y-m-d'),
            'given_by_type' => $record->given_by_type,
            'given_by_name' => $record->given_by_name ?: $record->healthcare_provider,
            'location_type' => $record->location_type,
            'location_name' => $record->location_name,
            'batch_number' => $record->batch_number,
            'certificate_url' => $record->certificate_url,
            'verified' => (bool) $record->verified,
            'verified_at' => $record->verified_at?->toIso8601String(),
            'campaign_id' => $record->campaign_id,
        ];
    }

    protected function checkupArray(HealthCheckup $checkup): array
    {
        return [
            'id' => $checkup->id,
            'checkup_date' => $checkup->checkup_date?->format('Y-m-d'),
            'checkup_type' => $checkup->checkup_type,
            'doctor_name' => $checkup->doctor_name,
            'findings' => $checkup->findings,
            'findings_level' => $checkup->findings_level,
            'recommendations' => $checkup->recommendations,
            'follow_up_date' => $checkup->follow_up_date?->format('Y-m-d'),
            'referral_required' => (bool) $checkup->referral_required,
            'status' => $checkup->status,
            'parent_notified' => (bool) $checkup->parent_notified,
        ];
    }

    public function upsertStudent(string $tenantId, ?string $identifier, array $data, $actor): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $profile = StudentHealthProfile::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->first();
        if (! $profile) {
            $profile = new StudentHealthProfile([
                'tenant_id' => $tenantId,
                'student_id' => $student->id,
                'blood_group' => $student->blood_group,
                'general_health_status' => 'healthy',
                'health_category' => 'normal',
                'qr_token' => $this->uniqueQrToken(),
                'qr_generated_at' => now(),
                'created_by' => $actor?->id,
            ]);
        }

        $fields = [
            'blood_group', 'general_health_status', 'health_category',
            'primary_physician_name', 'primary_physician_phone', 'primary_physician_specialty', 'primary_physician_hospital',
            'health_insurance_provider', 'health_insurance_policy_number', 'health_insurance_expiry_date', 'health_insurance_coverage',
            'organ_donor', 'organ_donor_consent_by', 'emergency_medical_info', 'preferred_hospital',
            'special_instructions', 'current_medications', 'chronic_conditions_summary', 'notes',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $profile->{$field} = $data[$field];
            }
        }
        if (array_key_exists('organ_donor', $data)) {
            if ($data['organ_donor']) {
                $profile->organ_donor_consent_by = $data['organ_donor_consent_by'] ?? $profile->organ_donor_consent_by;
                $profile->organ_donor_consent_at = now();
            } else {
                $profile->organ_donor_consent_at = null;
            }
        }
        if (array_key_exists('height_cm', $data)) {
            $profile->height_cm = $data['height_cm'];
        }
        if (array_key_exists('weight_kg', $data)) {
            $profile->weight_kg = $data['weight_kg'];
        }
        $height = $profile->height_cm !== null ? (float) $profile->height_cm : null;
        $weight = $profile->weight_kg !== null ? (float) $profile->weight_kg : null;
        $bmi = $this->healthBmiPayload($height, $weight);
        $profile->bmi = $bmi['bmi'];
        $profile->bmi_status = $bmi['bmi_status'];
        if (! $profile->qr_token) {
            $profile->qr_token = $this->uniqueQrToken();
            $profile->qr_generated_at = now();
        }
        $profile->blood_group = $profile->blood_group ?: $student->blood_group;
        $profile->updated_by = $actor?->id;
        $profile->save();

        if (array_key_exists('blood_group', $data) && $data['blood_group'] !== null && $data['blood_group'] !== '') {
            $student->blood_group = $data['blood_group'];
            $student->save();
        }

        return $this->showStudent($tenantId, $student->id);
    }

    public function generateQr(string $tenantId, ?string $identifier, bool $regenerate = false, $actor = null): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $profile = StudentHealthProfile::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->first();
        if (! $profile) {
            $profile = StudentHealthProfile::create([
                'tenant_id' => $tenantId,
                'student_id' => $student->id,
                'blood_group' => $student->blood_group,
                'general_health_status' => 'healthy',
                'health_category' => 'normal',
                'qr_token' => $this->uniqueQrToken(),
                'qr_generated_at' => now(),
                'created_by' => $actor?->id,
            ]);
        } elseif ($regenerate || ! $profile->qr_token) {
            $profile->qr_token = $this->uniqueQrToken();
            $profile->qr_generated_at = now();
            $profile->updated_by = $actor?->id;
            $profile->save();
        }

        $url = $this->emergencyUrl($profile->qr_token);
        $allergies = Allergy::where('tenant_id', $tenantId)->where('student_id', $student->id)->where('is_active', true)->get();
        $payload = [
            'type' => 'student_health_emergency',
            'token' => $profile->qr_token,
            'url' => $url,
            'student_code' => $student->student_id,
            'student_name' => $student->name_en ?: $student->name_bn ?: $student->student_id,
            'blood_group' => $profile->blood_group ?: $student->blood_group,
            'generated_at' => $profile->qr_generated_at?->toIso8601String(),
        ];

        return [
            'qr_token' => $profile->qr_token,
            'qr_url' => $url,
            'qr_payload' => $payload,
            'bracelet_format' => $this->braceletFormat($student, $profile, $allergies),
            'print_html' => $this->buildCardHtml($student, $profile, $allergies, true),
        ];
    }

    public function printCard(string $tenantId, ?string $identifier): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $student->load(['healthProfile', 'currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $profile = $student->healthProfile;
        if (! $profile) {
            $profile = StudentHealthProfile::create([
                'tenant_id' => $tenantId,
                'student_id' => $student->id,
                'blood_group' => $student->blood_group,
                'general_health_status' => 'healthy',
                'health_category' => 'normal',
                'qr_token' => $this->uniqueQrToken(),
                'qr_generated_at' => now(),
            ]);
        }
        $allergies = Allergy::where('tenant_id', $tenantId)->where('student_id', $student->id)->where('is_active', true)->get();
        $url = $this->emergencyUrl($profile->qr_token);

        return [
            'student' => $this->healthStudentSummary($student),
            'blood_group' => $profile->blood_group ?: $student->blood_group,
            'qr_token' => $profile->qr_token,
            'qr_url' => $url,
            'qr_payload' => [
                'type' => 'student_health_emergency',
                'token' => $profile->qr_token,
                'url' => $url,
            ],
            'card_orientation' => 'id_card_back',
            'print_html' => $this->buildCardHtml($student, $profile, $allergies, false),
            'bracelet_format' => $this->braceletFormat($student, $profile, $allergies),
        ];
    }

    protected function emergencyUrl(string $token): string
    {
        return url('/api/public/health/emergency/'.$token);
    }

    protected function uniqueQrToken(): string
    {
        do {
            $token = Str::lower(Str::random(40));
        } while (StudentHealthProfile::where('qr_token', $token)->exists());

        return $token;
    }

    protected function braceletFormat(Student $student, StudentHealthProfile $profile, $allergies): array
    {
        $critical = collect($allergies)->filter(fn (Allergy $a) => $this->isCriticalAllergy($a));
        $allergyNames = $critical->pluck('allergy_name')->implode(',');
        $blood = $profile->blood_group ?: ($student->blood_group ?: 'UNK');
        $content = 'MED-ALERT|'.$student->student_id.'|'.$blood.'|'.($allergyNames ?: 'NO-CRITICAL-ALLERGY');

        return [
            'format' => 'compact_medical_alert',
            'prefix' => 'MED-ALERT',
            'content' => $content,
            'fields' => [
                'student_code' => $student->student_id,
                'blood_group' => $blood,
                'critical_allergies' => $allergyNames ?: null,
                'qr_url' => $this->emergencyUrl($profile->qr_token),
            ],
            'qr_url' => $this->emergencyUrl($profile->qr_token),
            'label' => 'Medical Alert Bracelet',
        ];
    }

    protected function buildCardHtml(Student $student, StudentHealthProfile $profile, $allergies, bool $compact): string
    {
        $summary = $this->healthStudentSummary($student);
        $url = $this->emergencyUrl($profile->qr_token);
        $critical = collect($allergies)->filter(fn (Allergy $a) => $this->isCriticalAllergy($a));
        $allergyText = $critical->map(fn (Allergy $a) => e($a->allergy_name.' ('.$a->severity.')'))->implode(', ');
        $blood = e((string) ($profile->blood_group ?: ($student->blood_group ?: '-')));
        $name = e((string) $summary['name']);
        $className = e(trim(($summary['class_name'] ?? '').' '.($summary['section_name'] ?? '')));
        $school = e($this->healthSchoolName($student->tenant_id));
        $guardian = $this->primaryGuardian($student);
        $contact = e(trim(($guardian?->name_en ?: $guardian?->name_bn ?: '').' '.($guardian?->mobile ?? '')));
        $hospital = e((string) ($profile->preferred_hospital ?? ''));
        $instructions = e((string) ($profile->special_instructions ?? ''));
        $medications = e((string) ($profile->current_medications ?? ''));
        $qrBlock = '<div class="qr" data-qr-code="'.e($url).'" data-qr-token="'.e($profile->qr_token).'">'
            .'<div class="qr-box">QR</div><div class="qr-url">'.e($url).'</div></div>';
        $style = '<style>body{font-family:Arial,sans-serif;color:#111827;margin:0;padding:8px;}'
            .'.card{width:86mm;min-height:54mm;border:1px solid #94a3b8;border-radius:6px;padding:8px;box-sizing:border-box;}'
            .'h1{font-size:14px;margin:0 0 4px;}h2{font-size:11px;margin:0 0 6px;color:#475569;}'
            .'.blood{font-size:28px;font-weight:bold;color:#b91c1c;margin:2px 0;}'
            .'.label{font-size:9px;color:#64748b;text-transform:uppercase;}.value{font-size:11px;margin-bottom:4px;}'
            .'.alert{color:#b91c1c;font-weight:bold;}'
            .'.qr{display:flex;align-items:center;gap:6px;margin-top:6px;}.qr-box{width:42px;height:42px;border:1px dashed #64748b;display:flex;align-items:center;justify-content:center;font-size:9px;}'
            .'.qr-url{font-size:7px;word-break:break-all;}</style>';

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Student Health ID Card</title>'.$style.'</head><body><div class="card">'
            .'<h1>'.e($school).'</h1><h2>Student Health Emergency Card</h2>'
            .'<div class="label">Student</div><div class="value">'.$name.' ('.e($student->student_id).') '.$className.'</div>'
            .'<div class="label">Blood Group</div><div class="blood">'.$blood.'</div>'
            .'<div class="label">Critical Allergies</div><div class="value alert">'.($allergyText ?: 'None recorded').'</div>';
        if (! $compact) {
            $html .= '<div class="label">Current Medications</div><div class="value">'.($medications ?: '-').'</div>'
                .'<div class="label">Emergency Contact</div><div class="value">'.($contact ?: '-').'</div>'
                .'<div class="label">Preferred Hospital</div><div class="value">'.($hospital ?: '-').'</div>'
                .'<div class="label">Special Instructions</div><div class="value">'.($instructions ?: '-').'</div>';
        }
        $html .= $qrBlock.'</div></body></html>';

        return $html;
    }

    public function emergencyByToken(string $token): array
    {
        $token = trim($token);
        if ($token === '') {
            $this->fail('token', 'Emergency token is required.');
        }
        $profile = StudentHealthProfile::where('qr_token', $token)->first();
        if (! $profile) {
            $this->fail('token', 'Emergency health record not found.');
        }
        $student = Student::where('tenant_id', $profile->tenant_id)->find($profile->student_id);
        if (! $student) {
            $this->fail('token', 'Student not found for this emergency record.');
        }
        $student->load(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $profile->increment('qr_scanned_count');
        $profile->forceFill(['last_qr_scanned_at' => now()])->save();

        $allergies = Allergy::where('tenant_id', $profile->tenant_id)
            ->where('student_id', $student->id)
            ->where('is_active', true)
            ->orderByRaw("case when severity = 'severe' then 0 else 1 end")
            ->get();
        $conditions = MedicalCondition::where('tenant_id', $profile->tenant_id)
            ->where('student_id', $student->id)
            ->where('is_active', true)
            ->get();
        $guardian = $this->primaryGuardian($student);
        $emergencyContacts = EmergencyContact::where('tenant_id', $profile->tenant_id)
            ->where('student_id', $student->id)
            ->orderByDesc('is_primary')
            ->get();

        $criticalAllergies = $allergies->filter(fn (Allergy $a) => $this->isCriticalAllergy($a))->map(fn (Allergy $a) => [
            'allergy_name' => $a->allergy_name,
            'allergen_category' => $a->allergen_category,
            'severity' => $a->severity,
            'reaction_type' => $a->reaction_type,
            'reaction' => $a->reaction,
            'symptoms' => $a->symptoms,
            'epinephrine_required' => (bool) $a->epinephrine_required,
            'epipen_available' => (bool) $a->epipen_available,
            'epipen_location' => $a->epipen_location,
        ])->values()->all();

        return [
            'student' => [
                'student_id' => $student->student_id,
                'name' => $student->name_en ?: $student->name_bn ?: $student->student_id,
                'name_en' => $student->name_en,
                'name_bn' => $student->name_bn,
                'photo_url' => $student->photo_url,
                'gender' => $student->gender,
                'date_of_birth' => $student->date_of_birth?->format('Y-m-d'),
                'class_name' => $student->currentAcademic?->schoolClass?->class_name,
                'section_name' => $student->currentAcademic?->schoolSection?->section_name,
                'roll_number' => $student->currentAcademic?->roll_number,
            ],
            'school_name' => $this->healthSchoolName($profile->tenant_id),
            'blood_group' => $profile->blood_group ?: $student->blood_group,
            'critical_allergies' => $criticalAllergies,
            'allergies' => $allergies->map(fn (Allergy $a) => [
                'allergy_name' => $a->allergy_name,
                'severity' => $a->severity,
                'reaction_type' => $a->reaction_type,
                'reaction' => $a->reaction,
            ])->values()->all(),
            'current_medications' => $profile->current_medications ?: $conditions->pluck('medication')->filter()->implode('; '),
            'chronic_conditions' => $conditions->map(fn (MedicalCondition $c) => [
                'condition_name' => $c->condition_name,
                'condition_key' => $c->condition_key,
                'severity' => $c->severity,
                'medication' => $c->medication,
                'action_plan' => $c->action_plan ?: $c->management_plan,
            ])->values()->all(),
            'emergency_contact' => $guardian ? [
                'name' => $guardian->name_en ?: $guardian->name_bn,
                'relationship' => $guardian->guardian_type,
                'mobile' => $guardian->mobile,
                'alternative_mobile' => $emergencyContacts->firstWhere('is_primary', true)?->alternative_mobile,
            ] : null,
            'emergency_contacts' => $emergencyContacts->map(fn (EmergencyContact $contact) => [
                'contact_name' => $contact->contact_name,
                'relationship' => $contact->relationship,
                'mobile' => $contact->mobile,
                'alternative_mobile' => $contact->alternative_mobile,
                'is_primary' => (bool) $contact->is_primary,
            ])->values()->all(),
            'preferred_hospital' => $profile->preferred_hospital,
            'special_instructions' => $profile->special_instructions,
            'emergency_medical_info' => $profile->emergency_medical_info,
            'general_health_status' => $profile->general_health_status,
            'general_health_status_label' => StudentHealthProfile::GENERAL_HEALTH_STATUSES[$profile->general_health_status] ?? null,
            'health_category' => $profile->health_category,
            'health_category_label' => StudentHealthProfile::HEALTH_CATEGORIES[$profile->health_category] ?? null,
            'organ_donor' => (bool) $profile->organ_donor,
            'qr_token' => $profile->qr_token,
            'accessed_at' => now()->toIso8601String(),
        ];
    }
}
