<?php

namespace App\Services\Health;

use App\Models\HealthAppointment;
use App\Models\HealthDoctor;
use App\Models\HealthDoctorSchedule;
use App\Models\HealthVisit;
use App\Models\Student;
use App\Models\StudentParent;
use App\Models\User;
use App\Services\Health\Concerns\HealthHelpers;
use App\Services\Notifications\NotificationEngine;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;

class VisitingDoctorService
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
            'doctor_statuses' => HealthDoctor::STATUSES,
            'schedule_purposes' => HealthDoctorSchedule::PURPOSES,
            'schedule_statuses' => HealthDoctorSchedule::STATUSES,
            'appointment_statuses' => HealthAppointment::STATUSES,
            'booking_sources' => HealthAppointment::BOOKING_SOURCES,
        ];
    }

    // ===== Doctors =====

    public function doctorPayload(HealthDoctor $doctor, bool $detail = false): array
    {
        $doctor->loadMissing(['schedules', 'appointments']);
        $data = $doctor->toArray();
        $data['status_label'] = HealthDoctor::STATUSES[$doctor->status] ?? $doctor->status;
        $data['is_active'] = $doctor->status === 'active';
        $data['schedules_count'] = $doctor->schedules->count();
        $data['upcoming_schedules_count'] = $doctor->schedules
            ->filter(fn (HealthDoctorSchedule $schedule) => $schedule->visit_date !== null
                && $schedule->visit_date->gte(now()->startOfDay())
                && in_array($schedule->status, ['draft', 'published'], true))
            ->count();
        $data['appointments_count'] = $doctor->appointments->count();

        if ($detail) {
            $data['upcoming_schedules'] = $doctor->schedules
                ->filter(fn (HealthDoctorSchedule $schedule) => $schedule->visit_date !== null
                    && $schedule->visit_date->gte(now()->startOfDay())
                    && in_array($schedule->status, ['draft', 'published'], true))
                ->sortBy(fn (HealthDoctorSchedule $schedule) => $schedule->visit_date->timestamp.'-'.$schedule->start_time)
                ->take(10)
                ->map(fn (HealthDoctorSchedule $schedule) => $this->schedulePayload($schedule))
                ->values()
                ->all();
            $data['recent_appointments'] = $doctor->appointments
                ->sortByDesc(fn (HealthAppointment $appointment) => $appointment->appointment_date?->timestamp ?? 0)
                ->take(10)
                ->map(fn (HealthAppointment $appointment) => $this->appointmentPayload($appointment))
                ->values()
                ->all();
        }

        return $data;
    }

    public function listDoctors(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthDoctor::where('tenant_id', $tenantId)->with(['schedules', 'appointments']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['specialty'])) {
            $query->where('specialty', 'ilike', '%'.$filters['specialty'].'%');
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('doctor_code', 'ilike', '%'.$search.'%')
                    ->orWhere('name', 'ilike', '%'.$search.'%')
                    ->orWhere('qualification', 'ilike', '%'.$search.'%')
                    ->orWhere('specialty', 'ilike', '%'.$search.'%')
                    ->orWhere('registration_number', 'ilike', '%'.$search.'%')
                    ->orWhere('mobile', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderBy('name')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthDoctor $doctor) => $this->doctorPayload($doctor));

        return $paginator;
    }

    public function showDoctor(string $tenantId, string $id): array
    {
        return $this->doctorPayload($this->findHealthDoctor($tenantId, $id), true);
    }

    public function createDoctor(string $tenantId, array $data, User $actor): array
    {
        $doctor = HealthDoctor::create([
            'tenant_id' => $tenantId,
            'doctor_code' => $this->nextNumber(HealthDoctor::class, $tenantId, 'doctor_code', 'DOC-'),
            'name' => $data['name'],
            'photo_url' => $data['photo_url'] ?? null,
            'qualification' => $data['qualification'],
            'specialty' => $data['specialty'] ?? null,
            'registration_number' => $data['registration_number'] ?? null,
            'mobile' => $data['mobile'] ?? null,
            'email' => $data['email'] ?? null,
            'address' => $data['address'] ?? null,
            'chamber_info' => $data['chamber_info'] ?? null,
            'status' => $data['status'] ?? 'active',
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->doctorPayload($doctor->fresh(), true);
    }

    public function updateDoctor(string $tenantId, string $id, array $data, User $actor): array
    {
        $doctor = $this->findHealthDoctor($tenantId, $id);
        foreach ([
            'name', 'photo_url', 'qualification', 'specialty', 'registration_number',
            'mobile', 'email', 'address', 'chamber_info', 'status', 'notes',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $doctor->{$field} = $data[$field];
            }
        }
        $doctor->updated_by = $actor->id;
        $doctor->save();

        return $this->doctorPayload($doctor->fresh(), true);
    }

    public function deleteDoctor(string $tenantId, string $id): array
    {
        $doctor = $this->findHealthDoctor($tenantId, $id);
        if ($doctor->schedules()->exists() || $doctor->appointments()->exists()) {
            $this->fail('doctor', 'Cannot delete a doctor with schedules or appointments. Set status to inactive instead.');
        }
        $doctor->delete();

        return ['deleted' => true, 'id' => $id];
    }

    // ===== Doctor Schedules =====

    public function schedulePayload(HealthDoctorSchedule $schedule, bool $detail = false): array
    {
        $schedule->loadMissing(['doctor', 'appointments']);
        $data = $schedule->toArray();
        $data['purpose_label'] = HealthDoctorSchedule::PURPOSES[$schedule->purpose] ?? $schedule->purpose;
        $data['status_label'] = HealthDoctorSchedule::STATUSES[$schedule->status] ?? $schedule->status;
        $data['doctor_name'] = $schedule->doctor?->name;
        $data['doctor_specialty'] = $schedule->doctor?->specialty;
        $booked = $schedule->appointments->whereNotIn('status', ['cancelled', 'no_show'])->count();
        $data['booked_count'] = $booked;
        $data['completed_count'] = $schedule->appointments->where('status', 'completed')->count();
        $data['available_slots'] = $schedule->max_patients !== null
            ? max(0, (int) $schedule->max_patients - $booked)
            : null;
        $data['is_full'] = $schedule->max_patients !== null && $booked >= (int) $schedule->max_patients;
        $data['is_published'] = $schedule->status === 'published';
        $data['booking_open'] = $schedule->status === 'published'
            && ! $data['is_full']
            && $schedule->visit_date !== null
            && $schedule->visit_date->toDateString() >= now()->toDateString();
        $data['duration_minutes'] = $schedule->duration_minutes
            ?: $this->healthMinutesBetween($schedule->start_time, $schedule->end_time);

        if ($detail) {
            $data['appointments'] = $schedule->appointments
                ->sortBy(fn (HealthAppointment $appointment) => sprintf(
                    '%010d-%s',
                    $appointment->token_number ?? 9999999999,
                    (string) ($appointment->appointment_time ?? '')
                ))
                ->map(fn (HealthAppointment $appointment) => $this->appointmentPayload($appointment))
                ->values()
                ->all();
        }

        return $data;
    }

    public function listSchedules(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthDoctorSchedule::where('tenant_id', $tenantId)->with(['doctor', 'appointments']);
        foreach (['doctor_id', 'status', 'purpose'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date'])) {
            $query->whereDate('visit_date', Carbon::parse($filters['date'])->toDateString());
        }
        if (! empty($filters['from'])) {
            $query->whereDate('visit_date', '>=', Carbon::parse($filters['from'])->toDateString());
        }
        if (! empty($filters['to'])) {
            $query->whereDate('visit_date', '<=', Carbon::parse($filters['to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('location', 'ilike', '%'.$search.'%')
                    ->orWhere('purpose_notes', 'ilike', '%'.$search.'%')
                    ->orWhereHas('doctor', fn ($doctorQuery) => $doctorQuery->where('name', 'ilike', '%'.$search.'%'));
            });
        }
        $paginator = $query->orderBy('visit_date')->orderBy('start_time')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthDoctorSchedule $schedule) => $this->schedulePayload($schedule));

        return $paginator;
    }

    public function calendar(string $tenantId, array $filters = []): array
    {
        if (! empty($filters['month'])) {
            $month = (string) $filters['month'];
            if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
                $this->fail('month', 'Month must be in YYYY-MM format.');
            }
            $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        } elseif (! empty($filters['from'])) {
            $start = Carbon::parse($filters['from'])->startOfMonth();
        } else {
            $start = now()->startOfMonth();
        }
        $end = ! empty($filters['to'])
            ? Carbon::parse($filters['to'])->endOfDay()
            : $start->copy()->endOfMonth();

        $query = HealthDoctorSchedule::where('tenant_id', $tenantId)
            ->whereDate('visit_date', '>=', $start->toDateString())
            ->whereDate('visit_date', '<=', $end->toDateString())
            ->with(['doctor', 'appointments']);
        if (! empty($filters['doctor_id'])) {
            $query->where('doctor_id', $filters['doctor_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $schedules = $query->orderBy('visit_date')->orderBy('start_time')->get();

        $days = [];
        foreach ($schedules as $schedule) {
            $date = $schedule->visit_date?->format('Y-m-d');
            if (! $date) {
                continue;
            }
            if (! isset($days[$date])) {
                $days[$date] = [
                    'date' => $date,
                    'day_name' => Carbon::parse($date)->format('l'),
                    'schedules' => [],
                ];
            }
            $days[$date]['schedules'][] = $this->schedulePayload($schedule);
        }
        foreach ($days as $date => $day) {
            $days[$date]['schedules_count'] = count($day['schedules']);
        }

        return [
            'month' => $start->format('Y-m'),
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'total_schedules' => $schedules->count(),
            'published_count' => $schedules->where('status', 'published')->count(),
            'days' => array_values($days),
        ];
    }

    protected function ensureNoScheduleOverlap(
        string $tenantId,
        string $doctorId,
        string $visitDate,
        string $startTime,
        ?string $endTime,
        ?string $ignoreId = null
    ): void {
        $query = HealthDoctorSchedule::where('tenant_id', $tenantId)
            ->where('doctor_id', $doctorId)
            ->whereDate('visit_date', $visitDate)
            ->where('status', '!=', 'cancelled');
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }
        $sameTime = (clone $query)->where('start_time', $startTime)->exists();
        if ($sameTime) {
            $this->fail('start_time', 'This doctor already has a schedule at this time.');
        }
        if ($endTime !== null) {
            $overlap = (clone $query)
                ->where('start_time', '<', $endTime)
                ->where(function ($where) use ($startTime) {
                    $where->where('end_time', '>', $startTime)->orWhereNull('end_time');
                })
                ->exists();
            if ($overlap) {
                $this->fail('start_time', 'The schedule overlaps with another schedule for this doctor.');
            }
        }
    }

    public function createSchedule(string $tenantId, array $data, User $actor): array
    {
        $doctor = $this->findHealthDoctor($tenantId, $data['doctor_id']);
        if ($doctor->status !== 'active') {
            $this->fail('doctor_id', 'Selected doctor is inactive.');
        }
        $visitDate = Carbon::parse($data['visit_date'])->toDateString();
        $startTime = $this->normalizeHealthTime($data['start_time']);
        $endTime = $this->normalizeHealthTime($data['end_time'] ?? null);
        if ($startTime === null) {
            $this->fail('start_time', 'Start time is required.');
        }
        if ($endTime !== null && $this->healthMinutesBetween($startTime, $endTime) <= 0) {
            $this->fail('end_time', 'End time must be after the start time.');
        }
        $this->ensureNoScheduleOverlap($tenantId, $doctor->id, $visitDate, $startTime, $endTime);

        $duration = $data['duration_minutes'] ?? $this->healthMinutesBetween($startTime, $endTime);
        $schedule = HealthDoctorSchedule::create([
            'tenant_id' => $tenantId,
            'doctor_id' => $doctor->id,
            'visit_date' => $visitDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration_minutes' => $duration,
            'purpose' => $data['purpose'] ?? 'general_consultation',
            'purpose_notes' => $data['purpose_notes'] ?? null,
            'location' => $data['location'] ?? null,
            'max_patients' => $data['max_patients'] ?? null,
            'status' => 'draft',
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->schedulePayload($schedule->fresh(), true);
    }

    public function showSchedule(string $tenantId, string $id): array
    {
        return $this->schedulePayload($this->findHealthSchedule($tenantId, $id), true);
    }

    public function updateSchedule(string $tenantId, string $id, array $data, User $actor): array
    {
        $schedule = $this->findHealthSchedule($tenantId, $id);
        if (in_array($schedule->status, ['completed', 'cancelled'], true)) {
            $this->fail('status', 'Completed or cancelled schedules cannot be edited.');
        }

        $doctorId = array_key_exists('doctor_id', $data) && $data['doctor_id']
            ? $data['doctor_id']
            : $schedule->doctor_id;
        if ($doctorId !== $schedule->doctor_id) {
            $doctor = $this->findHealthDoctor($tenantId, $doctorId);
            if ($doctor->status !== 'active') {
                $this->fail('doctor_id', 'Selected doctor is inactive.');
            }
            $schedule->doctor_id = $doctorId;
        }
        $visitDate = array_key_exists('visit_date', $data) && $data['visit_date']
            ? Carbon::parse($data['visit_date'])->toDateString()
            : $schedule->visit_date->toDateString();
        $startTime = array_key_exists('start_time', $data)
            ? $this->normalizeHealthTime($data['start_time'])
            : $schedule->start_time;
        $endTime = array_key_exists('end_time', $data)
            ? $this->normalizeHealthTime($data['end_time'])
            : $schedule->end_time;
        if ($startTime === null) {
            $this->fail('start_time', 'Start time is required.');
        }
        if ($endTime !== null && $this->healthMinutesBetween($startTime, $endTime) <= 0) {
            $this->fail('end_time', 'End time must be after the start time.');
        }
        $this->ensureNoScheduleOverlap($tenantId, $doctorId, $visitDate, $startTime, $endTime, $schedule->id);

        $schedule->visit_date = $visitDate;
        $schedule->start_time = $startTime;
        $schedule->end_time = $endTime;
        $schedule->duration_minutes = array_key_exists('duration_minutes', $data)
            ? $data['duration_minutes']
            : $this->healthMinutesBetween($startTime, $endTime);
        foreach (['purpose', 'purpose_notes', 'location', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $schedule->{$field} = $data[$field];
            }
        }
        if (array_key_exists('max_patients', $data)) {
            $booked = HealthAppointment::where('tenant_id', $tenantId)
                ->where('schedule_id', $schedule->id)
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->count();
            if ($data['max_patients'] !== null && (int) $data['max_patients'] < $booked) {
                $this->fail('max_patients', 'Max patients cannot be less than the already booked appointments ('.$booked.').');
            }
            $schedule->max_patients = $data['max_patients'];
        }
        $schedule->updated_by = $actor->id;
        $schedule->save();

        return $this->schedulePayload($schedule->fresh(), true);
    }

    protected function scheduleNotificationVariables(HealthDoctorSchedule $schedule, string $message): array
    {
        $schedule->loadMissing('doctor');
        $date = $schedule->visit_date?->format('d M Y');

        return [
            'doctor_name' => $schedule->doctor?->name ?? '',
            'doctor_specialty' => $schedule->doctor?->specialty ?? '',
            'specialty' => $schedule->doctor?->specialty ?? '',
            'visit_date' => $date,
            'start_time' => $schedule->start_time,
            'end_time' => $schedule->end_time ?? '',
            'purpose' => $schedule->purpose,
            'purpose_label' => HealthDoctorSchedule::PURPOSES[$schedule->purpose] ?? $schedule->purpose,
            'location' => $schedule->location ?? '',
            'max_patients' => $schedule->max_patients ?? '',
            'duration_minutes' => $schedule->duration_minutes ?? '',
            'school_name' => $this->healthSchoolName($schedule->tenant_id),
            'time' => now()->format('h:i A'),
            'date' => now()->format('d M Y'),
            'message' => $message,
        ];
    }

    public function publishSchedule(string $tenantId, string $id, User $actor): array
    {
        $schedule = $this->findHealthSchedule($tenantId, $id);
        if ($schedule->status === 'published') {
            $this->fail('status', 'Schedule is already published.');
        }
        if (! in_array($schedule->status, ['draft'], true)) {
            $this->fail('status', 'Only draft schedules can be published.');
        }
        $schedule->status = 'published';
        $schedule->published_at = now();
        $schedule->updated_by = $actor->id;
        $schedule->save();

        $schedule->loadMissing('doctor');
        $message = 'Doctor schedule published: '.($schedule->doctor?->name ?? 'Doctor').' will visit on '
            .($schedule->visit_date?->format('d M Y') ?? '').' at '.$schedule->start_time.'.';
        $variables = $this->scheduleNotificationVariables($schedule, $message);
        $staffResult = $this->notifyHealthRoles(
            $tenantId,
            'health.doctor.schedule_published',
            $variables,
            ['school_nurse', 'nurse', 'medical_officer', 'teacher', 'class_teacher', 'principal', 'vice_principal', 'school_admin']
        );
        $doctorDirect = $schedule->doctor
            ? $this->notifyDoctorDirect($schedule->doctor, 'health.doctor.schedule_published', $variables, ['sms', 'email'])
            : 0;
        $schedule->notification_result = [
            'staff' => $staffResult,
            'doctor_direct_queued' => $doctorDirect,
        ];
        $schedule->save();

        return $this->schedulePayload($schedule->fresh(), true);
    }

    public function remindSchedule(string $tenantId, string $id, User $actor): array
    {
        $schedule = $this->findHealthSchedule($tenantId, $id);
        if ($schedule->status !== 'published') {
            $this->fail('status', 'Only published schedules can send reminders.');
        }
        $schedule->loadMissing('doctor');
        $message = 'Reminder: '.($schedule->doctor?->name ?? 'Doctor').' will visit on '
            .($schedule->visit_date?->format('d M Y') ?? '').' at '.$schedule->start_time.'.';
        $variables = $this->scheduleNotificationVariables($schedule, $message);
        $staffResult = $this->notifyHealthRoles(
            $tenantId,
            'health.doctor.schedule_published',
            $variables,
            ['school_nurse', 'nurse', 'medical_officer', 'teacher', 'class_teacher', 'principal', 'vice_principal', 'school_admin']
        );
        $doctorDirect = $schedule->doctor
            ? $this->notifyDoctorDirect($schedule->doctor, 'health.doctor.schedule_published', $variables, ['sms', 'email'])
            : 0;
        $result = [
            'staff' => $staffResult,
            'doctor_direct_queued' => $doctorDirect,
            'queued' => ((int) ($staffResult['queued'] ?? 0)) + $doctorDirect,
        ];
        $schedule->reminder_sent_at = now();
        $schedule->reminder_result = $result;
        $schedule->updated_by = $actor->id;
        $schedule->save();

        return $this->schedulePayload($schedule->fresh(), true) + [
            'reminder_result' => $result,
        ];
    }

    public function deleteSchedule(string $tenantId, string $id): array
    {
        $schedule = $this->findHealthSchedule($tenantId, $id);
        if ($schedule->appointments()->exists()) {
            $this->fail('schedule', 'Cannot delete a schedule that already has appointments.');
        }
        $schedule->delete();

        return ['deleted' => true, 'id' => $id];
    }

    // ===== Appointments =====

    public function appointmentPayload(HealthAppointment $appointment, bool $detail = false): array
    {
        $appointment->loadMissing(['doctor', 'schedule', 'booker', 'visit']);
        $data = $appointment->toArray();
        $data['patient_type_label'] = HealthVisit::PATIENT_TYPES[$appointment->patient_type] ?? $appointment->patient_type;
        $data['status_label'] = HealthAppointment::STATUSES[$appointment->status] ?? $appointment->status;
        $data['booking_source_label'] = HealthAppointment::BOOKING_SOURCES[$appointment->booking_source] ?? $appointment->booking_source;
        $data['doctor_name'] = $appointment->doctor?->name;
        $data['doctor_specialty'] = $appointment->doctor?->specialty;
        $data['schedule_purpose'] = $appointment->schedule?->purpose;
        $data['schedule_purpose_label'] = $appointment->schedule
            ? (HealthDoctorSchedule::PURPOSES[$appointment->schedule->purpose] ?? $appointment->schedule->purpose)
            : null;
        $data['schedule_location'] = $appointment->schedule?->location;
        $data['booked_by_name'] = $this->healthDisplayName($appointment->booker);
        $data['visit_code'] = $appointment->visit?->visit_code;
        $data['token_label'] = $appointment->token_number
            ? '#'.str_pad((string) $appointment->token_number, 3, '0', STR_PAD_LEFT)
            : null;
        $data['can_check_in'] = $appointment->status === 'booked';
        $data['can_start'] = in_array($appointment->status, ['booked', 'checked_in'], true);
        $data['can_complete'] = in_array($appointment->status, ['checked_in', 'in_progress'], true);
        $data['can_cancel'] = in_array($appointment->status, ['booked', 'checked_in'], true);
        $data['is_active'] = in_array($appointment->status, ['booked', 'checked_in', 'in_progress'], true);

        if ($detail) {
            $history = $this->appointmentHistoryFor($appointment->tenant_id, $appointment->patient_type, $appointment->patient_id);
            $data['previous_visits'] = $history['previous_visits'];
            $data['medical_summary'] = $history['medical_summary'];
            $data['doctor_info'] = $appointment->doctor ? [
                'id' => $appointment->doctor->id,
                'doctor_code' => $appointment->doctor->doctor_code,
                'name' => $appointment->doctor->name,
                'qualification' => $appointment->doctor->qualification,
                'specialty' => $appointment->doctor->specialty,
                'registration_number' => $appointment->doctor->registration_number,
                'chamber_info' => $appointment->doctor->chamber_info,
            ] : null;
        }

        return $data;
    }

    protected function appointmentHistoryFor(string $tenantId, string $patientType, ?string $patientId): array
    {
        $summary = [
            'blood_group' => null,
            'known_allergies' => [],
            'chronic_conditions' => [],
        ];
        if (! $patientId) {
            return ['previous_visits' => [], 'medical_summary' => $summary];
        }
        $visits = HealthVisit::where('tenant_id', $tenantId)
            ->where('patient_type', $patientType)
            ->where('patient_id', $patientId)
            ->with(['diagnosis', 'treatment'])
            ->orderByDesc('visit_date')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();
        $latest = $visits->first();
        if ($latest) {
            $summary = [
                'blood_group' => $latest->blood_group,
                'known_allergies' => array_values((array) ($latest->known_allergies ?? [])),
                'chronic_conditions' => array_values((array) ($latest->chronic_conditions ?? [])),
            ];
        } elseif ($patientType === 'student') {
            try {
                $snapshot = $this->patientSnapshot($tenantId, 'student', $patientId);
                $summary = [
                    'blood_group' => $snapshot['blood_group'],
                    'known_allergies' => $snapshot['known_allergies'],
                    'chronic_conditions' => $snapshot['chronic_conditions'],
                ];
            } catch (\Throwable $e) {
                // Ignore history enrichment failures.
            }
        }

        $previous = $visits->take(5)->map(fn (HealthVisit $visit) => [
            'id' => $visit->id,
            'visit_code' => $visit->visit_code,
            'visit_date' => $visit->visit_date?->format('Y-m-d'),
            'visit_time' => $visit->visit_time,
            'visit_type' => $visit->visit_type,
            'visit_type_label' => HealthVisit::VISIT_TYPES[$visit->visit_type] ?? $visit->visit_type,
            'chief_complaint' => $visit->chief_complaint,
            'status' => $visit->status,
            'diagnosis' => $visit->diagnosis ? [
                'primary_diagnosis' => $visit->diagnosis->primary_diagnosis,
                'category' => $visit->diagnosis->category,
                'severity' => $visit->diagnosis->severity,
            ] : null,
            'treatment' => $visit->treatment ? [
                'treatment_type' => $visit->treatment->treatment_type,
                'treatment_plan' => $visit->treatment->treatment_plan,
            ] : null,
        ])->values()->all();

        return ['previous_visits' => $previous, 'medical_summary' => $summary];
    }

    public function listAppointments(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthAppointment::where('tenant_id', $tenantId)
            ->with(['doctor', 'schedule', 'booker', 'visit']);
        foreach (['doctor_id', 'schedule_id', 'status', 'patient_type', 'patient_id', 'booking_source'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['appointment_date'])) {
            $query->whereDate('appointment_date', Carbon::parse($filters['appointment_date'])->toDateString());
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('appointment_date', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('appointment_date', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('appointment_code', 'ilike', '%'.$search.'%')
                    ->orWhere('token_code', 'ilike', '%'.$search.'%')
                    ->orWhere('patient_name', 'ilike', '%'.$search.'%')
                    ->orWhere('patient_code', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('appointment_date')
            ->orderBy('appointment_time')
            ->orderBy('token_number')
            ->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthAppointment $appointment) => $this->appointmentPayload($appointment));

        return $paginator;
    }

    public function showAppointment(string $tenantId, string $id): array
    {
        return $this->appointmentPayload($this->findHealthAppointment($tenantId, $id), true);
    }

    protected function resolveAppointmentPatient(string $tenantId, array $data, User $actor): array
    {
        $actorType = strtolower((string) ($actor->user_type ?? ''));
        $actorRoles = $this->healthRoleSlugs($actor);
        $isStudentActor = $actorType === 'student' || in_array('student', $actorRoles, true);
        $isParentActor = $actorType === 'parent' || in_array('parent', $actorRoles, true);

        if ($isStudentActor) {
            $student = null;
            if ($actor->profile_type === 'student' && $actor->profile_id) {
                $student = Student::where('tenant_id', $tenantId)->find($actor->profile_id);
            }
            if (! $student) {
                $student = Student::where('tenant_id', $tenantId)
                    ->where(function ($where) use ($actor) {
                        if ($actor->email) {
                            $where->orWhere('email', $actor->email);
                        }
                        if ($actor->phone) {
                            $where->orWhere('mobile', $actor->phone);
                        }
                    })
                    ->first();
            }
            if (! $student) {
                $this->fail('patient_id', 'Your student profile is not linked to this account.');
            }
            if (! empty($data['patient_id']) || ! empty($data['patient_code'])) {
                $requested = $this->patientSnapshot($tenantId, 'student', $data['patient_id'] ?? $data['patient_code']);
                if ($requested['patient_id'] !== $student->id) {
                    $this->fail('patient_id', 'You can only book appointments for yourself.');
                }
            }
            $snapshot = $this->patientSnapshot($tenantId, 'student', $student->id);
            $snapshot['booking_source'] = 'online';

            return $snapshot;
        }

        if ($isParentActor) {
            $childIds = StudentParent::where('user_id', $actor->id)
                ->where('status', 'active')
                ->pluck('student_id')
                ->unique()
                ->values()
                ->all();
            if (! $childIds) {
                $this->fail('patient_id', 'No linked student was found for this parent account.');
            }
            $snapshot = null;
            if (! empty($data['patient_id']) || ! empty($data['patient_code'])) {
                $candidate = $this->patientSnapshot($tenantId, 'student', $data['patient_id'] ?? $data['patient_code']);
                if (! in_array($candidate['patient_id'], $childIds, true)) {
                    $this->fail('patient_id', 'You can only book appointments for your linked children.');
                }
                $snapshot = $candidate;
            } elseif (count($childIds) === 1) {
                $snapshot = $this->patientSnapshot($tenantId, 'student', $childIds[0]);
            } else {
                $this->fail('patient_id', 'Please select a child for the appointment.');
            }
            $snapshot['booking_source'] = 'online';

            return $snapshot;
        }

        $patientType = $data['patient_type'] ?? null;
        if (! $patientType) {
            $this->fail('patient_type', 'Patient type is required.');
        }
        $this->assertPatientType($patientType);
        $identifier = $data['patient_id'] ?? ($data['patient_code'] ?? null);
        if ($identifier) {
            $snapshot = $this->patientSnapshot($tenantId, $patientType, $identifier);
        } elseif (! empty($data['patient_name'])) {
            $snapshot = [
                'patient_type' => $patientType,
                'patient_id' => null,
                'patient_code' => $data['patient_code'] ?? null,
                'patient_name' => $data['patient_name'],
                'class_name' => $data['class_name'] ?? null,
                'section_name' => $data['section_name'] ?? null,
                'department' => $data['department'] ?? null,
            ];
        } else {
            $this->fail('patient_id', 'Patient is required.');
        }
        $snapshot['booking_source'] = $data['booking_source'] ?? 'front_desk';

        return $snapshot;
    }

    public function bookAppointment(string $tenantId, array $data, User $actor): array
    {
        $schedule = null;
        if (! empty($data['schedule_id'])) {
            $schedule = $this->findHealthSchedule($tenantId, $data['schedule_id']);
            if ($schedule->status !== 'published') {
                $this->fail('schedule_id', 'Appointments can only be booked for a published schedule.');
            }
            $doctor = $this->findHealthDoctor($tenantId, $schedule->doctor_id);
            $appointmentDate = $schedule->visit_date->toDateString();
            $appointmentTime = $this->normalizeHealthTime($data['appointment_time'] ?? null) ?? $schedule->start_time;
            if ($schedule->end_time !== null && $appointmentTime !== null) {
                $slotStart = $this->timeToMinutes($appointmentTime);
                if ($slotStart < $this->timeToMinutes($schedule->start_time) || $slotStart >= $this->timeToMinutes($schedule->end_time)) {
                    $this->fail('appointment_time', 'Appointment time must be within the doctor schedule window.');
                }
            }
            $booked = HealthAppointment::where('tenant_id', $tenantId)
                ->where('schedule_id', $schedule->id)
                ->whereNotIn('status', ['cancelled', 'no_show'])
                ->count();
            if ($schedule->max_patients !== null && $booked >= (int) $schedule->max_patients) {
                $this->fail('schedule_id', 'Selected schedule is full.');
            }
        } else {
            if (empty($data['doctor_id'])) {
                $this->fail('doctor_id', 'Doctor or schedule is required.');
            }
            $doctor = $this->findHealthDoctor($tenantId, $data['doctor_id']);
            if ($doctor->status !== 'active') {
                $this->fail('doctor_id', 'Selected doctor is inactive.');
            }
            if (empty($data['appointment_date'])) {
                $this->fail('appointment_date', 'Appointment date is required.');
            }
            $appointmentDate = Carbon::parse($data['appointment_date'])->toDateString();
            $appointmentTime = $this->normalizeHealthTime($data['appointment_time'] ?? null);
        }

        $snapshot = $this->resolveAppointmentPatient($tenantId, $data, $actor);

        $tokenNumber = ((int) HealthAppointment::where('tenant_id', $tenantId)
            ->where('doctor_id', $doctor->id)
            ->whereDate('appointment_date', $appointmentDate)
            ->max('token_number')) + 1;
        $tokenCode = 'TKN-'.Carbon::parse($appointmentDate)->format('Ymd').'-'.str_pad((string) $tokenNumber, 3, '0', STR_PAD_LEFT);

        $appointment = HealthAppointment::create([
            'tenant_id' => $tenantId,
            'schedule_id' => $schedule?->id,
            'doctor_id' => $doctor->id,
            'appointment_code' => $this->nextNumber(HealthAppointment::class, $tenantId, 'appointment_code', 'APT-'),
            'patient_type' => $snapshot['patient_type'],
            'patient_id' => $snapshot['patient_id'],
            'patient_name' => $snapshot['patient_name'],
            'patient_code' => $snapshot['patient_code'] ?? null,
            'class_name' => $snapshot['class_name'] ?? null,
            'section_name' => $snapshot['section_name'] ?? null,
            'department' => $snapshot['department'] ?? null,
            'booked_by' => $actor->id,
            'booking_source' => $snapshot['booking_source'],
            'appointment_date' => $appointmentDate,
            'appointment_time' => $appointmentTime,
            'token_number' => $tokenNumber,
            'token_code' => $tokenCode,
            'status' => 'booked',
            'chief_complaint' => $data['chief_complaint'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->appointmentPayload($appointment->fresh());
    }

    public function checkInAppointment(string $tenantId, string $id, User $actor): array
    {
        $appointment = $this->findHealthAppointment($tenantId, $id);
        if ($appointment->status !== 'booked') {
            $this->fail('status', 'Only booked appointments can be checked in.');
        }
        $appointment->status = 'checked_in';
        $appointment->checked_in_at = now();
        $appointment->updated_by = $actor->id;
        $appointment->save();

        return $this->appointmentPayload($appointment->fresh(), true);
    }

    public function startAppointment(string $tenantId, string $id, User $actor): array
    {
        $appointment = $this->findHealthAppointment($tenantId, $id);
        if (! in_array($appointment->status, ['booked', 'checked_in'], true)) {
            $this->fail('status', 'Only booked or checked-in appointments can be started.');
        }
        $appointment->checked_in_at = $appointment->checked_in_at ?: now();
        $appointment->status = 'in_progress';
        $appointment->started_at = now();
        $appointment->updated_by = $actor->id;
        $appointment->save();

        return $this->appointmentPayload($appointment->fresh(), true);
    }

    public function completeAppointment(string $tenantId, string $id, array $data, User $actor): array
    {
        $appointment = $this->findHealthAppointment($tenantId, $id);
        if (! in_array($appointment->status, ['checked_in', 'in_progress'], true)) {
            $this->fail('status', 'Only checked-in or in-progress appointments can be completed.');
        }
        if (! empty($data['visit_id'])) {
            $visit = $this->findHealthVisit($tenantId, $data['visit_id']);
            if ($appointment->patient_id && $visit->patient_id !== $appointment->patient_id) {
                $this->fail('visit_id', 'Selected visit does not belong to this patient.');
            }
            $appointment->visit_id = $visit->id;
        }
        if (array_key_exists('chief_complaint', $data)) {
            $appointment->chief_complaint = $data['chief_complaint'];
        }
        if (array_key_exists('notes', $data)) {
            $appointment->notes = $data['notes'];
        }
        $appointment->status = 'completed';
        $appointment->started_at = $appointment->started_at ?: ($appointment->checked_in_at ?: now());
        $appointment->completed_at = now();
        $appointment->updated_by = $actor->id;
        $appointment->save();

        return $this->appointmentPayload($appointment->fresh(), true);
    }

    public function cancelAppointment(string $tenantId, string $id, array $data, User $actor): array
    {
        $appointment = $this->findHealthAppointment($tenantId, $id);
        if (! in_array($appointment->status, ['booked', 'checked_in'], true)) {
            $this->fail('status', 'Only booked or checked-in appointments can be cancelled.');
        }
        $appointment->status = 'cancelled';
        if (! empty($data['reason'])) {
            $existing = trim((string) $appointment->notes);
            $appointment->notes = trim(($existing !== '' ? $existing."\n" : '').'Cancelled: '.$data['reason']);
        } elseif (array_key_exists('notes', $data)) {
            $appointment->notes = $data['notes'];
        }
        $appointment->updated_by = $actor->id;
        $appointment->save();

        return $this->appointmentPayload($appointment->fresh(), true);
    }

    public function doctorDashboard(string $tenantId, array $filters = []): array
    {
        $date = ! empty($filters['date'])
            ? Carbon::parse($filters['date'])->toDateString()
            : now()->toDateString();
        $doctor = null;
        $query = HealthAppointment::where('tenant_id', $tenantId)
            ->whereDate('appointment_date', $date)
            ->with(['doctor', 'schedule', 'booker', 'visit']);

        if (! empty($filters['doctor_id'])) {
            $doctor = $this->findHealthDoctor($tenantId, $filters['doctor_id']);
            $query->where('doctor_id', $doctor->id);
        }
        $appointments = $query->orderBy('appointment_time')->orderBy('token_number')->get();

        $rows = $appointments->map(function (HealthAppointment $appointment) {
            $history = $this->appointmentHistoryFor($appointment->tenant_id, $appointment->patient_type, $appointment->patient_id);

            return $this->appointmentPayload($appointment) + [
                'previous_visits' => $history['previous_visits'],
                'medical_summary' => $history['medical_summary'],
            ];
        })->values()->all();

        $nextToken = $appointments
            ->filter(fn (HealthAppointment $appointment) => in_array($appointment->status, ['booked', 'checked_in'], true))
            ->sortBy('token_number')
            ->first();

        $data = [
            'date' => $date,
            'generated_at' => now()->toIso8601String(),
            'doctor' => $doctor ? $this->doctorPayload($doctor) : null,
            'summary' => [
                'total' => $appointments->count(),
                'booked' => $appointments->where('status', 'booked')->count(),
                'checked_in' => $appointments->where('status', 'checked_in')->count(),
                'in_progress' => $appointments->where('status', 'in_progress')->count(),
                'completed' => $appointments->where('status', 'completed')->count(),
                'cancelled' => $appointments->where('status', 'cancelled')->count(),
                'no_show' => $appointments->where('status', 'no_show')->count(),
                'next_token_number' => $nextToken?->token_number,
                'next_token_code' => $nextToken?->token_code,
                'next_patient_name' => $nextToken?->patient_name,
            ],
            'appointments' => $rows,
        ];

        if ($doctor) {
            $data['upcoming_schedules'] = HealthDoctorSchedule::where('tenant_id', $tenantId)
                ->where('doctor_id', $doctor->id)
                ->whereDate('visit_date', '>=', now()->toDateString())
                ->whereIn('status', ['draft', 'published'])
                ->with(['doctor', 'appointments'])
                ->orderBy('visit_date')
                ->orderBy('start_time')
                ->limit(10)
                ->get()
                ->map(fn (HealthDoctorSchedule $schedule) => $this->schedulePayload($schedule))
                ->values()
                ->all();
        }

        return $data;
    }
}
