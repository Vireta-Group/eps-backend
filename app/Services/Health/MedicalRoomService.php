<?php

namespace App\Services\Health;

use App\Models\Employee;
use App\Models\HealthDiagnosis;
use App\Models\HealthTreatment;
use App\Models\HealthVisit;
use App\Models\HealthVisitQueue;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Models\Visitor;
use App\Services\Health\Concerns\HealthHelpers;
use App\Services\Notifications\NotificationEngine;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class MedicalRoomService
{
    use HealthHelpers;

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(): array
    {
        return [
            'patient_types' => HealthVisit::PATIENT_TYPES,
            'visit_types' => HealthVisit::VISIT_TYPES,
            'visit_statuses' => HealthVisit::STATUSES,
            'temperature_units' => HealthVisit::TEMPERATURE_UNITS,
            'queue_priorities' => HealthVisitQueue::PRIORITIES,
            'queue_statuses' => HealthVisitQueue::STATUSES,
            'diagnosis_categories' => HealthDiagnosis::CATEGORIES,
            'severity_levels' => HealthDiagnosis::SEVERITIES,
            'treatment_types' => HealthTreatment::TYPES,
            'procedures' => HealthTreatment::PROCEDURES,
            'frequent_visitor_thresholds' => [
                'last_30_days' => 3,
                'last_90_days' => 5,
            ],
        ];
    }

    // ===== Patient Lookup =====

    public function lookupPatients(string $tenantId, array $filters): array
    {
        $patientType = $filters['patient_type'] ?? 'student';
        $this->assertPatientType($patientType);
        $query = trim((string) ($filters['q'] ?? ''));
        $matches = [];

        if ($query !== '') {
            $like = '%'.$query.'%';
            if ($patientType === 'student') {
                $students = Student::where('tenant_id', $tenantId)
                    ->where(function ($where) use ($like) {
                        $where->where('name_en', 'ilike', $like)
                            ->orWhere('name_bn', 'ilike', $like)
                            ->orWhere('student_id', 'ilike', $like)
                            ->orWhere('mobile', 'ilike', $like);
                    })
                    ->orderBy('name_en')
                    ->limit(25)
                    ->get();
                foreach ($students as $student) {
                    $matches[] = $this->patientSnapshot($tenantId, 'student', $student->id);
                }
            } elseif ($patientType === 'teacher' || $patientType === 'staff') {
                $modelClass = $patientType === 'teacher' ? Teacher::class : Employee::class;
                $rows = $modelClass::where('tenant_id', $tenantId)
                    ->where(function ($where) use ($like) {
                        $where->where('employee_id', 'ilike', $like)
                            ->orWhereHas('user', function ($userQuery) use ($like) {
                                $userQuery->where('name_en', 'ilike', $like)
                                    ->orWhere('name_bn', 'ilike', $like)
                                    ->orWhere('email', 'ilike', $like)
                                    ->orWhere('phone', 'ilike', $like);
                            });
                    })
                    ->limit(25)
                    ->get();
                foreach ($rows as $row) {
                    $matches[] = $this->patientSnapshot($tenantId, $patientType, $row->id);
                }
            } else {
                $visitors = Visitor::where('tenant_id', $tenantId)
                    ->where(function ($where) use ($like) {
                        $where->where('name_en', 'ilike', $like)
                            ->orWhere('name_bn', 'ilike', $like)
                            ->orWhere('visitor_code', 'ilike', $like)
                            ->orWhere('mobile', 'ilike', $like);
                    })
                    ->orderBy('name_en')
                    ->limit(25)
                    ->get();
                foreach ($visitors as $visitor) {
                    $matches[] = $this->patientSnapshot($tenantId, 'visitor', $visitor->id);
                }
            }
        }

        return [
            'patient_type' => $patientType,
            'patient_type_label' => HealthVisit::PATIENT_TYPES[$patientType],
            'query' => $query,
            'count' => count($matches),
            'matches' => $matches,
        ];
    }

    // ===== Visits =====

    protected function calculateBmiValue($heightCm, $weightKg): ?float
    {
        if ($heightCm === null || $heightCm === '' || $weightKg === null || $weightKg === '') {
            return null;
        }
        $height = (float) $heightCm;
        $weight = (float) $weightKg;
        if ($height <= 0 || $weight <= 0) {
            return null;
        }

        return round($weight / (($height / 100) ** 2), 1);
    }

    protected function bmiCategory(?float $bmi): ?string
    {
        if ($bmi === null) {
            return null;
        }

        return match (true) {
            $bmi < 18.5 => 'Underweight',
            $bmi < 25 => 'Normal',
            $bmi < 30 => 'Overweight',
            default => 'Obese',
        };
    }

    public function visitPayload(HealthVisit $visit, bool $detail = false): array
    {
        $visit->loadMissing(['queueEntry', 'diagnosis', 'treatment']);
        if ($detail) {
            $visit->loadMissing([
                'prescriptions.items',
                'prescriptions.dispensings',
                'referrals',
                'restRecords',
            ]);
        }

        $data = $visit->toArray();
        $data['patient_type_label'] = HealthVisit::PATIENT_TYPES[$visit->patient_type] ?? $visit->patient_type;
        $data['visit_type_label'] = HealthVisit::VISIT_TYPES[$visit->visit_type] ?? $visit->visit_type;
        $data['status_label'] = HealthVisit::STATUSES[$visit->status] ?? $visit->status;
        $data['temperature_unit_label'] = HealthVisit::TEMPERATURE_UNITS[$visit->temperature_unit] ?? $visit->temperature_unit;
        $data['known_allergies'] = array_values((array) ($visit->known_allergies ?? []));
        $data['chronic_conditions'] = array_values((array) ($visit->chronic_conditions ?? []));
        $data['known_allergy_count'] = count($data['known_allergies']);
        $data['chronic_condition_count'] = count($data['chronic_conditions']);
        $data['allergy_alert'] = $data['known_allergy_count'] > 0;
        $data['allergy_summary'] = collect($data['known_allergies'])
            ->map(fn ($allergy) => is_array($allergy) ? ($allergy['allergy_name'] ?? null) : (string) $allergy)
            ->filter()
            ->implode(', ');
        $data['vital_signs'] = [
            'temperature' => $visit->temperature,
            'temperature_unit' => $visit->temperature_unit,
            'blood_pressure' => ($visit->bp_systolic && $visit->bp_diastolic)
                ? $visit->bp_systolic.'/'.$visit->bp_diastolic
                : null,
            'bp_systolic' => $visit->bp_systolic,
            'bp_diastolic' => $visit->bp_diastolic,
            'pulse_rate' => $visit->pulse_rate,
            'respiratory_rate' => $visit->respiratory_rate,
            'oxygen_saturation' => $visit->oxygen_saturation,
            'blood_glucose' => $visit->blood_glucose,
            'weight_kg' => $visit->weight_kg,
            'height_cm' => $visit->height_cm,
            'bmi' => $visit->bmi,
            'bmi_category' => $this->bmiCategory($visit->bmi !== null ? (float) $visit->bmi : null),
        ];
        $data['is_active'] = $visit->status === 'active';
        $data['is_terminal'] = in_array($visit->status, ['completed', 'referred_out', 'emergency_transport'], true);
        $data['visited_for_minutes'] = $visit->completed_at && $visit->created_at
            ? max(0, (int) round($visit->created_at->diffInMinutes($visit->completed_at)))
            : null;
        $data['queue'] = $visit->queueEntry ? $this->queuePayload($visit->queueEntry) : null;
        $data['diagnosis'] = $visit->diagnosis ? $this->diagnosisPayload($visit->diagnosis) : null;
        $data['treatment'] = $visit->treatment ? $this->treatmentPayload($visit->treatment) : null;

        if ($detail) {
            $data['prescriptions'] = $visit->prescriptions
                ->map(fn ($prescription) => [
                    'id' => $prescription->id,
                    'prescription_code' => $prescription->prescription_code,
                    'status' => $prescription->status,
                    'status_label' => \App\Models\HealthPrescription::STATUSES[$prescription->status] ?? $prescription->status,
                    'allergy_alert' => (bool) $prescription->allergy_alert,
                    'items_count' => $prescription->items->count(),
                    'dispensings_count' => $prescription->dispensings->count(),
                ])
                ->values()
                ->all();
            $data['referrals'] = $visit->referrals
                ->map(fn ($referral) => [
                    'id' => $referral->id,
                    'referral_code' => $referral->referral_code,
                    'referred_to_type' => $referral->referred_to_type,
                    'referred_to_name' => $referral->referred_to_name,
                    'urgency' => $referral->urgency,
                    'urgency_label' => \App\Models\HealthReferral::URGENCIES[$referral->urgency] ?? $referral->urgency,
                    'is_emergency' => (bool) $referral->is_emergency,
                    'status' => $referral->status,
                ])
                ->values()
                ->all();
            $data['rest_records'] = $visit->restRecords
                ->map(fn ($record) => [
                    'id' => $record->id,
                    'bed_number' => $record->bed_number,
                    'status' => $record->status,
                    'started_at' => $record->started_at?->toIso8601String(),
                    'ended_at' => $record->ended_at?->toIso8601String(),
                ])
                ->values()
                ->all();
            $data['prescriptions_count'] = $visit->prescriptions->count();
            $data['referrals_count'] = $visit->referrals->count();
            $data['rest_records_count'] = $visit->restRecords->count();
        }

        return $data;
    }

    public function listVisits(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthVisit::where('tenant_id', $tenantId)
            ->with(['queueEntry', 'diagnosis', 'treatment']);

        foreach (['patient_type', 'patient_id', 'visit_type', 'status'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('visit_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('visit_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['diagnosis'])) {
            $diagnosis = $filters['diagnosis'];
            $query->whereHas('diagnosis', function ($where) use ($diagnosis) {
                $where->where('primary_diagnosis', 'ilike', '%'.$diagnosis.'%')
                    ->orWhere('secondary_diagnosis', 'ilike', '%'.$diagnosis.'%')
                    ->orWhere('category', $diagnosis);
            });
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('visit_code', 'ilike', '%'.$search.'%')
                    ->orWhere('patient_name', 'ilike', '%'.$search.'%')
                    ->orWhere('patient_code', 'ilike', '%'.$search.'%')
                    ->orWhere('chief_complaint', 'ilike', '%'.$search.'%');
            });
        }

        $paginator = $query->orderByDesc('visit_date')
            ->orderByDesc('created_at')
            ->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthVisit $visit) => $this->visitPayload($visit));

        return $paginator;
    }

    public function createVisit(string $tenantId, array $data, User $actor): array
    {
        $patientType = $data['patient_type'];
        $identifier = $data['patient_id'] ?? $data['patient_code'] ?? null;
        $snapshot = $this->patientSnapshot($tenantId, $patientType, $identifier);

        $referredById = $data['referred_by'] ?? null;
        $referredByName = $data['referred_by_name'] ?? null;
        if ($referredById) {
            $referredBy = $this->findTenantUser($tenantId, $referredById, 'referred_by');
            $referredByName = $referredByName ?: $this->healthDisplayName($referredBy);
        }
        $attendedBy = $data['attended_by'] ?? null;
        if ($attendedBy) {
            $this->findTenantUser($tenantId, $attendedBy, 'attended_by');
        }

        $heightCm = isset($data['height_cm']) ? (float) $data['height_cm'] : null;
        $weightKg = isset($data['weight_kg']) ? (float) $data['weight_kg'] : null;

        $visit = HealthVisit::create([
            'tenant_id' => $tenantId,
            'visit_code' => $this->nextNumber(HealthVisit::class, $tenantId, 'visit_code', 'VIS-'),
            'visit_date' => ! empty($data['visit_date']) ? Carbon::parse($data['visit_date'])->toDateString() : now()->toDateString(),
            'visit_time' => $this->normalizeHealthTime($data['visit_time'] ?? null) ?? now()->format('H:i'),
            'patient_type' => $snapshot['patient_type'],
            'patient_id' => $snapshot['patient_id'],
            'patient_code' => $snapshot['patient_code'],
            'patient_name' => $snapshot['patient_name'],
            'patient_photo_url' => $snapshot['patient_photo_url'],
            'patient_gender' => $snapshot['patient_gender'],
            'patient_dob' => $snapshot['patient_dob'],
            'blood_group' => $snapshot['blood_group'],
            'known_allergies' => $snapshot['known_allergies'],
            'chronic_conditions' => $snapshot['chronic_conditions'],
            'school_class_id' => $snapshot['school_class_id'],
            'class_name' => $snapshot['class_name'],
            'school_section_id' => $snapshot['school_section_id'],
            'section_name' => $snapshot['section_name'],
            'department' => $snapshot['department'],
            'designation' => $snapshot['designation'],
            'visit_type' => $data['visit_type'],
            'referred_by' => $referredById,
            'referred_by_name' => $referredByName,
            'chief_complaint' => $data['chief_complaint'],
            'symptom_duration' => $data['symptom_duration'] ?? null,
            'temperature' => $data['temperature'] ?? null,
            'temperature_unit' => $data['temperature_unit'] ?? 'C',
            'bp_systolic' => $data['bp_systolic'] ?? null,
            'bp_diastolic' => $data['bp_diastolic'] ?? null,
            'pulse_rate' => $data['pulse_rate'] ?? null,
            'respiratory_rate' => $data['respiratory_rate'] ?? null,
            'oxygen_saturation' => $data['oxygen_saturation'] ?? null,
            'blood_glucose' => $data['blood_glucose'] ?? null,
            'weight_kg' => $weightKg,
            'height_cm' => $heightCm,
            'bmi' => $this->calculateBmiValue($heightCm, $weightKg),
            'status' => 'active',
            'attended_by' => $attendedBy,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        if (! empty($data['add_to_queue'])) {
            $this->enqueueVisit($tenantId, $visit->id, [
                'priority' => $data['priority'] ?? null,
            ], $actor);
        }

        return $this->visitPayload($visit->fresh(), true);
    }

    public function showVisit(string $tenantId, string $id): array
    {
        return $this->visitPayload($this->findHealthVisit($tenantId, $id), true);
    }

    public function updateVisit(string $tenantId, string $id, array $data, User $actor): array
    {
        $visit = $this->findHealthVisit($tenantId, $id);

        foreach ([
            'chief_complaint', 'symptom_duration', 'temperature', 'temperature_unit',
            'bp_systolic', 'bp_diastolic', 'pulse_rate', 'respiratory_rate',
            'oxygen_saturation', 'blood_glucose', 'notes',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $visit->{$field} = $data[$field];
            }
        }
        if (array_key_exists('visit_date', $data) && $data['visit_date'] !== null) {
            $visit->visit_date = Carbon::parse($data['visit_date'])->toDateString();
        }
        if (array_key_exists('visit_time', $data)) {
            $visit->visit_time = $this->normalizeHealthTime($data['visit_time']);
        }
        if (array_key_exists('visit_type', $data) && $data['visit_type'] !== null) {
            $visit->visit_type = $data['visit_type'];
        }
        if (array_key_exists('referred_by', $data) || array_key_exists('referred_by_name', $data)) {
            $referredById = array_key_exists('referred_by', $data) ? $data['referred_by'] : $visit->referred_by;
            $referredByName = array_key_exists('referred_by_name', $data) ? $data['referred_by_name'] : $visit->referred_by_name;
            if ($referredById) {
                $referredBy = $this->findTenantUser($tenantId, $referredById, 'referred_by');
                $referredByName = $referredByName ?: $this->healthDisplayName($referredBy);
            }
            $visit->referred_by = $referredById;
            $visit->referred_by_name = $referredByName;
        }
        if (array_key_exists('weight_kg', $data)) {
            $visit->weight_kg = $data['weight_kg'];
        }
        if (array_key_exists('height_cm', $data)) {
            $visit->height_cm = $data['height_cm'];
        }
        if (array_key_exists('weight_kg', $data) || array_key_exists('height_cm', $data)) {
            $visit->bmi = $this->calculateBmiValue($visit->height_cm, $visit->weight_kg);
        }
        $visit->updated_by = $actor->id;
        $visit->save();

        return $this->visitPayload($visit->fresh(), true);
    }

    public function updateVisitStatus(string $tenantId, string $id, array $data, User $actor): array
    {
        $visit = $this->findHealthVisit($tenantId, $id);
        $status = $data['status'];
        if (! array_key_exists($status, HealthVisit::STATUSES)) {
            $this->fail('status', 'Invalid visit status selected.');
        }
        $visit->status = $status;
        if (array_key_exists('notes', $data)) {
            $visit->notes = $data['notes'];
        }
        if ($status === 'active') {
            $visit->completed_at = null;
        } else {
            $visit->completed_at = $visit->completed_at ?: now();
        }
        $visit->updated_by = $actor->id;
        $visit->save();

        if (in_array($status, ['completed', 'referred_out', 'emergency_transport'], true)) {
            $queue = HealthVisitQueue::where('tenant_id', $tenantId)
                ->where('visit_id', $visit->id)
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->first();
            if ($queue) {
                $queue->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                ]);
            }
        }

        return $this->visitPayload($visit->fresh(), true);
    }

    // ===== Patient Visit History & Pattern Detection =====

    public function patientHistory(string $tenantId, string $patientType, string $identifier, array $filters = [], int $perPage = 25): array
    {
        $snapshot = $this->patientSnapshot($tenantId, $patientType, $identifier);

        $baseQuery = fn () => HealthVisit::where('tenant_id', $tenantId)
            ->where('patient_type', $snapshot['patient_type'])
            ->where('patient_id', $snapshot['patient_id']);

        $allVisits = $baseQuery()->with('diagnosis')->orderBy('visit_date')->orderBy('created_at')->get();
        $chronological = $allVisits->filter(fn (HealthVisit $visit) => $visit->visit_date !== null)
            ->sortBy(fn (HealthVisit $visit) => $visit->visit_date->timestamp)
            ->values();

        $threshold30 = now()->subDays(29)->startOfDay();
        $threshold90 = now()->subDays(89)->startOfDay();
        $last30 = $chronological->filter(fn (HealthVisit $visit) => $visit->visit_date->gte($threshold30))->count();
        $last90 = $chronological->filter(fn (HealthVisit $visit) => $visit->visit_date->gte($threshold90))->count();
        $frequent = $last30 >= 3 || $last90 >= 5;

        $topDiagnoses = $allVisits
            ->map(fn (HealthVisit $visit) => $visit->diagnosis?->primary_diagnosis)
            ->filter()
            ->countBy()
            ->sortDesc()
            ->take(5)
            ->map(fn ($count, $name) => ['diagnosis' => $name, 'count' => $count])
            ->values()
            ->all();
        $topCategories = $allVisits
            ->map(fn (HealthVisit $visit) => $visit->diagnosis?->category)
            ->filter()
            ->countBy()
            ->sortDesc()
            ->map(fn ($count, $category) => [
                'category' => $category,
                'label' => HealthDiagnosis::CATEGORIES[$category] ?? $category,
                'count' => $count,
            ])
            ->values()
            ->all();

        $query = $baseQuery()->with(['queueEntry', 'diagnosis', 'treatment']);
        if (! empty($filters['date_from'])) {
            $query->whereDate('visit_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('visit_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['visit_type'])) {
            $query->where('visit_type', $filters['visit_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['diagnosis'])) {
            $diagnosis = $filters['diagnosis'];
            $query->whereHas('diagnosis', function ($where) use ($diagnosis) {
                $where->where('primary_diagnosis', 'ilike', '%'.$diagnosis.'%')
                    ->orWhere('secondary_diagnosis', 'ilike', '%'.$diagnosis.'%')
                    ->orWhere('category', $diagnosis);
            });
        }
        $order = strtolower((string) ($filters['order'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
        $paginator = $query->orderBy('visit_date', $order)
            ->orderBy('created_at', $order)
            ->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthVisit $visit) => $this->visitPayload($visit));

        return [
            'patient' => $snapshot,
            'pattern' => [
                'total_visits' => $allVisits->count(),
                'visits_last_30_days' => $last30,
                'visits_last_90_days' => $last90,
                'frequent_visitor' => $frequent,
                'frequency_label' => $frequent ? 'Frequent Visitor' : 'Regular',
                'frequent_thresholds' => ['last_30_days' => 3, 'last_90_days' => 5],
                'first_visit_date' => $chronological->first()?->visit_date?->format('Y-m-d'),
                'last_visit_date' => $chronological->last()?->visit_date?->format('Y-m-d'),
                'top_diagnoses' => $topDiagnoses,
                'top_diagnosis_categories' => $topCategories,
            ],
            'visits' => $paginator,
        ];
    }

    // ===== Visit Queue =====

    public function queuePayload(HealthVisitQueue $queue): array
    {
        $queue->loadMissing('visit');
        $data = $queue->toArray();
        $data['priority_label'] = HealthVisitQueue::PRIORITIES[$queue->priority] ?? $queue->priority;
        $data['status_label'] = HealthVisitQueue::STATUSES[$queue->status] ?? $queue->status;
        $data['patient_name'] = $queue->visit?->patient_name;
        $data['patient_type'] = $queue->visit?->patient_type;
        $data['patient_code'] = $queue->visit?->patient_code;
        $data['visit_code'] = $queue->visit?->visit_code;
        $data['visit_type'] = $queue->visit?->visit_type;
        $data['visit_status'] = $queue->visit?->status;
        $data['token_label'] = '#'.str_pad((string) $queue->token_number, 3, '0', STR_PAD_LEFT);
        $data['is_emergency'] = $queue->priority === 'emergency';
        $data['waited_minutes'] = $queue->queued_at
            ? max(0, (int) round($queue->queued_at->diffInMinutes(now())))
            : null;
        $data['is_waiting'] = $queue->status === 'waiting';
        $data['is_active'] = in_array($queue->status, ['waiting', 'called', 'in_progress'], true);
        $data['can_call'] = $queue->status === 'waiting';
        $data['can_start'] = in_array($queue->status, ['waiting', 'called'], true);
        $data['can_complete'] = in_array($queue->status, ['called', 'in_progress'], true);
        $data['can_cancel'] = in_array($queue->status, ['waiting', 'called'], true);

        return $data;
    }

    public function listQueue(string $tenantId, array $filters = []): array
    {
        $date = ! empty($filters['date'])
            ? Carbon::parse($filters['date'])->toDateString()
            : now()->toDateString();

        $query = HealthVisitQueue::where('tenant_id', $tenantId)
            ->whereDate('queue_date', $date)
            ->with('visit');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['priority'])) {
            $query->where('priority', $filters['priority']);
        }
        $queues = $query->orderByRaw("CASE priority WHEN 'emergency' THEN 0 WHEN 'urgent' THEN 1 ELSE 2 END")
            ->orderBy('token_number')
            ->get();

        $allDayQueues = HealthVisitQueue::where('tenant_id', $tenantId)
            ->whereDate('queue_date', $date)
            ->get();
        $completedWaits = $allDayQueues
            ->filter(fn (HealthVisitQueue $queue) => $queue->started_at !== null && $queue->queued_at !== null)
            ->map(fn (HealthVisitQueue $queue) => max(0, (int) round($queue->queued_at->diffInMinutes($queue->started_at))))
            ->values();
        $avgMinutes = ! empty($filters['avg_minutes'])
            ? max(1, (int) $filters['avg_minutes'])
            : ($completedWaits->isNotEmpty() ? max(1, (int) round($completedWaits->avg())) : 10);

        $inProgress = $allDayQueues->where('status', 'in_progress')->count();
        $slot = $inProgress;
        $payloads = [];
        foreach ($queues as $queue) {
            if ($queue->status === 'waiting') {
                if ($queue->priority === 'emergency') {
                    $queue->estimated_wait_minutes = 0;
                } else {
                    $queue->estimated_wait_minutes = $slot * $avgMinutes;
                    $slot++;
                }
            } elseif (in_array($queue->status, ['called', 'in_progress'], true)) {
                $queue->estimated_wait_minutes = 0;
            }
            $payloads[] = $this->queuePayload($queue);
        }

        return [
            'date' => $date,
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total' => $allDayQueues->count(),
                'waiting' => $allDayQueues->where('status', 'waiting')->count(),
                'called' => $allDayQueues->where('status', 'called')->count(),
                'in_progress' => $allDayQueues->where('status', 'in_progress')->count(),
                'completed' => $allDayQueues->where('status', 'completed')->count(),
                'cancelled' => $allDayQueues->where('status', 'cancelled')->count(),
                'emergency_waiting' => $allDayQueues->where('status', 'waiting')->where('priority', 'emergency')->count(),
                'average_wait_minutes' => $avgMinutes,
            ],
            'queue' => $payloads,
        ];
    }

    public function enqueueVisit(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findHealthVisit($tenantId, $visitId);
        if (HealthVisitQueue::where('tenant_id', $tenantId)->where('visit_id', $visit->id)->exists()) {
            $this->fail('visit_id', 'This visit is already in the queue.');
        }
        if ($visit->status !== 'active') {
            $this->fail('visit_id', 'Only active visits can be added to the queue.');
        }

        $date = ! empty($data['queue_date'])
            ? Carbon::parse($data['queue_date'])->toDateString()
            : now()->toDateString();

        $priority = $data['priority'] ?? null;
        if ($priority === null || ! array_key_exists($priority, HealthVisitQueue::PRIORITIES)) {
            $priority = match ($visit->visit_type) {
                'emergency' => 'emergency',
                'referred' => 'urgent',
                default => 'normal',
            };
        }

        $tokenNumber = ((int) HealthVisitQueue::where('tenant_id', $tenantId)
            ->whereDate('queue_date', $date)
            ->max('token_number')) + 1;
        $tokenCode = 'TKN-'.Carbon::parse($date)->format('Ymd').'-'.str_pad((string) $tokenNumber, 3, '0', STR_PAD_LEFT);

        $activeAhead = HealthVisitQueue::where('tenant_id', $tenantId)
            ->whereDate('queue_date', $date)
            ->whereIn('status', ['waiting', 'in_progress'])
            ->where('priority', '!=', 'emergency')
            ->count();

        $queue = HealthVisitQueue::create([
            'tenant_id' => $tenantId,
            'visit_id' => $visit->id,
            'queue_date' => $date,
            'token_number' => $tokenNumber,
            'token_code' => $tokenCode,
            'priority' => $priority,
            'status' => 'waiting',
            'queued_at' => now(),
            'estimated_wait_minutes' => $priority === 'emergency' ? 0 : $activeAhead * 10,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        return $this->queuePayload($queue->fresh());
    }

    public function callQueue(string $tenantId, string $queueId, User $actor): array
    {
        $queue = $this->findHealthQueue($tenantId, $queueId);
        if ($queue->status !== 'waiting') {
            $this->fail('status', 'Only waiting tokens can be called.');
        }
        $queue->status = 'called';
        $queue->called_at = now();
        $queue->save();

        return $this->queuePayload($queue->fresh());
    }

    public function startQueue(string $tenantId, string $queueId, User $actor): array
    {
        $queue = $this->findHealthQueue($tenantId, $queueId);
        if (! in_array($queue->status, ['waiting', 'called'], true)) {
            $this->fail('status', 'Only waiting or called tokens can be started.');
        }
        $queue->status = 'in_progress';
        $queue->called_at = $queue->called_at ?: now();
        $queue->started_at = now();
        $queue->save();

        $visit = $queue->visit;
        if ($visit && ! $visit->attended_by) {
            $visit->update(['attended_by' => $actor->id, 'updated_by' => $actor->id]);
        }

        return $this->queuePayload($queue->fresh());
    }

    public function completeQueue(string $tenantId, string $queueId, User $actor): array
    {
        $queue = $this->findHealthQueue($tenantId, $queueId);
        if (! in_array($queue->status, ['called', 'in_progress'], true)) {
            $this->fail('status', 'Only called or in-progress tokens can be completed.');
        }
        $queue->status = 'completed';
        $queue->completed_at = now();
        if (! $queue->started_at) {
            $queue->started_at = $queue->called_at ?: now();
        }
        $queue->save();

        $visit = $queue->visit;
        if ($visit && $visit->status === 'active') {
            $visit->update([
                'status' => 'completed',
                'completed_at' => now(),
                'updated_by' => $actor->id,
            ]);
        }

        return $this->queuePayload($queue->fresh());
    }

    public function cancelQueue(string $tenantId, string $queueId, array $data, User $actor): array
    {
        $queue = $this->findHealthQueue($tenantId, $queueId);
        if (! in_array($queue->status, ['waiting', 'called'], true)) {
            $this->fail('status', 'Only waiting or called tokens can be cancelled.');
        }
        $queue->status = 'cancelled';
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason !== '') {
            $queue->notes = trim(($queue->notes ? $queue->notes."\n" : '').'Cancelled: '.$reason);
        }
        $queue->save();

        return $this->queuePayload($queue->fresh());
    }

    // ===== Diagnosis =====

    public function diagnosisPayload(HealthDiagnosis $diagnosis): array
    {
        $diagnosis->loadMissing('diagnoser');
        $data = $diagnosis->toArray();
        $data['category_label'] = HealthDiagnosis::CATEGORIES[$diagnosis->category] ?? $diagnosis->category;
        $data['severity_label'] = HealthDiagnosis::SEVERITIES[$diagnosis->severity] ?? $diagnosis->severity;
        $data['requires_referral'] = in_array($diagnosis->severity, ['severe', 'critical'], true);
        $data['requires_emergency_transfer'] = $diagnosis->severity === 'critical';
        $data['diagnosed_by_name'] = $this->healthDisplayName($diagnosis->diagnoser);

        return $data;
    }

    public function getDiagnosis(string $tenantId, string $visitId): ?array
    {
        $visit = $this->findHealthVisit($tenantId, $visitId);
        $diagnosis = HealthDiagnosis::where('tenant_id', $tenantId)->where('visit_id', $visit->id)->first();

        return $diagnosis ? $this->diagnosisPayload($diagnosis) : null;
    }

    public function saveDiagnosis(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findHealthVisit($tenantId, $visitId);
        $diagnosis = HealthDiagnosis::where('tenant_id', $tenantId)->where('visit_id', $visit->id)->first();
        $payload = [
            'tenant_id' => $tenantId,
            'visit_id' => $visit->id,
            'primary_diagnosis' => $data['primary_diagnosis'],
            'icd_code' => $data['icd_code'] ?? null,
            'secondary_diagnosis' => $data['secondary_diagnosis'] ?? null,
            'category' => $data['category'],
            'severity' => $data['severity'] ?? 'mild',
            'clinical_notes' => $data['clinical_notes'] ?? null,
            'differential_diagnosis' => $data['differential_diagnosis'] ?? null,
            'diagnosed_by' => $actor->id,
        ];

        if ($diagnosis) {
            $diagnosis->update($payload);
        } else {
            $diagnosis = HealthDiagnosis::create($payload);
        }

        return $this->diagnosisPayload($diagnosis->fresh());
    }

    // ===== Treatment =====

    public function canPerformInjection(User $user): bool
    {
        if (in_array($user->user_type, ['super_admin', 'tenant_admin', 'admin'], true)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'super_admin',
            'tenant_admin',
            'school_admin',
            'principal',
            'vice_principal',
            'admin',
            'school_nurse',
            'nurse',
            'medical_officer',
            'doctor',
            'visiting_doctor',
            'first_aid_officer',
        ]);
    }

    public function treatmentPayload(HealthTreatment $treatment): array
    {
        $treatment->loadMissing('treater');
        $data = $treatment->toArray();
        $data['treatment_type_label'] = HealthTreatment::TYPES[$treatment->treatment_type] ?? $treatment->treatment_type;
        $data['procedure_label'] = $treatment->procedure_type
            ? (HealthTreatment::PROCEDURES[$treatment->procedure_type] ?? $treatment->procedure_type)
            : null;
        $data['treated_by_name'] = $this->healthDisplayName($treatment->treater);
        $data['is_injection'] = $treatment->procedure_type === 'injection';

        return $data;
    }

    public function getTreatment(string $tenantId, string $visitId): ?array
    {
        $visit = $this->findHealthVisit($tenantId, $visitId);
        $treatment = HealthTreatment::where('tenant_id', $tenantId)->where('visit_id', $visit->id)->first();

        return $treatment ? $this->treatmentPayload($treatment) : null;
    }

    public function saveTreatment(string $tenantId, string $visitId, array $data, User $actor): array
    {
        $visit = $this->findHealthVisit($tenantId, $visitId);
        $treatment = HealthTreatment::where('tenant_id', $tenantId)->where('visit_id', $visit->id)->first();

        if (($data['procedure_type'] ?? null) === 'injection' && ! $this->canPerformInjection($actor)) {
            $this->fail('procedure_type', 'You do not have permission to record injection procedures.');
        }

        $followUpRequired = array_key_exists('follow_up_required', $data)
            ? (bool) $data['follow_up_required']
            : (bool) ($treatment?->follow_up_required ?? false);
        $followUpDate = array_key_exists('follow_up_date', $data)
            ? $data['follow_up_date']
            : $treatment?->follow_up_date?->format('Y-m-d');
        if ($followUpRequired && empty($followUpDate)) {
            $this->fail('follow_up_date', 'Follow-up date is required when follow-up is needed.');
        }

        $payload = [
            'tenant_id' => $tenantId,
            'visit_id' => $visit->id,
            'treatment_plan' => $data['treatment_plan'] ?? null,
            'treatment_type' => $data['treatment_type'],
            'procedure_type' => $data['procedure_type'] ?? null,
            'procedure_name' => $data['procedure_name'] ?? null,
            'treatment_notes' => $data['treatment_notes'] ?? null,
            'response_to_treatment' => $data['response_to_treatment'] ?? null,
            'follow_up_required' => $followUpRequired,
            'follow_up_date' => $followUpRequired ? $followUpDate : ($followUpDate ?: null),
            'rest_duration_minutes' => $data['rest_duration_minutes'] ?? null,
            'treated_by' => $actor->id,
        ];

        if ($treatment) {
            $treatment->update($payload);
        } else {
            $treatment = HealthTreatment::create($payload);
        }

        return $this->treatmentPayload($treatment->fresh());
    }
}
