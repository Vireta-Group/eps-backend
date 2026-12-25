<?php

namespace App\Services\Health;

use App\Models\HealthGrowthAlert;
use App\Models\HealthGrowthReport;
use App\Models\Student;
use App\Models\StudentHealthProfile;
use App\Models\StudentHealthRecord;
use App\Services\Health\Concerns\HealthProfileHelpers;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class HealthGrowthService
{
    use HealthProfileHelpers;

    public const MEASUREMENT_FREQUENCIES = [
        'term' => 'Per Term',
        'annual' => 'Annual',
        'monthly' => 'Monthly',
        'quarterly' => 'Quarterly',
        'other' => 'Other',
    ];

    public const NATIONAL_REFERENCE = [
        'male' => [
            '5-9' => ['height_cm' => 126.5, 'weight_kg' => 24.5, 'bmi' => 15.6],
            '10-12' => ['height_cm' => 143.2, 'weight_kg' => 34.5, 'bmi' => 16.8],
            '13-15' => ['height_cm' => 161.8, 'weight_kg' => 48.5, 'bmi' => 18.5],
            '16-18' => ['height_cm' => 171.0, 'weight_kg' => 57.0, 'bmi' => 19.5],
        ],
        'female' => [
            '5-9' => ['height_cm' => 125.5, 'weight_kg' => 24.0, 'bmi' => 15.6],
            '10-12' => ['height_cm' => 145.0, 'weight_kg' => 36.0, 'bmi' => 17.1],
            '13-15' => ['height_cm' => 155.8, 'weight_kg' => 46.0, 'bmi' => 19.0],
            '16-18' => ['height_cm' => 161.0, 'weight_kg' => 52.0, 'bmi' => 20.0],
        ],
    ];

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(): array
    {
        return [
            'bmi_categories' => StudentHealthProfile::BMI_CATEGORIES,
            'measurement_frequencies' => self::MEASUREMENT_FREQUENCIES,
            'alert_types' => HealthGrowthAlert::ALERT_TYPES,
            'alert_severities' => HealthGrowthAlert::SEVERITIES,
            'alert_statuses' => HealthGrowthAlert::STATUSES,
            'report_types' => HealthGrowthReport::REPORT_TYPES,
            'who_standard' => 'WHO Growth Standard (5-18 years, approximate with age/sex median and percentile bands)',
            'national_reference' => self::NATIONAL_REFERENCE,
        ];
    }

    protected function findRecord(string $tenantId, string $id): StudentHealthRecord
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $record = StudentHealthRecord::where('tenant_id', $tenantId)->find($id);
        if (! $record) {
            abort(404);
        }

        return $record;
    }

    protected function findAlert(string $tenantId, string $id): HealthGrowthAlert
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $alert = HealthGrowthAlert::where('tenant_id', $tenantId)->find($id);
        if (! $alert) {
            abort(404);
        }

        return $alert;
    }

    public function measurementPayload(StudentHealthRecord $record, ?Student $student = null): array
    {
        $student = $student ?: $record->student;
        if ($student) {
            $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        }
        $record->loadMissing('recordedBy');
        $height = $record->height_cm !== null ? (float) $record->height_cm : null;
        $weight = $record->weight_kg !== null ? (float) $record->weight_kg : null;
        $bmiValue = $record->bmi !== null ? (float) $record->bmi : null;
        $bmiStatus = $record->bmi_status;
        $assessment = $student ? $this->healthGrowthAssessment($student, $height, $weight, $bmiValue, $bmiStatus, $record->record_date) : null;

        return [
            'id' => $record->id,
            'tenant_id' => $record->tenant_id,
            'student_id' => $record->student_id,
            'student' => $student ? $this->healthStudentSummary($student) : null,
            'record_date' => $record->record_date?->format('Y-m-d'),
            'height_cm' => $height,
            'weight_kg' => $weight,
            'bmi' => $bmiValue,
            'bmi_status' => $bmiStatus,
            'bmi_status_label' => StudentHealthProfile::BMI_CATEGORIES[$bmiStatus] ?? null,
            'measured_by' => $record->recorded_by,
            'measured_by_name' => $record->measured_by_name ?: $this->healthDisplayName($record->recordedBy),
            'measurement_frequency' => $record->measurement_frequency,
            'notes' => $record->notes,
            'growth_assessment' => $assessment,
            'created_by' => $record->created_by,
            'created_at' => $record->created_at?->toIso8601String(),
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
    }

    public function alertPayload(HealthGrowthAlert $alert): array
    {
        $alert->loadMissing(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'resolver']);
        $student = $alert->student;

        return [
            'id' => $alert->id,
            'tenant_id' => $alert->tenant_id,
            'student_id' => $alert->student_id,
            'student' => $student ? $this->healthStudentSummary($student) : null,
            'alert_type' => $alert->alert_type,
            'alert_type_label' => HealthGrowthAlert::ALERT_TYPES[$alert->alert_type] ?? $alert->alert_type,
            'severity' => $alert->severity,
            'severity_label' => HealthGrowthAlert::SEVERITIES[$alert->severity] ?? $alert->severity,
            'title' => $alert->title,
            'description' => $alert->description,
            'measurement_date' => $alert->measurement_date?->format('Y-m-d'),
            'height_cm' => $alert->height_cm !== null ? (float) $alert->height_cm : null,
            'weight_kg' => $alert->weight_kg !== null ? (float) $alert->weight_kg : null,
            'bmi' => $alert->bmi !== null ? (float) $alert->bmi : null,
            'bmi_status' => $alert->bmi_status,
            'baseline_value' => $alert->baseline_value !== null ? (float) $alert->baseline_value : null,
            'current_value' => $alert->current_value !== null ? (float) $alert->current_value : null,
            'change_percent' => $alert->change_percent !== null ? (float) $alert->change_percent : null,
            'status' => $alert->status,
            'status_label' => HealthGrowthAlert::STATUSES[$alert->status] ?? $alert->status,
            'resolved_by' => $alert->resolved_by,
            'resolved_by_name' => $this->healthDisplayName($alert->resolver),
            'resolved_at' => $alert->resolved_at?->toIso8601String(),
            'resolution_notes' => $alert->resolution_notes,
            'notified_at' => $alert->notified_at?->toIso8601String(),
            'created_at' => $alert->created_at?->toIso8601String(),
        ];
    }

    protected function syncProfileFromRecord(Student $student, StudentHealthRecord $record, $actor = null): StudentHealthProfile
    {
        $profile = StudentHealthProfile::where('tenant_id', $student->tenant_id)
            ->where('student_id', $student->id)
            ->first();
        if (! $profile) {
            $profile = new StudentHealthProfile([
                'tenant_id' => $student->tenant_id,
                'student_id' => $student->id,
                'blood_group' => $student->blood_group,
                'general_health_status' => 'healthy',
                'health_category' => 'normal',
                'qr_token' => $this->uniqueProfileQrToken(),
                'qr_generated_at' => now(),
                'created_by' => $actor?->id,
            ]);
        }
        $profile->height_cm = $record->height_cm;
        $profile->weight_kg = $record->weight_kg;
        $profile->bmi = $record->bmi;
        $profile->bmi_status = $record->bmi_status;
        $profile->last_measurement_date = $record->record_date;
        $profile->updated_by = $actor?->id;
        $profile->save();

        return $profile;
    }

    protected function uniqueProfileQrToken(): string
    {
        do {
            $token = Str::lower(Str::random(40));
        } while (StudentHealthProfile::where('qr_token', $token)->exists());

        return $token;
    }

    public function storeMeasurement(string $tenantId, ?string $identifier, array $data, $actor): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $recordDate = isset($data['record_date']) && $data['record_date']
            ? Carbon::parse($data['record_date'])->format('Y-m-d')
            : now()->format('Y-m-d');
        $height = array_key_exists('height_cm', $data) && $data['height_cm'] !== null ? (float) $data['height_cm'] : null;
        $weight = array_key_exists('weight_kg', $data) && $data['weight_kg'] !== null ? (float) $data['weight_kg'] : null;
        $bmi = $this->healthBmiPayload($height, $weight, isset($data['bmi']) ? (float) $data['bmi'] : null);
        $record = StudentHealthRecord::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->whereDate('record_date', $recordDate)
            ->first();
        $created = false;
        if (! $record) {
            $record = new StudentHealthRecord([
                'tenant_id' => $tenantId,
                'student_id' => $student->id,
                'record_date' => $recordDate,
                'created_by' => $actor?->id,
            ]);
            $created = true;
        }
        $record->height_cm = $height;
        $record->weight_kg = $weight;
        $record->bmi = $bmi['bmi'];
        $record->bmi_status = $bmi['bmi_status'];
        $record->notes = array_key_exists('notes', $data) ? $data['notes'] : $record->notes;
        $record->recorded_by = $actor?->id;
        $record->measured_by_name = $data['measured_by_name'] ?? ($record->measured_by_name ?: $this->healthDisplayName($actor));
        $record->measurement_frequency = $data['measurement_frequency'] ?? ($record->measurement_frequency ?: 'term');
        $record->save();

        $profile = $this->syncProfileFromRecord($student, $record, $actor);
        $alerts = $this->evaluateGrowthAlerts($student, $record);
        $notification = null;
        if ($alerts) {
            $notification = $this->notifyGrowthAlerts($student, $alerts);
        }

        return [
            'created' => $created,
            'measurement' => $this->measurementPayload($record->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'recordedBy']), $student),
            'alerts' => array_map(fn (HealthGrowthAlert $alert) => $this->alertPayload($alert), $alerts),
            'notification' => $notification,
            'profile' => [
                'id' => $profile->id,
                'height_cm' => $profile->height_cm !== null ? (float) $profile->height_cm : null,
                'weight_kg' => $profile->weight_kg !== null ? (float) $profile->weight_kg : null,
                'bmi' => $profile->bmi !== null ? (float) $profile->bmi : null,
                'bmi_status' => $profile->bmi_status,
                'last_measurement_date' => $profile->last_measurement_date?->format('Y-m-d'),
            ],
        ];
    }

    protected function notifyGrowthAlerts(Student $student, array $alerts): array
    {
        $types = collect($alerts)->map(fn (HealthGrowthAlert $alert) => $alert->title ?: (HealthGrowthAlert::ALERT_TYPES[$alert->alert_type] ?? $alert->alert_type))->implode(', ');
        $highest = collect($alerts)->sortByDesc(function (HealthGrowthAlert $alert) {
            return array_search($alert->severity, ['low', 'medium', 'high', 'critical'], true);
        })->first();
        $variables = $this->healthStudentNotificationVariables($student, [
            'alert_count' => (string) count($alerts),
            'alert_types' => $types,
            'severity' => $highest?->severity ?? 'medium',
            'severity_label' => HealthGrowthAlert::SEVERITIES[$highest?->severity ?? 'medium'] ?? 'Medium',
            'latest_bmi' => (string) ($highest?->bmi ?? ''),
            'latest_weight' => (string) ($highest?->weight_kg ?? ''),
            'message' => 'Growth pattern alert generated. Please review the growth chart and contact the school health room.',
        ]);
        $result = $this->notifyStudentFamily($student, 'health.growth.abnormal_alert', $variables, ['sms']);
        HealthGrowthAlert::whereIn('id', collect($alerts)->pluck('id')->all())->update(['notified_at' => now()]);

        return $result;
    }

    protected function evaluateGrowthAlerts(Student $student, StudentHealthRecord $record): array
    {
        $previous = StudentHealthRecord::where('tenant_id', $student->tenant_id)
            ->where('student_id', $student->id)
            ->whereDate('record_date', '<', $record->record_date->format('Y-m-d'))
            ->orderByDesc('record_date')
            ->first();
        $currentWeight = $record->weight_kg !== null ? (float) $record->weight_kg : null;
        $currentHeight = $record->height_cm !== null ? (float) $record->height_cm : null;
        $currentBmi = $record->bmi !== null ? (float) $record->bmi : null;
        $candidates = [];
        if ($previous && $previous->weight_kg !== null && $currentWeight !== null && (float) $previous->weight_kg > 0) {
            $days = max(0, (int) $previous->record_date->diffInDays($record->record_date));
            $change = (($currentWeight - (float) $previous->weight_kg) / (float) $previous->weight_kg) * 100;
            if (abs($change) >= 10 && $days <= 180) {
                $gain = $change > 0;
                $candidates[] = [
                    'alert_type' => $gain ? 'sudden_weight_gain' : 'sudden_weight_loss',
                    'severity' => abs($change) >= 15 ? 'high' : 'medium',
                    'title' => $gain ? 'Sudden Weight Gain Detected' : 'Sudden Weight Loss Detected',
                    'description' => 'Weight changed by '.round(abs($change), 1).'% over '.$days.' days (from '.(float) $previous->weight_kg.' kg to '.$currentWeight.' kg).',
                    'baseline_value' => (float) $previous->weight_kg,
                    'current_value' => $currentWeight,
                    'change_percent' => round($change, 2),
                ];
            }
        }
        $assessment = $this->healthGrowthAssessment($student, $currentHeight, $currentWeight, $currentBmi, $record->bmi_status, $record->record_date);
        $reference = $assessment['who_reference'];
        foreach ($assessment['flags'] as $flag) {
            if ($flag === 'growth_stunting') {
                $median = $reference['height_median'] ?? null;
                $candidates[] = [
                    'alert_type' => 'growth_stunting',
                    'severity' => ($assessment['percentile_height'] ?? 100) < 1 ? 'critical' : 'high',
                    'title' => 'Growth Stunting Alert',
                    'description' => 'Height is below the 5th percentile of the WHO growth standard for age and gender.',
                    'baseline_value' => $median,
                    'current_value' => $currentHeight,
                    'change_percent' => ($median && $currentHeight) ? round((($currentHeight - $median) / $median) * 100, 2) : null,
                ];
            } elseif ($flag === 'obesity_trend') {
                $median = $reference['bmi_median'] ?? null;
                $candidates[] = [
                    'alert_type' => 'obesity_trend',
                    'severity' => (($assessment['percentile_bmi'] ?? 0) >= 97 || $record->bmi_status === 'obese') ? 'high' : 'medium',
                    'title' => 'Obesity Trend Alert',
                    'description' => 'BMI is in the obese range or at/above the 95th percentile for age and gender.',
                    'baseline_value' => $median,
                    'current_value' => $currentBmi,
                    'change_percent' => ($median && $currentBmi) ? round((($currentBmi - $median) / $median) * 100, 2) : null,
                ];
            } elseif ($flag === 'underweight_trend') {
                $median = $reference['bmi_median'] ?? null;
                $candidates[] = [
                    'alert_type' => 'underweight_trend',
                    'severity' => $record->bmi_status === 'underweight' ? 'high' : 'medium',
                    'title' => 'Underweight Trend Alert',
                    'description' => 'BMI is in the underweight range or below the 5th percentile for age and gender.',
                    'baseline_value' => $median,
                    'current_value' => $currentBmi,
                    'change_percent' => ($median && $currentBmi) ? round((($currentBmi - $median) / $median) * 100, 2) : null,
                ];
            }
        }
        if ($previous && $currentHeight !== null && $previous->height_cm !== null) {
            $days = max(0, (int) $previous->record_date->diffInDays($record->record_date));
            if ($days >= 180 && ((float) $record->height_cm - (float) $previous->height_cm) < 0.8) {
                $candidates[] = [
                    'alert_type' => 'height_stagnation',
                    'severity' => 'medium',
                    'title' => 'Height Stagnation Alert',
                    'description' => 'Height has not increased as expected over '.$days.' days.',
                    'baseline_value' => (float) $previous->height_cm,
                    'current_value' => $currentHeight,
                    'change_percent' => null,
                ];
            }
        }
        $createdAlerts = [];
        foreach ($candidates as $candidate) {
            $exists = HealthGrowthAlert::where('tenant_id', $student->tenant_id)
                ->where('student_id', $student->id)
                ->where('alert_type', $candidate['alert_type'])
                ->whereIn('status', ['open', 'acknowledged'])
                ->exists();
            if ($exists) {
                continue;
            }
            $createdAlerts[] = HealthGrowthAlert::create([
                'tenant_id' => $student->tenant_id,
                'student_id' => $student->id,
                'alert_type' => $candidate['alert_type'],
                'severity' => $candidate['severity'],
                'title' => $candidate['title'],
                'description' => $candidate['description'],
                'measurement_date' => $record->record_date,
                'height_cm' => $currentHeight,
                'weight_kg' => $currentWeight,
                'bmi' => $currentBmi,
                'bmi_status' => $record->bmi_status,
                'baseline_value' => $candidate['baseline_value'],
                'current_value' => $candidate['current_value'],
                'change_percent' => $candidate['change_percent'],
                'status' => 'open',
                'created_by' => $record->recorded_by,
                'updated_by' => $record->recorded_by,
            ]);
        }

        return $createdAlerts;
    }

    public function listMeasurements(string $tenantId, ?string $identifier, array $filters = []): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $query = StudentHealthRecord::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->with('recordedBy');
        if (! empty($filters['date_from'])) {
            $query->whereDate('record_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('record_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['measurement_frequency'])) {
            $query->where('measurement_frequency', $filters['measurement_frequency']);
        }
        $records = $query->orderByDesc('record_date')->get();
        $asc = $records->sortBy(fn ($r) => $r->record_date?->timestamp ?? 0)->values();
        $first = $asc->first();
        $latest = $asc->last();

        return [
            'student' => $this->healthStudentSummary($student),
            'total' => $records->count(),
            'measurements' => $records->map(fn (StudentHealthRecord $record) => $this->measurementPayload($record, $student))->all(),
            'summary' => [
                'first_measurement_date' => $first?->record_date?->format('Y-m-d'),
                'latest_measurement_date' => $latest?->record_date?->format('Y-m-d'),
                'first_height_cm' => $first?->height_cm !== null ? (float) $first->height_cm : null,
                'latest_height_cm' => $latest?->height_cm !== null ? (float) $latest->height_cm : null,
                'height_change_cm' => ($first?->height_cm !== null && $latest?->height_cm !== null) ? round((float) $latest->height_cm - (float) $first->height_cm, 1) : null,
                'first_weight_kg' => $first?->weight_kg !== null ? (float) $first->weight_kg : null,
                'latest_weight_kg' => $latest?->weight_kg !== null ? (float) $latest->weight_kg : null,
                'weight_change_kg' => ($first?->weight_kg !== null && $latest?->weight_kg !== null) ? round((float) $latest->weight_kg - (float) $first->weight_kg, 1) : null,
                'latest_bmi' => $latest?->bmi !== null ? (float) $latest->bmi : null,
                'latest_bmi_status' => $latest?->bmi_status,
                'latest_growth_assessment' => $latest ? $this->healthGrowthAssessment(
                    $student,
                    $latest->height_cm !== null ? (float) $latest->height_cm : null,
                    $latest->weight_kg !== null ? (float) $latest->weight_kg : null,
                    $latest->bmi !== null ? (float) $latest->bmi : null,
                    $latest->bmi_status,
                    $latest->record_date
                ) : null,
            ],
        ];
    }

    public function showMeasurement(string $tenantId, string $id): array
    {
        $record = $this->findRecord($tenantId, $id);
        $student = Student::where('tenant_id', $tenantId)->find($record->student_id);

        return $this->measurementPayload($record, $student);
    }

    public function updateMeasurement(string $tenantId, string $id, array $data, $actor): array
    {
        $record = $this->findRecord($tenantId, $id);
        $student = Student::where('tenant_id', $tenantId)->find($record->student_id);
        if (! $student) {
            $this->fail('student', 'Student not found for this measurement.');
        }
        if (! empty($data['record_date'])) {
            $newDate = Carbon::parse($data['record_date'])->format('Y-m-d');
            $exists = StudentHealthRecord::where('tenant_id', $tenantId)
                ->where('student_id', $record->student_id)
                ->whereDate('record_date', $newDate)
                ->where('id', '!=', $record->id)
                ->exists();
            if ($exists) {
                $this->fail('record_date', 'A measurement already exists for this student on this date.');
            }
            $record->record_date = $newDate;
        }
        if (array_key_exists('height_cm', $data)) {
            $record->height_cm = $data['height_cm'];
        }
        if (array_key_exists('weight_kg', $data)) {
            $record->weight_kg = $data['weight_kg'];
        }
        $height = $record->height_cm !== null ? (float) $record->height_cm : null;
        $weight = $record->weight_kg !== null ? (float) $record->weight_kg : null;
        $bmi = $this->healthBmiPayload($height, $weight, isset($data['bmi']) ? (float) $data['bmi'] : null);
        $record->bmi = $bmi['bmi'];
        $record->bmi_status = $bmi['bmi_status'];
        foreach (['notes', 'measured_by_name', 'measurement_frequency'] as $field) {
            if (array_key_exists($field, $data)) {
                $record->{$field} = $data[$field];
            }
        }
        $record->save();

        $latest = StudentHealthRecord::where('tenant_id', $tenantId)
            ->where('student_id', $record->student_id)
            ->orderByDesc('record_date')
            ->first();
        $profile = null;
        if ($latest && $latest->id === $record->id) {
            $profile = $this->syncProfileFromRecord($student, $record, $actor);
        }

        return [
            'measurement' => $this->measurementPayload($record->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'recordedBy']), $student),
            'profile' => $profile ? [
                'id' => $profile->id,
                'height_cm' => $profile->height_cm !== null ? (float) $profile->height_cm : null,
                'weight_kg' => $profile->weight_kg !== null ? (float) $profile->weight_kg : null,
                'bmi' => $profile->bmi !== null ? (float) $profile->bmi : null,
                'bmi_status' => $profile->bmi_status,
                'last_measurement_date' => $profile->last_measurement_date?->format('Y-m-d'),
            ] : null,
        ];
    }

    public function deleteMeasurement(string $tenantId, string $id): array
    {
        $record = $this->findRecord($tenantId, $id);
        $payload = $this->measurementPayload($record);
        $studentId = $record->student_id;
        $record->delete();
        $student = Student::where('tenant_id', $tenantId)->find($studentId);
        $profile = StudentHealthProfile::where('tenant_id', $tenantId)->where('student_id', $studentId)->first();
        if ($student && $profile) {
            $latest = StudentHealthRecord::where('tenant_id', $tenantId)
                ->where('student_id', $studentId)
                ->orderByDesc('record_date')
                ->first();
            if ($latest) {
                $this->syncProfileFromRecord($student, $latest);
            } else {
                $profile->height_cm = null;
                $profile->weight_kg = null;
                $profile->bmi = null;
                $profile->bmi_status = null;
                $profile->last_measurement_date = null;
                $profile->save();
            }
        }

        return ['deleted' => true, 'measurement' => $payload];
    }

    public function bulkStoreMeasurements(string $tenantId, array $data, $actor): array
    {
        $items = $data['measurements'] ?? [];
        $created = 0;
        $updated = 0;
        $failed = 0;
        $errors = [];
        $results = [];
        foreach ($items as $index => $item) {
            $identifier = $item['student_id'] ?? ($item['student'] ?? null);
            if (! $identifier) {
                $failed++;
                $errors[] = ['index' => $index, 'message' => 'student_id is required.'];
                continue;
            }
            try {
                $result = $this->storeMeasurement($tenantId, (string) $identifier, $item, $actor);
                if ($result['created']) {
                    $created++;
                } else {
                    $updated++;
                }
                $results[] = $result;
            } catch (ValidationException $e) {
                $failed++;
                $errors[] = ['index' => $index, 'student_id' => $identifier, 'message' => $e->getMessage()];
            }
        }

        return [
            'total_submitted' => count($items),
            'created_count' => $created,
            'updated_count' => $updated,
            'failed_count' => $failed,
            'errors' => $errors,
            'results' => $results,
        ];
    }

    public function growthChart(string $tenantId, ?string $identifier, array $filters = []): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $query = StudentHealthRecord::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->with('recordedBy');
        if (! empty($filters['date_from'])) {
            $query->whereDate('record_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('record_date', '<=', $filters['date_to']);
        }
        $records = $query->orderBy('record_date')->get();
        $points = [];
        foreach ($records as $record) {
            $height = $record->height_cm !== null ? (float) $record->height_cm : null;
            $weight = $record->weight_kg !== null ? (float) $record->weight_kg : null;
            $bmi = $record->bmi !== null ? (float) $record->bmi : null;
            $assessment = $this->healthGrowthAssessment($student, $height, $weight, $bmi, $record->bmi_status, $record->record_date);
            $ref = $assessment['who_reference'];
            $points[] = [
                'id' => $record->id,
                'date' => $record->record_date?->format('Y-m-d'),
                'height_cm' => $height,
                'weight_kg' => $weight,
                'bmi' => $bmi,
                'bmi_status' => $record->bmi_status,
                'bmi_status_label' => StudentHealthProfile::BMI_CATEGORIES[$record->bmi_status] ?? null,
                'measured_by_name' => $record->measured_by_name ?: $this->healthDisplayName($record->recordedBy),
                'percentile_height' => $assessment['percentile_height'],
                'percentile_weight' => $assessment['percentile_weight'],
                'percentile_bmi' => $assessment['percentile_bmi'],
                'who_height_p5' => $ref['height_p5'] ?? null,
                'who_height_p50' => $ref['height_p50'] ?? null,
                'who_height_p95' => $ref['height_p95'] ?? null,
                'who_weight_p5' => $ref['weight_p5'] ?? null,
                'who_weight_p50' => $ref['weight_p50'] ?? null,
                'who_weight_p95' => $ref['weight_p95'] ?? null,
                'who_bmi_p5' => $ref['bmi_p5'] ?? null,
                'who_bmi_p50' => $ref['bmi_p50'] ?? null,
                'who_bmi_p95' => $ref['bmi_p95'] ?? null,
                'flags' => $assessment['flags'],
            ];
        }
        $latestRecord = $records->last();
        $latestAssessment = $latestRecord ? $this->healthGrowthAssessment(
            $student,
            $latestRecord->height_cm !== null ? (float) $latestRecord->height_cm : null,
            $latestRecord->weight_kg !== null ? (float) $latestRecord->weight_kg : null,
            $latestRecord->bmi !== null ? (float) $latestRecord->bmi : null,
            $latestRecord->bmi_status,
            $latestRecord->record_date
        ) : null;
        $openAlerts = HealthGrowthAlert::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->whereIn('status', ['open', 'acknowledged'])
            ->orderByDesc('created_at')
            ->get();
        $buildSeries = fn (string $key, string $unit) => [
            'label' => ucfirst($key).' over Time',
            'unit' => $unit,
            'line' => array_map(fn ($p) => ['date' => $p['date'], 'value' => $p[$key]], $points),
        ];

        return [
            'student' => $this->healthStudentSummary($student),
            'measurements' => $points,
            'charts' => [
                'height' => array_merge($buildSeries('height_cm', 'cm'), [
                    'who' => array_map(fn ($p) => [
                        'date' => $p['date'],
                        'p5' => $p['who_height_p5'],
                        'p50' => $p['who_height_p50'],
                        'p95' => $p['who_height_p95'],
                    ], $points),
                ]),
                'weight' => array_merge($buildSeries('weight_kg', 'kg'), [
                    'who' => array_map(fn ($p) => [
                        'date' => $p['date'],
                        'p5' => $p['who_weight_p5'],
                        'p50' => $p['who_weight_p50'],
                        'p95' => $p['who_weight_p95'],
                    ], $points),
                ]),
                'bmi' => array_merge($buildSeries('bmi', 'kg/m2'), [
                    'who' => array_map(fn ($p) => [
                        'date' => $p['date'],
                        'p5' => $p['who_bmi_p5'],
                        'p50' => $p['who_bmi_p50'],
                        'p95' => $p['who_bmi_p95'],
                    ], $points),
                ]),
            ],
            'who_reference' => $latestAssessment['who_reference'] ?? null,
            'latest_assessment' => $latestAssessment,
            'abnormal_flags' => $latestAssessment['flags'] ?? [],
            'open_alerts' => $openAlerts->map(fn (HealthGrowthAlert $alert) => $this->alertPayload($alert))->all(),
        ];
    }

    public function sendGrowthReport(string $tenantId, ?string $identifier, array $data, $actor): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $query = StudentHealthRecord::where('tenant_id', $tenantId)->where('student_id', $student->id);
        if (! empty($data['period_from'])) {
            $query->whereDate('record_date', '>=', $data['period_from']);
        }
        if (! empty($data['period_to'])) {
            $query->whereDate('record_date', '<=', $data['period_to']);
        }
        $records = $query->orderBy('record_date')->get();
        if ($records->isEmpty()) {
            $latest = StudentHealthRecord::where('tenant_id', $tenantId)->where('student_id', $student->id)->orderByDesc('record_date')->first();
            if (! $latest) {
                $this->fail('student', 'No growth measurement is available for this student.');
            }
            $records = collect([$latest]);
        }
        $latest = $records->last();
        $first = $records->first();
        $height = $latest->height_cm !== null ? (float) $latest->height_cm : null;
        $weight = $latest->weight_kg !== null ? (float) $latest->weight_kg : null;
        $bmi = $latest->bmi !== null ? (float) $latest->bmi : null;
        $assessment = $this->healthGrowthAssessment($student, $height, $weight, $bmi, $latest->bmi_status, $latest->record_date);
        $flags = $assessment['flags'];
        $summaryText = 'Growth report from '.$first->record_date?->format('d M Y').' to '.$latest->record_date?->format('d M Y').'. '
            .'Latest height: '.($height ?? '-').' cm, weight: '.($weight ?? '-').' kg, BMI: '.($bmi ?? '-').' ('.(StudentHealthProfile::BMI_CATEGORIES[$latest->bmi_status] ?? 'N/A').').';
        $recommendationsText = match (true) {
            in_array('growth_stunting', $flags, true) => 'Height is below the expected range. Please consult a pediatrician and ensure balanced nutrition and adequate sleep.',
            in_array('obesity_trend', $flags, true) => 'BMI is in the high range. Encourage regular physical activity, balanced diet, and consult a physician if needed.',
            in_array('underweight_trend', $flags, true) => 'BMI is in the low range. Please ensure adequate nutrition and consult a physician for evaluation.',
            default => 'Growth measurements are within the expected range. Continue balanced nutrition, physical activity, and routine checkups.',
        };
        $report = HealthGrowthReport::create([
            'tenant_id' => $tenantId,
            'student_id' => $student->id,
            'report_type' => $data['report_type'] ?? 'growth_report',
            'period_from' => $records->first()->record_date,
            'period_to' => $records->last()->record_date,
            'height_cm' => $height,
            'weight_kg' => $weight,
            'bmi' => $bmi,
            'bmi_status' => $latest->bmi_status,
            'percentile_height' => $assessment['percentile_height'],
            'percentile_weight' => $assessment['percentile_weight'],
            'percentile_bmi' => $assessment['percentile_bmi'],
            'growth_summary' => $summaryText,
            'recommendations' => $recommendationsText,
            'report_payload' => [
                'student' => $this->healthStudentSummary($student),
                'measurements_count' => $records->count(),
                'first_measurement_date' => $first->record_date?->format('Y-m-d'),
                'latest_measurement_date' => $latest->record_date?->format('Y-m-d'),
                'first_height_cm' => $first->height_cm !== null ? (float) $first->height_cm : null,
                'latest_height_cm' => $height,
                'height_change_cm' => ($first->height_cm !== null && $height !== null) ? round($height - (float) $first->height_cm, 1) : null,
                'first_weight_kg' => $first->weight_kg !== null ? (float) $first->weight_kg : null,
                'latest_weight_kg' => $weight,
                'weight_change_kg' => ($first->weight_kg !== null && $weight !== null) ? round($weight - (float) $first->weight_kg, 1) : null,
                'latest_bmi' => $bmi,
                'who_reference' => $assessment['who_reference'],
                'percentiles' => [
                    'height' => $assessment['percentile_height'],
                    'weight' => $assessment['percentile_weight'],
                    'bmi' => $assessment['percentile_bmi'],
                ],
                'flags' => $flags,
            ],
            'sent_to_parent' => false,
            'generated_by' => $actor?->id,
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ]);
        $variables = $this->healthStudentNotificationVariables($student, [
            'period_from' => $first->record_date?->format('d M Y') ?? '',
            'period_to' => $latest->record_date?->format('d M Y') ?? '',
            'height_cm' => (string) ($height ?? ''),
            'weight_kg' => (string) ($weight ?? ''),
            'bmi' => (string) ($bmi ?? ''),
            'bmi_status' => StudentHealthProfile::BMI_CATEGORIES[$latest->bmi_status] ?? 'N/A',
            'percentile_height' => (string) ($assessment['percentile_height'] ?? ''),
            'percentile_weight' => (string) ($assessment['percentile_weight'] ?? ''),
            'percentile_bmi' => (string) ($assessment['percentile_bmi'] ?? ''),
            'growth_summary' => $summaryText,
            'recommendations' => $recommendationsText,
            'message' => 'Growth report is ready for review.',
        ]);
        $result = $this->notifyStudentFamily($student, 'health.growth.report', $variables, ['sms', 'email']);
        $report->sent_to_parent = true;
        $report->parent_notified_at = now();
        $report->notification_result = $result;
        $report->save();

        return [
            'report' => $this->reportPayload($report->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'generator'])),
            'notification' => $result,
        ];
    }

    public function reportPayload(HealthGrowthReport $report): array
    {
        $report->loadMissing(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'generator']);
        $student = $report->student;

        return [
            'id' => $report->id,
            'tenant_id' => $report->tenant_id,
            'student_id' => $report->student_id,
            'student' => $student ? $this->healthStudentSummary($student) : null,
            'report_type' => $report->report_type,
            'report_type_label' => HealthGrowthReport::REPORT_TYPES[$report->report_type] ?? $report->report_type,
            'period_from' => $report->period_from?->format('Y-m-d'),
            'period_to' => $report->period_to?->format('Y-m-d'),
            'height_cm' => $report->height_cm !== null ? (float) $report->height_cm : null,
            'weight_kg' => $report->weight_kg !== null ? (float) $report->weight_kg : null,
            'bmi' => $report->bmi !== null ? (float) $report->bmi : null,
            'bmi_status' => $report->bmi_status,
            'percentile_height' => $report->percentile_height !== null ? (float) $report->percentile_height : null,
            'percentile_weight' => $report->percentile_weight !== null ? (float) $report->percentile_weight : null,
            'percentile_bmi' => $report->percentile_bmi !== null ? (float) $report->percentile_bmi : null,
            'growth_summary' => $report->growth_summary,
            'recommendations' => $report->recommendations,
            'report_payload' => $report->report_payload,
            'sent_to_parent' => (bool) $report->sent_to_parent,
            'parent_notified_at' => $report->parent_notified_at?->toIso8601String(),
            'notification_result' => $report->notification_result,
            'generated_by' => $report->generated_by,
            'generated_by_name' => $this->healthDisplayName($report->generator),
            'created_at' => $report->created_at?->toIso8601String(),
        ];
    }

    public function listAlerts(string $tenantId, array $filters = [], int $perPage = 25): array
    {
        $query = HealthGrowthAlert::where('tenant_id', $tenantId)
            ->with(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'resolver']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['alert_type'])) {
            $query->where('alert_type', $filters['alert_type']);
        }
        if (! empty($filters['severity'])) {
            $query->where('severity', $filters['severity']);
        }
        if (! empty($filters['student_id'])) {
            $student = $this->resolveHealthStudent($tenantId, $filters['student_id']);
            $query->where('student_id', $student->id);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('measurement_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('measurement_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['class_id']) || ! empty($filters['section_id']) || ! empty($filters['gender']) || ! empty($filters['search'])) {
            $query->whereHas('student', function ($studentQuery) use ($filters) {
                $this->applyHealthStudentFilters($studentQuery, $filters);
            });
        }
        $paginator = $query->orderByRaw("case when status = 'open' then 0 else 1 end")->orderByDesc('measurement_date')->paginate($perPage);
        $paginator->through(fn (HealthGrowthAlert $alert) => $this->alertPayload($alert));

        return $paginator->toArray();
    }

    public function resolveAlert(string $tenantId, string $id, array $data, $actor): array
    {
        $alert = $this->findAlert($tenantId, $id);
        $status = $data['status'] ?? 'resolved';
        if (! in_array($status, ['resolved', 'dismissed', 'acknowledged'], true)) {
            $this->fail('status', 'Invalid alert status.');
        }
        $alert->status = $status;
        if (in_array($status, ['resolved', 'dismissed'], true)) {
            $alert->resolved_by = $actor?->id;
            $alert->resolved_at = now();
        }
        $alert->resolution_notes = $data['resolution_notes'] ?? ($data['notes'] ?? $alert->resolution_notes);
        $alert->updated_by = $actor?->id;
        $alert->save();

        return $this->alertPayload($alert->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'resolver']));
    }

    protected function profileDataset(string $tenantId, array $filters = []): array
    {
        $profiles = StudentHealthProfile::where('tenant_id', $tenantId)
            ->where(function ($where) {
                $where->whereNotNull('height_cm')->orWhereNotNull('weight_kg')->orWhereNotNull('bmi');
            })
            ->whereHas('student', function ($studentQuery) use ($filters) {
                $studentQuery->where('is_active', true);
                $this->applyHealthStudentFilters($studentQuery, $filters);
            })
            ->with(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection'])
            ->get();
        $rows = [];
        foreach ($profiles as $profile) {
            $student = $profile->student;
            if (! $student) {
                continue;
            }
            $academic = $student->currentAcademic;
            $age = $student->date_of_birth ? (int) $student->date_of_birth->diffInYears(now()) : null;
            $rows[] = [
                'profile_id' => $profile->id,
                'student_id' => $student->id,
                'student_code' => $student->student_id,
                'student_name' => $student->name_en ?: ($student->name_bn ?: $student->student_id),
                'gender' => $student->gender ?: 'other',
                'age_years' => $age,
                'class_id' => $academic?->school_class_id,
                'class_name' => $academic?->schoolClass?->class_name ?: 'Unassigned',
                'section_id' => $academic?->school_section_id,
                'section_name' => $academic?->schoolSection?->section_name ?: '-',
                'height_cm' => $profile->height_cm !== null ? (float) $profile->height_cm : null,
                'weight_kg' => $profile->weight_kg !== null ? (float) $profile->weight_kg : null,
                'bmi' => $profile->bmi !== null ? (float) $profile->bmi : null,
                'bmi_status' => $profile->bmi_status,
            ];
        }

        return $rows;
    }

    protected function aggregateRows(array $rows): array
    {
        $count = count($rows);
        $heightSum = 0.0;
        $heightCount = 0;
        $weightSum = 0.0;
        $weightCount = 0;
        $bmiSum = 0.0;
        $bmiCount = 0;
        $distribution = ['underweight' => 0, 'normal' => 0, 'overweight' => 0, 'obese' => 0, 'unknown' => 0];
        $genderCounts = [];
        foreach ($rows as $row) {
            if ($row['height_cm'] !== null) {
                $heightSum += $row['height_cm'];
                $heightCount++;
            }
            if ($row['weight_kg'] !== null) {
                $weightSum += $row['weight_kg'];
                $weightCount++;
            }
            if ($row['bmi'] !== null) {
                $bmiSum += $row['bmi'];
                $bmiCount++;
            }
            $status = $row['bmi_status'] ?: 'unknown';
            if (! isset($distribution[$status])) {
                $distribution[$status] = 0;
            }
            $distribution[$status]++;
            $gender = $row['gender'] ?: 'other';
            if (! isset($genderCounts[$gender])) {
                $genderCounts[$gender] = 0;
            }
            $genderCounts[$gender]++;
        }

        return [
            'students' => $count,
            'average_height_cm' => $heightCount > 0 ? round($heightSum / $heightCount, 1) : null,
            'average_weight_kg' => $weightCount > 0 ? round($weightSum / $weightCount, 1) : null,
            'average_bmi' => $bmiCount > 0 ? round($bmiSum / $bmiCount, 1) : null,
            'bmi_distribution' => $distribution,
            'underweight_students' => $distribution['underweight'] ?? 0,
            'overweight_students' => $distribution['overweight'] ?? 0,
            'obese_students' => $distribution['obese'] ?? 0,
            'gender_counts' => $genderCounts,
        ];
    }

    public function classAnalytics(string $tenantId, array $filters = []): array
    {
        $rows = $this->profileDataset($tenantId, $filters);
        $classes = [];
        $sections = [];
        foreach ($rows as $row) {
            $className = $row['class_name'];
            $classes[$className][] = $row;
            $sectionKey = $className.' / '.$row['section_name'];
            if (! isset($sections[$sectionKey])) {
                $sections[$sectionKey] = ['class_name' => $className, 'section_name' => $row['section_name'], 'rows' => []];
            }
            $sections[$sectionKey]['rows'][] = $row;
        }
        $classResult = [];
        foreach ($classes as $className => $classRows) {
            $classResult[] = array_merge(['class_name' => $className], $this->aggregateRows($classRows));
        }
        usort($classResult, fn ($a, $b) => strcmp($a['class_name'], $b['class_name']));
        $sectionResult = [];
        foreach ($sections as $section) {
            $sectionResult[] = array_merge([
                'class_name' => $section['class_name'],
                'section_name' => $section['section_name'],
            ], $this->aggregateRows($section['rows']));
        }
        usort($sectionResult, fn ($a, $b) => strcmp($a['class_name'].$a['section_name'], $b['class_name'].$b['section_name']));

        return [
            'generated_at' => now()->toIso8601String(),
            'filters' => $filters,
            'total_students_measured' => count($rows),
            'overall' => $this->aggregateRows($rows),
            'class_wise' => $classResult,
            'section_wise' => $sectionResult,
        ];
    }

    public function genderAnalytics(string $tenantId, array $filters = []): array
    {
        $rows = $this->profileDataset($tenantId, $filters);
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['gender'] ?: 'other'][] = $row;
        }
        $result = [];
        foreach ($groups as $gender => $genderRows) {
            $result[] = array_merge(['gender' => $gender], $this->aggregateRows($genderRows));
        }
        usort($result, fn ($a, $b) => strcmp($a['gender'], $b['gender']));

        return [
            'generated_at' => now()->toIso8601String(),
            'filters' => $filters,
            'total_students_measured' => count($rows),
            'overall' => $this->aggregateRows($rows),
            'by_gender' => $result,
        ];
    }

    public function yearAnalytics(string $tenantId, array $filters = []): array
    {
        $query = StudentHealthRecord::where('tenant_id', $tenantId)
            ->with(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection']);
        $query->whereHas('student', function ($studentQuery) use ($filters) {
            $studentQuery->where('is_active', true);
            $this->applyHealthStudentFilters($studentQuery, $filters);
        });
        if (! empty($filters['year_from'])) {
            $query->whereDate('record_date', '>=', $filters['year_from'].'-01-01');
        }
        if (! empty($filters['year_to'])) {
            $query->whereDate('record_date', '<=', $filters['year_to'].'-12-31');
        }
        $records = $query->orderBy('record_date')->get();
        $years = [];
        foreach ($records as $record) {
            $year = (string) ($record->record_date?->format('Y') ?? 'unknown');
            $student = $record->student;
            if (! $student) {
                continue;
            }
            if (! isset($years[$year])) {
                $years[$year] = [
                    'year' => $year,
                    'measurements' => 0,
                    'student_ids' => [],
                    'height_sum' => 0.0,
                    'height_count' => 0,
                    'weight_sum' => 0.0,
                    'weight_count' => 0,
                    'bmi_sum' => 0.0,
                    'bmi_count' => 0,
                    'bmi_distribution' => ['underweight' => 0, 'normal' => 0, 'overweight' => 0, 'obese' => 0, 'unknown' => 0],
                ];
            }
            $years[$year]['measurements']++;
            $years[$year]['student_ids'][$student->id] = true;
            if ($record->height_cm !== null) {
                $years[$year]['height_sum'] += (float) $record->height_cm;
                $years[$year]['height_count']++;
            }
            if ($record->weight_kg !== null) {
                $years[$year]['weight_sum'] += (float) $record->weight_kg;
                $years[$year]['weight_count']++;
            }
            if ($record->bmi !== null) {
                $years[$year]['bmi_sum'] += (float) $record->bmi;
                $years[$year]['bmi_count']++;
            }
            $status = $record->bmi_status ?: 'unknown';
            if (! isset($years[$year]['bmi_distribution'][$status])) {
                $years[$year]['bmi_distribution'][$status] = 0;
            }
            $years[$year]['bmi_distribution'][$status]++;
        }
        $result = [];
        foreach ($years as $year => $data) {
            $result[] = [
                'year' => $year,
                'measurements' => $data['measurements'],
                'students' => count($data['student_ids']),
                'average_height_cm' => $data['height_count'] > 0 ? round($data['height_sum'] / $data['height_count'], 1) : null,
                'average_weight_kg' => $data['weight_count'] > 0 ? round($data['weight_sum'] / $data['weight_count'], 1) : null,
                'average_bmi' => $data['bmi_count'] > 0 ? round($data['bmi_sum'] / $data['bmi_count'], 1) : null,
                'bmi_distribution' => $data['bmi_distribution'],
            ];
        }
        usort($result, fn ($a, $b) => strcmp($a['year'], $b['year']));
        $comparison = null;
        if (count($result) >= 2) {
            $previous = $result[count($result) - 2];
            $current = $result[count($result) - 1];
            $diff = fn ($a, $b) => ($a !== null && $b !== null) ? round($b - $a, 1) : null;
            $pct = fn ($a, $b) => ($a !== null && $b !== null && $a != 0) ? round((($b - $a) / abs($a)) * 100, 2) : null;
            $comparison = [
                'previous_year' => $previous['year'],
                'current_year' => $current['year'],
                'height_change_cm' => $diff($previous['average_height_cm'], $current['average_height_cm']),
                'height_change_percent' => $pct($previous['average_height_cm'], $current['average_height_cm']),
                'weight_change_kg' => $diff($previous['average_weight_kg'], $current['average_weight_kg']),
                'weight_change_percent' => $pct($previous['average_weight_kg'], $current['average_weight_kg']),
                'bmi_change' => $diff($previous['average_bmi'], $current['average_bmi']),
                'bmi_change_percent' => $pct($previous['average_bmi'], $current['average_bmi']),
            ];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'filters' => $filters,
            'years' => $result,
            'year_over_year' => $comparison,
        ];
    }

    protected function ageBand(?int $age): ?string
    {
        if ($age === null) {
            return null;
        }
        if ($age < 10) {
            return '5-9';
        }
        if ($age < 13) {
            return '10-12';
        }
        if ($age < 16) {
            return '13-15';
        }

        return '16-18';
    }

    public function nationalComparison(string $tenantId, array $filters = []): array
    {
        $rows = $this->profileDataset($tenantId, $filters);
        $groups = [];
        foreach ($rows as $row) {
            $band = $this->ageBand($row['age_years']);
            if (! $band) {
                continue;
            }
            $gender = in_array($row['gender'], ['male', 'female'], true) ? $row['gender'] : 'male';
            $key = $gender.'|'.$band;
            if (! isset($groups[$key])) {
                $groups[$key] = [];
            }
            $groups[$key][] = $row;
        }
        $comparisons = [];
        foreach (self::NATIONAL_REFERENCE as $gender => $bands) {
            foreach ($bands as $band => $reference) {
                $key = $gender.'|'.$band;
                $groupRows = $groups[$key] ?? [];
                $agg = $this->aggregateRows($groupRows);
                $diff = fn ($school, $national) => ($school !== null && $national !== null) ? round($school - $national, 1) : null;
                $compare = function ($school, $national) {
                    if ($school === null || $national === null) {
                        return 'no_data';
                    }
                    $delta = $school - $national;
                    if (abs($delta) < 0.5) {
                        return 'at_standard';
                    }

                    return $delta > 0 ? 'above_standard' : 'below_standard';
                };
                $comparisons[] = [
                    'gender' => $gender,
                    'age_band' => $band,
                    'students' => $agg['students'],
                    'school' => [
                        'average_height_cm' => $agg['average_height_cm'],
                        'average_weight_kg' => $agg['average_weight_kg'],
                        'average_bmi' => $agg['average_bmi'],
                    ],
                    'national_reference' => $reference,
                    'difference' => [
                        'height_cm' => $diff($agg['average_height_cm'], $reference['height_cm']),
                        'weight_kg' => $diff($agg['average_weight_kg'], $reference['weight_kg']),
                        'bmi' => $diff($agg['average_bmi'], $reference['bmi']),
                    ],
                    'status' => [
                        'height' => $compare($agg['average_height_cm'], $reference['height_cm']),
                        'weight' => $compare($agg['average_weight_kg'], $reference['weight_kg']),
                        'bmi' => $compare($agg['average_bmi'], $reference['bmi']),
                    ],
                ];
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'filters' => $filters,
            'standard' => 'Bangladesh national growth reference (approximate age/sex bands)',
            'total_students_measured' => count($rows),
            'overall' => $this->aggregateRows($rows),
            'comparisons' => $comparisons,
        ];
    }
}
