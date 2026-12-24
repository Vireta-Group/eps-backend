<?php

namespace App\Services\Security;

use App\Models\SecurityGate;
use App\Models\SecurityGateLog;
use App\Models\SecurityGatePass;
use App\Models\SecurityGateSetting;
use App\Models\SecurityLateSlip;
use App\Models\SecurityStudentRelease;
use App\Models\Student;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\SecurityGateHelpers;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class SecurityLateService
{
    use SecurityGateHelpers;

    public function __construct(
        protected NotificationDispatchService $dispatcher,
        protected NotificationEngine $engine,
        protected SecurityGateService $gates
    ) {
    }

    // ===== Late Slips =====

    public function listLateSlips(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = SecurityLateSlip::with(['student', 'gateLog', 'gate'])->where('tenant_id', $tenantId);
        foreach (['student_id', 'status', 'late_level', 'gate_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date'])) {
            $query->where('slip_date', $filters['date']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('slip_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('slip_date', '<=', $filters['to']);
        }
        if (! empty($filters['month'])) {
            $month = $this->parseMonth($filters['month']);
            $query->whereBetween('slip_date', [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()]);
        }
        if (array_key_exists('parent_meeting_required', $filters) && $filters['parent_meeting_required'] !== null && $filters['parent_meeting_required'] !== '') {
            $query->where('parent_meeting_required', filter_var($filters['parent_meeting_required'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('slip_number', 'ilike', $like)
                    ->orWhereHas('student', function ($studentQuery) use ($like) {
                        $studentQuery->where('name_en', 'ilike', $like)
                            ->orWhere('name_bn', 'ilike', $like)
                            ->orWhere('student_id', 'ilike', $like);
                    });
            });
        }

        return $query->orderByDesc('slip_date')->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (SecurityLateSlip $slip) => $this->lateSlipPayload($slip));
    }

    public function findLateSlip(string $tenantId, string $id): SecurityLateSlip
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $slip = SecurityLateSlip::with(['student', 'gateLog', 'gate'])->where('tenant_id', $tenantId)->find($id);
        if (! $slip) {
            abort(404);
        }

        return $slip;
    }

    public function slipData(SecurityLateSlip $slip): array
    {
        return $this->lateSlipPayload($slip);
    }

    public function createLateSlip(string $tenantId, array $data, User $actor): array
    {
        $identifier = $data['student_id'] ?? $data['student_code'] ?? $data['code'] ?? null;
        $student = $this->resolveStudent($tenantId, $identifier);
        $setting = $this->settingRow($tenantId);
        $log = null;
        $gate = null;
        $lateLevel = $data['late_level'] ?? 'late';

        if (! empty($data['gate_log_id'])) {
            if (! Str::isUuid($data['gate_log_id'])) {
                $this->fail('gate_log_id', 'Gate log not found.');
            }
            $log = SecurityGateLog::where('tenant_id', $tenantId)->find($data['gate_log_id']);
            if (! $log) {
                $this->fail('gate_log_id', 'Gate log not found.');
            }
            if ($log->person_type !== 'student' || $log->person_id !== $student->id) {
                $this->fail('gate_log_id', 'Gate log does not belong to this student.');
            }
            if (SecurityLateSlip::where('tenant_id', $tenantId)->where('gate_log_id', $log->id)->exists()) {
                $this->fail('gate_log_id', 'Late slip already exists for this gate log.');
            }
            $gate = $log->gate_id ? SecurityGate::where('tenant_id', $tenantId)->find($log->gate_id) : null;
            $arrival = $log->occurred_at;
            $lateLevel = $log->late_level ?: $lateLevel;
        } else {
            $arrival = $this->parseOccurredAt($data['arrival_time'] ?? null);
            if (! empty($data['gate_id'])) {
                if (! Str::isUuid($data['gate_id'])) {
                    $this->fail('gate_id', 'Gate not found.');
                }
                $gate = SecurityGate::where('tenant_id', $tenantId)->find($data['gate_id']);
                if (! $gate) {
                    $this->fail('gate_id', 'Gate not found.');
                }
            }
        }
        if (! in_array($lateLevel, SecurityGateLog::LATE_LEVELS, true)) {
            $this->fail('late_level', 'Invalid late level.');
        }

        $arrivalDate = $arrival->toDateString();
        $prefix = 'LS-'.$arrival->format('Ymd').'-';
        $slipNumber = $this->nextNumber(SecurityLateSlip::class, $tenantId, 'slip_number', $prefix);
        $threshold = max(1, (int) $setting->late_parent_meeting_threshold);
        $existingCount = SecurityLateSlip::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->whereBetween('slip_date', [$arrival->copy()->startOfMonth()->toDateString(), $arrival->copy()->endOfMonth()->toDateString()])
            ->count();
        $monthlyCount = $existingCount + 1;
        $meetingRequired = (bool) ($data['parent_meeting_required'] ?? false) || $monthlyCount >= $threshold;
        $signature = $data['gate_staff_signature'] ?? ($actor->name_en ?: $actor->name_bn ?: $actor->email);

        $slip = SecurityLateSlip::create([
            'tenant_id' => $tenantId,
            'student_id' => $student->id,
            'gate_log_id' => $log?->id,
            'gate_id' => $gate?->id,
            'slip_number' => $slipNumber,
            'slip_date' => $arrivalDate,
            'arrival_time' => $arrival,
            'late_level' => $lateLevel,
            'reason' => $data['reason'] ?? null,
            'gate_staff_signature' => $signature,
            'issued_by' => $actor->id,
            'status' => SecurityLateSlip::STATUS_ISSUED,
            'parent_meeting_required' => $meetingRequired,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        $notified = 0;
        $parentIds = $this->studentParentUserIds($student);
        $guardian = $this->primaryGuardian($student);
        $studentName = $student->name_en ?: $student->name_bn ?: $student->student_id;
        $variables = $this->parentVariables($student, $arrival, [
            'late_level' => $lateLevel,
            'late_level_label' => ucwords(str_replace('_', ' ', $lateLevel)),
            'message' => sprintf('Your child %s arrived late at school at %s.', $studentName, $arrival->format('h:i A')),
        ]);
        if ($parentIds) {
            $result = $this->engine->trigger($tenantId, 'security.student.late_entry', $variables, ['user_ids' => $parentIds]);
            $notified += (int) ($result['queued'] ?? 0);
        }
        if ($notified === 0 && $guardian) {
            $notified += $this->queueGuardianDirect($tenantId, 'security.student.late_entry', $variables, $guardian);
        }
        if ($notified > 0) {
            $slip->update(['parent_notified_at' => now()]);
        }
        if ($meetingRequired) {
            $meetingVariables = array_merge($variables, [
                'late_count' => $monthlyCount,
                'threshold' => $threshold,
                'month' => $arrival->format('F Y'),
                'message' => sprintf('%s has been late %d times this month. A parent meeting is required.', $studentName, $monthlyCount),
            ]);
            $meetingRecipients = array_values(array_unique(array_merge($parentIds, $this->classTeacherUserIds($student))));
            if ($meetingRecipients) {
                $this->engine->trigger($tenantId, 'security.student.late_threshold', $meetingVariables, ['user_ids' => $meetingRecipients]);
            }
            if (! $parentIds && $guardian) {
                $this->queueGuardianDirect($tenantId, 'security.student.late_threshold', $meetingVariables, $guardian);
            }
        }

        return [
            'slip' => $this->lateSlipPayload($slip->fresh()),
            'monthly_late_count' => $monthlyCount,
            'threshold' => $threshold,
            'parent_notified' => $notified > 0,
            'notifications_queued' => $notified,
            'message' => 'Late slip issued.',
        ];
    }

    public function confirmLateSlip(SecurityLateSlip $slip, array $data, User $actor): array
    {
        $slip->update([
            'status' => SecurityLateSlip::STATUS_CONFIRMED,
            'teacher_confirmed_by' => $actor->id,
            'teacher_confirmed_at' => now(),
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $slip->notes,
        ]);

        return [
            'slip' => $this->lateSlipPayload($slip->fresh()),
            'message' => 'Late slip confirmed by class teacher.',
        ];
    }

    public function printLateSlip(SecurityLateSlip $slip): array
    {
        $slip->loadMissing(['student', 'gateLog', 'gate']);
        $printHtml = $this->lateSlipPrintHtml($slip);
        $slip->increment('print_count');
        $slip->update(['last_printed_at' => now()]);
        $slip->refresh();

        return [
            'print' => [
                'supported' => true,
                'format' => 'pdf_ready_html',
                'slip_number' => $slip->slip_number,
                'print_count' => $slip->print_count,
                'last_printed_at' => $slip->last_printed_at?->toIso8601String(),
            ],
            'print_html' => $printHtml,
            'slip' => $this->lateSlipPayload($slip),
        ];
    }

    protected function lateSlipPrintHtml(SecurityLateSlip $slip): string
    {
        $tenant = Tenant::find($slip->tenant_id);
        $student = $slip->student;
        $studentName = $student?->name_en ?: $student?->name_bn ?: $student?->student_id;
        $class = $slip->gateLog?->class_name ?? $student?->currentAcademic?->schoolClass?->class_name ?? '-';
        $section = $slip->gateLog?->section_name ?? $student?->currentAcademic?->schoolSection?->section_name ?? '-';
        $arrival = $slip->arrival_time?->format('d M Y, h:i A') ?? '-';
        $lateLevel = ucwords(str_replace('_', ' ', (string) ($slip->late_level ?? 'late')));
        $reason = $slip->reason ? nl2br(e($slip->reason)) : '-';

        $body = '<div style="border:2px solid #0f172a;border-radius:8px;padding:20px;max-width:680px;margin:0 auto;">'
            .'<h1 style="margin:0 0 2px;font-size:20px;">'.e($tenant?->name_en ?? 'School').'</h1>'
            .'<p style="margin:0 0 12px;color:#b91c1c;font-weight:bold;">LATE ENTRY SLIP</p>'
            .'<table style="width:100%;border-collapse:collapse;font-size:14px;">'
            .'<tr><td style="padding:4px 8px;width:180px;"><strong>Slip No.</strong></td><td style="padding:4px 8px;">'.e($slip->slip_number).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Student</strong></td><td style="padding:4px 8px;">'.e(($studentName ?? '-').' ('.$student?->student_id.')').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Class / Section</strong></td><td style="padding:4px 8px;">'.e($class.' / '.$section).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Arrival Time</strong></td><td style="padding:4px 8px;">'.e($arrival).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Late Level</strong></td><td style="padding:4px 8px;">'.e($lateLevel).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Reason</strong></td><td style="padding:4px 8px;">'.$reason.'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Gate Staff Signature</strong></td><td style="padding:4px 8px;">'.e($slip->gate_staff_signature ?? '-').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Class Teacher Confirm</strong></td><td style="padding:4px 8px;">'.e($slip->teacher_confirmed_at ? 'Confirmed on '.$slip->teacher_confirmed_at->format('d M Y, h:i A') : 'Pending').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Parent Meeting Required</strong></td><td style="padding:4px 8px;">'.($slip->parent_meeting_required ? 'Yes' : 'No').'</td></tr>'
            .'</table>'
            .'<p style="margin:16px 0 0;font-size:12px;color:#475569;">Printed: '.e(now()->format('d M Y, h:i A')).' | Print count: '.e((string) $slip->print_count).'</p>'
            .'</div>';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Late Slip - '.e($slip->slip_number).'</title></head><body style="font-family:Arial,sans-serif;color:#0f172a;padding:24px;">'.$body.'</body></html>';
    }

    // ===== Student Releases =====

    public function listReleases(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = SecurityStudentRelease::with(['student', 'gatePass', 'gate'])->where('tenant_id', $tenantId);
        foreach (['student_id', 'gate_pass_id', 'gate_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (array_key_exists('id_verified', $filters) && $filters['id_verified'] !== null && $filters['id_verified'] !== '') {
            $query->where('id_verified', filter_var($filters['id_verified'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date'])) {
            $query->whereDate('released_at', $filters['date']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('released_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('released_at', '<=', $filters['to']);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('released_to_name', 'ilike', $like)
                    ->orWhere('id_number', 'ilike', $like)
                    ->orWhereHas('student', function ($studentQuery) use ($like) {
                        $studentQuery->where('name_en', 'ilike', $like)
                            ->orWhere('name_bn', 'ilike', $like)
                            ->orWhere('student_id', 'ilike', $like);
                    });
            });
        }

        return $query->orderByDesc('released_at')
            ->paginate($perPage)
            ->through(fn (SecurityStudentRelease $release) => $this->releasePayload($release));
    }

    public function findRelease(string $tenantId, string $id): SecurityStudentRelease
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $release = SecurityStudentRelease::with(['student', 'gatePass', 'gate'])->where('tenant_id', $tenantId)->find($id);
        if (! $release) {
            abort(404);
        }

        return $release;
    }

    public function releaseData(SecurityStudentRelease $release): array
    {
        return $this->releasePayload($release);
    }

    public function createRelease(string $tenantId, array $data, User $actor): array
    {
        $identifier = $data['student_id'] ?? $data['student_code'] ?? $data['code'] ?? null;
        $student = $this->resolveStudent($tenantId, $identifier);
        $releasedAt = $this->parseOccurredAt($data['released_at'] ?? null);
        $pass = null;
        $log = null;

        if (! empty($data['gate_pass_id'])) {
            if (! Str::isUuid($data['gate_pass_id'])) {
                $this->fail('gate_pass_id', 'Gate pass not found.');
            }
            $pass = SecurityGatePass::where('tenant_id', $tenantId)->find($data['gate_pass_id']);
            if (! $pass) {
                $this->fail('gate_pass_id', 'Gate pass not found.');
            }
            $this->validatePassForHolder($pass, 'student', $student->id, ['issued', 'approved']);
        }
        if (! empty($data['gate_log_id'])) {
            if (! Str::isUuid($data['gate_log_id'])) {
                $this->fail('gate_log_id', 'Gate log not found.');
            }
            $log = SecurityGateLog::where('tenant_id', $tenantId)->find($data['gate_log_id']);
            if (! $log) {
                $this->fail('gate_log_id', 'Gate log not found.');
            }
            if ($log->person_type !== 'student' || $log->person_id !== $student->id) {
                $this->fail('gate_log_id', 'Gate log does not belong to this student.');
            }
        }

        $gateId = $data['gate_id'] ?? $log?->gate_id ?? null;
        if ($gateId && ! Str::isUuid($gateId)) {
            $this->fail('gate_id', 'Gate not found.');
        }
        if ($gateId && ! SecurityGate::where('tenant_id', $tenantId)->where('id', $gateId)->exists()) {
            $this->fail('gate_id', 'Gate not found.');
        }

        if ($pass && ! $log) {
            $exit = $this->gates->recordStudentExit($tenantId, [
                'student_id' => $student->id,
                'gate_id' => $data['gate_id'] ?? null,
                'method' => $data['method'] ?? 'manual',
                'occurred_at' => $releasedAt->toDateTimeString(),
                'gate_pass_id' => $pass->id,
                'picked_by_parent' => true,
                'reason' => $data['reason'] ?? null,
                'notes' => $data['notes'] ?? null,
            ], $actor);
            $log = SecurityGateLog::where('tenant_id', $tenantId)->find($exit['log_id'] ?? null);
            if ($log) {
                $releasedAt = $log->occurred_at;
                $gateId = $gateId ?: $log->gate_id;
            }
        } elseif ($pass && $log && ! $pass->used_at) {
            $this->markPassUsedOnExit($pass, $log, $actor->id);
        }

        $release = SecurityStudentRelease::create([
            'tenant_id' => $tenantId,
            'student_id' => $student->id,
            'gate_log_id' => $log?->id,
            'gate_pass_id' => $pass?->id,
            'gate_id' => $gateId,
            'released_at' => $releasedAt,
            'released_to_name' => $data['released_to_name'],
            'relation' => $data['relation'],
            'id_type' => $data['id_type'] ?? null,
            'id_number' => $data['id_number'] ?? null,
            'id_verified' => (bool) ($data['id_verified'] ?? false),
            'verified_by' => ! empty($data['id_verified']) ? $actor->id : null,
            'reason' => $data['reason'] ?? null,
            'parent_contact' => $data['parent_contact'] ?? null,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        return [
            'release' => $this->releasePayload($release->fresh()),
            'log' => $log ? $this->logPayload($log->fresh()) : null,
            'message' => 'Student release record created.',
        ];
    }

    // ===== Dashboard & Reports =====

    public function dashboard(string $tenantId): array
    {
        $setting = $this->settingRow($tenantId);
        $date = now()->toDateString();
        $summary = $this->dailySummary($tenantId, $date);
        $recentLogs = SecurityGateLog::with('gate')->where('tenant_id', $tenantId)
            ->orderByDesc('occurred_at')->limit(15)->get()
            ->map(fn (SecurityGateLog $log) => $this->logPayload($log))->all();
        $pendingSlips = SecurityLateSlip::with(['student', 'gateLog', 'gate'])->where('tenant_id', $tenantId)
            ->where('status', SecurityLateSlip::STATUS_ISSUED)->orderByDesc('created_at')->limit(10)->get();
        $gates = SecurityGate::where('tenant_id', $tenantId)->get();
        $unauthorizedTodayCount = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('status', 'unauthorized_exit')->whereDate('log_date', $date)->count();
        $unauthorizedToday = SecurityGateLog::with('gate')->where('tenant_id', $tenantId)
            ->where('status', 'unauthorized_exit')->whereDate('log_date', $date)
            ->orderByDesc('occurred_at')->limit(10)->get()
            ->map(fn (SecurityGateLog $log) => $this->logPayload($log))->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'date' => $date,
            'settings' => [
                'school_start_time' => $this->formatTimeValue($setting->school_start_time),
                'school_end_time' => $this->formatTimeValue($setting->school_end_time),
                'staff_start_time' => $this->formatTimeValue($setting->staff_start_time),
                'staff_end_time' => $this->formatTimeValue($setting->staff_end_time),
                'late_grace_minutes' => (int) $setting->late_grace_minutes,
                'late_parent_meeting_threshold' => (int) $setting->late_parent_meeting_threshold,
            ],
            'summary' => $summary,
            'gates' => [
                'total' => $gates->count(),
                'active' => $gates->where('status', 'active')->count(),
                'inactive' => $gates->where('status', 'inactive')->count(),
                'maintenance' => $gates->where('status', 'maintenance')->count(),
            ],
            'gate_passes' => [
                'pending_approval' => SecurityGatePass::where('tenant_id', $tenantId)->where('status', SecurityGatePass::STATUS_PENDING)->count(),
                'approved' => SecurityGatePass::where('tenant_id', $tenantId)->where('status', SecurityGatePass::STATUS_APPROVED)->count(),
                'issued' => SecurityGatePass::where('tenant_id', $tenantId)->where('status', SecurityGatePass::STATUS_ISSUED)->count(),
            ],
            'pending_late_slips_count' => SecurityLateSlip::where('tenant_id', $tenantId)->where('status', SecurityLateSlip::STATUS_ISSUED)->count(),
            'pending_late_slips' => $pendingSlips->map(fn (SecurityLateSlip $slip) => $this->lateSlipPayload($slip))->values()->all(),
            'unauthorized_exits_today_count' => $unauthorizedTodayCount,
            'unauthorized_exits_today' => $unauthorizedToday,
            'recent_logs' => $recentLogs,
        ];
    }

    public function dailySummary(string $tenantId, ?string $date = null): array
    {
        $date = $date ? Carbon::parse($date)->toDateString() : now()->toDateString();
        $logs = SecurityGateLog::with('gate')->where('tenant_id', $tenantId)
            ->where('log_date', $date)->orderBy('occurred_at')->get();

        $studentLogs = $logs->where('person_type', 'student')->values();
        $staffLogs = $logs->where('person_type', 'staff')->values();
        $latestStudent = $studentLogs->groupBy('person_id')->map(fn ($items) => $items->sortByDesc(fn (SecurityGateLog $log) => $log->occurred_at->getTimestamp())->first());
        $latestStaff = $staffLogs->groupBy('person_id')->map(fn ($items) => $items->sortByDesc(fn (SecurityGateLog $log) => $log->occurred_at->getTimestamp())->first());

        $studentEntries = $studentLogs->where('log_type', 'entry')->count();
        $studentExits = $studentLogs->where('log_type', 'exit')->count();
        $staffEntries = $staffLogs->where('log_type', 'entry')->count();
        $staffExits = $staffLogs->where('log_type', 'exit')->count();
        $studentLate = $studentLogs->where('log_type', 'entry')->where('status', 'late')->count();
        $staffLate = $staffLogs->where('log_type', 'entry')->where('status', 'late')->count();
        $reentryCount = $studentLogs->where('log_type', 'entry')->where('status', 'reentry')->count();
        $studentEarly = $studentLogs->where('log_type', 'exit')->where('status', 'early_departure')->count();
        $staffEarly = $staffLogs->where('log_type', 'exit')->where('status', 'early_departure')->count();
        $unauthorized = $studentLogs->where('status', 'unauthorized_exit')->count();
        $afterHours = $staffLogs->where('status', 'after_hours_exit')->count();

        $gateWise = $logs->groupBy(fn (SecurityGateLog $log) => $log->gate_id ?: 'none')
            ->map(function ($items, $gateId) {
                $first = $items->first();

                return [
                    'gate_id' => $gateId === 'none' ? null : $gateId,
                    'gate_name' => $first->gate?->name,
                    'gate_code' => $first->gate?->code,
                    'entry_count' => $items->where('log_type', 'entry')->count(),
                    'exit_count' => $items->where('log_type', 'exit')->count(),
                    'late_count' => $items->where('status', 'late')->count(),
                    'early_departure_count' => $items->where('status', 'early_departure')->count(),
                    'unauthorized_exit_count' => $items->where('status', 'unauthorized_exit')->count(),
                ];
            })->values()->all();

        $methodWise = $logs->groupBy('method')->map(fn ($items, $method) => [
            'method' => $method,
            'count' => $items->count(),
        ])->values()->all();

        return [
            'date' => $date,
            'total_entries' => $studentEntries + $staffEntries,
            'total_exits' => $studentExits + $staffExits,
            'student_entries' => $studentEntries,
            'student_exits' => $studentExits,
            'student_currently_inside' => $latestStudent->filter(fn ($log) => $log && $log->log_type === 'entry')->count(),
            'staff_entries' => $staffEntries,
            'staff_exits' => $staffExits,
            'staff_currently_inside' => $latestStaff->filter(fn ($log) => $log && $log->log_type === 'entry')->count(),
            'late_entry_count' => $studentLate + $staffLate,
            'student_late_count' => $studentLate,
            'staff_late_count' => $staffLate,
            'reentry_count' => $reentryCount,
            'early_departure_count' => $studentEarly + $staffEarly,
            'student_early_departure_count' => $studentEarly,
            'staff_early_departure_count' => $staffEarly,
            'unauthorized_exit_count' => $unauthorized,
            'after_hours_exit_count' => $afterHours,
            'late_slips_count' => SecurityLateSlip::where('tenant_id', $tenantId)->where('slip_date', $date)->count(),
            'pending_late_slips' => SecurityLateSlip::where('tenant_id', $tenantId)->where('slip_date', $date)->where('status', SecurityLateSlip::STATUS_ISSUED)->count(),
            'gate_wise' => $gateWise,
            'method_wise' => $methodWise,
        ];
    }

    protected function parseMonth(?string $month): Carbon
    {
        if (! $month) {
            return now()->startOfMonth();
        }
        try {
            if (preg_match('/^\d{4}-\d{2}$/', $month)) {
                return Carbon::createFromFormat('Y-m', $month)->startOfMonth();
            }

            return Carbon::parse($month)->startOfMonth();
        } catch (\Throwable $e) {
            $this->fail('month', 'Invalid month format. Use YYYY-MM.');
        }
    }

    public function lateReport(string $tenantId, array $filters): array
    {
        $start = $this->parseMonth($filters['month'] ?? null);
        $end = $start->copy()->endOfMonth();
        $from = $start->toDateString();
        $to = $end->toDateString();
        $type = $filters['type'] ?? 'all';
        $setting = $this->settingRow($tenantId);
        $threshold = max(1, (int) $setting->late_parent_meeting_threshold);
        $studentStart = $this->timeToMinutes($setting->school_start_time);
        $staffStart = $this->timeToMinutes($setting->staff_start_time);

        $base = SecurityGateLog::with('gate')->where('tenant_id', $tenantId)
            ->whereBetween('log_date', [$from, $to])
            ->where('log_type', 'entry')
            ->where('status', 'late');

        $studentLogs = collect();
        $studentRecords = [];
        if ($type !== 'staff') {
            $studentQuery = (clone $base)->where('person_type', 'student');
            if (! empty($filters['student_id'])) {
                $studentQuery->where('person_id', $filters['student_id']);
            }
            if (! empty($filters['school_class_id'])) {
                $studentQuery->where('school_class_id', $filters['school_class_id']);
            }
            if (! empty($filters['school_section_id'])) {
                $studentQuery->where('school_section_id', $filters['school_section_id']);
            }
            $studentLogs = $studentQuery->orderBy('occurred_at')->get();
            $slips = SecurityLateSlip::with(['student', 'gateLog', 'gate'])->where('tenant_id', $tenantId)
                ->whereBetween('slip_date', [$from, $to])->get();
            $studentRecords = $studentLogs->groupBy('person_id')->map(function ($logs, $studentId) use ($slips, $studentStart, $threshold) {
                $first = $logs->first();
                $studentSlips = $slips->where('student_id', $studentId);
                $lateMinutes = $logs->sum(fn (SecurityGateLog $log) => max(0, ($log->occurred_at->hour * 60 + $log->occurred_at->minute) - $studentStart));
                $levels = [];
                foreach (SecurityGateLog::LATE_LEVELS as $level) {
                    $levels[$level] = $logs->where('late_level', $level)->count();
                }

                return [
                    'student_id' => $studentId,
                    'student_name' => $first->person_name,
                    'student_code' => $first->person_code,
                    'class_name' => $first->class_name,
                    'section_name' => $first->section_name,
                    'roll_number' => $first->roll_number,
                    'late_count' => $logs->count(),
                    'total_late_minutes' => $lateMinutes,
                    'late_levels' => $levels,
                    'late_dates' => $logs->map(fn (SecurityGateLog $log) => $log->occurred_at->format('Y-m-d'))->unique()->values()->all(),
                    'slips_count' => $studentSlips->count(),
                    'parent_meeting_required' => $studentSlips->contains(fn ($slip) => (bool) $slip->parent_meeting_required),
                    'is_habitual' => $logs->count() >= $threshold,
                ];
            })->sortByDesc('late_count')->values()->all();
        }

        $staffLogs = collect();
        $staffRecords = [];
        if ($type !== 'student') {
            $staffQuery = (clone $base)->where('person_type', 'staff');
            if (! empty($filters['staff_id'])) {
                $staffQuery->where('person_id', $filters['staff_id']);
            }
            $staffLogs = $staffQuery->orderBy('occurred_at')->get();
            $staffRecords = $staffLogs->groupBy('person_id')->map(function ($logs, $staffId) use ($staffStart, $threshold) {
                $first = $logs->first();
                $lateMinutes = $logs->sum(fn (SecurityGateLog $log) => max(0, ($log->occurred_at->hour * 60 + $log->occurred_at->minute) - $staffStart));
                $levels = [];
                foreach (SecurityGateLog::LATE_LEVELS as $level) {
                    $levels[$level] = $logs->where('late_level', $level)->count();
                }

                return [
                    'staff_id' => $staffId,
                    'staff_name' => $first->person_name,
                    'staff_code' => $first->person_code,
                    'department' => $first->department,
                    'designation' => $first->designation,
                    'late_count' => $logs->count(),
                    'total_late_minutes' => $lateMinutes,
                    'late_levels' => $levels,
                    'late_dates' => $logs->map(fn (SecurityGateLog $log) => $log->occurred_at->format('Y-m-d'))->unique()->values()->all(),
                    'is_habitual' => $logs->count() >= $threshold,
                ];
            })->sortByDesc('late_count')->values()->all();
        }

        $slipsForReport = SecurityLateSlip::where('tenant_id', $tenantId)->whereBetween('slip_date', [$from, $to])->get();

        return [
            'month' => $start->format('Y-m'),
            'month_label' => $start->format('F Y'),
            'from' => $from,
            'to' => $to,
            'threshold' => $threshold,
            'summary' => [
                'student_late_total' => $studentLogs->count(),
                'staff_late_total' => $staffLogs->count(),
                'unique_late_students' => count($studentRecords),
                'unique_late_staff' => count($staffRecords),
                'slips_total' => $slipsForReport->count(),
                'pending_confirmation' => $slipsForReport->where('status', SecurityLateSlip::STATUS_ISSUED)->count(),
                'parent_meeting_required_students' => $slipsForReport->where('parent_meeting_required', true)->pluck('student_id')->unique()->count(),
            ],
            'students' => array_values($studentRecords),
            'staff' => array_values($staffRecords),
            'habitual_late_comers' => [
                'students' => array_values(array_filter($studentRecords, fn ($record) => $record['is_habitual'])),
                'staff' => array_values(array_filter($staffRecords, fn ($record) => $record['is_habitual'])),
            ],
        ];
    }

    public function earlyDepartureReport(string $tenantId, array $filters): array
    {
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from'])->toDateString() : now()->toDateString();
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to'])->toDateString() : $from;
        $query = SecurityGateLog::with('gate')->where('tenant_id', $tenantId)
            ->whereBetween('log_date', [$from, $to])
            ->where('status', 'early_departure');
        if (! empty($filters['person_type'])) {
            $query->where('person_type', $filters['person_type']);
        }
        $logs = $query->orderByDesc('occurred_at')->get();
        $releases = SecurityStudentRelease::with(['student', 'gatePass', 'gate'])->where('tenant_id', $tenantId)
            ->whereDate('released_at', '>=', $from)
            ->whereDate('released_at', '<=', $to)
            ->orderByDesc('released_at')->get();

        return [
            'from' => $from,
            'to' => $to,
            'summary' => [
                'total_early_departures' => $logs->count(),
                'student_early_departures' => $logs->where('person_type', 'student')->count(),
                'staff_early_departures' => $logs->where('person_type', 'staff')->count(),
                'authorized_with_gate_pass' => $logs->whereNotNull('gate_pass_id')->count(),
                'release_records' => $releases->count(),
            ],
            'early_departures' => $logs->map(fn (SecurityGateLog $log) => $this->logPayload($log))->values()->all(),
            'releases' => $releases->map(fn (SecurityStudentRelease $release) => $this->releasePayload($release))->values()->all(),
        ];
    }

    public function unauthorizedExitReport(string $tenantId, array $filters): array
    {
        $from = ! empty($filters['from']) ? Carbon::parse($filters['from'])->toDateString() : now()->toDateString();
        $to = ! empty($filters['to']) ? Carbon::parse($filters['to'])->toDateString() : $from;
        $query = SecurityGateLog::with('gate')->where('tenant_id', $tenantId)
            ->where('status', 'unauthorized_exit')
            ->whereBetween('log_date', [$from, $to]);
        foreach (['gate_id', 'person_type', 'school_class_id', 'school_section_id'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        $logs = $query->orderByDesc('occurred_at')->get();

        return [
            'from' => $from,
            'to' => $to,
            'summary' => [
                'total_unauthorized_exits' => $logs->count(),
                'students' => $logs->where('person_type', 'student')->count(),
                'staff' => $logs->where('person_type', 'staff')->count(),
                'alerts_sent' => $logs->whereNotNull('alert_sent_at')->count(),
                'parents_notified' => $logs->whereNotNull('parent_notified_at')->count(),
            ],
            'unauthorized_exits' => $logs->map(fn (SecurityGateLog $log) => $this->logPayload($log))->values()->all(),
        ];
    }
}
