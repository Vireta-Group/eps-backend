<?php

namespace App\Services\Health;

use App\Models\HealthVaccinationCampaign;
use App\Models\Student;
use App\Models\VaccinationRecord;
use App\Services\Health\Concerns\HealthProfileHelpers;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Support\Str;

class HealthVaccinationService
{
    use HealthProfileHelpers;

    public const STANDARD_SCHEDULE = [
        [
            'code' => 'bcg', 'vaccine_name' => 'BCG', 'age_label' => 'At birth', 'match' => ['bcg'],
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 0],
            ],
        ],
        [
            'code' => 'hepatitis_b', 'vaccine_name' => 'Hepatitis B', 'age_label' => 'Birth, 6 weeks, 14 weeks', 'match' => ['hepatitis b', 'hep b', 'hbv'],
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 0],
                ['dose_number' => '2nd', 'age_days' => 42],
                ['dose_number' => '3rd', 'age_days' => 98],
            ],
        ],
        [
            'code' => 'polio', 'vaccine_name' => 'Polio (OPV, IPV)', 'age_label' => 'Birth, 6, 10, 14 weeks', 'match' => ['polio', 'opv', 'ipv'],
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 0],
                ['dose_number' => '2nd', 'age_days' => 42],
                ['dose_number' => '3rd', 'age_days' => 70],
                ['dose_number' => '4th', 'age_days' => 98],
            ],
        ],
        [
            'code' => 'dpt', 'vaccine_name' => 'DPT', 'age_label' => '6, 10, 14 weeks and 18 months booster', 'match' => ['dpt', 'dtp'],
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 42],
                ['dose_number' => '2nd', 'age_days' => 70],
                ['dose_number' => '3rd', 'age_days' => 98],
                ['dose_number' => 'Booster', 'age_days' => 548],
            ],
        ],
        [
            'code' => 'measles_rubella', 'vaccine_name' => 'Measles-Rubella', 'age_label' => '9 months and 15 months', 'match' => ['measles', 'rubella', 'mr'],
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 274],
                ['dose_number' => '2nd', 'age_days' => 456],
            ],
        ],
        [
            'code' => 'pneumococcal', 'vaccine_name' => 'Pneumococcal', 'age_label' => '6, 10, 14 weeks', 'match' => ['pneumococcal', 'pcv'],
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 42],
                ['dose_number' => '2nd', 'age_days' => 70],
                ['dose_number' => '3rd', 'age_days' => 98],
            ],
        ],
        [
            'code' => 'rotavirus', 'vaccine_name' => 'Rotavirus', 'age_label' => '6, 10, 14 weeks', 'match' => ['rotavirus', 'rota'],
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 42],
                ['dose_number' => '2nd', 'age_days' => 70],
                ['dose_number' => '3rd', 'age_days' => 98],
            ],
        ],
        [
            'code' => 'hpv', 'vaccine_name' => 'HPV (Girls)', 'age_label' => '10 years (girls)', 'match' => ['hpv'], 'girls_only' => true,
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 3650],
                ['dose_number' => '2nd', 'age_days' => 3833],
            ],
        ],
        [
            'code' => 'covid', 'vaccine_name' => 'COVID-19', 'age_label' => '5 years and above', 'match' => ['covid'],
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 1826],
                ['dose_number' => '2nd', 'age_days' => 1854],
            ],
        ],
        [
            'code' => 'typhoid', 'vaccine_name' => 'Typhoid', 'age_label' => '2 years and above', 'match' => ['typhoid'],
            'doses' => [
                ['dose_number' => '1st', 'age_days' => 730],
            ],
        ],
        [
            'code' => 'influenza', 'vaccine_name' => 'Influenza (Annual)', 'age_label' => 'Annual from 6 months', 'match' => ['influenza', 'flu'], 'annual' => true,
            'doses' => [
                ['dose_number' => 'Annual', 'age_days' => 182],
            ],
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
            'standard_schedule' => $this->standardSchedule(),
            'dose_numbers' => ['1st', '2nd', '3rd', '4th', 'Booster', 'Annual'],
            'given_by_types' => ['doctor' => 'Doctor', 'nurse' => 'Nurse', 'health_worker' => 'Health Worker', 'other' => 'Other'],
            'location_types' => ['hospital' => 'Hospital', 'school' => 'School', 'home' => 'Home', 'clinic' => 'Clinic', 'other' => 'Other'],
            'campaign_types' => HealthVaccinationCampaign::CAMPAIGN_TYPES,
            'target_groups' => HealthVaccinationCampaign::TARGET_GROUPS,
            'organizer_types' => HealthVaccinationCampaign::ORGANIZER_TYPES,
            'campaign_statuses' => HealthVaccinationCampaign::STATUSES,
            'vaccine_statuses' => [
                'given' => 'Given',
                'due' => 'Due',
                'missed' => 'Missed / Overdue',
                'upcoming' => 'Upcoming',
                'not_applicable' => 'Not Applicable',
            ],
        ];
    }

    public function standardSchedule(): array
    {
        return collect(self::STANDARD_SCHEDULE)->map(fn (array $item) => [
            'code' => $item['code'],
            'vaccine_name' => $item['vaccine_name'],
            'age_label' => $item['age_label'],
            'annual' => (bool) ($item['annual'] ?? false),
            'girls_only' => (bool) ($item['girls_only'] ?? false),
            'doses' => collect($item['doses'])->map(fn (array $dose) => [
                'dose_number' => $dose['dose_number'],
                'age_days' => $dose['age_days'],
                'due_age_label' => $this->ageDaysLabel($dose['age_days']),
            ])->all(),
        ])->all();
    }

    protected function ageDaysLabel(int $days): string
    {
        if ($days <= 0) {
            return 'At birth';
        }
        if ($days < 60) {
            return (int) round($days / 7).' weeks';
        }
        if ($days < 730) {
            return (int) round($days / 30.4375).' months';
        }

        return (int) round($days / 365.25).' years';
    }

    protected function findRecord(string $tenantId, string $id): VaccinationRecord
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $record = VaccinationRecord::where('tenant_id', $tenantId)->find($id);
        if (! $record) {
            abort(404);
        }

        return $record;
    }

    protected function findCampaign(string $tenantId, string $id): HealthVaccinationCampaign
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $campaign = HealthVaccinationCampaign::where('tenant_id', $tenantId)->find($id);
        if (! $campaign) {
            abort(404);
        }

        return $campaign;
    }

    protected function resolveVaccineCode(array $data): array
    {
        $code = trim((string) ($data['vaccine_code'] ?? ''));
        $name = trim((string) ($data['vaccine_name'] ?? ''));
        if ($code !== '') {
            foreach (self::STANDARD_SCHEDULE as $item) {
                if ($item['code'] === $code) {
                    return ['vaccine_code' => $item['code'], 'vaccine_name' => $name !== '' ? $name : $item['vaccine_name']];
                }
            }
        }
        $lower = Str::lower($name);
        foreach (self::STANDARD_SCHEDULE as $item) {
            if ($lower !== '' && Str::contains($lower, $item['match'])) {
                return ['vaccine_code' => $item['code'], 'vaccine_name' => $name !== '' ? $name : $item['vaccine_name']];
            }
        }

        return ['vaccine_code' => $code !== '' ? $code : null, 'vaccine_name' => $name];
    }

    protected function recordMatchesSchedule(VaccinationRecord $record, array $schedule): bool
    {
        if ($record->vaccine_code && $record->vaccine_code === $schedule['code']) {
            return true;
        }
        $name = Str::lower((string) $record->vaccine_name);
        foreach ($schedule['match'] as $term) {
            if (Str::contains($name, $term)) {
                return true;
            }
        }

        return false;
    }

    protected function doseRecordsFor($records, array $schedule): array
    {
        $matching = collect($records)->filter(fn ($record) => $this->recordMatchesSchedule($record, $schedule))
            ->sortBy(fn ($record) => $record->vaccination_date?->timestamp ?? 0)
            ->values();
        $doseCount = count($schedule['doses']);
        $result = [];
        foreach ($schedule['doses'] as $index => $dose) {
            $exact = $matching->first(function ($record) use ($dose, $index) {
                $label = Str::lower(trim((string) $record->dose_number));
                $expected = Str::lower($dose['dose_number']);

                return $label !== '' && ($label === $expected || ($expected === 'annual' && Str::contains($label, 'annual')));
            });
            if (! $exact && $matching->count() > $index) {
                $exact = $matching->get($index);
            }
            $result[$index] = $exact;
        }

        return [$result, $matching, $doseCount];
    }

    protected function evaluateVaccineForStudent(Student $student, array $schedule, array $records): array
    {
        $today = now()->startOfDay();
        $doseStatuses = [];
        $doseRecords = [];
        $isGirlsOnly = (bool) ($schedule['girls_only'] ?? false);
        if ($isGirlsOnly && strtolower((string) $student->gender) !== 'female') {
            foreach ($schedule['doses'] as $dose) {
                $doseStatuses[] = [
                    'dose_number' => $dose['dose_number'],
                    'status' => 'not_applicable',
                    'due_date' => null,
                    'given_date' => null,
                    'record_id' => null,
                    'verified' => false,
                ];
            }

            return [
                'code' => $schedule['code'],
                'vaccine_name' => $schedule['vaccine_name'],
                'age_label' => $schedule['age_label'],
                'status' => 'not_applicable',
                'given_count' => 0,
                'total_doses' => count($schedule['doses']),
                'doses' => $doseStatuses,
                'next_due_date' => null,
                'is_missed' => false,
                'needs_reminder' => false,
            ];
        }
        [$matchedByDose, $matching] = $this->doseRecordsFor($records, $schedule);
        $dob = $student->date_of_birth ? $student->date_of_birth->copy()->startOfDay() : null;
        $vaccineRecords = $matching->all();

        foreach ($schedule['doses'] as $index => $dose) {
            $record = $matchedByDose[$index] ?? null;
            if ($record) {
                $doseStatuses[] = [
                    'dose_number' => $dose['dose_number'],
                    'status' => 'given',
                    'due_date' => null,
                    'given_date' => $record->vaccination_date?->format('Y-m-d'),
                    'record_id' => $record->id,
                    'verified' => (bool) $record->verified,
                ];
                continue;
            }
            if (! $dob) {
                $doseStatuses[] = [
                    'dose_number' => $dose['dose_number'],
                    'status' => 'upcoming',
                    'due_date' => null,
                    'given_date' => null,
                    'record_id' => null,
                    'verified' => false,
                ];
                continue;
            }
            if (! empty($schedule['annual'])) {
                $latest = $vaccineRecords ? collect($vaccineRecords)->sortByDesc(fn ($r) => $r->vaccination_date?->timestamp ?? 0)->first() : null;
                $dueDate = $latest?->vaccination_date ? $latest->vaccination_date->copy()->addYear() : $dob->copy()->addMonths(6);
                if ($latest && $latest->vaccination_date && $latest->vaccination_date->greaterThanOrEqualTo($today->copy()->subYear())) {
                    $doseStatuses[] = [
                        'dose_number' => $dose['dose_number'],
                        'status' => 'given',
                        'due_date' => $dueDate->format('Y-m-d'),
                        'given_date' => $latest->vaccination_date->format('Y-m-d'),
                        'record_id' => $latest->id,
                        'verified' => (bool) $latest->verified,
                    ];
                    continue;
                }
                $dueStatus = $this->dueDateStatus($dueDate, $today);
                $doseStatuses[] = [
                    'dose_number' => $dose['dose_number'],
                    'status' => $dueStatus,
                    'due_date' => $dueDate->format('Y-m-d'),
                    'given_date' => $latest?->vaccination_date?->format('Y-m-d'),
                    'record_id' => $latest?->id,
                    'verified' => (bool) $latest?->verified,
                ];
                continue;
            }
            $dueDate = $dob->copy()->addDays((int) $dose['age_days']);
            $doseStatuses[] = [
                'dose_number' => $dose['dose_number'],
                'status' => $this->dueDateStatus($dueDate, $today),
                'due_date' => $dueDate->format('Y-m-d'),
                'given_date' => null,
                'record_id' => null,
                'verified' => false,
            ];
        }

        $statuses = array_column($doseStatuses, 'status');
        $total = count($doseStatuses);
        $givenCount = count(array_filter($statuses, fn ($s) => $s === 'given'));
        $missed = in_array('missed', $statuses, true);
        $due = in_array('due', $statuses, true);
        if ($givenCount === $total && $total > 0) {
            $status = 'given';
        } elseif ($missed) {
            $status = 'missed';
        } elseif ($due) {
            $status = 'due';
        } else {
            $status = 'upcoming';
        }
        $nextDue = collect($doseStatuses)
            ->filter(fn ($dose) => in_array($dose['status'], ['due', 'missed', 'upcoming'], true) && $dose['due_date'])
            ->sortBy('due_date')
            ->first();

        return [
            'code' => $schedule['code'],
            'vaccine_name' => $schedule['vaccine_name'],
            'age_label' => $schedule['age_label'],
            'status' => $status,
            'given_count' => $givenCount,
            'total_doses' => $total,
            'doses' => $doseStatuses,
            'next_due_date' => $nextDue['due_date'] ?? null,
            'is_missed' => $missed,
            'needs_reminder' => $due || $missed,
        ];
    }

    protected function dueDateStatus(Carbon $dueDate, Carbon $today): string
    {
        $due = $dueDate->copy()->startOfDay();
        if ($due->lt($today->copy()->subDays(7))) {
            return 'missed';
        }
        if ($due->lte($today->copy()->addDays(30))) {
            return 'due';
        }

        return 'upcoming';
    }

    public function studentScheduleStatus(Student $student, ?array $records = null): array
    {
        $records = $records ?? VaccinationRecord::where('tenant_id', $student->tenant_id)
            ->where('student_id', $student->id)
            ->orderBy('vaccination_date')
            ->get()
            ->all();
        $vaccines = [];
        foreach (self::STANDARD_SCHEDULE as $schedule) {
            $vaccines[] = $this->evaluateVaccineForStudent($student, $schedule, (array) $records);
        }
        $dueDoses = [];
        $missedDoses = [];
        $givenDoses = 0;
        $applicableDoses = 0;
        foreach ($vaccines as $vaccine) {
            foreach ($vaccine['doses'] as $dose) {
                if ($dose['status'] === 'not_applicable') {
                    continue;
                }
                $applicableDoses++;
                if ($dose['status'] === 'given') {
                    $givenDoses++;
                } elseif ($dose['status'] === 'due') {
                    $dueDoses[] = [
                        'vaccine_code' => $vaccine['code'],
                        'vaccine_name' => $vaccine['vaccine_name'],
                        'dose_number' => $dose['dose_number'],
                        'due_date' => $dose['due_date'],
                    ];
                } elseif ($dose['status'] === 'missed') {
                    $missedDoses[] = [
                        'vaccine_code' => $vaccine['code'],
                        'vaccine_name' => $vaccine['vaccine_name'],
                        'dose_number' => $dose['dose_number'],
                        'due_date' => $dose['due_date'],
                    ];
                }
            }
        }

        return [
            'student' => $this->healthStudentSummary($student),
            'schedule' => $vaccines,
            'summary' => [
                'total_vaccines' => count($vaccines),
                'applicable_doses' => $applicableDoses,
                'given_doses' => $givenDoses,
                'pending_doses' => max(0, $applicableDoses - $givenDoses - count($missedDoses)),
                'due_doses' => count($dueDoses),
                'missed_doses' => count($missedDoses),
                'coverage_percent' => $applicableDoses > 0 ? round(($givenDoses / $applicableDoses) * 100, 2) : 0.0,
                'next_due_date' => collect(array_merge($dueDoses, $missedDoses))->pluck('due_date')->filter()->sort()->first(),
            ],
            'due_doses' => $dueDoses,
            'missed_doses' => $missedDoses,
        ];
    }

    public function listStudentVaccinations(string $tenantId, ?string $identifier): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $records = VaccinationRecord::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->orderByDesc('vaccination_date')
            ->get();
        $status = $this->studentScheduleStatus($student, $records->all());

        return [
            'student' => $this->healthStudentSummary($student),
            'records' => $records->map(fn (VaccinationRecord $record) => $this->recordPayload($record))->all(),
            'total_records' => $records->count(),
            'verified_records' => $records->where('verified', true)->count(),
            'unverified_records' => $records->where('verified', false)->count(),
            'standard_schedule_status' => $status['schedule'],
            'summary' => $status['summary'],
            'due_doses' => $status['due_doses'],
            'missed_doses' => $status['missed_doses'],
        ];
    }

    public function recordPayload(VaccinationRecord $record): array
    {
        $record->loadMissing(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'campaign']);
        $student = $record->student;
        $dueStatus = null;
        if ($record->next_due_date) {
            $due = $record->next_due_date->copy()->startOfDay();
            if ($due->lt(now()->startOfDay())) {
                $dueStatus = 'missed';
            } elseif ($due->lte(now()->addDays(30))) {
                $dueStatus = 'due';
            } else {
                $dueStatus = 'upcoming';
            }
        }

        return [
            'id' => $record->id,
            'tenant_id' => $record->tenant_id,
            'student_id' => $record->student_id,
            'student' => $student ? $this->healthStudentSummary($student) : null,
            'vaccine_name' => $record->vaccine_name,
            'vaccine_code' => $record->vaccine_code,
            'brand_name' => $record->brand_name,
            'dose_number' => $record->dose_number,
            'vaccination_date' => $record->vaccination_date?->format('Y-m-d'),
            'next_due_date' => $record->next_due_date?->format('Y-m-d'),
            'due_status' => $dueStatus,
            'healthcare_provider' => $record->healthcare_provider,
            'given_by_type' => $record->given_by_type,
            'given_by_name' => $record->given_by_name ?: $record->healthcare_provider,
            'location_type' => $record->location_type,
            'location_name' => $record->location_name,
            'batch_number' => $record->batch_number,
            'certificate_url' => $record->certificate_url,
            'verified' => (bool) $record->verified,
            'verified_by' => $record->verified_by,
            'verified_by_name' => $record->verified_by_name,
            'verified_at' => $record->verified_at?->toIso8601String(),
            'campaign_id' => $record->campaign_id,
            'campaign_name' => $record->campaign?->name,
            'reminder_sent_at' => $record->reminder_sent_at?->toIso8601String(),
            'reminder_result' => $record->reminder_result,
            'notes' => $record->notes,
            'created_by' => $record->created_by,
            'created_at' => $record->created_at?->toIso8601String(),
            'updated_at' => $record->updated_at?->toIso8601String(),
        ];
    }

    public function createRecord(string $tenantId, array $data, $actor): array
    {
        $student = $this->resolveHealthStudent($tenantId, $data['student_id'] ?? null);
        $mapped = $this->resolveVaccineCode($data);
        $campaignId = $data['campaign_id'] ?? null;
        if ($campaignId !== null) {
            $this->findCampaign($tenantId, $campaignId);
        }
        $record = VaccinationRecord::create([
            'tenant_id' => $tenantId,
            'student_id' => $student->id,
            'vaccine_name' => $mapped['vaccine_name'] ?: ($data['vaccine_name'] ?? 'Vaccine'),
            'vaccine_code' => $mapped['vaccine_code'],
            'brand_name' => $data['brand_name'] ?? null,
            'dose_number' => $data['dose_number'] ?? null,
            'vaccination_date' => $data['vaccination_date'] ?? now()->format('Y-m-d'),
            'next_due_date' => $data['next_due_date'] ?? null,
            'healthcare_provider' => $data['healthcare_provider'] ?? ($data['given_by_name'] ?? null),
            'given_by_type' => $data['given_by_type'] ?? null,
            'given_by_name' => $data['given_by_name'] ?? null,
            'location_type' => $data['location_type'] ?? null,
            'location_name' => $data['location_name'] ?? null,
            'batch_number' => $data['batch_number'] ?? null,
            'certificate_url' => $data['certificate_url'] ?? null,
            'verified' => false,
            'campaign_id' => $campaignId,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor?->id,
        ]);

        return $this->recordPayload($record->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'campaign']));
    }

    public function showRecord(string $tenantId, string $id): array
    {
        return $this->recordPayload($this->findRecord($tenantId, $id));
    }

    public function updateRecord(string $tenantId, string $id, array $data, $actor): array
    {
        $record = $this->findRecord($tenantId, $id);
        $fields = [
            'vaccine_name', 'vaccine_code', 'brand_name', 'dose_number', 'vaccination_date', 'next_due_date',
            'healthcare_provider', 'given_by_type', 'given_by_name', 'location_type', 'location_name',
            'batch_number', 'certificate_url', 'campaign_id', 'notes',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $record->{$field} = $data[$field];
            }
        }
        if (array_key_exists('vaccine_name', $data)) {
            $mapped = $this->resolveVaccineCode([
                'vaccine_code' => $data['vaccine_code'] ?? $record->vaccine_code,
                'vaccine_name' => $data['vaccine_name'],
            ]);
            $record->vaccine_code = array_key_exists('vaccine_code', $data) ? $mapped['vaccine_code'] : $record->vaccine_code;
        }
        if (! empty($data['campaign_id'])) {
            $this->findCampaign($tenantId, $data['campaign_id']);
        }
        if (array_key_exists('given_by_name', $data) && ! array_key_exists('healthcare_provider', $data)) {
            $record->healthcare_provider = $data['given_by_name'];
        }
        $record->save();

        return $this->recordPayload($record->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'campaign']));
    }

    public function deleteRecord(string $tenantId, string $id): array
    {
        $record = $this->findRecord($tenantId, $id);
        $payload = $this->recordPayload($record);
        $record->delete();

        return ['deleted' => true, 'record' => $payload];
    }

    public function verifyRecord(string $tenantId, string $id, array $data, $actor): array
    {
        $record = $this->findRecord($tenantId, $id);
        $verified = array_key_exists('verified', $data) ? (bool) $data['verified'] : true;
        $record->verified = $verified;
        $record->verified_by = $verified ? $actor?->id : null;
        $record->verified_by_name = $verified ? $this->healthDisplayName($actor) : null;
        $record->verified_at = $verified ? now() : null;
        if (array_key_exists('notes', $data)) {
            $record->notes = $data['notes'];
        }
        $record->save();

        return $this->recordPayload($record->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'campaign']));
    }

    public function remindRecord(string $tenantId, string $id, $actor): array
    {
        $record = $this->findRecord($tenantId, $id);
        $student = Student::where('tenant_id', $tenantId)->find($record->student_id);
        if (! $student) {
            $this->fail('student', 'Student not found for this vaccination record.');
        }
        $isMissed = $record->next_due_date && $record->next_due_date->copy()->startOfDay()->lt(now()->startOfDay());
        $event = $isMissed ? 'health.vaccination.missed_alert' : 'health.vaccination.due_reminder';
        $variables = $this->healthStudentNotificationVariables($student, [
            'vaccine_name' => $record->vaccine_name,
            'dose_number' => (string) ($record->dose_number ?? ''),
            'due_date' => $record->next_due_date?->format('d M Y') ?? now()->format('d M Y'),
            'missed_days' => $isMissed ? (string) max(1, (int) $record->next_due_date->diffInDays(now())) : '0',
            'message' => $isMissed
                ? 'Vaccination is overdue. Please contact the school health room.'
                : 'Vaccination is due. Please schedule the dose.',
        ]);
        $result = $this->notifyStudentFamily($student, $event, $variables, ['sms']);
        $record->reminder_sent_at = now();
        $record->reminder_result = $result;
        $record->save();

        return [
            'record' => $this->recordPayload($record->fresh(['student.currentAcademic.schoolClass', 'student.currentAcademic.schoolSection', 'campaign'])),
            'event_key' => $event,
            'notification' => $result,
        ];
    }

    public function studentStatus(string $tenantId, ?string $identifier): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);

        return $this->studentScheduleStatus($student);
    }

    public function remindStudent(string $tenantId, ?string $identifier, $actor): array
    {
        $student = $this->resolveHealthStudent($tenantId, $identifier);
        $status = $this->studentScheduleStatus($student);
        $due = $status['due_doses'];
        $missed = $status['missed_doses'];
        if (! $due && ! $missed) {
            $this->fail('student', 'No due or missed vaccinations found for this student.');
        }
        $combined = array_merge($due, $missed);
        $nextDue = collect($combined)->pluck('due_date')->filter()->sort()->first();
        $vaccineNames = collect($combined)->pluck('vaccine_name')->unique()->implode(', ');
        $isMissed = count($missed) > 0;
        $event = $isMissed ? 'health.vaccination.missed_alert' : 'health.vaccination.due_reminder';
        $variables = $this->healthStudentNotificationVariables($student, [
            'vaccine_name' => $vaccineNames,
            'dose_number' => collect($combined)->pluck('dose_number')->unique()->implode(', '),
            'due_date' => $nextDue ? Carbon::parse($nextDue)->format('d M Y') : now()->format('d M Y'),
            'missed_days' => (string) max(0, count($missed)),
            'message' => $isMissed
                ? 'One or more vaccinations are overdue. Please contact the school health room.'
                : 'Vaccinations are due soon. Please schedule them.',
        ]);
        $result = $this->notifyStudentFamily($student, $event, $variables, ['sms']);
        VaccinationRecord::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->whereNotNull('next_due_date')
            ->whereDate('next_due_date', '<=', now()->addDays(30)->format('Y-m-d'))
            ->update([
                'reminder_sent_at' => now(),
                'reminder_result' => json_encode($result),
            ]);

        return [
            'student' => $this->healthStudentSummary($student),
            'event_key' => $event,
            'due_count' => count($due),
            'missed_count' => count($missed),
            'due_doses' => $due,
            'missed_doses' => $missed,
            'notification' => $result,
        ];
    }

    protected function studentsForVaccinationReport(string $tenantId, array $filters = []): array
    {
        $query = Student::where('tenant_id', $tenantId)
            ->with(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $this->applyHealthStudentFilters($query, $filters);
        if (($filters['only_active'] ?? null) !== null ? filter_var($filters['only_active'], FILTER_VALIDATE_BOOLEAN) : true) {
            $query->where('is_active', true);
        }
        $students = $query->orderBy('name_en')->get();
        $result = [];
        foreach ($students as $student) {
            $records = VaccinationRecord::where('tenant_id', $tenantId)
                ->where('student_id', $student->id)
                ->orderBy('vaccination_date')
                ->get();
            $status = $this->studentScheduleStatus($student, $records->all());
            $result[] = ['student' => $student, 'status' => $status, 'records' => $records];
        }

        return $result;
    }

    public function coverageReport(string $tenantId, array $filters = []): array
    {
        $rows = $this->studentsForVaccinationReport($tenantId, $filters);
        $vaccineFilter = $filters['vaccine_code'] ?? null;
        $vaccines = [];
        foreach (self::STANDARD_SCHEDULE as $schedule) {
            if ($vaccineFilter && $schedule['code'] !== $vaccineFilter) {
                continue;
            }
            $applicable = 0;
            $given = 0;
            $due = 0;
            $missed = 0;
            $upcoming = 0;
            foreach ($rows as $row) {
                $item = collect($row['status']['schedule'])->firstWhere('code', $schedule['code']);
                if (! $item || $item['status'] === 'not_applicable') {
                    continue;
                }
                $applicable++;
                if ($item['status'] === 'given') {
                    $given++;
                } elseif ($item['status'] === 'due') {
                    $due++;
                } elseif ($item['status'] === 'missed') {
                    $missed++;
                } else {
                    $upcoming++;
                }
            }
            $vaccines[] = [
                'vaccine_code' => $schedule['code'],
                'vaccine_name' => $schedule['vaccine_name'],
                'applicable_students' => $applicable,
                'given_students' => $given,
                'due_students' => $due,
                'missed_students' => $missed,
                'upcoming_students' => $upcoming,
                'pending_students' => max(0, $applicable - $given),
                'coverage_rate' => $applicable > 0 ? round(($given / $applicable) * 100, 2) : 0.0,
            ];
        }
        $totalDoses = 0;
        $givenDoses = 0;
        foreach ($rows as $row) {
            $totalDoses += (int) $row['status']['summary']['applicable_doses'];
            $givenDoses += (int) $row['status']['summary']['given_doses'];
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'filters' => $filters,
            'total_students' => count($rows),
            'total_applicable_doses' => $totalDoses,
            'total_given_doses' => $givenDoses,
            'overall_coverage_rate' => $totalDoses > 0 ? round(($givenDoses / $totalDoses) * 100, 2) : 0.0,
            'vaccines' => $vaccines,
        ];
    }

    public function pendingReport(string $tenantId, array $filters = []): array
    {
        $rows = $this->studentsForVaccinationReport($tenantId, $filters);
        $vaccineFilter = $filters['vaccine_code'] ?? null;
        $items = [];
        foreach ($rows as $row) {
            $student = $row['status']['student'];
            foreach ($row['status']['schedule'] as $vaccine) {
                if ($vaccineFilter && $vaccine['code'] !== $vaccineFilter) {
                    continue;
                }
                foreach ($vaccine['doses'] as $dose) {
                    if (! in_array($dose['status'], ['due', 'upcoming'], true)) {
                        continue;
                    }
                    $items[] = [
                        'student_id' => $student['id'],
                        'student_code' => $student['student_id'],
                        'student_name' => $student['name'],
                        'class_name' => $student['class_name'],
                        'section_name' => $student['section_name'],
                        'roll_number' => $student['roll_number'],
                        'guardian_mobile' => $student['guardian_mobile'],
                        'vaccine_code' => $vaccine['code'],
                        'vaccine_name' => $vaccine['vaccine_name'],
                        'dose_number' => $dose['dose_number'],
                        'due_date' => $dose['due_date'],
                        'status' => $dose['status'],
                    ];
                }
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'filters' => $filters,
            'total' => count($items),
            'items' => $items,
        ];
    }

    public function overdueReport(string $tenantId, array $filters = []): array
    {
        $rows = $this->studentsForVaccinationReport($tenantId, $filters);
        $vaccineFilter = $filters['vaccine_code'] ?? null;
        $items = [];
        foreach ($rows as $row) {
            $student = $row['status']['student'];
            foreach ($row['status']['schedule'] as $vaccine) {
                if ($vaccineFilter && $vaccine['code'] !== $vaccineFilter) {
                    continue;
                }
                foreach ($vaccine['doses'] as $dose) {
                    if ($dose['status'] !== 'missed') {
                        continue;
                    }
                    $daysOverdue = $dose['due_date'] ? max(0, (int) Carbon::parse($dose['due_date'])->diffInDays(now())) : null;
                    $items[] = [
                        'student_id' => $student['id'],
                        'student_code' => $student['student_id'],
                        'student_name' => $student['name'],
                        'class_name' => $student['class_name'],
                        'section_name' => $student['section_name'],
                        'roll_number' => $student['roll_number'],
                        'guardian_mobile' => $student['guardian_mobile'],
                        'vaccine_code' => $vaccine['code'],
                        'vaccine_name' => $vaccine['vaccine_name'],
                        'dose_number' => $dose['dose_number'],
                        'due_date' => $dose['due_date'],
                        'days_overdue' => $daysOverdue,
                        'status' => 'missed',
                    ];
                }
            }
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'filters' => $filters,
            'total' => count($items),
            'items' => $items,
        ];
    }

    public function byClassReport(string $tenantId, array $filters = []): array
    {
        $rows = $this->studentsForVaccinationReport($tenantId, $filters);
        $classes = [];
        foreach ($rows as $row) {
            $student = $row['status']['student'];
            $className = $student['class_name'] ?: 'Unassigned';
            $sectionName = $student['section_name'] ?: '-';
            if (! isset($classes[$className])) {
                $classes[$className] = [
                    'class_name' => $className,
                    'students' => 0,
                    'applicable_doses' => 0,
                    'given_doses' => 0,
                    'due_doses' => 0,
                    'missed_doses' => 0,
                    'vaccines' => [],
                ];
            }
            $classes[$className]['students']++;
            $classes[$className]['applicable_doses'] += (int) $row['status']['summary']['applicable_doses'];
            $classes[$className]['given_doses'] += (int) $row['status']['summary']['given_doses'];
            $classes[$className]['due_doses'] += (int) $row['status']['summary']['due_doses'];
            $classes[$className]['missed_doses'] += (int) $row['status']['summary']['missed_doses'];
            foreach ($row['status']['schedule'] as $vaccine) {
                if ($vaccine['status'] === 'not_applicable') {
                    continue;
                }
                $code = $vaccine['code'];
                if (! isset($classes[$className]['vaccines'][$code])) {
                    $classes[$className]['vaccines'][$code] = [
                        'vaccine_code' => $code,
                        'vaccine_name' => $vaccine['vaccine_name'],
                        'applicable' => 0,
                        'given' => 0,
                    ];
                }
                $classes[$className]['vaccines'][$code]['applicable']++;
                if ($vaccine['status'] === 'given') {
                    $classes[$className]['vaccines'][$code]['given']++;
                }
            }
        }
        $result = [];
        foreach ($classes as $className => $class) {
            foreach ($class['vaccines'] as $code => $vaccine) {
                $class['vaccines'][$code]['coverage_rate'] = $vaccine['applicable'] > 0
                    ? round(($vaccine['given'] / $vaccine['applicable']) * 100, 2)
                    : 0.0;
            }
            $class['vaccines'] = array_values($class['vaccines']);
            $class['coverage_rate'] = $class['applicable_doses'] > 0
                ? round(($class['given_doses'] / $class['applicable_doses']) * 100, 2)
                : 0.0;
            $result[] = $class;
        }
        usort($result, fn ($a, $b) => strcmp($a['class_name'], $b['class_name']));

        return [
            'generated_at' => now()->toIso8601String(),
            'filters' => $filters,
            'total_classes' => count($result),
            'classes' => $result,
        ];
    }

    public function exportReport(string $tenantId, array $filters = []): array
    {
        $type = $filters['report_type'] ?? 'coverage';
        if ($type === 'pending') {
            $report = $this->pendingReport($tenantId, $filters);
            $headers = ['Student Code', 'Student Name', 'Class', 'Section', 'Roll', 'Guardian Mobile', 'Vaccine', 'Dose', 'Due Date', 'Status'];
            $rows = array_map(fn ($item) => [
                $item['student_code'], $item['student_name'], $item['class_name'], $item['section_name'], $item['roll_number'],
                $item['guardian_mobile'], $item['vaccine_name'], $item['dose_number'], $item['due_date'], $item['status'],
            ], $report['items']);
            $title = 'Pending Vaccination Report';
        } elseif ($type === 'overdue') {
            $report = $this->overdueReport($tenantId, $filters);
            $headers = ['Student Code', 'Student Name', 'Class', 'Section', 'Roll', 'Guardian Mobile', 'Vaccine', 'Dose', 'Due Date', 'Days Overdue'];
            $rows = array_map(fn ($item) => [
                $item['student_code'], $item['student_name'], $item['class_name'], $item['section_name'], $item['roll_number'],
                $item['guardian_mobile'], $item['vaccine_name'], $item['dose_number'], $item['due_date'], $item['days_overdue'],
            ], $report['items']);
            $title = 'Overdue Vaccination Report';
        } elseif ($type === 'by_class') {
            $report = $this->byClassReport($tenantId, $filters);
            $headers = ['Class', 'Students', 'Applicable Doses', 'Given Doses', 'Due Doses', 'Missed Doses', 'Coverage %'];
            $rows = array_map(fn ($class) => [
                $class['class_name'], $class['students'], $class['applicable_doses'], $class['given_doses'],
                $class['due_doses'], $class['missed_doses'], $class['coverage_rate'],
            ], $report['classes']);
            $title = 'Class-wise Vaccination Coverage Report';
        } else {
            $report = $this->coverageReport($tenantId, $filters);
            $headers = ['Vaccine', 'Applicable Students', 'Given', 'Due', 'Missed', 'Upcoming', 'Pending', 'Coverage %'];
            $rows = array_map(fn ($vaccine) => [
                $vaccine['vaccine_name'], $vaccine['applicable_students'], $vaccine['given_students'], $vaccine['due_students'],
                $vaccine['missed_students'], $vaccine['upcoming_students'], $vaccine['pending_students'], $vaccine['coverage_rate'],
            ], $report['vaccines']);
            $title = 'Vaccination Coverage Report';
        }

        return [
            'report_type' => $type,
            'headers' => $headers,
            'rows' => $rows,
            'total' => count($rows),
            'csv' => $this->healthRowsToCsv($headers, $rows),
            'print_html' => $this->healthRowsToHtml($title, $this->healthSchoolName($tenantId), $headers, $rows),
            'filename' => 'vaccination-'.$type.'-report-'.now()->format('Ymd-His'),
        ];
    }

    // ===== Campaigns =====

    public function listCampaigns(string $tenantId, array $filters = [], int $perPage = 25): array
    {
        $query = HealthVaccinationCampaign::where('tenant_id', $tenantId)->withCount('vaccinations');
        if (! empty($filters['campaign_type'])) {
            $query->where('campaign_type', $filters['campaign_type']);
        }
        if (! empty($filters['campaign_status'])) {
            $query->where('campaign_status', $filters['campaign_status']);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('name', 'ilike', $like)->orWhere('campaign_code', 'ilike', $like);
            });
        }
        if (! empty($filters['from'])) {
            $query->whereDate('start_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('start_date', '<=', $filters['to']);
        }
        $paginator = $query->orderByDesc('start_date')->paginate($perPage);
        $paginator->through(fn (HealthVaccinationCampaign $campaign) => $this->campaignPayload($campaign, true));

        return $paginator->toArray();
    }

    public function campaignPayload(HealthVaccinationCampaign $campaign, bool $withStats = false): array
    {
        $data = [
            'id' => $campaign->id,
            'tenant_id' => $campaign->tenant_id,
            'campaign_code' => $campaign->campaign_code,
            'name' => $campaign->name,
            'campaign_type' => $campaign->campaign_type,
            'campaign_type_label' => HealthVaccinationCampaign::CAMPAIGN_TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
            'description' => $campaign->description,
            'vaccine_names' => (array) ($campaign->vaccine_names ?? []),
            'target_group' => $campaign->target_group,
            'target_group_label' => HealthVaccinationCampaign::TARGET_GROUPS[$campaign->target_group] ?? $campaign->target_group,
            'target_class_ids' => (array) ($campaign->target_class_ids ?? []),
            'target_gender' => $campaign->target_gender,
            'target_criteria' => (array) ($campaign->target_criteria ?? []),
            'start_date' => $campaign->start_date?->format('Y-m-d'),
            'end_date' => $campaign->end_date?->format('Y-m-d'),
            'venue' => $campaign->venue,
            'organizer_type' => $campaign->organizer_type,
            'organizer_type_label' => HealthVaccinationCampaign::ORGANIZER_TYPES[$campaign->organizer_type] ?? $campaign->organizer_type,
            'organizer_name' => $campaign->organizer_name,
            'service_provider_name' => $campaign->service_provider_name,
            'provider_doctor_name' => $campaign->provider_doctor_name,
            'provider_doctor_qualification' => $campaign->provider_doctor_qualification,
            'required_equipment' => (array) ($campaign->required_equipment ?? []),
            'required_medicines' => (array) ($campaign->required_medicines ?? []),
            'consent_required' => (bool) $campaign->consent_required,
            'budget_estimate' => $campaign->budget_estimate !== null ? (float) $campaign->budget_estimate : null,
            'campaign_status' => $campaign->campaign_status,
            'campaign_status_label' => HealthVaccinationCampaign::STATUSES[$campaign->campaign_status] ?? $campaign->campaign_status,
            'verification_status' => $campaign->verification_status,
            'notes' => $campaign->notes,
            'vaccinations_count' => (int) ($campaign->vaccinations_count ?? $campaign->vaccinations()->count()),
            'created_at' => $campaign->created_at?->toIso8601String(),
            'updated_at' => $campaign->updated_at?->toIso8601String(),
        ];
        if ($withStats) {
            $stats = $this->campaignCoverageStats($campaign);
            $data['coverage'] = [
                'target_students' => $stats['target_students'],
                'vaccinated_students' => $stats['vaccinated_students'],
                'coverage_rate' => $stats['coverage_rate'],
            ];
        }

        return $data;
    }

    protected function campaignStudentQuery(HealthVaccinationCampaign $campaign)
    {
        $query = Student::where('tenant_id', $campaign->tenant_id)->where('is_active', true);
        if ($campaign->target_group === 'all_students') {
            return $query;
        }
        if ($campaign->target_group === 'class_range') {
            $classIds = array_values(array_filter((array) ($campaign->target_class_ids ?? [])));
            if (! $classIds) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereHas('currentAcademic', fn ($academic) => $academic->whereIn('school_class_id', $classIds));
        }
        if ($campaign->target_group === 'gender') {
            return $query->where('gender', $campaign->target_gender);
        }
        if ($campaign->target_group === 'custom') {
            $ids = (array) (((array) ($campaign->target_criteria ?? []))['student_ids'] ?? []);
            if (! $ids) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereIn('id', $ids);
        }

        // all_staff target has no student vaccination records directly
        return $query->whereRaw('1 = 0');
    }

    protected function campaignCoverageStats(HealthVaccinationCampaign $campaign): array
    {
        $targetIds = $this->campaignStudentQuery($campaign)->pluck('id');
        $targetCount = $targetIds->count();
        $vaccinatedIds = VaccinationRecord::where('tenant_id', $campaign->tenant_id)
            ->where('campaign_id', $campaign->id)
            ->whereIn('student_id', $targetIds->all())
            ->distinct()
            ->pluck('student_id');
        $vaccinatedCount = $vaccinatedIds->count();

        return [
            'target_students' => $targetCount,
            'vaccinated_students' => $vaccinatedCount,
            'coverage_rate' => $targetCount > 0 ? round(($vaccinatedCount / $targetCount) * 100, 2) : 0.0,
            'unvaccinated_student_ids' => $targetIds->diff($vaccinatedIds)->values()->all(),
            'vaccinated_student_ids' => $vaccinatedIds->values()->all(),
        ];
    }

    public function createCampaign(string $tenantId, array $data, $actor): array
    {
        $prefix = 'VC-'.now()->format('Ym').'-';
        $code = $this->nextNumber(HealthVaccinationCampaign::class, $tenantId, 'campaign_code', $prefix);
        $campaign = HealthVaccinationCampaign::create([
            'tenant_id' => $tenantId,
            'campaign_code' => $code,
            'name' => $data['name'],
            'campaign_type' => $data['campaign_type'] ?? 'mass_vaccination',
            'description' => $data['description'] ?? null,
            'vaccine_names' => $data['vaccine_names'] ?? null,
            'target_group' => $data['target_group'] ?? 'all_students',
            'target_class_ids' => $data['target_class_ids'] ?? null,
            'target_gender' => $data['target_gender'] ?? null,
            'target_criteria' => $data['target_criteria'] ?? null,
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'] ?? null,
            'venue' => $data['venue'] ?? null,
            'organizer_type' => $data['organizer_type'] ?? 'school',
            'organizer_name' => $data['organizer_name'] ?? null,
            'service_provider_name' => $data['service_provider_name'] ?? null,
            'provider_doctor_name' => $data['provider_doctor_name'] ?? null,
            'provider_doctor_qualification' => $data['provider_doctor_qualification'] ?? null,
            'required_equipment' => $data['required_equipment'] ?? null,
            'required_medicines' => $data['required_medicines'] ?? null,
            'consent_required' => (bool) ($data['consent_required'] ?? false),
            'budget_estimate' => $data['budget_estimate'] ?? null,
            'campaign_status' => $data['campaign_status'] ?? 'planned',
            'verification_status' => $data['verification_status'] ?? 'pending',
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ]);

        return $this->campaignPayload($campaign->fresh(), true);
    }

    public function showCampaign(string $tenantId, string $id): array
    {
        $campaign = $this->findCampaign($tenantId, $id);

        return $this->campaignPayload($campaign, true);
    }

    public function updateCampaign(string $tenantId, string $id, array $data, $actor): array
    {
        $campaign = $this->findCampaign($tenantId, $id);
        $fields = [
            'name', 'campaign_type', 'description', 'vaccine_names', 'target_group', 'target_class_ids',
            'target_gender', 'target_criteria', 'start_date', 'end_date', 'venue', 'organizer_type',
            'organizer_name', 'service_provider_name', 'provider_doctor_name', 'provider_doctor_qualification',
            'required_equipment', 'required_medicines', 'consent_required', 'budget_estimate',
            'campaign_status', 'verification_status', 'notes',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $campaign->{$field} = $data[$field];
            }
        }
        $campaign->updated_by = $actor?->id;
        $campaign->save();

        return $this->campaignPayload($campaign->fresh(), true);
    }

    public function deleteCampaign(string $tenantId, string $id): array
    {
        $campaign = $this->findCampaign($tenantId, $id);
        if ($campaign->vaccinations()->exists()) {
            $this->fail('campaign', 'Campaign has vaccination records and cannot be deleted.');
        }
        $payload = $this->campaignPayload($campaign);
        $campaign->delete();

        return ['deleted' => true, 'campaign' => $payload];
    }

    public function campaignCoverage(string $tenantId, string $id): array
    {
        $campaign = $this->findCampaign($tenantId, $id);
        $stats = $this->campaignCoverageStats($campaign);
        $students = $this->campaignStudentQuery($campaign)
            ->with(['currentAcademic.schoolClass', 'currentAcademic.schoolSection'])
            ->orderBy('name_en')
            ->get()
            ->map(fn (Student $student) => array_merge($this->healthStudentSummary($student), [
                'vaccinated' => in_array($student->id, $stats['vaccinated_student_ids'], true),
            ]))->all();
        $records = VaccinationRecord::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->with(['student', 'campaign'])
            ->orderByDesc('vaccination_date')
            ->get();
        $byClass = [];
        foreach ($students as $student) {
            $className = $student['class_name'] ?: 'Unassigned';
            if (! isset($byClass[$className])) {
                $byClass[$className] = ['class_name' => $className, 'target' => 0, 'vaccinated' => 0];
            }
            $byClass[$className]['target']++;
            if ($student['vaccinated']) {
                $byClass[$className]['vaccinated']++;
            }
        }
        foreach ($byClass as $class => $data) {
            $byClass[$class]['coverage_rate'] = $data['target'] > 0 ? round(($data['vaccinated'] / $data['target']) * 100, 2) : 0.0;
        }

        return [
            'campaign' => $this->campaignPayload($campaign, true),
            'target_students' => $stats['target_students'],
            'vaccinated_students' => $stats['vaccinated_students'],
            'coverage_rate' => $stats['coverage_rate'],
            'by_class' => array_values($byClass),
            'students' => $students,
            'records' => $records->map(fn (VaccinationRecord $record) => $this->recordPayload($record))->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }
}
