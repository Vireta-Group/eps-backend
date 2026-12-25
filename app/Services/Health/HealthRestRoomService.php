<?php

namespace App\Services\Health;

use App\Models\HealthRestBed;
use App\Models\HealthRestRecord;
use App\Models\Student;
use App\Models\User;
use App\Services\Health\Concerns\HealthHelpers;
use App\Services\Notifications\NotificationEngine;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;

class HealthRestRoomService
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
            'bed_types' => HealthRestBed::TYPES,
            'bed_statuses' => HealthRestBed::STATUSES,
            'rest_statuses' => HealthRestRecord::STATUSES,
        ];
    }

    // ===== Beds =====

    public function bedPayload(HealthRestBed $bed): array
    {
        $bed->loadMissing('activeRestRecord');
        $data = $bed->toArray();
        $data['bed_type_label'] = HealthRestBed::TYPES[$bed->bed_type] ?? $bed->bed_type;
        $data['status_label'] = HealthRestBed::STATUSES[$bed->status] ?? $bed->status;
        $data['is_available'] = $bed->is_active && $bed->status === 'available';
        $active = $bed->activeRestRecord;
        $data['active_rest_record'] = $active ? $this->restRecordPayload($active) : null;
        $data['current_patient_name'] = $active?->patient_name;
        $data['current_patient_type'] = $active?->patient_type;
        $data['occupied_since'] = $active?->started_at?->toIso8601String();
        $data['resting_minutes'] = $active?->started_at
            ? max(0, (int) round($active->started_at->diffInMinutes(now())))
            : null;

        return $data;
    }

    public function listBeds(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthRestBed::where('tenant_id', $tenantId)->with('activeRestRecord');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['bed_type'])) {
            $query->where('bed_type', $filters['bed_type']);
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('bed_number', 'ilike', '%'.$search.'%')
                    ->orWhere('room_name', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderBy('sort_order')->orderBy('bed_number')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthRestBed $bed) => $this->bedPayload($bed));

        return $paginator;
    }

    public function showBed(string $tenantId, string $id): array
    {
        return $this->bedPayload($this->findHealthBed($tenantId, $id));
    }

    public function createBed(string $tenantId, array $data, User $actor): array
    {
        $bedNumber = trim((string) $data['bed_number']);
        $exists = HealthRestBed::where('tenant_id', $tenantId)->where('bed_number', $bedNumber)->exists();
        if ($exists) {
            $this->fail('bed_number', 'A bed with this number already exists.');
        }
        $bed = HealthRestBed::create([
            'tenant_id' => $tenantId,
            'bed_number' => $bedNumber,
            'room_name' => $data['room_name'] ?? 'Medical Room',
            'bed_type' => $data['bed_type'] ?? 'general',
            'status' => 'available',
            'notes' => $data['notes'] ?? null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        return $this->bedPayload($bed->fresh());
    }

    public function updateBed(string $tenantId, string $id, array $data, User $actor): array
    {
        $bed = $this->findHealthBed($tenantId, $id);
        $hasActive = HealthRestRecord::where('tenant_id', $tenantId)
            ->where('bed_id', $bed->id)
            ->where('status', 'resting')
            ->exists();

        if (array_key_exists('bed_number', $data)) {
            $bedNumber = trim((string) $data['bed_number']);
            $duplicate = HealthRestBed::where('tenant_id', $tenantId)
                ->where('bed_number', $bedNumber)
                ->where('id', '!=', $bed->id)
                ->exists();
            if ($duplicate) {
                $this->fail('bed_number', 'A bed with this number already exists.');
            }
            $bed->bed_number = $bedNumber;
        }
        if (array_key_exists('status', $data)) {
            if ($hasActive && $data['status'] !== 'occupied') {
                $this->fail('status', 'Cannot change the status of an occupied bed. Discharge the patient first.');
            }
            if (! $hasActive && $data['status'] === 'occupied') {
                $this->fail('status', 'Occupied status is set automatically when a patient is assigned.');
            }
            $bed->status = $data['status'];
        }
        if (array_key_exists('is_active', $data) && $hasActive && ! $data['is_active']) {
            $this->fail('is_active', 'Cannot deactivate a bed while a patient is resting on it.');
        }
        foreach (['room_name', 'bed_type', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $bed->{$field} = $data[$field];
            }
        }
        if (array_key_exists('is_active', $data)) {
            $bed->is_active = (bool) $data['is_active'];
        }
        if (array_key_exists('sort_order', $data)) {
            $bed->sort_order = (int) $data['sort_order'];
        }
        $bed->updated_by = $actor->id;
        $bed->save();

        return $this->bedPayload($bed->fresh());
    }

    public function deleteBed(string $tenantId, string $id): array
    {
        $bed = $this->findHealthBed($tenantId, $id);
        $hasActive = HealthRestRecord::where('tenant_id', $tenantId)
            ->where('bed_id', $bed->id)
            ->where('status', 'resting')
            ->exists();
        if ($hasActive) {
            $this->fail('bed', 'Cannot delete a bed while a patient is resting on it.');
        }
        $bed->delete();

        return ['deleted' => true, 'id' => $id];
    }

    // ===== Rest Records =====

    public function restRecordPayload(HealthRestRecord $record, bool $detail = false): array
    {
        $record->loadMissing(['bed', 'visit', 'discharger', 'creator']);
        $data = $record->toArray();
        $data['status_label'] = HealthRestRecord::STATUSES[$record->status] ?? $record->status;
        $data['bed_type'] = $record->bed?->bed_type;
        $data['bed_type_label'] = $record->bed ? (HealthRestBed::TYPES[$record->bed->bed_type] ?? $record->bed->bed_type) : null;
        $data['room_name'] = $record->bed?->room_name;
        $data['visit_code'] = $record->visit?->visit_code;
        $data['discharged_by_name'] = $this->healthDisplayName($record->discharger);
        $data['created_by_name'] = $this->healthDisplayName($record->creator);
        $data['is_resting'] = $record->status === 'resting';
        $data['duration_minutes'] = $record->started_at
            ? max(0, (int) round($record->started_at->diffInMinutes($record->ended_at ?? now())))
            : null;
        $expectedEnd = ($record->status === 'resting' && $record->started_at && $record->expected_duration_minutes)
            ? $record->started_at->copy()->addMinutes((int) $record->expected_duration_minutes)
            : null;
        $data['expected_end_at'] = $expectedEnd?->toIso8601String();
        $data['is_overdue'] = $expectedEnd !== null && $expectedEnd->lt(now());
        $data['parent_notified'] = $record->parent_notified_at !== null;
        $data['teacher_notified'] = $record->teacher_notified_at !== null;

        if ($detail && $record->visit) {
            $data['visit_summary'] = [
                'id' => $record->visit->id,
                'visit_code' => $record->visit->visit_code,
                'visit_type' => $record->visit->visit_type,
                'status' => $record->visit->status,
                'chief_complaint' => $record->visit->chief_complaint,
            ];
        }

        return $data;
    }

    public function assignRest(string $tenantId, array $data, User $actor): array
    {
        if (! empty($data['bed_id'])) {
            $bed = $this->findHealthBed($tenantId, $data['bed_id']);
            if (! $bed->is_active) {
                $this->fail('bed_id', 'Selected bed is inactive.');
            }
            $occupied = HealthRestRecord::where('tenant_id', $tenantId)
                ->where('bed_id', $bed->id)
                ->where('status', 'resting')
                ->exists();
            if ($bed->status !== 'available' || $occupied) {
                $this->fail('bed_id', 'Selected bed is not available.');
            }
        } else {
            $occupiedBedIds = HealthRestRecord::where('tenant_id', $tenantId)
                ->where('status', 'resting')
                ->whereNotNull('bed_id')
                ->pluck('bed_id')
                ->all();
            $bed = HealthRestBed::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->where('status', 'available')
                ->whereNotIn('id', $occupiedBedIds)
                ->orderBy('sort_order')
                ->orderBy('bed_number')
                ->first();
            if (! $bed) {
                $this->fail('bed_id', 'No rest bed is currently available.');
            }
        }

        $patient = [
            'patient_type' => null,
            'patient_id' => null,
            'patient_name' => null,
            'class_name' => null,
            'section_name' => null,
            'department' => null,
        ];
        $visitId = $data['visit_id'] ?? null;

        if ($visitId) {
            $visit = $this->findHealthVisit($tenantId, $visitId);
            $alreadyInVisit = HealthRestRecord::where('tenant_id', $tenantId)
                ->where('visit_id', $visit->id)
                ->where('status', 'resting')
                ->exists();
            if ($alreadyInVisit) {
                $this->fail('visit_id', 'This patient is already resting in the Medical Room.');
            }
            $patient = [
                'patient_type' => $visit->patient_type,
                'patient_id' => $visit->patient_id,
                'patient_name' => $visit->patient_name,
                'class_name' => $visit->class_name,
                'section_name' => $visit->section_name,
                'department' => $visit->department,
            ];
        } elseif (! empty($data['patient_type']) && (! empty($data['patient_id']) || ! empty($data['patient_code']))) {
            $snapshot = $this->patientSnapshot($tenantId, $data['patient_type'], $data['patient_id'] ?? $data['patient_code']);
            $patient = [
                'patient_type' => $snapshot['patient_type'],
                'patient_id' => $snapshot['patient_id'],
                'patient_name' => $snapshot['patient_name'],
                'class_name' => $snapshot['class_name'],
                'section_name' => $snapshot['section_name'],
                'department' => $snapshot['department'],
            ];
        } elseif (! empty($data['patient_name'])) {
            $patientType = $data['patient_type'] ?? 'visitor';
            $this->assertPatientType($patientType);
            $patient = [
                'patient_type' => $patientType,
                'patient_id' => null,
                'patient_name' => $data['patient_name'],
                'class_name' => $data['class_name'] ?? null,
                'section_name' => $data['section_name'] ?? null,
                'department' => $data['department'] ?? null,
            ];
        } else {
            $this->fail('patient_id', 'Patient is required.');
        }

        if ($patient['patient_id']) {
            $alreadyResting = HealthRestRecord::where('tenant_id', $tenantId)
                ->where('patient_type', $patient['patient_type'])
                ->where('patient_id', $patient['patient_id'])
                ->where('status', 'resting')
                ->first();
            if ($alreadyResting) {
                $this->fail('patient_id', 'Patient is already resting in bed '.($alreadyResting->bed_number ?: 'assigned').'.');
            }
        }

        $record = HealthRestRecord::create([
            'tenant_id' => $tenantId,
            'visit_id' => $visitId,
            'bed_id' => $bed->id,
            'bed_number' => $bed->bed_number,
            'patient_type' => $patient['patient_type'],
            'patient_id' => $patient['patient_id'],
            'patient_name' => $patient['patient_name'],
            'class_name' => $patient['class_name'],
            'section_name' => $patient['section_name'],
            'department' => $patient['department'],
            'started_at' => now(),
            'expected_duration_minutes' => $data['expected_duration_minutes'] ?? null,
            'status' => 'resting',
            'created_by' => $actor->id,
        ]);

        $bed->status = 'occupied';
        $bed->updated_by = $actor->id;
        $bed->save();

        $this->notifyRestAssigned($record, $bed);

        return $this->restRecordPayload($record->fresh(), true);
    }

    protected function notifyRestAssigned(HealthRestRecord $record, HealthRestBed $bed): void
    {
        if ($record->patient_type !== 'student' || ! $record->patient_id) {
            return;
        }
        $student = Student::where('tenant_id', $record->tenant_id)->find($record->patient_id);
        if (! $student) {
            return;
        }

        $variables = [
            'student_name' => $record->patient_name,
            'patient_name' => $record->patient_name,
            'student_code' => $student->student_id,
            'class' => $record->class_name ?? '',
            'section' => $record->section_name ?? '',
            'bed_number' => $record->bed_number ?? $bed->bed_number,
            'room_name' => $bed->room_name ?? 'Medical Room',
            'expected_duration' => $record->expected_duration_minutes
                ? $record->expected_duration_minutes.' minutes'
                : 'until discharged',
            'expected_duration_minutes' => $record->expected_duration_minutes,
            'started_at' => $record->started_at?->format('h:i A'),
            'time' => now()->format('h:i A'),
            'date' => now()->format('d M Y'),
            'school_name' => $this->healthSchoolName($record->tenant_id),
            'message' => 'Your child '.$record->patient_name.' is feeling unwell and is resting in the Medical Room.',
        ];

        $parentResult = $this->notifyStudentFamily($student, 'health.rest.parent_notice', $variables, ['sms']);
        $teacherResult = $this->notifyClassTeacher($student, 'health.rest.teacher_notice', $variables);

        $parentNotified = ((int) ($parentResult['queued'] ?? 0)) > 0;
        $teacherNotified = ((int) ($teacherResult['queued'] ?? 0)) > 0;

        $record->parent_notified_at = $parentNotified ? now() : null;
        $record->teacher_notified_at = $teacherNotified ? now() : null;
        $record->notification_result = [
            'parent' => $parentResult,
            'teacher' => $teacherResult,
        ];
        $record->save();
    }

    public function listRestRecords(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthRestRecord::where('tenant_id', $tenantId)->with(['bed', 'visit', 'discharger']);
        foreach (['status', 'patient_type', 'patient_id', 'bed_id', 'visit_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->where('started_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('started_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('patient_name', 'ilike', '%'.$search.'%')
                    ->orWhere('bed_number', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('started_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (HealthRestRecord $record) => $this->restRecordPayload($record));

        return $paginator;
    }

    public function showRestRecord(string $tenantId, string $id): array
    {
        return $this->restRecordPayload($this->findHealthRestRecord($tenantId, $id), true);
    }

    public function activeRest(string $tenantId): array
    {
        $records = HealthRestRecord::where('tenant_id', $tenantId)
            ->where('status', 'resting')
            ->with(['bed', 'visit'])
            ->orderBy('started_at')
            ->get();
        $beds = HealthRestBed::where('tenant_id', $tenantId)->where('is_active', true)->get();

        return [
            'generated_at' => now()->toIso8601String(),
            'bed_summary' => [
                'total' => $beds->count(),
                'available' => $beds->where('status', 'available')->count(),
                'occupied' => $beds->where('status', 'occupied')->count(),
                'maintenance' => $beds->where('status', 'maintenance')->count(),
            ],
            'resting_count' => $records->count(),
            'overdue_count' => $records
                ->filter(function (HealthRestRecord $record) {
                    if (! $record->started_at || ! $record->expected_duration_minutes) {
                        return false;
                    }

                    return $record->started_at->copy()->addMinutes((int) $record->expected_duration_minutes)->lt(now());
                })
                ->count(),
            'records' => $records->map(fn (HealthRestRecord $record) => $this->restRecordPayload($record))->values()->all(),
        ];
    }

    public function dischargeRest(string $tenantId, string $restId, array $data, User $actor): array
    {
        $record = $this->findHealthRestRecord($tenantId, $restId);
        if ($record->status !== 'resting') {
            $this->fail('status', 'Only resting patients can be discharged.');
        }
        $record->ended_at = now();
        $record->status = 'discharged';
        $record->discharge_notes = $data['discharge_notes'] ?? ($data['notes'] ?? null);
        $record->discharged_by = $actor->id;
        $record->save();

        if ($record->bed_id) {
            $bed = HealthRestBed::where('tenant_id', $tenantId)->find($record->bed_id);
            if ($bed) {
                $bed->status = $bed->is_active ? 'available' : 'maintenance';
                $bed->updated_by = $actor->id;
                $bed->save();
            }
        }

        return $this->restRecordPayload($record->fresh(), true);
    }
}
