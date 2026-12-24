<?php

namespace App\Services\Security;

use App\Models\SecurityGatePass;
use App\Models\SecurityGatePassEvent;
use App\Models\Student;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\SecurityGateHelpers;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class SecurityGatePassService
{
    use SecurityGateHelpers;

    public function __construct(
        protected NotificationDispatchService $dispatcher,
        protected NotificationEngine $engine,
        protected SecurityGateService $gates
    ) {
    }

    public function listPasses(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $this->expireOverduePasses($tenantId);
        $query = SecurityGatePass::with('approver')->where('tenant_id', $tenantId);
        foreach (['holder_type', 'holder_id', 'status', 'pass_type'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (array_key_exists('is_reentry', $filters) && $filters['is_reentry'] !== null && $filters['is_reentry'] !== '') {
            $query->where('is_reentry', filter_var($filters['is_reentry'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['date'])) {
            $query->whereDate('created_at', $filters['date']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }
        if (! empty($filters['search'])) {
            $like = '%'.$filters['search'].'%';
            $query->where(function ($where) use ($like) {
                $where->where('pass_number', 'ilike', $like)
                    ->orWhere('holder_name', 'ilike', $like)
                    ->orWhere('holder_code', 'ilike', $like);
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (SecurityGatePass $pass) => $this->payload($pass));
    }

    public function findPass(string $tenantId, string $id): SecurityGatePass
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $pass = SecurityGatePass::with(['approver', 'events'])->where('tenant_id', $tenantId)->find($id);
        if (! $pass) {
            abort(404);
        }
        $this->expirePassIfOverdue($pass);

        return $pass->fresh(['approver', 'events']);
    }

    public function payload(SecurityGatePass $pass, bool $detail = false): array
    {
        $pass->loadMissing('approver');
        $data = $pass->toArray();
        $data['holder_type_label'] = ucfirst((string) $pass->holder_type);
        $data['pass_type_label'] = SecurityGatePass::TYPES[$pass->holder_type][$pass->pass_type] ?? $pass->pass_type;
        $data['status_label'] = ucfirst((string) $pass->status);
        $data['is_expired'] = $pass->expires_at ? $pass->expires_at->isPast() : false;
        $data['approved_by_name'] = $pass->approver?->name_en ?: $pass->approver?->name_bn;
        if ($detail) {
            $pass->loadMissing('events');
            $data['events'] = $pass->events->map(fn (SecurityGatePassEvent $event) => [
                'id' => $event->id,
                'event_type' => $event->event_type,
                'actor_id' => $event->actor_id,
                'notes' => $event->notes,
                'created_at' => $event->created_at?->toIso8601String(),
            ])->values()->all();
        }

        return $data;
    }

    protected function recordEvent(SecurityGatePass $pass, string $eventType, ?User $actor, ?string $notes = null): void
    {
        SecurityGatePassEvent::create([
            'tenant_id' => $pass->tenant_id,
            'gate_pass_id' => $pass->id,
            'event_type' => $eventType,
            'actor_id' => $actor?->id,
            'notes' => $notes,
        ]);
    }

    public function createPass(string $tenantId, array $data, User $actor): array
    {
        $holderType = $data['holder_type'] ?? 'student';
        if (! in_array($holderType, SecurityGatePass::HOLDER_TYPES, true)) {
            $this->fail('holder_type', 'Invalid holder type.');
        }
        $passType = $data['pass_type'] ?? null;
        $validTypes = array_keys(SecurityGatePass::TYPES[$holderType] ?? []);
        if (! $passType || ! in_array($passType, $validTypes, true)) {
            $this->fail('pass_type', 'Invalid pass type for '.$holderType.'.');
        }

        $payload = [
            'tenant_id' => $tenantId,
            'holder_type' => $holderType,
            'pass_type' => $passType,
            'purpose' => $data['purpose'],
            'is_reentry' => $passType === 'reentry' || ! empty($data['is_reentry']),
            'approver_role' => $holderType === 'student' ? 'class_teacher_or_admin' : ($holderType === 'staff' ? 'department_head_or_admin' : 'admin'),
            'status' => SecurityGatePass::STATUS_PENDING,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ];

        if ($holderType === 'student') {
            $student = $this->resolveStudent($tenantId, $data['holder_id'] ?? $data['holder_code'] ?? $data['student_id'] ?? $data['code'] ?? null);
            $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
            $academic = $student->currentAcademic;
            $payload['holder_id'] = $student->id;
            $payload['holder_code'] = $student->student_id;
            $payload['holder_name'] = $student->name_en ?: $student->name_bn ?: $student->student_id;
            $payload['holder_photo_url'] = $student->photo_url;
            $payload['school_class_id'] = $academic?->school_class_id;
            $payload['school_section_id'] = $academic?->school_section_id;
            $payload['class_name'] = $academic?->schoolClass?->class_name;
            $payload['section_name'] = $academic?->schoolSection?->section_name;
        } elseif ($holderType === 'staff') {
            $staff = $this->resolveStaff($tenantId, [
                'staff_type' => $data['staff_type'] ?? null,
                'staff_id' => $data['holder_id'] ?? $data['staff_id'] ?? null,
                'staff_code' => $data['holder_code'] ?? $data['code'] ?? null,
                'user_id' => $data['user_id'] ?? null,
            ]);
            $payload['holder_id'] = $staff['staff_id'];
            $payload['holder_code'] = $staff['staff_code'];
            $payload['holder_name'] = $staff['staff_name'];
            $payload['holder_photo_url'] = $staff['photo_url'] ?? null;
            $payload['department'] = $staff['department'];
        } else {
            $holderName = trim((string) ($data['holder_name'] ?? $data['name'] ?? ''));
            if ($holderName === '') {
                $this->fail('holder_name', 'Visitor name is required.');
            }
            $holderId = $data['holder_id'] ?? null;
            if ($holderId && Str::isUuid($holderId)) {
                $payload['holder_id'] = $holderId;
            } elseif ($holderId) {
                $payload['holder_code'] = $payload['holder_code'] ?? (string) $holderId;
            }
            $payload['holder_name'] = $holderName;
            $payload['holder_code'] = $data['holder_code'] ?? $data['code'] ?? ($payload['holder_code'] ?? null);
            $payload['holder_photo_url'] = $data['holder_photo_url'] ?? null;
            $payload['department'] = $data['organization'] ?? $data['department'] ?? null;
        }

        $exitTime = isset($data['exit_time']) && $data['exit_time'] ? Carbon::parse($data['exit_time']) : now();
        $expectedReturn = isset($data['expected_return_time']) && $data['expected_return_time'] ? Carbon::parse($data['expected_return_time']) : null;
        if ($expectedReturn && $expectedReturn->lessThan($exitTime)) {
            $this->fail('expected_return_time', 'Expected return time must be after exit time.');
        }
        $payload['exit_time'] = $exitTime;
        $payload['expected_return_time'] = $expectedReturn;
        $expiresAt = isset($data['expires_at']) && $data['expires_at'] ? Carbon::parse($data['expires_at']) : $expectedReturn;
        $payload['expires_at'] = $expiresAt;

        $prefix = 'GP-'.now()->format('Ymd').'-';
        $payload['pass_number'] = $this->nextNumber(SecurityGatePass::class, $tenantId, 'pass_number', $prefix);
        $payload['qr_token'] = $this->generateQrToken();
        $pass = SecurityGatePass::create($payload);
        $this->recordEvent($pass, 'created', $actor, $data['notes'] ?? 'Gate pass requested.');

        return [
            'pass' => $this->payload($pass->fresh(), true),
            'message' => 'Gate pass request created.',
        ];
    }

    protected function generateQrToken(): string
    {
        do {
            $token = 'GP-'.Str::upper(Str::random(48));
        } while (SecurityGatePass::where('qr_token', $token)->exists());

        return $token;
    }

    public function approvePass(SecurityGatePass $pass, array $data, User $actor): array
    {
        if ($pass->status !== SecurityGatePass::STATUS_PENDING) {
            $this->fail('status', 'Only pending gate passes can be approved.');
        }
        $pass->update([
            'status' => SecurityGatePass::STATUS_APPROVED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
            'rejection_reason' => null,
            'notes' => array_key_exists('notes', $data) ? $data['notes'] : $pass->notes,
        ]);
        $this->recordEvent($pass, 'approved', $actor, $data['notes'] ?? 'Gate pass approved.');

        return [
            'pass' => $this->payload($pass->fresh(), true),
            'message' => 'Gate pass approved.',
        ];
    }

    public function rejectPass(SecurityGatePass $pass, array $data, User $actor): array
    {
        if ($pass->status !== SecurityGatePass::STATUS_PENDING) {
            $this->fail('status', 'Only pending gate passes can be rejected.');
        }
        $reason = trim((string) ($data['rejection_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('rejection_reason', 'Rejection reason is required.');
        }
        $pass->update([
            'status' => SecurityGatePass::STATUS_REJECTED,
            'rejection_reason' => $reason,
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ]);
        $this->recordEvent($pass, 'rejected', $actor, $reason);

        return [
            'pass' => $this->payload($pass->fresh(), true),
            'message' => 'Gate pass rejected.',
        ];
    }

    public function issuePass(SecurityGatePass $pass, array $data, User $actor): array
    {
        if ($pass->status !== SecurityGatePass::STATUS_APPROVED) {
            $this->fail('status', 'Only approved gate passes can be issued.');
        }
        $issuedAt = now();
        $expiresAt = $data['expires_at'] ?? $pass->expires_at ?? $pass->expected_return_time ?? $issuedAt->copy()->addDay();
        $expiresAt = $expiresAt instanceof Carbon ? $expiresAt->copy() : Carbon::parse($expiresAt);
        if ($expiresAt->lessThanOrEqualTo($issuedAt)) {
            $this->fail('expires_at', 'Expiry time must be in the future.');
        }

        $pass->update([
            'status' => SecurityGatePass::STATUS_ISSUED,
            'issued_by' => $actor->id,
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ]);
        $this->recordEvent($pass, 'issued', $actor, 'Gate pass issued with QR document.');
        $pass->refresh();
        $notified = $this->notifyPassIssued($pass, $data);

        return [
            'pass' => $this->payload($pass->fresh(), true),
            'notifications_queued' => $notified,
            'message' => 'Gate pass issued.',
        ];
    }

    protected function notifyPassIssued(SecurityGatePass $pass, array $data): int
    {
        $tenant = Tenant::find($pass->tenant_id);
        $variables = [
            'pass_number' => $pass->pass_number,
            'holder_name' => $pass->holder_name,
            'holder_code' => $pass->holder_code ?? '',
            'holder_type' => $pass->holder_type,
            'pass_type' => $pass->pass_type,
            'pass_type_label' => SecurityGatePass::TYPES[$pass->holder_type][$pass->pass_type] ?? $pass->pass_type,
            'purpose' => $pass->purpose,
            'exit_time' => $pass->exit_time?->format('d M Y, h:i A') ?? '',
            'expected_return_time' => $pass->expected_return_time?->format('d M Y, h:i A') ?? '',
            'issued_at' => $pass->issued_at?->format('d M Y, h:i A') ?? '',
            'expires_at' => $pass->expires_at?->format('d M Y, h:i A') ?? '',
            'qr_token' => $pass->qr_token,
            'school_name' => $tenant?->name_en ?? '',
            'message' => sprintf('Gate pass %s issued for %s. Valid until %s.', $pass->pass_number, $pass->holder_name, $pass->expires_at?->format('d M Y, h:i A') ?? ''),
        ];
        $queued = 0;

        if ($pass->holder_type === 'student' && $pass->holder_id) {
            $student = Student::find($pass->holder_id);
            if ($student) {
                $parentIds = $this->studentParentUserIds($student);
                if ($parentIds) {
                    $result = $this->engine->trigger($pass->tenant_id, 'security.gate_pass.issued', $variables, ['user_ids' => $parentIds]);
                    $queued += (int) ($result['queued'] ?? 0);
                }
                if ($queued === 0 && ($guardian = $this->primaryGuardian($student))) {
                    $queued += $this->queueGuardianDirect($pass->tenant_id, 'security.gate_pass.issued', $variables, $guardian);
                }
            }
        } elseif ($pass->holder_type === 'staff' && $pass->holder_id) {
            try {
                $staff = $this->resolveStaff($pass->tenant_id, ['staff_id' => $pass->holder_id]);
                if (! empty($staff['user_id'])) {
                    $result = $this->engine->trigger($pass->tenant_id, 'security.gate_pass.issued', $variables, ['user_ids' => [$staff['user_id']]]);
                    $queued += (int) ($result['queued'] ?? 0);
                }
            } catch (\Throwable $e) {
                // Pass issuance should not fail because staff record was removed.
            }
        } elseif ($pass->holder_type === 'visitor') {
            $phone = trim((string) ($data['recipient_phone'] ?? $data['holder_phone'] ?? ''));
            $email = trim((string) ($data['recipient_email'] ?? $data['holder_email'] ?? ''));
            foreach (['sms' => $phone, 'email' => $email] as $channel => $target) {
                if ($target === '') {
                    continue;
                }
                if ($channel === 'email' && ! filter_var($target, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }
                try {
                    $notification = $this->dispatcher->queue(
                        $pass->tenant_id,
                        'security.gate_pass.issued',
                        $channel,
                        $variables,
                        null,
                        'visitor',
                        $channel === 'sms' ? $target : null,
                        $channel === 'email' ? $target : null
                    );
                    if ($notification !== null) {
                        $queued++;
                    }
                } catch (\Throwable $e) {
                    // Continue with remaining channels.
                }
            }
        }

        return $queued;
    }

    public function cancelPass(SecurityGatePass $pass, array $data, User $actor): array
    {
        if (! in_array($pass->status, [SecurityGatePass::STATUS_PENDING, SecurityGatePass::STATUS_APPROVED, SecurityGatePass::STATUS_ISSUED], true)) {
            $this->fail('status', 'This gate pass cannot be cancelled (status: '.$pass->status.').');
        }
        $reason = $data['reason'] ?? $data['notes'] ?? null;
        $pass->update([
            'status' => SecurityGatePass::STATUS_CANCELLED,
            'notes' => $reason ?? $pass->notes,
        ]);
        $this->recordEvent($pass, 'cancelled', $actor, $reason ?? 'Gate pass cancelled.');

        return [
            'pass' => $this->payload($pass->fresh(), true),
            'message' => 'Gate pass cancelled.',
        ];
    }

    public function expirePassIfOverdue(SecurityGatePass $pass): bool
    {
        if (! $pass->expires_at || ! $pass->expires_at->isPast()) {
            return false;
        }
        if (! in_array($pass->status, [SecurityGatePass::STATUS_PENDING, SecurityGatePass::STATUS_APPROVED, SecurityGatePass::STATUS_ISSUED], true)) {
            return false;
        }
        $pass->update(['status' => SecurityGatePass::STATUS_EXPIRED]);
        $this->recordEvent($pass, 'expired', null, 'Gate pass expired automatically.');
        $pass->refresh();

        return true;
    }

    public function expireOverduePasses(string $tenantId): array
    {
        $passes = SecurityGatePass::where('tenant_id', $tenantId)
            ->whereIn('status', [SecurityGatePass::STATUS_PENDING, SecurityGatePass::STATUS_APPROVED, SecurityGatePass::STATUS_ISSUED])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->get();
        foreach ($passes as $pass) {
            $pass->update(['status' => SecurityGatePass::STATUS_EXPIRED]);
            $this->recordEvent($pass, 'expired', null, 'Gate pass expired automatically.');
        }

        return [
            'expired_count' => $passes->count(),
            'pass_numbers' => $passes->pluck('pass_number')->values()->all(),
            'message' => $passes->count().' overdue gate pass(es) expired.',
        ];
    }

    public function verifyToken(string $tenantId, string $token): array
    {
        $pass = SecurityGatePass::with('approver')->where('tenant_id', $tenantId)->where('qr_token', $token)->first();
        if (! $pass) {
            $this->fail('qr_token', 'Invalid gate pass QR token.');
        }
        $this->expirePassIfOverdue($pass);
        $pass->refresh();
        $valid = $pass->status === SecurityGatePass::STATUS_ISSUED;
        $reason = null;
        if (! $valid) {
            $reason = match ($pass->status) {
                SecurityGatePass::STATUS_PENDING => 'Gate pass is still pending approval.',
                SecurityGatePass::STATUS_APPROVED => 'Gate pass has not been issued yet.',
                SecurityGatePass::STATUS_REJECTED => 'Gate pass was rejected.',
                SecurityGatePass::STATUS_USED => 'Gate pass has already been used.',
                SecurityGatePass::STATUS_EXPIRED => 'Gate pass has expired.',
                SecurityGatePass::STATUS_CANCELLED => 'Gate pass was cancelled.',
                default => 'Gate pass is not valid.',
            };
        }

        return [
            'valid' => $valid,
            'reason' => $reason,
            'pass' => $this->payload($pass),
        ];
    }

    public function usePass(SecurityGatePass $pass, array $data, User $actor): array
    {
        $this->expirePassIfOverdue($pass);
        $pass->refresh();
        if ($pass->status !== SecurityGatePass::STATUS_ISSUED) {
            $this->fail('status', 'Gate pass is not valid for use (status: '.$pass->status.').');
        }

        if ($pass->holder_type === 'student') {
            $logType = $data['log_type'] ?? null;
            if (! $logType) {
                $logType = ($pass->is_reentry && $pass->exit_gate_log_id && ! $pass->reentry_gate_log_id) ? 'entry' : 'exit';
            }
            if (! in_array($logType, ['entry', 'exit'], true)) {
                $this->fail('log_type', 'Log type must be entry or exit.');
            }
            $payload = [
                'student_id' => $pass->holder_id,
                'gate_id' => $data['gate_id'] ?? null,
                'method' => $data['method'] ?? 'manual',
                'occurred_at' => $data['occurred_at'] ?? null,
                'gate_pass_id' => $pass->id,
                'reason' => $data['reason'] ?? $pass->purpose,
                'notes' => $data['notes'] ?? null,
            ];
            $result = $logType === 'entry'
                ? $this->gates->recordStudentEntry($pass->tenant_id, $payload, $actor)
                : $this->gates->recordStudentExit($pass->tenant_id, array_merge($payload, [
                    'left_by_bus' => $data['left_by_bus'] ?? false,
                    'picked_by_parent' => $data['picked_by_parent'] ?? false,
                ]), $actor);

            return $result + ['pass' => $this->payload($pass->fresh(), true)];
        }

        if ($pass->holder_type === 'staff') {
            if (($data['log_type'] ?? 'exit') !== 'exit') {
                $this->fail('log_type', 'Staff gate pass can only be used at exit.');
            }
            $staff = $this->resolveStaff($pass->tenant_id, ['staff_id' => $pass->holder_id]);
            $result = $this->gates->recordStaffExit($pass->tenant_id, [
                'staff_type' => $staff['staff_type'],
                'staff_id' => $staff['staff_id'],
                'gate_id' => $data['gate_id'] ?? null,
                'method' => $data['method'] ?? 'manual',
                'occurred_at' => $data['occurred_at'] ?? null,
                'gate_pass_id' => $pass->id,
                'reason' => $data['reason'] ?? $pass->purpose,
                'notes' => $data['notes'] ?? null,
            ], $actor);

            return $result + ['pass' => $this->payload($pass->fresh(), true)];
        }

        // Visitor pass: one-time usage record.
        $pass->update([
            'status' => SecurityGatePass::STATUS_USED,
            'used_at' => $this->parseOccurredAt($data['occurred_at'] ?? null),
        ]);
        $this->recordEvent($pass, 'used', $actor, $data['notes'] ?? 'Visitor gate pass used.');

        return [
            'beep' => 'success',
            'status' => 'used',
            'pass' => $this->payload($pass->fresh(), true),
            'message' => 'Visitor gate pass marked as used.',
        ];
    }

    public function printPass(SecurityGatePass $pass): array
    {
        $pass->loadMissing(['approver', 'events']);
        $printHtml = $this->printHtml($pass);
        $payload = $this->payload($pass, true);

        return [
            'print' => [
                'supported' => true,
                'format' => 'pdf_ready_html',
                'pass_number' => $pass->pass_number,
                'qr_token' => $pass->qr_token,
            ],
            'print_html' => $printHtml,
            'pass' => $payload,
        ];
    }

    protected function printHtml(SecurityGatePass $pass): string
    {
        $tenant = Tenant::find($pass->tenant_id);
        $passType = SecurityGatePass::TYPES[$pass->holder_type][$pass->pass_type] ?? $pass->pass_type;
        $issuedBy = $pass->approver?->name_en ?: $pass->approver?->name_bn ?: '-';
        $classLine = trim(($pass->class_name ?? '').' '.($pass->section_name ? '('.$pass->section_name.')' : ''));
        if ($classLine === '' && $pass->department) {
            $classLine = $pass->department;
        }
        $photo = $pass->holder_photo_url
            ? '<img src="'.e($pass->holder_photo_url).'" alt="Holder photo" style="width:84px;height:84px;object-fit:cover;border:1px solid #cbd5e1;border-radius:6px;">'
            : '';

        $body = '<div style="border:4px solid #0f172a;border-radius:12px;padding:22px;max-width:680px;margin:0 auto;">'
            .'<table style="width:100%;border-collapse:collapse;"><tr>'
            .'<td style="vertical-align:top;"><h1 style="margin:0 0 4px;font-size:20px;">'.e($tenant?->name_en ?? 'School').'</h1>'
            .'<p style="margin:0 0 10px;font-weight:bold;color:#1d4ed8;">GATE PASS</p></td>'
            .'<td style="text-align:right;vertical-align:top;">'.$photo.'</td></tr></table>'
            .'<table style="width:100%;border-collapse:collapse;font-size:14px;">'
            .'<tr><td style="padding:4px 8px;width:190px;"><strong>Pass No.</strong></td><td style="padding:4px 8px;">'.e($pass->pass_number).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Pass Type</strong></td><td style="padding:4px 8px;">'.e($passType).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Holder</strong></td><td style="padding:4px 8px;">'.e($pass->holder_name).' ('.e($pass->holder_code ?: ucfirst($pass->holder_type)).')</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Class / Department</strong></td><td style="padding:4px 8px;">'.e($classLine ?: '-').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Purpose</strong></td><td style="padding:4px 8px;">'.nl2br(e($pass->purpose)).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Exit Time</strong></td><td style="padding:4px 8px;">'.e($pass->exit_time?->format('d M Y, h:i A') ?? '-').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Expected Return</strong></td><td style="padding:4px 8px;">'.e($pass->expected_return_time?->format('d M Y, h:i A') ?? '-').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Issued At</strong></td><td style="padding:4px 8px;">'.e($pass->issued_at?->format('d M Y, h:i A') ?? '-').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Expires At</strong></td><td style="padding:4px 8px;">'.e($pass->expires_at?->format('d M Y, h:i A') ?? '-').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Approved / Issued By</strong></td><td style="padding:4px 8px;">'.e($issuedBy).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Status</strong></td><td style="padding:4px 8px;">'.e(strtoupper($pass->status)).'</td></tr>'
            .'</table>'
            .'<div style="margin:16px 0;padding:12px;border:1px dashed #64748b;text-align:center;word-break:break-all;">'
            .'<div style="font-weight:bold;margin-bottom:4px;">QR Code (scan at gate)</div>'
            .'<div style="font-family:monospace;font-size:12px;" data-qr-code="'.e($pass->qr_token).'">'.e($pass->qr_token).'</div>'
            .'</div>'
            .'<div style="display:flex;justify-content:space-between;margin-top:24px;font-size:12px;">'
            .'<div style="border:1px dashed #94a3b8;border-radius:50%;width:76px;height:76px;text-align:center;line-height:76px;">School Seal</div>'
            .'<div style="text-align:right;">Issued: '.e(now()->format('d M Y, h:i A')).'</div>'
            .'</div>'
            .'</div>';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Gate Pass - '.e($pass->pass_number).'</title></head><body style="font-family:Arial,sans-serif;color:#0f172a;padding:24px;">'.$body.'</body></html>';
    }
}
