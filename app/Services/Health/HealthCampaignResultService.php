<?php

namespace App\Services\Health;

use App\Models\HealthCampaign;
use App\Models\HealthCampaignCertificate;
use App\Models\HealthCampaignFollowup;
use App\Models\HealthCampaignParentCommunication;
use App\Models\HealthCampaignParticipant;
use App\Models\HealthCampaignResult;
use App\Models\Student;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Health\Concerns\HealthCampaignHelpers;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class HealthCampaignResultService
{
    use HealthCampaignHelpers;

    protected const TEMPLATE_COLUMNS = [
        'participant_code', 'participant_name', 'class_name', 'section_name', 'service_type',
        'service_received', 'vaccine_name', 'dose_number', 'batch_number', 'vaccine_expiry_date',
        'checkup_type', 'test_performed', 'visual_acuity_right', 'visual_acuity_left', 'color_vision',
        'dental_cavity', 'dental_alignment', 'gum_health', 'blood_group', 'hemoglobin', 'blood_sugar',
        'height_cm', 'weight_kg', 'findings_status', 'findings_details', 'action_required', 'notes',
    ];

    protected const RESULT_TEXT_FIELDS = [
        'service_received', 'vaccine_name', 'dose_number', 'batch_number', 'checkup_type',
        'test_performed', 'visual_acuity_right', 'visual_acuity_left', 'color_vision',
        'dental_cavity', 'dental_alignment', 'gum_health', 'blood_group', 'findings_details', 'notes',
    ];

    protected const RESULT_NUMERIC_FIELDS = ['hemoglobin', 'blood_sugar', 'height_cm', 'weight_kg'];

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function parentCanAccessStudent(User $user, ?string $studentId): bool
    {
        return $this->isParentLinkedToStudent($user, $studentId);
    }

    // ===== Results =====

    public function listResults(string $tenantId, string $campaignId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $query = HealthCampaignResult::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->with(['participant', 'student']);
        foreach (['service_type', 'findings_status', 'action_required'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['class_name'])) {
            $className = $filters['class_name'];
            $query->whereHas('participant', fn ($participant) => $participant->where('class_name', $className));
        }
        if (! empty($filters['gender'])) {
            $gender = $filters['gender'];
            $query->whereHas('participant', fn ($participant) => $participant->where('gender', $gender));
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('service_received', 'ilike', '%'.$search.'%')
                    ->orWhere('vaccine_name', 'ilike', '%'.$search.'%')
                    ->orWhere('findings_details', 'ilike', '%'.$search.'%')
                    ->orWhereHas('participant', fn ($participant) => $participant
                        ->where('participant_name', 'ilike', '%'.$search.'%')
                        ->orWhere('participant_code', 'ilike', '%'.$search.'%'));
            });
        }
        $query->orderByDesc('recorded_at')->orderByDesc('created_at');
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(function (HealthCampaignResult $result) {
            $payload = $this->campaignResultPayload($result);
            $payload['participant_name'] = $result->participant?->participant_name;
            $payload['participant_code'] = $result->participant?->participant_code;
            $payload['class_name'] = $result->participant?->class_name;
            $payload['section_name'] = $result->participant?->section_name;
            $payload['roll_number'] = $result->participant?->roll_number;

            return $payload;
        });

        return $paginator;
    }

    public function showResult(string $tenantId, string $id): array
    {
        $result = $this->findHealthCampaignResult($tenantId, $id);
        $result->loadMissing(['campaign', 'participant', 'student']);
        $payload = $this->campaignResultPayload($result);
        $payload['campaign_name'] = $result->campaign?->name;
        $payload['participant_name'] = $result->participant?->participant_name;
        $payload['participant_code'] = $result->participant?->participant_code;
        $payload['followups'] = HealthCampaignFollowup::where('tenant_id', $tenantId)
            ->where('campaign_id', $result->campaign_id)
            ->where('participant_id', $result->participant_id)
            ->orderBy('created_at')
            ->get()
            ->map(fn (HealthCampaignFollowup $followup) => $this->campaignFollowupPayload($followup->setRelation('campaign', $result->campaign)))
            ->values()
            ->all();

        return $payload;
    }

    public function recordResult(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $this->assertResultCampaignStatus($campaign);
        $participantId = $data['participant_id'] ?? null;
        if (! $participantId) {
            $this->fail('participant_id', 'Participant is required.');
        }
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, (string) $participantId);
        $this->assertParticipantCanHaveResult($participant);
        $existing = HealthCampaignResult::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->where('participant_id', $participant->id)
            ->first();
        if ($existing) {
            $this->fail('participant_id', 'Result already recorded for this participant. Use update instead.');
        }
        $this->assertResultInput($data, true);

        $result = new HealthCampaignResult([
            'tenant_id' => $tenantId,
            'campaign_id' => $campaign->id,
            'participant_id' => $participant->id,
        ]);
        $this->applyResultFields($result, $data, $campaign, $participant);
        $result->recorded_by = $actor->id;
        $result->recorded_by_name = $this->healthDisplayName($actor);
        $result->recorded_at = now();
        $result->save();

        $this->markParticipantCompleted($participant, $actor);
        $result = $result->fresh();
        $followup = $this->ensureAutoFollowupForResult($result, $campaign, $participant, $actor);
        $notification = $this->notifyResultParentIfNeeded($result, $campaign, $participant);

        return $this->resultResponsePayload($result, $followup, $notification);
    }

    public function updateResult(string $tenantId, string $id, array $data, User $actor): array
    {
        $result = $this->findHealthCampaignResult($tenantId, $id);
        $campaign = $this->findHealthCampaign($tenantId, $result->campaign_id);
        $this->assertResultCampaignStatus($campaign);
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, $result->participant_id);
        $this->assertResultInput($data, false);

        $this->applyResultFields($result, $data, $campaign, $participant);
        $result->updated_by = $actor->id;
        $result->save();
        $result = $result->fresh();
        $followup = $this->ensureAutoFollowupForResult($result, $campaign, $participant, $actor);
        $notification = $this->notifyResultParentIfNeeded($result, $campaign, $participant);

        return $this->resultResponsePayload($result, $followup, $notification);
    }

    public function deleteResult(string $tenantId, string $id): array
    {
        $result = $this->findHealthCampaignResult($tenantId, $id);
        $certificateExists = HealthCampaignCertificate::where('tenant_id', $tenantId)
            ->where('campaign_id', $result->campaign_id)
            ->where('participant_id', $result->participant_id)
            ->exists();
        if ($certificateExists) {
            $this->fail('result', 'Cannot delete a result after a certificate has been generated.');
        }
        $result->delete();

        return ['deleted' => true, 'id' => $id];
    }

    // ===== Bulk Result Entry =====

    public function bulkTemplate(string $tenantId, string $campaignId): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $participants = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->where('participation_status', '!=', 'excluded')
            ->orderBy('participant_name')
            ->get();
        $defaultService = HealthCampaignResult::CAMPAIGN_SERVICE_MAP[$campaign->campaign_type] ?? 'general_checkup';
        $rows = [];
        foreach ($participants as $participant) {
            $rows[] = [
                'participant_code' => $participant->participant_code,
                'participant_name' => $participant->participant_name,
                'class_name' => (string) ($participant->class_name ?? ''),
                'section_name' => (string) ($participant->section_name ?? ''),
                'service_type' => $defaultService,
                'service_received' => '',
                'vaccine_name' => '',
                'dose_number' => '',
                'batch_number' => '',
                'vaccine_expiry_date' => '',
                'checkup_type' => '',
                'test_performed' => '',
                'visual_acuity_right' => '',
                'visual_acuity_left' => '',
                'color_vision' => '',
                'dental_cavity' => '',
                'dental_alignment' => '',
                'gum_health' => '',
                'blood_group' => '',
                'hemoglobin' => '',
                'blood_sugar' => '',
                'height_cm' => '',
                'weight_kg' => '',
                'findings_status' => 'normal',
                'findings_details' => '',
                'action_required' => 'none',
                'notes' => '',
            ];
        }
        $headers = self::TEMPLATE_COLUMNS;
        $csv = $this->healthRowsToCsv($headers, array_map(fn ($row) => array_values($row), $rows));

        return [
            'campaign_id' => $campaign->id,
            'campaign_name' => $campaign->name,
            'headers' => $headers,
            'rows' => $rows,
            'total' => count($rows),
            'csv' => $csv,
            'filename' => 'campaign-result-template-'.$campaign->campaign_code,
        ];
    }

    public function bulkImport(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $this->assertResultCampaignStatus($campaign);
        $rows = [];
        if (! empty($data['csv']) && is_string($data['csv'])) {
            $rows = $this->parseResultCsv($data['csv']);
        } elseif (! empty($data['rows']) && is_array($data['rows'])) {
            $rows = array_values($data['rows']);
        }
        if ($rows === []) {
            $this->fail('rows', 'Import rows or CSV content is required.');
        }

        $defaultService = HealthCampaignResult::CAMPAIGN_SERVICE_MAP[$campaign->campaign_type] ?? 'general_checkup';
        $created = 0;
        $updated = 0;
        $errors = [];
        $imported = [];
        foreach ($rows as $index => $row) {
            $rowNumber = $index + 1;
            if (! is_array($row)) {
                $errors[] = ['row' => $rowNumber, 'participant_code' => '', 'errors' => ['Row data must be an object.']];
                continue;
            }
            $code = trim((string) ($row['participant_code'] ?? ''));
            $identifier = $code !== '' ? $code : trim((string) ($row['participant_id'] ?? ''));
            if ($identifier === '') {
                $errors[] = ['row' => $rowNumber, 'participant_code' => '', 'errors' => ['Participant code is required.']];
                continue;
            }
            $participant = HealthCampaignParticipant::where('tenant_id', $tenantId)
                ->where('campaign_id', $campaign->id)
                ->where(function ($where) use ($identifier, $code) {
                    $where->where('participant_code', $identifier);
                    if (Str::isUuid($identifier)) {
                        $where->orWhere('id', $identifier);
                    }
                    if ($code !== '') {
                        $where->orWhere('participant_code', $code);
                    }
                })
                ->first();
            if (! $participant) {
                $errors[] = ['row' => $rowNumber, 'participant_code' => $code, 'errors' => ['Participant not found in this campaign.']];
                continue;
            }
            if (in_array($participant->participation_status, ['excluded', 'absent'], true)) {
                $errors[] = ['row' => $rowNumber, 'participant_code' => $code ?: $participant->participant_code, 'errors' => ['Excluded or absent participants cannot receive results.']];
                continue;
            }
            $rowErrors = $this->resultValidationErrors($row, false);
            if ($rowErrors !== []) {
                $errors[] = [
                    'row' => $rowNumber,
                    'participant_code' => $code ?: $participant->participant_code,
                    'errors' => array_values($rowErrors),
                ];
                continue;
            }
            try {
                $existing = HealthCampaignResult::where('tenant_id', $tenantId)
                    ->where('campaign_id', $campaign->id)
                    ->where('participant_id', $participant->id)
                    ->first();
                $result = $existing ?: new HealthCampaignResult([
                    'tenant_id' => $tenantId,
                    'campaign_id' => $campaign->id,
                    'participant_id' => $participant->id,
                ]);
                if (trim((string) ($row['service_type'] ?? '')) === '' && ! $result->service_type) {
                    $row['service_type'] = $defaultService;
                }
                if (trim((string) ($row['findings_status'] ?? '')) === '' && ! $result->findings_status) {
                    $row['findings_status'] = 'normal';
                }
                if (trim((string) ($row['action_required'] ?? '')) === '' && ! $result->action_required) {
                    $row['action_required'] = 'none';
                }
                $this->applyResultFields($result, $row, $campaign, $participant);
                if (! $existing) {
                    $result->recorded_by = $actor->id;
                    $result->recorded_by_name = $this->healthDisplayName($actor);
                    $result->recorded_at = now();
                } else {
                    $result->updated_by = $actor->id;
                }
                $result->save();
                $this->markParticipantCompleted($participant, $actor);
                $result = $result->fresh();
                $this->ensureAutoFollowupForResult($result, $campaign, $participant, $actor);
                $this->notifyResultParentIfNeeded($result, $campaign, $participant);
                if ($existing) {
                    $updated++;
                } else {
                    $created++;
                }
                $imported[] = $this->campaignResultPayload($result);
            } catch (\Throwable $e) {
                $errors[] = [
                    'row' => $rowNumber,
                    'participant_code' => $code ?: $participant->participant_code,
                    'errors' => [$e->getMessage()],
                ];
            }
        }

        $errorHeaders = ['Row', 'Participant Code', 'Errors'];
        $errorRows = array_map(fn ($error) => [
            $error['row'],
            $error['participant_code'],
            implode('; ', $error['errors']),
        ], $errors);

        return [
            'campaign_id' => $campaign->id,
            'campaign_name' => $campaign->name,
            'total_rows' => count($rows),
            'created' => $created,
            'updated' => $updated,
            'imported' => $created + $updated,
            'skipped' => count($errors),
            'errors_count' => count($errors),
            'errors' => $errors,
            'error_report' => [
                'headers' => $errorHeaders,
                'rows' => $errors,
                'csv' => $this->healthRowsToCsv($errorHeaders, $errorRows),
                'html' => $this->healthRowsToHtml('Bulk Result Import Errors - '.$campaign->name, $this->healthSchoolName($tenantId), $errorHeaders, $errorRows),
                'filename' => 'campaign-result-errors-'.$campaign->campaign_code,
            ],
            'results' => $imported,
        ];
    }

    // ===== Campaign Summary Report =====

    public function campaignReport(string $tenantId, string $campaignId, array $filters = []): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $participants = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->get();
        $results = HealthCampaignResult::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->get();
        $followups = HealthCampaignFollowup::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->get();
        $participantsById = $participants->keyBy('id');
        $nonExcluded = $participants->whereNotIn('participation_status', ['excluded']);
        $participatedIds = $results->pluck('participant_id')->all();
        $resultsCount = $results->count();
        $planned = (int) ($campaign->expected_participants ?: $nonExcluded->count());
        $denominator = $planned > 0 ? $planned : $nonExcluded->count();
        $coverageRate = $denominator > 0 ? round(($resultsCount / $denominator) * 100, 2) : 0.0;

        $normal = $results->where('findings_status', 'normal')->count();
        $abnormal = $results->where('findings_status', 'abnormal')->count();
        $requiresFollowup = $results->where('findings_status', 'requires_followup')->count();
        $referralCount = $results->where('action_required', 'referral')->count();
        $pendingResults = max(0, $nonExcluded->count() - $resultsCount);

        // Vaccination coverage
        $vaccinationResults = $results->where('service_type', 'vaccination');
        $vaccinatedResults = $vaccinationResults->filter(fn (HealthCampaignResult $r) => trim((string) ($r->vaccine_name ?: $r->service_received)) !== '');
        $vaccinationByVaccine = $vaccinatedResults
            ->groupBy(fn (HealthCampaignResult $r) => trim((string) ($r->vaccine_name ?: $r->service_received)))
            ->map(fn ($group, $name) => ['vaccine_name' => $name, 'count' => $group->count()])
            ->values()->all();

        // Eye problems
        $eyeResults = $results->where('service_type', 'eye_test');
        $eyeProblemRows = $eyeResults->filter(fn (HealthCampaignResult $r) => $r->findings_status !== 'normal'
            || in_array(strtolower((string) $r->color_vision), ['abnormal', 'deficient', 'red_green', 'color_blind', 'no'], true));

        // Dental issues
        $dentalResults = $results->where('service_type', 'dental_checkup');
        $dentalCavity = $dentalResults->filter(fn (HealthCampaignResult $r) => $this->isPositiveFinding($r->dental_cavity));
        $dentalAlignment = $dentalResults->filter(fn (HealthCampaignResult $r) => $this->isPositiveFinding($r->dental_alignment));
        $dentalGum = $dentalResults->filter(fn (HealthCampaignResult $r) => $this->isPositiveFinding($r->gum_health));

        // Nutrition / BMI
        $bmiResults = $results->whereNotNull('bmi');
        $nutritionDistribution = $bmiResults->groupBy('bmi_status')->map->count()->all();

        // Class-wise coverage
        $classGroups = [];
        foreach ($participants as $participant) {
            $className = trim((string) ($participant->class_name ?? '')) ?: 'Unspecified';
            if (! isset($classGroups[$className])) {
                $classGroups[$className] = ['class_name' => $className, 'total' => 0, 'participated' => 0, 'normal' => 0, 'abnormal' => 0, 'requires_followup' => 0, 'coverage_rate' => 0.0];
            }
            if ($participant->participation_status === 'excluded') {
                continue;
            }
            $classGroups[$className]['total']++;
            if (in_array($participant->id, $participatedIds, true)) {
                $classGroups[$className]['participated']++;
            }
        }
        foreach ($results as $result) {
            $participant = $participantsById->get($result->participant_id);
            $className = trim((string) ($participant?->class_name ?? '')) ?: 'Unspecified';
            if (isset($classGroups[$className])) {
                if ($result->findings_status === 'normal') {
                    $classGroups[$className]['normal']++;
                } elseif ($result->findings_status === 'abnormal') {
                    $classGroups[$className]['abnormal']++;
                } elseif ($result->findings_status === 'requires_followup') {
                    $classGroups[$className]['requires_followup']++;
                }
            }
        }
        foreach ($classGroups as &$group) {
            $group['coverage_rate'] = $group['total'] > 0 ? round(($group['participated'] / $group['total']) * 100, 2) : 0.0;
        }
        unset($group);
        $classWiseCoverage = array_values($classGroups);
        usort($classWiseCoverage, fn ($a, $b) => strcmp($a['class_name'], $b['class_name']));

        // Gender analysis
        $genderGroups = [];
        foreach ($participants as $participant) {
            if ($participant->participation_status === 'excluded') {
                continue;
            }
            $gender = trim((string) ($participant->gender ?? '')) ?: 'unspecified';
            if (! isset($genderGroups[$gender])) {
                $genderGroups[$gender] = ['gender' => $gender, 'total' => 0, 'participated' => 0, 'normal' => 0, 'abnormal' => 0, 'requires_followup' => 0, 'referral' => 0, 'coverage_rate' => 0.0];
            }
            $genderGroups[$gender]['total']++;
            if (in_array($participant->id, $participatedIds, true)) {
                $genderGroups[$gender]['participated']++;
            }
        }
        foreach ($results as $result) {
            $participant = $participantsById->get($result->participant_id);
            $gender = trim((string) ($participant?->gender ?? '')) ?: 'unspecified';
            if (isset($genderGroups[$gender])) {
                $genderGroups[$gender][$result->findings_status] = ($genderGroups[$gender][$result->findings_status] ?? 0) + 1;
                if ($result->action_required === 'referral') {
                    $genderGroups[$gender]['referral']++;
                }
            }
        }
        foreach ($genderGroups as &$group) {
            $group['coverage_rate'] = $group['total'] > 0 ? round(($group['participated'] / $group['total']) * 100, 2) : 0.0;
        }
        unset($group);
        $genderAnalysis = array_values($genderGroups);

        $headers = ['Participant Code', 'Participant Name', 'Class', 'Section', 'Service Type', 'Findings Status', 'Action Required', 'Findings Details', 'Recorded By', 'Recorded At'];
        $exportRows = $results->map(function (HealthCampaignResult $result) use ($participantsById) {
            $participant = $participantsById->get($result->participant_id);

            return [
                $participant?->participant_code ?? '',
                $participant?->participant_name ?? '',
                $participant?->class_name ?? '',
                $participant?->section_name ?? '',
                HealthCampaignResult::SERVICE_TYPES[$result->service_type] ?? (string) $result->service_type,
                HealthCampaignResult::FINDINGS_STATUSES[$result->findings_status] ?? $result->findings_status,
                HealthCampaignResult::ACTION_REQUIRED[$result->action_required] ?? $result->action_required,
                $result->findings_details ?? '',
                $result->recorded_by_name ?? '',
                $result->recorded_at?->format('d M Y, h:i A') ?? '',
            ];
        })->values()->all();

        return [
            'campaign_id' => $campaign->id,
            'campaign_code' => $campaign->campaign_code,
            'campaign_name' => $campaign->name,
            'campaign_type_label' => HealthCampaign::CAMPAIGN_TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
            'campaign_date' => $campaign->campaign_date?->format('Y-m-d'),
            'status' => $campaign->status,
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_planned' => $planned,
                'total_registered' => $participants->count(),
                'total_excluded' => $participants->where('participation_status', 'excluded')->count(),
                'total_present' => $participants->where('participation_status', 'present')->count(),
                'total_absent' => $participants->where('participation_status', 'absent')->count(),
                'total_participated' => $resultsCount,
                'coverage_rate' => $coverageRate,
                'normal_results' => $normal,
                'abnormal_results' => $abnormal,
                'requires_followup_results' => $requiresFollowup,
                'concern_count' => $abnormal + $requiresFollowup,
                'referral_count' => $referralCount,
                'pending_result_count' => $pendingResults,
                'followups_total' => $followups->count(),
                'followups_pending' => $followups->whereIn('status', ['pending', 'in_progress'])->count(),
                'followups_completed' => $followups->where('status', 'completed')->count(),
                'followups_overdue' => $followups->filter(fn (HealthCampaignFollowup $f) => $f->due_date !== null
                    && $f->due_date->copy()->startOfDay()->lt(now()->startOfDay())
                    && ! in_array($f->status, ['completed', 'not_possible'], true))->count(),
            ],
            'finding_distribution' => [
                'vaccination_coverage' => [
                    'total_vaccination_results' => $vaccinationResults->count(),
                    'vaccinated_count' => $vaccinatedResults->count(),
                    'coverage_rate' => $vaccinationResults->count() > 0 ? round(($vaccinatedResults->count() / $vaccinationResults->count()) * 100, 2) : 0.0,
                    'by_vaccine' => $vaccinationByVaccine,
                ],
                'common_eye_problems' => [
                    'total_eye_tests' => $eyeResults->count(),
                    'problem_count' => $eyeProblemRows->count(),
                    'problem_rate' => $eyeResults->count() > 0 ? round(($eyeProblemRows->count() / $eyeResults->count()) * 100, 2) : 0.0,
                    'cases' => $eyeProblemRows->map(fn (HealthCampaignResult $r) => [
                        'participant_id' => $r->participant_id,
                        'findings_details' => $r->findings_details,
                        'visual_acuity_right' => $r->visual_acuity_right,
                        'visual_acuity_left' => $r->visual_acuity_left,
                        'color_vision' => $r->color_vision,
                    ])->values()->all(),
                ],
                'dental_issues' => [
                    'total_dental_checkups' => $dentalResults->count(),
                    'cavity_count' => $dentalCavity->count(),
                    'alignment_issue_count' => $dentalAlignment->count(),
                    'gum_issue_count' => $dentalGum->count(),
                ],
                'nutrition_status' => [
                    'measured_count' => $bmiResults->count(),
                    'distribution' => $nutritionDistribution,
                    'underweight_count' => (int) ($nutritionDistribution['underweight'] ?? 0),
                    'normal_count' => (int) ($nutritionDistribution['normal'] ?? 0),
                    'overweight_count' => (int) ($nutritionDistribution['overweight'] ?? 0),
                    'obese_count' => (int) ($nutritionDistribution['obese'] ?? 0),
                ],
            ],
            'class_wise_coverage' => $classWiseCoverage,
            'gender_analysis' => $genderAnalysis,
            'export' => [
                'headers' => $headers,
                'rows' => $exportRows,
                'csv' => $this->healthRowsToCsv($headers, $exportRows),
                'print_html' => $this->healthRowsToHtml('Campaign Summary Report - '.$campaign->name, $this->healthSchoolName($tenantId), $headers, $exportRows),
                'filename' => 'campaign-summary-'.$campaign->campaign_code,
            ],
        ];
    }

    // ===== Auto-identify Follow-ups =====

    public function autoIdentifyFollowups(?string $tenantId = null): array
    {
        $tenantIds = $tenantId ? [$tenantId] : Tenant::pluck('id')->all();
        $summary = [
            'tenants' => 0,
            'abnormal_results_checked' => 0,
            'deferred_participants_checked' => 0,
            'absent_participants_checked' => 0,
            'abnormal_followups_created' => 0,
            'deferred_followups_created' => 0,
            'absent_followups_created' => 0,
            'created' => 0,
            'skipped_existing' => 0,
        ];
        $allowedStatuses = ['approved', 'ongoing', 'completed'];

        foreach ($tenantIds as $tid) {
            $summary['tenants']++;

            $results = HealthCampaignResult::where('tenant_id', $tid)
                ->where(function ($where) {
                    $where->whereIn('findings_status', ['abnormal', 'requires_followup'])
                        ->orWhereIn('action_required', ['referral', 'followup_checkup']);
                })
                ->whereHas('campaign', fn ($campaign) => $campaign->whereIn('status', $allowedStatuses))
                ->with(['campaign', 'participant'])
                ->get();
            foreach ($results as $result) {
                $summary['abnormal_results_checked']++;
                if (! $result->campaign || ! $result->participant) {
                    continue;
                }
                $exists = HealthCampaignFollowup::where('tenant_id', $tid)
                    ->where('campaign_id', $result->campaign_id)
                    ->where('participant_id', $result->participant_id)
                    ->where('trigger_reason', 'abnormal_result')
                    ->exists();
                if ($exists) {
                    $summary['skipped_existing']++;
                    continue;
                }
                $this->createFollowupRecord(
                    $result->campaign,
                    $result->participant,
                    $this->autoFollowupDataForResult($result),
                    null,
                    false
                );
                $summary['abnormal_followups_created']++;
                $summary['created']++;
            }

            $deferred = HealthCampaignParticipant::where('tenant_id', $tid)
                ->where('participation_status', 'deferred')
                ->whereHas('campaign', fn ($campaign) => $campaign->whereIn('status', $allowedStatuses))
                ->with('campaign')
                ->get();
            foreach ($deferred as $participant) {
                $summary['deferred_participants_checked']++;
                if (! $participant->campaign) {
                    continue;
                }
                $exists = HealthCampaignFollowup::where('tenant_id', $tid)
                    ->where('campaign_id', $participant->campaign_id)
                    ->where('participant_id', $participant->id)
                    ->where('trigger_reason', 'deferred_participant')
                    ->exists();
                if ($exists) {
                    $summary['skipped_existing']++;
                    continue;
                }
                $type = in_array($participant->campaign->campaign_type, ['mass_vaccination', 'deworming', 'covid_flu_vaccination'], true)
                    ? 'vaccination_catchup'
                    : 'repeat_checkup';
                $this->createFollowupRecord($participant->campaign, $participant, [
                    'followup_type' => $type,
                    'priority' => 'soon',
                    'trigger_reason' => 'deferred_participant',
                    'description' => 'Participant was deferred during campaign '.$participant->campaign->name.'. Schedule a catch-up visit.',
                ], null, false);
                $summary['deferred_followups_created']++;
                $summary['created']++;
            }

            $absent = HealthCampaignParticipant::where('tenant_id', $tid)
                ->where('participation_status', 'absent')
                ->whereHas('campaign', fn ($campaign) => $campaign->whereIn('status', $allowedStatuses))
                ->with('campaign')
                ->get();
            foreach ($absent as $participant) {
                $summary['absent_participants_checked']++;
                if (! $participant->campaign) {
                    continue;
                }
                $exists = HealthCampaignFollowup::where('tenant_id', $tid)
                    ->where('campaign_id', $participant->campaign_id)
                    ->where('participant_id', $participant->id)
                    ->where('trigger_reason', 'absent_participant')
                    ->exists();
                if ($exists) {
                    $summary['skipped_existing']++;
                    continue;
                }
                $this->createFollowupRecord($participant->campaign, $participant, [
                    'followup_type' => 'parent_counseling',
                    'priority' => 'routine',
                    'trigger_reason' => 'absent_participant',
                    'description' => 'Participant missed campaign '.$participant->campaign->name.'. Contact parent and plan a medical room visit.',
                ], null, false);
                $summary['absent_followups_created']++;
                $summary['created']++;
            }
        }

        return $summary;
    }

    public function listFollowups(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthCampaignFollowup::where('tenant_id', $tenantId)->with('campaign');
        foreach (['campaign_id', 'status', 'priority', 'followup_type', 'trigger_reason', 'assigned_to', 'student_id', 'class_name'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['overdue']) && filter_var($filters['overdue'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereDate('due_date', '<', now()->toDateString())
                ->whereNotIn('status', ['completed', 'not_possible']);
        }
        if (! empty($filters['due_from'])) {
            $query->whereDate('due_date', '>=', $filters['due_from']);
        }
        if (! empty($filters['due_to'])) {
            $query->whereDate('due_date', '<=', $filters['due_to']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('student_name', 'ilike', '%'.$search.'%')
                    ->orWhere('guardian_name', 'ilike', '%'.$search.'%')
                    ->orWhere('description', 'ilike', '%'.$search.'%')
                    ->orWhere('class_name', 'ilike', '%'.$search.'%')
                    ->orWhereHas('campaign', fn ($campaign) => $campaign->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $query->orderByRaw("CASE WHEN status IN ('pending','in_progress') THEN 0 ELSE 1 END")
            ->orderByRaw("CASE priority WHEN 'urgent' THEN 0 WHEN 'soon' THEN 1 WHEN 'routine' THEN 2 ELSE 3 END")
            ->orderByRaw('due_date IS NULL')
            ->orderBy('due_date')
            ->orderByDesc('created_at');
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthCampaignFollowup $followup) => $this->campaignFollowupPayload($followup));

        return $paginator;
    }

    public function showFollowup(string $tenantId, string $id): array
    {
        $followup = $this->findHealthCampaignFollowup($tenantId, $id);
        $followup->loadMissing(['campaign', 'participant', 'result']);
        $payload = $this->campaignFollowupPayload($followup);
        $payload['participant_name'] = $followup->participant?->participant_name;
        $payload['participant_code'] = $followup->participant?->participant_code;
        $payload['result_summary'] = $followup->result ? $this->campaignResultPayload($followup->result) : null;

        return $payload;
    }

    public function createFollowup(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        if (in_array($campaign->status, ['cancelled'], true)) {
            $this->fail('status', 'Follow-ups cannot be created for a cancelled campaign.');
        }
        $participant = null;
        if (! empty($data['participant_id'])) {
            $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, (string) $data['participant_id']);
        } elseif (! empty($data['student_id'])) {
            $student = $this->resolveHealthStudent($tenantId, (string) $data['student_id']);
            $participant = HealthCampaignParticipant::where('tenant_id', $tenantId)
                ->where('campaign_id', $campaign->id)
                ->where('participant_type', 'student')
                ->where('participant_id', $student->id)
                ->first();
        }
        if (! $participant) {
            $this->fail('participant_id', 'A valid campaign participant is required for the follow-up.');
        }
        $type = $data['followup_type'] ?? null;
        if (! $type || ! array_key_exists((string) $type, HealthCampaignFollowup::FOLLOWUP_TYPES)) {
            $this->fail('followup_type', 'Invalid follow-up type selected.');
        }
        $priority = $data['priority'] ?? 'routine';
        if (! array_key_exists((string) $priority, HealthCampaignFollowup::PRIORITIES)) {
            $this->fail('priority', 'Invalid follow-up priority selected.');
        }
        $trigger = $data['trigger_reason'] ?? 'manual';
        if (! array_key_exists((string) $trigger, HealthCampaignFollowup::TRIGGER_REASONS)) {
            $this->fail('trigger_reason', 'Invalid follow-up trigger reason selected.');
        }
        $input = [
            'followup_type' => $type,
            'priority' => $priority,
            'trigger_reason' => $trigger,
            'description' => $data['description'] ?? null,
            'notes' => $data['notes'] ?? null,
        ];
        if (! empty($data['assigned_to'])) {
            $assignee = $this->findTenantUser($tenantId, (string) $data['assigned_to'], 'assigned_to');
            $input['assigned_to'] = $assignee?->id;
            $input['assigned_to_name'] = $this->healthDisplayName($assignee);
        }
        if (! empty($data['due_date'])) {
            $input['due_date'] = Carbon::parse($data['due_date'])->toDateString();
        }
        [$followup, $notification] = $this->createFollowupRecord($campaign, $participant, $input, $actor, true);
        $payload = $this->campaignFollowupPayload($followup);
        $payload['notification'] = $notification;

        return $payload;
    }

    public function updateFollowup(string $tenantId, string $id, array $data, User $actor): array
    {
        $followup = $this->findHealthCampaignFollowup($tenantId, $id);
        $campaign = $this->findHealthCampaign($tenantId, $followup->campaign_id);
        $participant = $followup->participant_id
            ? HealthCampaignParticipant::where('tenant_id', $tenantId)->where('campaign_id', $followup->campaign_id)->find($followup->participant_id)
            : null;

        if (array_key_exists('followup_type', $data)) {
            if (! array_key_exists((string) $data['followup_type'], HealthCampaignFollowup::FOLLOWUP_TYPES)) {
                $this->fail('followup_type', 'Invalid follow-up type selected.');
            }
            $followup->followup_type = $data['followup_type'];
        }
        if (array_key_exists('priority', $data)) {
            if (! array_key_exists((string) $data['priority'], HealthCampaignFollowup::PRIORITIES)) {
                $this->fail('priority', 'Invalid follow-up priority selected.');
            }
            $followup->priority = $data['priority'];
        }
        if (array_key_exists('trigger_reason', $data)) {
            if (! array_key_exists((string) $data['trigger_reason'], HealthCampaignFollowup::TRIGGER_REASONS)) {
                $this->fail('trigger_reason', 'Invalid follow-up trigger reason selected.');
            }
            $followup->trigger_reason = $data['trigger_reason'];
        }
        foreach (['description', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $followup->{$field} = $data[$field];
            }
        }
        if (array_key_exists('assigned_to', $data)) {
            $assignee = $data['assigned_to'] ? $this->findTenantUser($tenantId, (string) $data['assigned_to'], 'assigned_to') : null;
            $followup->assigned_to = $assignee?->id;
            $followup->assigned_to_name = $this->healthDisplayName($assignee);
        }
        if (array_key_exists('due_date', $data)) {
            $followup->due_date = $data['due_date'] ? Carbon::parse($data['due_date'])->toDateString() : null;
        }
        $statusChanged = false;
        if (array_key_exists('status', $data)) {
            if (! array_key_exists((string) $data['status'], HealthCampaignFollowup::STATUSES)) {
                $this->fail('status', 'Invalid follow-up status selected.');
            }
            $statusChanged = $followup->status !== $data['status'];
            $followup->status = $data['status'];
        }
        $notifyOutcome = false;
        if (array_key_exists('outcome', $data)) {
            $followup->outcome = $data['outcome'];
        }
        if (in_array($followup->status, ['completed', 'not_possible'], true)) {
            $outcome = trim((string) ($followup->outcome ?? ''));
            if ($outcome === '') {
                $this->fail('outcome', 'Outcome notes are required to complete or close a follow-up.');
            }
            $followup->outcome = $outcome;
            if ($statusChanged || ! $followup->outcome_recorded_at) {
                $followup->outcome_recorded_at = now();
                $followup->outcome_recorded_by = $actor->id;
                $notifyOutcome = true;
            }
        } elseif (array_key_exists('outcome', $data) || $statusChanged) {
            $followup->outcome_recorded_at = null;
            $followup->outcome_recorded_by = null;
        }
        $followup->updated_by = $actor->id;
        $followup->save();
        $followup->refresh();
        $followup->loadMissing('campaign');

        $notification = null;
        if ($notifyOutcome && $participant) {
            $notification = $this->notifyFollowupParentInternal($followup, $campaign, $participant);
        }
        $payload = $this->campaignFollowupPayload($followup);
        $payload['notification'] = $notification;

        return $payload;
    }

    public function deleteFollowup(string $tenantId, string $id): array
    {
        $followup = $this->findHealthCampaignFollowup($tenantId, $id);
        $followup->delete();

        return ['deleted' => true, 'id' => $id];
    }

    public function notifyFollowupParent(string $tenantId, string $id, User $actor): array
    {
        $followup = $this->findHealthCampaignFollowup($tenantId, $id);
        $campaign = $this->findHealthCampaign($tenantId, $followup->campaign_id);
        $participant = $followup->participant_id
            ? HealthCampaignParticipant::where('tenant_id', $tenantId)->where('campaign_id', $followup->campaign_id)->find($followup->participant_id)
            : null;
        if (! $participant) {
            $this->fail('participant', 'Follow-up has no linked participant to notify.');
        }
        $notification = $this->notifyFollowupParentInternal($followup, $campaign, $participant);
        $followup->refresh();
        $payload = $this->campaignFollowupPayload($followup);
        $payload['notification'] = $notification;

        return $payload;
    }

    public function followupDashboard(string $tenantId, array $filters = []): array
    {
        $followups = HealthCampaignFollowup::where('tenant_id', $tenantId)
            ->when(! empty($filters['campaign_id']), fn ($query) => $query->where('campaign_id', $filters['campaign_id']))
            ->with('campaign')
            ->get();
        $today = now()->startOfDay();
        $isOverdue = fn (HealthCampaignFollowup $followup) => $followup->due_date !== null
            && $followup->due_date->copy()->startOfDay()->lt($today)
            && ! in_array($followup->status, ['completed', 'not_possible'], true);
        $overdue = $followups->filter($isOverdue)->sortBy('due_date')->values();
        $pending = $followups->whereIn('status', ['pending', 'in_progress'])
            ->sortBy(fn (HealthCampaignFollowup $followup) => sprintf(
                '%s|%s|%s',
                in_array($followup->priority, ['urgent', 'soon'], true) ? '0' : '1',
                $followup->due_date?->format('Y-m-d') ?? '9999-12-31',
                $followup->created_at?->format('Y-m-d H:i:s') ?? ''
            ))->values();
        $completed = $followups->where('status', 'completed')
            ->sortByDesc(fn (HealthCampaignFollowup $followup) => $followup->outcome_recorded_at?->format('Y-m-d H:i:s') ?? '')
            ->values();

        $priorityOrder = array_keys(HealthCampaignFollowup::PRIORITIES);
        $byPriority = [];
        foreach ($priorityOrder as $priority) {
            $group = $followups->where('priority', $priority);
            $byPriority[] = [
                'priority' => $priority,
                'priority_label' => HealthCampaignFollowup::PRIORITIES[$priority],
                'total' => $group->count(),
                'pending' => $group->whereIn('status', ['pending', 'in_progress'])->count(),
                'completed' => $group->where('status', 'completed')->count(),
                'not_possible' => $group->where('status', 'not_possible')->count(),
                'overdue' => $group->filter($isOverdue)->count(),
            ];
        }

        $byCampaign = $followups->groupBy('campaign_id')->map(function ($group, $campaignId) use ($isOverdue) {
            $first = $group->first();

            return [
                'campaign_id' => $campaignId,
                'campaign_name' => $first?->campaign?->name,
                'total' => $group->count(),
                'pending' => $group->whereIn('status', ['pending', 'in_progress'])->count(),
                'completed' => $group->where('status', 'completed')->count(),
                'not_possible' => $group->where('status', 'not_possible')->count(),
                'overdue' => $group->filter($isOverdue)->count(),
            ];
        })->sortByDesc('total')->values()->all();

        $byClass = $followups->groupBy(fn (HealthCampaignFollowup $followup) => trim((string) ($followup->class_name ?? '')) ?: 'Unspecified')
            ->map(fn ($group, $className) => [
                'class_name' => $className,
                'total' => $group->count(),
                'pending' => $group->whereIn('status', ['pending', 'in_progress'])->count(),
                'completed' => $group->where('status', 'completed')->count(),
                'overdue' => $group->filter($isOverdue)->count(),
            ])->sortBy('class_name')->values()->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_followups' => $followups->count(),
                'pending' => $followups->where('status', 'pending')->count(),
                'in_progress' => $followups->where('status', 'in_progress')->count(),
                'open' => $followups->whereIn('status', ['pending', 'in_progress'])->count(),
                'completed' => $followups->where('status', 'completed')->count(),
                'not_possible' => $followups->where('status', 'not_possible')->count(),
                'overdue' => $overdue->count(),
            ],
            'pending_list' => $pending->take(50)->map(fn (HealthCampaignFollowup $followup) => $this->campaignFollowupPayload($followup))->all(),
            'overdue_list' => $overdue->take(50)->map(fn (HealthCampaignFollowup $followup) => $this->campaignFollowupPayload($followup))->all(),
            'completed_list' => $completed->take(20)->map(fn (HealthCampaignFollowup $followup) => $this->campaignFollowupPayload($followup))->all(),
            'by_priority' => $byPriority,
            'by_campaign' => $byCampaign,
            'by_class' => $byClass,
        ];
    }

    // ===== Certificates =====

    public function listCertificates(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthCampaignCertificate::where('tenant_id', $tenantId)->with('campaign');
        foreach (['campaign_id', 'student_id', 'recipient_type', 'findings_status'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('recipient_name', 'ilike', '%'.$search.'%')
                    ->orWhere('certificate_code', 'ilike', '%'.$search.'%')
                    ->orWhere('campaign_name', 'ilike', '%'.$search.'%')
                    ->orWhere('class_name', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('issued_at')->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthCampaignCertificate $certificate) => $this->campaignCertificatePayload($certificate));

        return $paginator;
    }

    public function showCertificate(string $tenantId, string $id): array
    {
        $certificate = $this->findHealthCampaignCertificate($tenantId, $id);
        $certificate->loadMissing(['campaign', 'participant', 'result']);
        $payload = $this->campaignCertificatePayload($certificate);
        $payload['participant_name'] = $certificate->participant?->participant_name;
        $payload['participant_code'] = $certificate->participant?->participant_code;

        return $payload;
    }

    public function generateCertificate(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $this->assertCertificateCampaignStatus($campaign);
        $participantId = $data['participant_id'] ?? null;
        if (! $participantId) {
            $this->fail('participant_id', 'Participant is required.');
        }
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, (string) $participantId);
        $result = HealthCampaignResult::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->where('participant_id', $participant->id)
            ->first();
        if (! $result) {
            $this->fail('participant_id', 'Record the campaign result before generating a certificate.');
        }
        $exists = HealthCampaignCertificate::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->where('participant_id', $participant->id)
            ->exists();
        if ($exists) {
            $this->fail('participant_id', 'Certificate already generated for this participant.');
        }
        $serviceReceived = trim((string) ($result->service_received ?: $result->vaccine_name ?: ''));
        if ($serviceReceived === '') {
            $serviceReceived = HealthCampaignResult::SERVICE_TYPES[$result->service_type] ?? (string) $result->service_type;
        }
        $resultSummary = trim((string) ($result->findings_details ?? ''));
        if ($resultSummary === '') {
            $resultSummary = HealthCampaignResult::FINDINGS_STATUSES[$result->findings_status] ?? (string) $result->findings_status;
        }

        $certificate = HealthCampaignCertificate::create([
            'tenant_id' => $tenantId,
            'campaign_id' => $campaign->id,
            'participant_id' => $participant->id,
            'result_id' => $result->id,
            'student_id' => $participant->participant_type === 'student' && Str::isUuid((string) $participant->participant_id) ? $participant->participant_id : null,
            'certificate_code' => $this->nextNumber(HealthCampaignCertificate::class, $tenantId, 'certificate_code', 'CERT-'.$campaign->campaign_code.'-'),
            'recipient_name' => $participant->participant_name,
            'recipient_type' => $participant->participant_type,
            'class_name' => $participant->class_name,
            'section_name' => $participant->section_name,
            'roll_number' => $participant->roll_number,
            'campaign_name' => $campaign->name,
            'campaign_type' => $campaign->campaign_type,
            'service_received' => $serviceReceived,
            'result_summary' => $resultSummary,
            'findings_status' => $result->findings_status,
            'campaign_date' => $campaign->campaign_date?->toDateString(),
            'doctor_name' => $campaign->doctor_name,
            'authority_name' => $data['authority_name'] ?? null,
            'authority_designation' => $data['authority_designation'] ?? null,
            'authority_signature' => $data['authority_signature'] ?? null,
            'issued_at' => now(),
            'issued_by' => $actor->id,
            'issued_by_name' => $this->healthDisplayName($actor),
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);
        $certificate->loadMissing('campaign');

        return $this->campaignCertificatePayload($certificate);
    }

    public function bulkGenerateCertificates(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $this->assertCertificateCampaignStatus($campaign);
        $query = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->whereHas('result')
            ->whereDoesntHave('certificate');
        if (! empty($data['participant_ids']) && is_array($data['participant_ids'])) {
            $query->whereIn('id', $data['participant_ids']);
        }
        $participants = $query->orderBy('participant_name')->get();
        $created = [];
        $skipped = [];
        foreach ($participants as $participant) {
            try {
                $created[] = $this->generateCertificate($tenantId, $campaign->id, [
                    'participant_id' => $participant->id,
                    'authority_name' => $data['authority_name'] ?? null,
                    'authority_designation' => $data['authority_designation'] ?? null,
                    'authority_signature' => $data['authority_signature'] ?? null,
                    'notes' => $data['notes'] ?? null,
                ], $actor);
            } catch (\Throwable $e) {
                $skipped[] = [
                    'participant_id' => $participant->id,
                    'participant_name' => $participant->participant_name,
                    'reason' => $e->getMessage(),
                ];
            }
        }

        return [
            'campaign_id' => $campaign->id,
            'campaign_name' => $campaign->name,
            'generated' => count($created),
            'skipped' => count($skipped),
            'skipped_details' => $skipped,
            'certificates' => $created,
        ];
    }

    public function certificatePrint(string $tenantId, string $id): array
    {
        $certificate = $this->findHealthCampaignCertificate($tenantId, $id);
        $certificate->loadMissing('campaign');
        $payload = $this->campaignCertificatePayload($certificate);
        $html = $this->certificateHtml($certificate, $tenantId);

        return [
            'certificate' => $payload,
            'html' => $html,
            'filename' => 'certificate-'.$certificate->certificate_code,
        ];
    }

    public function certificateDownload(string $tenantId, string $id): array
    {
        $certificate = $this->findHealthCampaignCertificate($tenantId, $id);
        $certificate->loadMissing('campaign');
        $payload = $this->campaignCertificatePayload($certificate);
        $html = $this->certificateHtml($certificate, $tenantId);

        return [
            'certificate' => $payload,
            'content' => $html,
            'mime' => 'text/html',
            'filename' => 'certificate-'.$certificate->certificate_code.'.html',
        ];
    }

    public function sendCertificateToParent(string $tenantId, string $id, User $actor): array
    {
        $certificate = $this->findHealthCampaignCertificate($tenantId, $id);
        $campaign = $this->findHealthCampaign($tenantId, $certificate->campaign_id);
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, $certificate->participant_id);
        $result = $certificate->result_id
            ? HealthCampaignResult::where('tenant_id', $tenantId)->find($certificate->result_id)
            : null;
        $variables = $this->campaignParticipantVariables($participant, $campaign, [
            'message' => 'The campaign certificate for '.$certificate->recipient_name.' is now available in the parent app. Certificate: '.$certificate->certificate_code.'.',
            'certificate_code' => $certificate->certificate_code,
            'service_received' => (string) ($certificate->service_received ?? ''),
            'result_summary' => (string) ($certificate->result_summary ?? ''),
            'findings_status_label' => HealthCampaignResult::FINDINGS_STATUSES[$certificate->findings_status ?? ''] ?? (string) ($certificate->findings_status ?? ''),
            'doctor_name' => (string) ($certificate->doctor_name ?? $campaign->doctor_name ?? ''),
        ]);
        if ($result) {
            $variables['findings_details'] = (string) ($result->findings_details ?? '');
        }
        $notification = $this->notifyCampaignParent($participant, $campaign, 'health.campaign.parent_notice', $variables, ['sms']);
        if ((int) ($notification['queued'] ?? 0) > 0 || (int) ($notification['engine']['recipients'] ?? 0) > 0) {
            $certificate->sent_to_parent_at = now();
        }
        $certificate->notification_result = $notification;
        $certificate->save();
        $certificate->loadMissing('campaign');
        $payload = $this->campaignCertificatePayload($certificate);
        $payload['notification'] = $notification;

        return $payload;
    }

    // ===== Parent Communication =====

    public function listParentCommunications(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthCampaignParentCommunication::where('tenant_id', $tenantId)->with('campaign');
        foreach (['campaign_id', 'response_status', 'letter_type', 'student_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('student_name', 'ilike', '%'.$search.'%')
                    ->orWhere('parent_name', 'ilike', '%'.$search.'%')
                    ->orWhere('letter_number', 'ilike', '%'.$search.'%')
                    ->orWhereHas('campaign', fn ($campaign) => $campaign->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderByDesc('letter_generated_at')->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthCampaignParentCommunication $communication) => $this->campaignParentCommunicationPayload($communication));

        return $paginator;
    }

    public function showParentCommunication(string $tenantId, string $id): array
    {
        $communication = $this->findHealthCampaignParentCommunication($tenantId, $id);
        $communication->loadMissing(['campaign', 'participant', 'result', 'followup']);

        return $this->campaignParentCommunicationPayload($communication);
    }

    public function generateParentLetter(string $tenantId, string $campaignId, string $participantId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        if (in_array($campaign->status, ['cancelled'], true)) {
            $this->fail('status', 'Parent letters cannot be generated for a cancelled campaign.');
        }
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, $participantId);
        $result = HealthCampaignResult::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->where('participant_id', $participant->id)
            ->first();
        if (! $result) {
            $this->fail('participant_id', 'Record the campaign result before generating a parent letter.');
        }
        $force = ! empty($data['force']) && filter_var($data['force'], FILTER_VALIDATE_BOOLEAN);
        if ($result->findings_status === 'normal' && $result->action_required === 'none' && ! $force) {
            $this->fail('participant_id', 'Parent letter is only for abnormal or follow-up required results.');
        }
        $letterType = $data['letter_type'] ?? 'abnormal_result_letter';
        if (! array_key_exists((string) $letterType, HealthCampaignParentCommunication::LETTER_TYPES)) {
            $this->fail('letter_type', 'Invalid letter type selected.');
        }
        $followup = null;
        if (! empty($data['followup_id'])) {
            $followup = $this->findHealthCampaignFollowup($tenantId, (string) $data['followup_id']);
            if ($followup->campaign_id !== $campaign->id) {
                $this->fail('followup_id', 'Follow-up does not belong to this campaign.');
            }
        }
        $communication = HealthCampaignParentCommunication::firstOrNew([
            'campaign_id' => $campaign->id,
            'participant_id' => $participant->id,
        ]);
        $isNew = ! $communication->exists;
        if ($isNew) {
            $communication->tenant_id = $tenantId;
            $communication->response_status = 'pending';
            $communication->created_by = $actor->id;
        }
        if (! $communication->letter_number) {
            $communication->letter_number = $this->nextNumber(HealthCampaignParentCommunication::class, $tenantId, 'letter_number', 'HCL-');
        }
        $findingsLabel = HealthCampaignResult::FINDINGS_STATUSES[$result->findings_status] ?? $result->findings_status;
        $actionLabel = HealthCampaignResult::ACTION_REQUIRED[$result->action_required] ?? $result->action_required;
        $findingsSummary = trim((string) ($data['findings_summary'] ?? ''));
        if ($findingsSummary === '') {
            $findingsSummary = trim((string) ($result->findings_details ?? ''));
        }
        if ($findingsSummary === '') {
            $findingsSummary = $findingsLabel.' findings recorded during '.$campaign->name.'.';
        }
        $recommendedAction = trim((string) ($data['recommended_action'] ?? ''));
        if ($recommendedAction === '') {
            $recommendedAction = match ($result->action_required) {
                'referral' => 'Please take the student to the referred doctor/hospital for further evaluation.',
                'followup_checkup' => 'Please bring the student for a follow-up checkup at the school medical room.',
                'parent_notification' => 'Please review the findings with the guardian and contact the school health team.',
                default => 'Please consult a doctor for further evaluation and inform the school.',
            };
        }
        $doctorSuggestion = trim((string) ($data['doctor_suggestion'] ?? ''));
        if ($doctorSuggestion === '') {
            $doctorSuggestion = $campaign->doctor_name
                ? 'Reviewed by '.$campaign->doctor_name.($campaign->doctor_qualification ? ' ('.$campaign->doctor_qualification.')' : '').'.'
                : '';
        }
        $studentName = $participant->participant_name;
        $parentName = $data['parent_name'] ?? ($participant->guardian_name ?: null);
        $letterPayload = [
            'letter_title' => 'Health Campaign Parent Communication',
            'letter_number' => $communication->letter_number,
            'letter_date' => now()->format('Y-m-d'),
            'school_name' => $this->healthSchoolName($tenantId),
            'parent_name' => $parentName,
            'student_name' => $studentName,
            'participant_code' => $participant->participant_code,
            'class_name' => $participant->class_name,
            'section_name' => $participant->section_name,
            'roll_number' => $participant->roll_number,
            'campaign_name' => $campaign->name,
            'campaign_type_label' => HealthCampaign::CAMPAIGN_TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
            'campaign_date' => $campaign->campaign_date?->format('Y-m-d'),
            'venue' => $campaign->venue,
            'doctor_name' => $campaign->doctor_name,
            'service_received' => $result->service_received ?: $result->vaccine_name ?: (HealthCampaignResult::SERVICE_TYPES[$result->service_type] ?? ''),
            'findings_status' => $result->findings_status,
            'findings_status_label' => $findingsLabel,
            'findings_summary' => $findingsSummary,
            'recommended_action' => $recommendedAction,
            'doctor_suggestion' => $doctorSuggestion,
            'follow_up_instruction' => trim((string) ($data['follow_up_instruction'] ?? '')),
            'authority_name' => (string) ($data['authority_name'] ?? ''),
            'authority_designation' => (string) ($data['authority_designation'] ?? ''),
            'school_contact' => (string) ($data['school_contact'] ?? ''),
            'generated_at' => now()->toIso8601String(),
            'generated_by' => $this->healthDisplayName($actor),
        ];
        $communication->fill([
            'result_id' => $result->id,
            'followup_id' => $followup?->id ?? $communication->followup_id,
            'student_id' => $participant->participant_type === 'student' && Str::isUuid((string) $participant->participant_id) ? $participant->participant_id : null,
            'letter_type' => $letterType,
            'parent_name' => $parentName,
            'student_name' => $studentName,
            'class_name' => $participant->class_name,
            'section_name' => $participant->section_name,
            'findings_summary' => $findingsSummary,
            'recommended_action' => $recommendedAction,
            'doctor_suggestion' => $doctorSuggestion !== '' ? $doctorSuggestion : null,
            'letter_payload' => $letterPayload,
            'letter_generated_at' => $communication->letter_generated_at ?? now(),
            'updated_by' => $actor->id,
        ]);
        $communication->save();
        $notification = $this->notifyParentCommunicationInternal($communication, $campaign, $participant, $result);
        $communication->refresh();
        $communication->loadMissing('campaign');
        $payload = $this->campaignParentCommunicationPayload($communication);
        $payload['notification'] = $notification;

        return $payload;
    }

    public function notifyParentCommunication(string $tenantId, string $id, User $actor): array
    {
        $communication = $this->findHealthCampaignParentCommunication($tenantId, $id);
        $campaign = $this->findHealthCampaign($tenantId, $communication->campaign_id);
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, $communication->participant_id);
        $result = $communication->result_id
            ? HealthCampaignResult::where('tenant_id', $tenantId)->find($communication->result_id)
            : null;
        $notification = $this->notifyParentCommunicationInternal($communication, $campaign, $participant, $result);
        $communication->refresh();
        $communication->loadMissing('campaign');
        $payload = $this->campaignParentCommunicationPayload($communication);
        $payload['notification'] = $notification;

        return $payload;
    }

    public function respondParentCommunication(string $tenantId, string $id, array $data, User $actor): array
    {
        $communication = $this->findHealthCampaignParentCommunication($tenantId, $id);
        $status = $data['response_status'] ?? $data['status'] ?? null;
        if (! $status || ! in_array((string) $status, ['acknowledged', 'meeting_requested', 'declined', 'concerned'], true)) {
            $this->fail('response_status', 'Invalid parent response status selected.');
        }
        $communication->response_status = $status;
        if (array_key_exists('response_notes', $data)) {
            $communication->response_notes = $data['response_notes'];
        } elseif (array_key_exists('notes', $data)) {
            $communication->response_notes = $data['notes'];
        }
        $communication->responded_at = now();
        $communication->responded_by = $actor->id;
        $communication->updated_by = $actor->id;
        if (! empty($data['meeting_at']) || ! empty($data['meeting_scheduled_at'])) {
            $meetingAt = $data['meeting_scheduled_at'] ?? $data['meeting_at'];
            $communication->meeting_scheduled_at = Carbon::parse($meetingAt);
            $communication->meeting_scheduled_by = $actor->id;
            if (array_key_exists('meeting_notes', $data)) {
                $communication->meeting_notes = $data['meeting_notes'];
            }
        }
        $communication->save();
        $communication->loadMissing('campaign');

        return $this->campaignParentCommunicationPayload($communication);
    }

    public function scheduleFollowupMeeting(string $tenantId, string $id, array $data, User $actor): array
    {
        $communication = $this->findHealthCampaignParentCommunication($tenantId, $id);
        $meetingAt = $data['meeting_at'] ?? $data['meeting_scheduled_at'] ?? null;
        if (! $meetingAt) {
            $this->fail('meeting_at', 'Meeting date and time is required.');
        }
        $communication->meeting_scheduled_at = Carbon::parse($meetingAt);
        if (array_key_exists('meeting_notes', $data)) {
            $communication->meeting_notes = $data['meeting_notes'];
        } elseif (array_key_exists('notes', $data)) {
            $communication->meeting_notes = $data['notes'];
        }
        $communication->meeting_scheduled_by = $actor->id;
        $communication->updated_by = $actor->id;
        $communication->save();
        $communication->loadMissing('campaign');

        return $this->campaignParentCommunicationPayload($communication);
    }

    // ===== Internals =====

    protected function assertResultCampaignStatus(HealthCampaign $campaign): void
    {
        if (! in_array($campaign->status, ['approved', 'ongoing', 'completed'], true)) {
            $this->fail('status', 'Results can only be recorded for approved, ongoing or completed campaigns.');
        }
    }

    protected function assertCertificateCampaignStatus(HealthCampaign $campaign): void
    {
        if (! in_array($campaign->status, ['approved', 'ongoing', 'completed'], true)) {
            $this->fail('status', 'Certificates can only be generated for approved, ongoing or completed campaigns.');
        }
    }

    protected function assertParticipantCanHaveResult(HealthCampaignParticipant $participant): void
    {
        if (in_array($participant->participation_status, ['excluded', 'absent'], true)) {
            $this->fail('participant_id', 'Excluded or absent participants cannot receive campaign results.');
        }
    }

    protected function assertResultInput(array $data, bool $strict = true): void
    {
        $errors = $this->resultValidationErrors($data, $strict);
        if ($errors !== []) {
            $field = array_key_first($errors);
            $this->fail($field, reset($errors));
        }
    }

    protected function resultValidationErrors(array $data, bool $strict = true): array
    {
        $errors = [];
        $serviceType = isset($data['service_type']) ? trim((string) $data['service_type']) : '';
        if ($serviceType !== '' && ! array_key_exists($serviceType, HealthCampaignResult::SERVICE_TYPES)) {
            $errors['service_type'] = 'Invalid service type selected.';
        }
        $findings = isset($data['findings_status']) ? trim((string) $data['findings_status']) : '';
        if ($findings !== '' && ! array_key_exists($findings, HealthCampaignResult::FINDINGS_STATUSES)) {
            $errors['findings_status'] = 'Invalid findings status selected.';
        }
        $action = isset($data['action_required']) ? trim((string) $data['action_required']) : '';
        if ($action !== '' && ! array_key_exists($action, HealthCampaignResult::ACTION_REQUIRED)) {
            $errors['action_required'] = 'Invalid action selection.';
        }
        foreach (self::RESULT_NUMERIC_FIELDS as $field) {
            if (isset($data[$field]) && trim((string) $data[$field]) !== '' && ! is_numeric($data[$field])) {
                $errors[$field] = ucfirst(str_replace('_', ' ', $field)).' must be a number.';
            }
        }
        if (isset($data['bmi']) && trim((string) $data['bmi']) !== '' && ! is_numeric($data['bmi'])) {
            $errors['bmi'] = 'BMI must be a number.';
        }
        foreach (['vaccine_expiry_date'] as $field) {
            if (! empty($data[$field])) {
                try {
                    Carbon::parse($data[$field]);
                } catch (\Throwable $e) {
                    $errors[$field] = ucfirst(str_replace('_', ' ', $field)).' must be a valid date.';
                }
            }
        }

        return $errors;
    }

    protected function applyResultFields(
        HealthCampaignResult $result,
        array $data,
        HealthCampaign $campaign,
        HealthCampaignParticipant $participant
    ): void {
        $result->student_id = $participant->participant_type === 'student' && Str::isUuid((string) $participant->participant_id)
            ? $participant->participant_id
            : $result->student_id;

        if (array_key_exists('service_type', $data) && trim((string) $data['service_type']) !== '') {
            $result->service_type = $data['service_type'];
        }
        if (! $result->service_type) {
            $result->service_type = HealthCampaignResult::CAMPAIGN_SERVICE_MAP[$campaign->campaign_type] ?? 'general_checkup';
        }

        foreach (self::RESULT_TEXT_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $result->{$field} = ($value === null || trim((string) $value) === '') ? null : trim((string) $value);
            }
        }
        foreach (self::RESULT_NUMERIC_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $result->{$field} = ($data[$field] === null || trim((string) $data[$field]) === '') ? null : (float) $data[$field];
            }
        }
        if (array_key_exists('vaccine_expiry_date', $data)) {
            $result->vaccine_expiry_date = ! empty($data['vaccine_expiry_date'])
                ? Carbon::parse($data['vaccine_expiry_date'])->toDateString()
                : null;
        }
        if (array_key_exists('findings_status', $data) && trim((string) $data['findings_status']) !== '') {
            $result->findings_status = $data['findings_status'];
        }
        if (! $result->findings_status) {
            $result->findings_status = 'normal';
        }
        if (array_key_exists('action_required', $data) && trim((string) $data['action_required']) !== '') {
            $result->action_required = $data['action_required'];
        }
        if (! $result->action_required) {
            $result->action_required = 'none';
        }
        if (array_key_exists('measurements', $data)) {
            $result->measurements = is_array($data['measurements']) ? $data['measurements'] : null;
        }

        $height = $result->height_cm !== null ? (float) $result->height_cm : null;
        $weight = $result->weight_kg !== null ? (float) $result->weight_kg : null;
        $givenBmi = array_key_exists('bmi', $data) && trim((string) $data['bmi']) !== '' ? (float) $data['bmi'] : null;
        if ($height !== null || $weight !== null || $givenBmi !== null || array_key_exists('bmi', $data)) {
            $calc = $this->healthBmiPayload($height, $weight, $givenBmi);
            $result->bmi = $calc['bmi'];
            $result->bmi_status = (array_key_exists('bmi_status', $data) && $data['bmi_status'])
                ? $data['bmi_status']
                : $calc['bmi_status'];
        } elseif (array_key_exists('bmi_status', $data)) {
            $result->bmi_status = $data['bmi_status'];
        }
    }

    protected function markParticipantCompleted(HealthCampaignParticipant $participant, User $actor): void
    {
        if ($participant->participation_status !== 'present') {
            $participant->participation_status = 'present';
        }
        if (! $participant->checked_in_at) {
            $participant->checked_in_at = now();
            if (! $participant->check_in_method) {
                $participant->check_in_method = 'manual';
            }
        }
        if (! $participant->completed_at) {
            $participant->completed_at = now();
        }
        $participant->updated_by = $actor->id;
        $participant->save();
    }

    protected function resultResponsePayload(HealthCampaignResult $result, ?HealthCampaignFollowup $followup, ?array $notification): array
    {
        $result->loadMissing(['campaign', 'participant']);
        $payload = $this->campaignResultPayload($result);
        $payload['participant_name'] = $result->participant?->participant_name;
        $payload['participant_code'] = $result->participant?->participant_code;
        $payload['auto_followup'] = $followup ? $this->campaignFollowupPayload($followup) : null;
        $payload['parent_notification'] = $notification;

        return $payload;
    }

    protected function notifyResultParentIfNeeded(HealthCampaignResult $result, HealthCampaign $campaign, HealthCampaignParticipant $participant): ?array
    {
        if ($result->findings_status === 'normal' && $result->action_required === 'none') {
            return null;
        }
        $findingsLabel = HealthCampaignResult::FINDINGS_STATUSES[$result->findings_status] ?? $result->findings_status;
        $actionLabel = HealthCampaignResult::ACTION_REQUIRED[$result->action_required] ?? $result->action_required;
        $message = match ($result->findings_status) {
            'abnormal' => 'An abnormal health result was recorded for '.$participant->participant_name.' during '.$campaign->name.'. Please contact the school health team.',
            'requires_followup' => 'A follow-up is required for '.$participant->participant_name.' based on the health campaign result during '.$campaign->name.'.',
            default => 'A health campaign result for '.$participant->participant_name.' requires your attention.',
        };
        if ($result->action_required === 'referral') {
            $message .= ' Referral to an external doctor is recommended.';
        } elseif ($result->action_required === 'followup_checkup') {
            $message .= ' A follow-up checkup is required.';
        }
        $variables = $this->campaignParticipantVariables($participant, $campaign, [
            'message' => $message,
            'service_type_label' => HealthCampaignResult::SERVICE_TYPES[$result->service_type] ?? (string) $result->service_type,
            'service_received' => (string) ($result->service_received ?? $result->vaccine_name ?? ''),
            'findings_status' => (string) $result->findings_status,
            'findings_status_label' => $findingsLabel,
            'findings_details' => (string) ($result->findings_details ?? ''),
            'action_required' => (string) $result->action_required,
            'action_required_label' => $actionLabel,
            'recorded_by_name' => (string) ($result->recorded_by_name ?? ''),
        ]);
        $notification = $this->notifyCampaignParent($participant, $campaign, 'health.campaign.abnormal_result', $variables, ['sms']);
        if ((int) ($notification['queued'] ?? 0) > 0 || (int) ($notification['engine']['recipients'] ?? 0) > 0) {
            $participant->parent_notified_at = now();
        }
        $participant->notification_result = $notification;
        $participant->save();

        return $notification;
    }

    protected function ensureAutoFollowupForResult(
        HealthCampaignResult $result,
        HealthCampaign $campaign,
        HealthCampaignParticipant $participant,
        ?User $actor
    ): ?HealthCampaignFollowup {
        if (! in_array($result->findings_status, ['abnormal', 'requires_followup'], true)) {
            return null;
        }
        $exists = HealthCampaignFollowup::where('tenant_id', $result->tenant_id)
            ->where('campaign_id', $result->campaign_id)
            ->where('participant_id', $result->participant_id)
            ->where('trigger_reason', 'abnormal_result')
            ->exists();
        if ($exists) {
            return null;
        }

        [$followup] = $this->createFollowupRecord(
            $campaign,
            $participant,
            $this->autoFollowupDataForResult($result),
            $actor,
            false
        );

        return $followup;
    }

    protected function autoFollowupDataForResult(HealthCampaignResult $result): array
    {
        if ($result->action_required === 'referral') {
            $type = 'referral_external_doctor';
        } elseif ($result->findings_status === 'requires_followup' || $result->action_required === 'followup_checkup') {
            $type = 'repeat_checkup';
        } else {
            $type = 'medical_room_visit';
        }
        $serviceLabel = HealthCampaignResult::SERVICE_TYPES[$result->service_type] ?? (string) $result->service_type;
        $findingsLabel = HealthCampaignResult::FINDINGS_STATUSES[$result->findings_status] ?? $result->findings_status;
        $description = trim($serviceLabel.' result: '.$findingsLabel.($result->findings_details ? ' - '.$result->findings_details : ''));

        return [
            'followup_type' => $type,
            'priority' => $result->findings_status === 'requires_followup' ? 'urgent' : 'soon',
            'trigger_reason' => 'abnormal_result',
            'description' => $description,
            'result_id' => $result->id,
        ];
    }

    protected function createFollowupRecord(
        HealthCampaign $campaign,
        HealthCampaignParticipant $participant,
        array $data,
        ?User $actor,
        bool $notify
    ): array {
        $priority = $data['priority'] ?? 'routine';
        $dueDate = ! empty($data['due_date'])
            ? Carbon::parse($data['due_date'])->toDateString()
            : now()->addDays(HealthCampaignFollowup::PRIORITY_DUE_DAYS[$priority] ?? 30)->toDateString();
        $studentId = $participant->participant_type === 'student' && Str::isUuid((string) $participant->participant_id)
            ? $participant->participant_id
            : null;
        $followup = HealthCampaignFollowup::create([
            'tenant_id' => $campaign->tenant_id,
            'campaign_id' => $campaign->id,
            'participant_id' => $participant->id,
            'result_id' => $data['result_id'] ?? null,
            'student_id' => $studentId,
            'student_name' => $participant->participant_name,
            'class_name' => $participant->class_name,
            'section_name' => $participant->section_name,
            'roll_number' => $participant->roll_number,
            'guardian_name' => $participant->guardian_name,
            'guardian_mobile' => $participant->guardian_mobile ?: $participant->mobile,
            'followup_type' => $data['followup_type'] ?? 'repeat_checkup',
            'priority' => $priority,
            'trigger_reason' => $data['trigger_reason'] ?? 'manual',
            'description' => $data['description'] ?? null,
            'assigned_to' => $data['assigned_to'] ?? null,
            'assigned_to_name' => $data['assigned_to_name'] ?? null,
            'due_date' => $dueDate,
            'status' => 'pending',
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ]);
        $followup->setRelation('campaign', $campaign);
        $notification = null;
        if ($notify) {
            $notification = $this->notifyFollowupParentInternal($followup, $campaign, $participant);
        }

        return [$followup, $notification];
    }

    protected function notifyFollowupParentInternal(HealthCampaignFollowup $followup, HealthCampaign $campaign, HealthCampaignParticipant $participant): array
    {
        $description = trim((string) ($followup->description ?? ''));
        if (in_array($followup->status, ['completed', 'not_possible'], true)) {
            $message = 'Follow-up for '.$participant->participant_name.' has been updated to '.$followup->status.($followup->outcome ? ' Outcome: '.$followup->outcome : '');
        } else {
            $message = 'A follow-up is required for '.$participant->participant_name.' after campaign '.$campaign->name.'. Type: '.($followup->followup_type_label ?? HealthCampaignFollowup::FOLLOWUP_TYPES[$followup->followup_type] ?? $followup->followup_type).'. Due: '.($followup->due_date?->format('d M Y') ?? 'soon').'.'.($description !== '' ? ' '.$description : '');
        }
        $variables = $this->campaignParticipantVariables($participant, $campaign, [
            'message' => $message,
            'followup_type_label' => HealthCampaignFollowup::FOLLOWUP_TYPES[$followup->followup_type] ?? (string) $followup->followup_type,
            'priority_label' => HealthCampaignFollowup::PRIORITIES[$followup->priority] ?? (string) $followup->priority,
            'trigger_reason_label' => HealthCampaignFollowup::TRIGGER_REASONS[$followup->trigger_reason] ?? (string) $followup->trigger_reason,
            'followup_status' => (string) $followup->status,
            'followup_status_label' => HealthCampaignFollowup::STATUSES[$followup->status] ?? (string) $followup->status,
            'due_date' => $followup->due_date?->format('d M Y') ?? '',
            'description' => $description,
            'outcome' => (string) ($followup->outcome ?? ''),
            'assigned_to_name' => (string) ($followup->assigned_to_name ?? ''),
        ]);
        $notification = $this->notifyCampaignParent($participant, $campaign, 'health.campaign.followup', $variables, ['sms']);
        if ((int) ($notification['queued'] ?? 0) > 0 || (int) ($notification['engine']['recipients'] ?? 0) > 0) {
            $followup->parent_notified_at = now();
        }
        $followup->notification_result = $notification;
        $followup->save();

        return $notification;
    }

    protected function notifyParentCommunicationInternal(
        HealthCampaignParentCommunication $communication,
        HealthCampaign $campaign,
        HealthCampaignParticipant $participant,
        ?HealthCampaignResult $result
    ): array {
        $findingsSummary = trim((string) ($communication->findings_summary ?? ''));
        $message = 'Important health campaign update for '.$participant->participant_name.' ('.$campaign->name.'). '.$findingsSummary.' Recommended action: '.($communication->recommended_action ?? '').' Letter: '.($communication->letter_number ?? '');
        $variables = $this->campaignParticipantVariables($participant, $campaign, [
            'message' => trim($message),
            'letter_number' => (string) ($communication->letter_number ?? ''),
            'letter_type_label' => HealthCampaignParentCommunication::LETTER_TYPES[$communication->letter_type] ?? (string) $communication->letter_type,
            'findings_summary' => $findingsSummary,
            'recommended_action' => (string) ($communication->recommended_action ?? ''),
            'doctor_suggestion' => (string) ($communication->doctor_suggestion ?? ''),
            'findings_status_label' => HealthCampaignResult::FINDINGS_STATUSES[$result->findings_status ?? ''] ?? '',
            'findings_details' => (string) ($result->findings_details ?? ''),
        ]);
        $notification = $this->notifyCampaignParent($participant, $campaign, 'health.campaign.abnormal_result', $variables, ['sms']);
        if ((int) ($notification['queued'] ?? 0) > 0 || (int) ($notification['engine']['recipients'] ?? 0) > 0) {
            $communication->notified_at = now();
        }
        $communication->notification_result = $notification;
        $communication->save();

        return $notification;
    }

    protected function certificateHtml(HealthCampaignCertificate $certificate, string $tenantId): string
    {
        $schoolName = $this->healthSchoolName($tenantId);
        $issuedAt = $certificate->issued_at?->format('d M Y') ?? now()->format('d M Y');
        $campaignDate = $certificate->campaign_date?->format('d M Y') ?? '';
        $authority = trim((string) ($certificate->authority_name ?? ''));
        $designation = trim((string) ($certificate->authority_designation ?? ''));
        $signature = trim((string) ($certificate->authority_signature ?? ''));
        $doctor = trim((string) ($certificate->doctor_name ?? ''));

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Certificate '.e($certificate->certificate_code).'</title>'
            .'<style>body{font-family:Georgia,"Times New Roman",serif;background:#f8fafc;margin:0;padding:32px;color:#111827;}'
            .'.certificate{max-width:820px;margin:0 auto;background:#ffffff;border:10px double #0f766e;padding:44px 52px;text-align:center;}'
            .'h1{font-size:30px;margin:0 0 4px;color:#0f766e;letter-spacing:1px;}h2{font-size:20px;margin:0 0 24px;font-weight:normal;}'
            .'.school{font-size:17px;font-weight:bold;margin-bottom:6px;}.code{font-size:12px;color:#475569;margin-bottom:22px;}'
            .'.recipient{font-size:26px;font-weight:bold;border-bottom:2px solid #0f766e;display:inline-block;padding:0 18px 6px;margin:14px 0;}'
            .'table{width:100%;border-collapse:collapse;margin:24px 0;text-align:left;font-size:14px;}td{padding:7px 10px;border-bottom:1px solid #e2e8f0;}'
            .'td.label{width:34%;font-weight:bold;color:#334155;}.statement{font-size:15px;line-height:1.7;margin:18px 0 28px;}'
            .'.signatures{display:flex;justify-content:space-between;gap:24px;margin-top:46px;font-size:13px;}'
            .'.signature{flex:1;border-top:1px solid #334155;padding-top:8px;}</style></head><body><div class="certificate">'
            .'<div class="school">'.e($schoolName).'</div><h1>Certificate of Health Campaign Participation</h1><h2>'.e($certificate->campaign_name).'</h2>'
            .'<div class="code">Certificate No: '.e($certificate->certificate_code).' | Issued: '.e($issuedAt).'</div>'
            .'<p>This certificate is proudly presented to</p><div class="recipient">'.e($certificate->recipient_name).'</div>'
            .'<p class="statement">for active participation and completion of the health campaign service'.($certificate->service_received ? ': <strong>'.e($certificate->service_received).'</strong>' : '').'.</p>'
            .'<table>'
            .'<tr><td class="label">Campaign</td><td>'.e($certificate->campaign_name).'</td></tr>'
            .'<tr><td class="label">Campaign Date</td><td>'.e($campaignDate).'</td></tr>'
            .'<tr><td class="label">Class / Section / Roll</td><td>'.e(trim(($certificate->class_name ?? '').' '.($certificate->section_name ?? '').' '.($certificate->roll_number ?? ''))).'</td></tr>'
            .'<tr><td class="label">Service Received</td><td>'.e((string) ($certificate->service_received ?? '')).'</td></tr>'
            .'<tr><td class="label">Result Summary</td><td>'.e((string) ($certificate->result_summary ?? '')).'</td></tr>'
            .($doctor !== '' ? '<tr><td class="label">Doctor</td><td>'.e($doctor).'</td></tr>' : '')
            .'</table><div class="signatures">'
            .'<div class="signature">'.e(trim($authority !== '' ? $authority : ($this->healthDisplayName($certificate->issuer) ?? ''))).'<br>'.e($designation !== '' ? $designation : 'Issued By').'</div>'
            .'<div class="signature">'.e($signature !== '' ? $signature : ($authority !== '' ? $authority : '')).'<br>Authorized Signature &amp; School Seal</div>'
            .'</div></div></body></html>';
    }

    protected function parseResultCsv(string $csv): array
    {
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', trim($csv));
        if ($csv === '') {
            return [];
        }
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $csv);
        rewind($handle);
        $rows = [];
        $headers = null;
        while (($line = fgetcsv($handle)) !== false) {
            if ($line === [null] || (count($line) === 1 && trim((string) $line[0]) === '')) {
                continue;
            }
            if ($headers === null) {
                $headers = array_map(fn ($header) => trim((string) $header), $line);
                continue;
            }
            $row = [];
            foreach ($headers as $index => $header) {
                if ($header === '') {
                    continue;
                }
                $row[$header] = isset($line[$index]) ? trim((string) $line[$index]) : null;
            }
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    protected function isPositiveFinding($value): bool
    {
        $normalized = strtolower(trim((string) ($value ?? '')));
        if ($normalized === '') {
            return false;
        }

        return ! in_array($normalized, ['none', 'normal', 'no', 'absent', 'healthy', 'ok', 'good', 'no cavity', 'nil', 'n/a'], true);
    }
}
