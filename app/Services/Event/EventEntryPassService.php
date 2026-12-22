<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventAttendanceLog;
use App\Models\EventEntryGate;
use App\Models\EventEntryPass;
use App\Models\EventParticipant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EventEntryPassService
{
    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public function generatePassNumber(string $tenantId): string
    {
        $prefix = 'PASS-'.now()->format('Ymd').'-';

        $numbers = EventEntryPass::where('tenant_id', $tenantId)
            ->where('pass_number', 'like', $prefix.'%')
            ->pluck('pass_number');

        $max = 0;
        foreach ($numbers as $number) {
            $seq = (int) substr((string) $number, strlen($prefix));
            if ($seq > $max) {
                $max = $seq;
            }
        }

        $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        while (EventEntryPass::where('tenant_id', $tenantId)->where('pass_number', $candidate)->exists()) {
            $max++;
            $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    public function resolvePassType(EventParticipant $participant): string
    {
        if ($participant->pass_type && array_key_exists($participant->pass_type, EventEntryPass::TYPES)) {
            return $participant->pass_type;
        }

        return match ($participant->participant_type) {
            'competitor' => EventEntryPass::TYPE_COMPETITOR,
            'staff' => EventEntryPass::TYPE_STAFF_VOLUNTEER,
            'external_guest', 'alumni' => EventEntryPass::TYPE_GUEST,
            default => EventEntryPass::TYPE_GENERAL,
        };
    }

    public function ensurePassForParticipant(EventParticipant $participant, ?User $actor = null): EventEntryPass
    {
        $existing = EventEntryPass::where('participant_id', $participant->id)->first();
        if ($existing) {
            return $existing;
        }

        $participant->loadMissing(['event', 'form']);
        $event = $participant->event;
        if (! $event) {
            $this->fail('event', 'Event not found for participant.');
        }

        $type = $this->resolvePassType($participant);
        $rawToken = Str::random(32);
        $signature = hash_hmac('sha256', $rawToken, (string) config('app.key'));
        $qrCode = $rawToken.'.'.$signature;

        $validFrom = $event->start_at;
        $validUntil = $event->end_at ?: $event->start_at?->copy()->endOfDay();
        $passNumber = $this->generatePassNumber($event->tenant_id);

        return EventEntryPass::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'participant_id' => $participant->id,
            'pass_number' => $passNumber,
            'pass_type' => $type,
            'color' => EventEntryPass::COLORS[$type] ?? '#64748b',
            'access_levels' => EventEntryPass::ACCESS_LEVELS[$type] ?? ['main_gate'],
            'qr_code' => $qrCode,
            'barcode' => 'BC-'.strtoupper(bin2hex(random_bytes(8))),
            'status' => EventEntryPass::STATUS_ACTIVE,
            'seat_number' => $participant->seat_number,
            'valid_from' => $validFrom,
            'valid_until' => $validUntil,
            'instructions' => $participant->form?->instructions ?? $event->description,
            'issued_at' => now(),
            'issued_by' => $actor?->id,
        ])->load(['event', 'participant']);
    }

    public function payload(EventEntryPass $pass, bool $includeEvent = true): array
    {
        $pass->loadMissing(['event', 'participant']);
        $participant = $pass->participant;
        $event = $pass->event;
        $type = $pass->pass_type;

        $payload = [
            'id' => $pass->id,
            'pass_number' => $pass->pass_number,
            'pass_type' => $type,
            'pass_type_label' => EventEntryPass::TYPES[$type] ?? ucfirst((string) $type),
            'color' => $pass->color ?: (EventEntryPass::COLORS[$type] ?? '#64748b'),
            'access_levels' => $pass->access_levels ?: (EventEntryPass::ACCESS_LEVELS[$type] ?? []),
            'qr_code' => $pass->qr_code,
            'qr_payload' => json_encode([
                'type' => 'event_entry_pass',
                'pass_number' => $pass->pass_number,
                'code' => $pass->qr_code,
                'event_code' => $event?->code,
            ]),
            'barcode' => $pass->barcode,
            'status' => $pass->status,
            'seat_number' => $pass->seat_number ?? $participant?->seat_number,
            'valid_from' => $pass->valid_from?->toIso8601String(),
            'valid_until' => $pass->valid_until?->toIso8601String(),
            'instructions' => $pass->instructions,
            'issued_at' => $pass->issued_at?->toIso8601String(),
            'issued_by' => $pass->issued_by,
            'email_sent_at' => $pass->email_sent_at?->toIso8601String(),
            'printed_at' => $pass->printed_at?->toIso8601String(),
            'scan_count' => $pass->scan_count,
            'last_scanned_at' => $pass->last_scanned_at?->toIso8601String(),
            'is_valid_now' => $pass->status === EventEntryPass::STATUS_ACTIVE
                && (! $pass->valid_from || now()->gte($pass->valid_from))
                && (! $pass->valid_until || now()->lte($pass->valid_until)),
            'participant' => $participant ? [
                'id' => $participant->id,
                'registration_number' => $participant->registration_number,
                'name' => $participant->name,
                'photo_url' => $participant->photo_url,
                'participant_type' => $participant->participant_type,
                'participant_type_label' => EventParticipant::TYPES[$participant->participant_type] ?? $participant->participant_type,
                'class_name' => $participant->class_name,
                'section_name' => $participant->section_name,
                'event_category' => $participant->event_category,
                'team_name' => $participant->team_name,
                'age_group' => $participant->age_group,
            ] : null,
        ];

        if ($includeEvent && $event) {
            $payload['event'] = [
                'id' => $event->id,
                'name_en' => $event->name_en,
                'name_bn' => $event->name_bn,
                'code' => $event->code,
                'logo' => $event->cover_image,
                'start_at' => $event->start_at?->toIso8601String(),
                'end_at' => $event->end_at?->toIso8601String(),
                'venue_type' => $event->venue_type,
                'venue_name' => $event->venue_name,
                'venue_room' => $event->venue_room,
                'venue_address' => $event->venue_address,
            ];
        }

        return $payload;
    }

    public function printData(EventEntryPass $pass, bool $markPrinted = true): array
    {
        $pass->loadMissing(['event', 'participant']);
        $data = $this->payload($pass);

        $data['print'] = [
            'supported' => true,
            'format' => 'pdf_ready_html',
            'card_size' => 'A5',
            'pass_color' => $data['color'],
        ];
        $data['print_html'] = $this->printHtml($pass);

        if ($markPrinted && ! $pass->printed_at) {
            $pass->update(['printed_at' => now()]);
            $data['printed_at'] = $pass->printed_at?->toIso8601String();
        }

        return $data;
    }

    public function printHtml(EventEntryPass $pass): string
    {
        $pass->loadMissing(['event', 'participant']);
        $data = $this->payload($pass);
        $participant = $pass->participant;
        $event = $pass->event;

        $instructions = $data['instructions']
            ? '<p><strong>Instructions:</strong> '.nl2br(e($data['instructions'])).'</p>'
            : '';

        $body = '<div style="border:6px solid '.e($data['color']).';border-radius:12px;padding:24px;max-width:680px;margin:0 auto;">'
            .'<h1 style="margin:0 0 4px;">'.e($event?->name_en ?? 'Event').'</h1>'
            .'<p style="margin:0 0 16px;color:'.$data['color'].';font-weight:bold;">'.e($data['pass_type_label']).'</p>'
            .'<table style="width:100%;border-collapse:collapse;">'
            .'<tr><td style="padding:4px 8px;width:180px;"><strong>Participant</strong></td><td style="padding:4px 8px;">'.e($participant?->name ?? '-').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Registration No.</strong></td><td style="padding:4px 8px;">'.e($participant?->registration_number ?? '-').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Participant Type / Category</strong></td><td style="padding:4px 8px;">'.e(($data['participant']['participant_type_label'] ?? '-').' / '.($participant?->event_category ?? $participant?->team_name ?? '-')).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Seat</strong></td><td style="padding:4px 8px;">'.e($data['seat_number'] ?? 'Not assigned').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Entry Date &amp; Time</strong></td><td style="padding:4px 8px;">'.e(($data['valid_from'] ?? '-').' to '.($data['valid_until'] ?? '-')).'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Venue</strong></td><td style="padding:4px 8px;">'.e(trim(($event?->venue_name ?? '').' '.($event?->venue_room ?? '').' '.($event?->venue_address ?? '')) ?: '-').'</td></tr>'
            .'<tr><td style="padding:4px 8px;"><strong>Pass No.</strong></td><td style="padding:4px 8px;">'.e($pass->pass_number).'</td></tr>'
            .'</table>'
            .'<div style="margin:16px 0;padding:12px;border:1px dashed #64748b;text-align:center;word-break:break-all;">'
            .'<div style="font-weight:bold;margin-bottom:4px;">QR / Barcode Pass Code</div>'
            .'<div style="font-family:monospace;font-size:12px;" data-qr-code="'.e($pass->qr_code).'">'.e($pass->qr_code).'</div>'
            .'<div style="margin-top:6px;font-size:12px;">Barcode: '.e($pass->barcode ?? $pass->pass_number).'</div>'
            .'</div>'
            .$instructions
            .'</div>';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Entry Pass - '.e($pass->pass_number).'</title></head><body style="font-family:Arial,sans-serif;color:#111827;">'.$body.'</body></html>';
    }

    public function sendPassEmail(EventEntryPass $pass): array
    {
        $pass->loadMissing(['event', 'participant']);
        $participant = $pass->participant;
        $event = $pass->event;
        $email = trim((string) ($participant?->email ?? ''));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail('email', 'Participant has no valid email address.');
        }

        $data = $this->payload($pass);
        $lines = [
            'Dear '.($participant?->name ?? 'Participant').',',
            '',
            'Your entry pass for '.($event?->name_en ?? 'the event').' is ready.',
            'Pass Number: '.$pass->pass_number,
            'Registration Number: '.($participant?->registration_number ?? '-'),
            'Pass Type: '.($data['pass_type_label'] ?? $pass->pass_type),
            'Seat Number: '.($data['seat_number'] ?? 'Not assigned'),
            'Event Date: '.($event?->start_at?->format('d M Y, h:i A') ?? '-'),
            'Venue: '.trim(($event?->venue_name ?? '').' '.($event?->venue_room ?? '').' '.($event?->venue_address ?? '')),
            '',
            'QR / Pass Code (scan at entry gate):',
            (string) $pass->qr_code,
            '',
            'Instructions: '.((string) ($data['instructions'] ?? '')),
        ];

        try {
            Mail::raw(implode("\n", $lines), function ($message) use ($email, $event, $pass) {
                $message->to($email)->subject('Entry Pass - '.($event?->name_en ?? 'Event').' ('.$pass->pass_number.')');
            });
        } catch (\Throwable $e) {
            return [
                'sent' => false,
                'email' => $email,
                'message' => 'Unable to send entry pass email: '.$e->getMessage(),
            ];
        }

        $pass->update(['email_sent_at' => now()]);
        $participant?->update(['confirmation_email_sent_at' => $participant->confirmation_email_sent_at ?? now()]);

        return [
            'sent' => true,
            'email' => $email,
            'pass_number' => $pass->pass_number,
            'sent_at' => $pass->email_sent_at?->toIso8601String(),
            'message' => 'Entry pass emailed.',
        ];
    }

    public function summary(Event $event): array
    {
        $passes = EventEntryPass::where('event_id', $event->id)->get();

        $byType = [];
        foreach (EventEntryPass::TYPES as $type => $label) {
            $subset = $passes->where('pass_type', $type);
            $byType[] = [
                'pass_type' => $type,
                'label' => $label,
                'color' => EventEntryPass::COLORS[$type] ?? '#64748b',
                'total' => $subset->count(),
                'active' => $subset->where('status', EventEntryPass::STATUS_ACTIVE)->count(),
                'used' => $subset->where('status', EventEntryPass::STATUS_USED)->count(),
            ];
        }

        $byStatus = [];
        foreach (EventEntryPass::STATUSES as $status) {
            $byStatus[$status] = $passes->where('status', $status)->count();
        }

        return [
            'event_id' => $event->id,
            'total_passes' => $passes->count(),
            'by_type' => $byType,
            'by_status' => $byStatus,
            'gates_count' => EventEntryGate::where('event_id', $event->id)->count(),
            'emailed_count' => $passes->whereNotNull('email_sent_at')->count(),
            'printed_count' => $passes->whereNotNull('printed_at')->count(),
        ];
    }

    public function listPasses(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventEntryPass::where('event_id', $event->id)
            ->with(['participant', 'event']);

        if (! empty($filters['pass_type'])) {
            $query->where('pass_type', $filters['pass_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('pass_number', 'like', '%'.$search.'%')
                    ->orWhere('barcode', 'like', '%'.$search.'%')
                    ->orWhereHas('participant', function ($pq) use ($search) {
                        $pq->where('name', 'like', '%'.$search.'%')
                            ->orWhere('registration_number', 'like', '%'.$search.'%')
                            ->orWhere('phone', 'like', '%'.$search.'%')
                            ->orWhere('email', 'like', '%'.$search.'%');
                    });
            });
        }

        $paginator = $query->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventEntryPass $pass) => $this->payload($pass));

        return $paginator;
    }

    // ===== Entry Gates =====

    public function listGates(Event $event): array
    {
        $gates = EventEntryGate::where('event_id', $event->id)
            ->with('scanner:id,name_en,name_bn,email,phone')
            ->orderBy('name')
            ->get();

        $validCounts = EventAttendanceLog::where('event_id', $event->id)
            ->where('result', EventAttendanceLog::RESULT_VALID)
            ->whereNotNull('gate_id')
            ->selectRaw('gate_id, COUNT(*) as total')
            ->groupBy('gate_id')
            ->pluck('total', 'gate_id');

        $scanCounts = EventAttendanceLog::where('event_id', $event->id)
            ->whereNotNull('gate_id')
            ->selectRaw('gate_id, COUNT(*) as total')
            ->groupBy('gate_id')
            ->pluck('total', 'gate_id');

        return $gates->map(fn (EventEntryGate $gate) => [
            'id' => $gate->id,
            'name' => $gate->name,
            'code' => $gate->code,
            'location' => $gate->location,
            'scanner_user_id' => $gate->scanner_user_id,
            'scanner_name' => $gate->scanner?->name_en ?? $gate->scanner?->name_bn,
            'is_active' => $gate->is_active,
            'notes' => $gate->notes,
            'valid_entries' => (int) ($validCounts[$gate->id] ?? 0),
            'total_scans' => (int) ($scanCounts[$gate->id] ?? 0),
        ])->values()->all();
    }

    public function createGate(Event $event, User $actor, array $data): EventEntryGate
    {
        $code = trim((string) ($data['code'] ?? ''));
        if ($code === '') {
            $seq = EventEntryGate::where('event_id', $event->id)->count() + 1;
            do {
                $code = 'GATE-'.str_pad((string) $seq, 2, '0', STR_PAD_LEFT);
                $exists = EventEntryGate::where('event_id', $event->id)->where('code', $code)->exists();
                if ($exists) {
                    $seq++;
                }
            } while ($exists);
        }

        if (EventEntryGate::where('event_id', $event->id)->where('code', $code)->exists()) {
            $this->fail('code', 'A gate with this code already exists for the event.');
        }

        if (! empty($data['scanner_user_id'])) {
            $scanner = User::where('tenant_id', $event->tenant_id)->find($data['scanner_user_id']);
            if (! $scanner) {
                $this->fail('scanner_user_id', 'Scanner user not found for this tenant.');
            }
        }

        return EventEntryGate::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'name' => $data['name'],
            'code' => $code,
            'location' => $data['location'] ?? null,
            'scanner_user_id' => $data['scanner_user_id'] ?? null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);
    }

    public function updateGate(EventEntryGate $gate, array $data): EventEntryGate
    {
        $updates = [];

        foreach (['name', 'code', 'location', 'scanner_user_id', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
        }

        if (isset($updates['code']) && trim((string) $updates['code']) === '') {
            $this->fail('code', 'Gate code is required.');
        }
        if (isset($updates['code']) && EventEntryGate::where('event_id', $gate->event_id)
            ->where('code', $updates['code'])
            ->where('id', '!=', $gate->id)
            ->exists()) {
            $this->fail('code', 'A gate with this code already exists for the event.');
        }
        if (! empty($updates['scanner_user_id'])) {
            $scanner = User::where('tenant_id', $gate->tenant_id)->find($updates['scanner_user_id']);
            if (! $scanner) {
                $this->fail('scanner_user_id', 'Scanner user not found for this tenant.');
            }
        }

        $gate->update($updates);
        $gate->refresh();

        return $gate;
    }

    public function deleteGate(EventEntryGate $gate): void
    {
        $gate->delete();
    }

    // ===== Gate Scan =====

    public function scan(Event $event, array $data, ?User $scanner = null): array
    {
        $code = trim((string) ($data['code'] ?? ''));
        if ($code === '') {
            $this->fail('code', 'Pass code is required.');
        }

        $gate = null;
        if (! empty($data['gate_id'])) {
            $gate = EventEntryGate::where('event_id', $event->id)->find($data['gate_id']);
            if (! $gate) {
                $this->fail('gate_id', 'Entry gate not found for this event.');
            }
        }

        $scannedAt = ! empty($data['scanned_at']) ? Carbon::parse($data['scanned_at']) : now();
        $isOfflineSync = (bool) ($data['is_offline_sync'] ?? false);
        $offlineCapturedAt = ! empty($data['offline_captured_at'])
            ? Carbon::parse($data['offline_captured_at'])
            : ($isOfflineSync ? $scannedAt : null);
        $effectiveTime = $offlineCapturedAt ?? $scannedAt;

        $outcome = DB::transaction(function () use ($event, $code, $gate, $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt, $effectiveTime) {
            $pass = EventEntryPass::where('event_id', $event->id)
                ->where(function ($q) use ($code) {
                    $q->where('qr_code', $code)
                        ->orWhere('barcode', $code)
                        ->orWhere('pass_number', $code);
                })
                ->lockForUpdate()
                ->first();

            if (! $pass) {
                $log = $this->recordScan($event, $gate, null, null, $code, EventAttendanceLog::RESULT_INVALID, 'Invalid pass.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'pass' => null, 'participant' => null];
            }

            $pass->load(['participant', 'event']);
            $participant = $pass->participant;

            if ($pass->status === EventEntryPass::STATUS_REVOKED) {
                $log = $this->recordScan($event, $gate, $pass, $participant, $code, EventAttendanceLog::RESULT_INVALID, 'Pass has been revoked.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'pass' => $pass, 'participant' => $participant];
            }

            if ($pass->status === EventEntryPass::STATUS_EXPIRED) {
                $log = $this->recordScan($event, $gate, $pass, $participant, $code, EventAttendanceLog::RESULT_EXPIRED, 'Pass has expired.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'pass' => $pass, 'participant' => $participant];
            }

            if ($pass->valid_from && $effectiveTime->lt($pass->valid_from)) {
                $log = $this->recordScan($event, $gate, $pass, $participant, $code, EventAttendanceLog::RESULT_EXPIRED, 'Pass is not valid yet. Valid from '.$pass->valid_from->format('d M Y, h:i A').'.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'pass' => $pass, 'participant' => $participant];
            }

            if ($pass->valid_until && $effectiveTime->gt($pass->valid_until)) {
                if ($pass->status === EventEntryPass::STATUS_ACTIVE && now()->gt($pass->valid_until)) {
                    $pass->update(['status' => EventEntryPass::STATUS_EXPIRED]);
                }
                $log = $this->recordScan($event, $gate, $pass, $participant, $code, EventAttendanceLog::RESULT_EXPIRED, 'Pass has expired.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'pass' => $pass, 'participant' => $participant];
            }

            if ($pass->status === EventEntryPass::STATUS_USED || $participant?->attendance_status === EventParticipant::ATTENDANCE_CHECKED_IN) {
                $at = $participant?->checked_in_at?->format('d M Y, h:i A') ?? $pass->last_scanned_at?->format('d M Y, h:i A') ?? 'earlier';
                $message = 'Duplicate entry alert: pass already used at '.$at.'.';
                $log = $this->recordScan($event, $gate, $pass, $participant, $code, EventAttendanceLog::RESULT_ALREADY_USED, $message, $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'pass' => $pass, 'participant' => $participant];
            }

            $pass->update([
                'status' => EventEntryPass::STATUS_USED,
                'scan_count' => ($pass->scan_count ?? 0) + 1,
                'last_scanned_at' => $effectiveTime,
            ]);

            if ($participant) {
                $participant->update([
                    'attendance_status' => EventParticipant::ATTENDANCE_CHECKED_IN,
                    'checked_in_at' => $participant->checked_in_at ?? $effectiveTime,
                    'check_in_gate_id' => $gate?->id,
                ]);
            }

            $log = $this->recordScan($event, $gate, $pass, $participant, $code, EventAttendanceLog::RESULT_VALID, 'Valid pass. Entry allowed.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

            return ['log' => $log, 'pass' => $pass->fresh(['participant', 'event']), 'participant' => $participant?->fresh()];
        });

        /** @var EventAttendanceLog $log */
        $log = $outcome['log'];
        $result = $log->result;
        $counts = $this->attendanceCounts($event);

        return [
            'result' => $result,
            'color' => EventAttendanceLog::COLORS[$result] ?? '#64748b',
            'allowed' => $result === EventAttendanceLog::RESULT_VALID,
            'message' => $log->message,
            'gate' => $gate ? ['id' => $gate->id, 'name' => $gate->name, 'location' => $gate->location] : null,
            'scanned_at' => $scannedAt->toIso8601String(),
            'scan' => $this->logPayload($log),
            'pass' => $outcome['pass'] ? $this->payload($outcome['pass'], false) : null,
            'participant' => $outcome['participant'] ? [
                'id' => $outcome['participant']->id,
                'registration_number' => $outcome['participant']->registration_number,
                'name' => $outcome['participant']->name,
                'participant_type' => $outcome['participant']->participant_type,
                'photo_url' => $outcome['participant']->photo_url,
                'class_name' => $outcome['participant']->class_name,
                'seat_number' => $outcome['participant']->seat_number,
                'attendance_status' => $outcome['participant']->attendance_status,
                'checked_in_at' => $outcome['participant']->checked_in_at?->toIso8601String(),
            ] : null,
            'attendance' => $counts,
        ];
    }

    public function syncOfflineScans(Event $event, array $scans, ?User $scanner = null): array
    {
        $results = [];
        $summary = [
            'total' => 0,
            'valid' => 0,
            'invalid' => 0,
            'already_used' => 0,
            'expired' => 0,
        ];

        foreach ($scans as $item) {
            $payload = is_array($item) ? $item : [];
            $payload['is_offline_sync'] = true;

            try {
                $outcome = $this->scan($event, $payload, $scanner);
                $summary['total']++;
                $summary[$outcome['result']] = ($summary[$outcome['result']] ?? 0) + 1;
                $results[] = [
                    'code' => $outcome['scan']['scanned_code'] ?? null,
                    'result' => $outcome['result'],
                    'color' => $outcome['color'],
                    'allowed' => $outcome['allowed'],
                    'message' => $outcome['message'],
                    'scanned_at' => $outcome['scanned_at'],
                ];
            } catch (ValidationException $e) {
                $summary['total']++;
                $summary['invalid']++;
                $results[] = [
                    'code' => $payload['code'] ?? null,
                    'result' => 'invalid',
                    'color' => EventAttendanceLog::COLORS[EventAttendanceLog::RESULT_INVALID],
                    'allowed' => false,
                    'message' => $e->getMessage(),
                    'scanned_at' => null,
                ];
            } catch (\Throwable $e) {
                $summary['total']++;
                $summary['invalid']++;
                $results[] = [
                    'code' => $payload['code'] ?? null,
                    'result' => 'invalid',
                    'color' => EventAttendanceLog::COLORS[EventAttendanceLog::RESULT_INVALID],
                    'allowed' => false,
                    'message' => $e->getMessage(),
                    'scanned_at' => null,
                ];
            }
        }

        return [
            'summary' => $summary,
            'results' => $results,
        ];
    }

    public function offlinePreload(Event $event, ?string $gateId = null): array
    {
        $passes = EventEntryPass::where('event_id', $event->id)
            ->where('status', EventEntryPass::STATUS_ACTIVE)
            ->with('participant:id,registration_number,name,participant_type,photo_url,event_category,team_name,class_name,section_name')
            ->orderBy('pass_number')
            ->get()
            ->map(fn (EventEntryPass $pass) => [
                'id' => $pass->id,
                'pass_number' => $pass->pass_number,
                'qr_code' => $pass->qr_code,
                'barcode' => $pass->barcode,
                'pass_type' => $pass->pass_type,
                'status' => $pass->status,
                'seat_number' => $pass->seat_number,
                'valid_from' => $pass->valid_from?->toIso8601String(),
                'valid_until' => $pass->valid_until?->toIso8601String(),
                'participant' => [
                    'id' => $pass->participant?->id,
                    'registration_number' => $pass->participant?->registration_number,
                    'name' => $pass->participant?->name,
                    'participant_type' => $pass->participant?->participant_type,
                    'photo_url' => $pass->participant?->photo_url,
                    'event_category' => $pass->participant?->event_category,
                    'team_name' => $pass->participant?->team_name,
                    'class_name' => $pass->participant?->class_name,
                    'section_name' => $pass->participant?->section_name,
                ],
            ])
            ->values()
            ->all();

        $gates = EventEntryGate::where('event_id', $event->id)
            ->when($gateId, fn ($q) => $q->where('id', $gateId))
            ->where('is_active', true)
            ->get(['id', 'name', 'code', 'location', 'scanner_user_id', 'is_active'])
            ->toArray();

        return [
            'event' => [
                'id' => $event->id,
                'name_en' => $event->name_en,
                'code' => $event->code,
                'start_at' => $event->start_at?->toIso8601String(),
                'end_at' => $event->end_at?->toIso8601String(),
            ],
            'generated_at' => now()->toIso8601String(),
            'pass_count' => count($passes),
            'gates' => $gates,
            'passes' => $passes,
        ];
    }

    // ===== Real-time Attendance =====

    public function liveAttendance(Event $event, ?string $gateId = null): array
    {
        $event->loadMissing('registrationForm');
        $capacity = $event->registrationForm?->capacity_limit ?? $event->max_capacity;

        $baseParticipants = EventParticipant::where('event_id', $event->id);
        $totalRegistered = (clone $baseParticipants)->where('status', EventParticipant::STATUS_CONFIRMED)->count();
        $totalAttended = (clone $baseParticipants)->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)->count();

        $validQuery = EventAttendanceLog::where('event_id', $event->id)
            ->where('result', EventAttendanceLog::RESULT_VALID)
            ->when($gateId, fn ($q) => $q->where('gate_id', $gateId));

        $entriesLastMinute = (clone $validQuery)->where('scanned_at', '>=', now()->subMinute())->count();
        $entriesLast5 = (clone $validQuery)->where('scanned_at', '>=', now()->subMinutes(5))->count();
        $entriesLastHour = (clone $validQuery)->where('scanned_at', '>=', now()->subHour())->count();

        $intervals = $this->peakIntervals((clone $validQuery)->orderBy('scanned_at')->pluck('scanned_at'));

        $liveAttendees = EventParticipant::where('event_id', $event->id)
            ->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)
            ->with(['entryPass' => fn ($q) => $q->select('id', 'participant_id', 'pass_number', 'pass_type', 'seat_number')])
            ->orderByDesc('checked_in_at')
            ->limit(100)
            ->get()
            ->map(fn (EventParticipant $p) => [
                'id' => $p->id,
                'registration_number' => $p->registration_number,
                'name' => $p->name,
                'participant_type' => $p->participant_type,
                'photo_url' => $p->photo_url,
                'class_name' => $p->class_name,
                'event_category' => $p->event_category,
                'checked_in_at' => $p->checked_in_at?->toIso8601String(),
                'seat_number' => $p->seat_number,
                'pass_number' => $p->entryPass?->pass_number,
                'pass_type' => $p->entryPass?->pass_type,
            ])
            ->values()
            ->all();

        $gates = EventEntryGate::where('event_id', $event->id)
            ->with('scanner:id,name_en,name_bn')
            ->orderBy('name')
            ->get();

        $gateStats = [];
        foreach ($gates as $gate) {
            $gateLogs = EventAttendanceLog::where('event_id', $event->id)->where('gate_id', $gate->id);
            $gateStats[] = [
                'id' => $gate->id,
                'name' => $gate->name,
                'code' => $gate->code,
                'location' => $gate->location,
                'is_active' => $gate->is_active,
                'scanner_name' => $gate->scanner?->name_en ?? $gate->scanner?->name_bn,
                'valid_entries' => (clone $gateLogs)->where('result', EventAttendanceLog::RESULT_VALID)->count(),
                'total_scans' => (clone $gateLogs)->count(),
                'last_scan_at' => (clone $gateLogs)->max('scanned_at'),
            ];
        }

        $recentScans = EventAttendanceLog::where('event_id', $event->id)
            ->when($gateId, fn ($q) => $q->where('gate_id', $gateId))
            ->with(['participant:id,registration_number,name,photo_url', 'pass:id,pass_number,pass_type'])
            ->orderByDesc('scanned_at')
            ->limit(20)
            ->get()
            ->map(fn (EventAttendanceLog $log) => $this->logPayload($log))
            ->values()
            ->all();

        $peak = null;
        foreach ($intervals as $interval) {
            if ($peak === null || $interval['count'] > $peak['count']) {
                $peak = $interval;
            }
        }

        return [
            'event_id' => $event->id,
            'generated_at' => now()->toIso8601String(),
            'capacity' => $capacity,
            'total_registered' => $totalRegistered,
            'total_attended' => $totalAttended,
            'remaining_capacity' => $capacity !== null ? max(0, (int) $capacity - $totalAttended) : null,
            'capacity_utilization_percent' => $capacity ? round(($totalAttended / (int) $capacity) * 100, 2) : 0.0,
            'registration_utilization_percent' => $capacity ? round(($totalRegistered / (int) $capacity) * 100, 2) : 0.0,
            'attendance_rate_percent' => $totalRegistered > 0 ? round(($totalAttended / $totalRegistered) * 100, 2) : 0.0,
            'entry_rate_per_minute' => round($entriesLast5 / 5, 2),
            'entries_last_minute' => $entriesLastMinute,
            'entries_last_5_minutes' => $entriesLast5,
            'entries_last_hour' => $entriesLastHour,
            'peak_time' => $peak,
            'peak_intervals' => $intervals,
            'gates' => $gateStats,
            'live_attendees' => $liveAttendees,
            'recent_scans' => $recentScans,
        ];
    }

    public function attendanceReport(Event $event): array
    {
        $participants = EventParticipant::where('event_id', $event->id)
            ->where('status', '!=', EventParticipant::STATUS_CANCELLED)
            ->get();

        $registered = $participants->where('status', EventParticipant::STATUS_CONFIRMED)->count();
        $attended = $participants->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)->count();
        $noShow = max(0, $registered - $attended);

        $validLogs = EventAttendanceLog::where('event_id', $event->id)
            ->where('result', EventAttendanceLog::RESULT_VALID)
            ->orderBy('scanned_at')
            ->get(['id', 'gate_id', 'gate_name', 'participant_id', 'scanned_at']);

        $hourly = [];
        foreach ($validLogs as $log) {
            if (! $log->scanned_at) {
                continue;
            }
            $hour = $log->scanned_at->format('H:00');
            $hourly[$hour] = ($hourly[$hour] ?? 0) + 1;
        }
        ksort($hourly);
        $entryDistribution = [];
        foreach ($hourly as $hour => $count) {
            $entryDistribution[] = ['hour' => $hour, 'count' => $count];
        }

        $categoryAttendance = [];
        $types = $participants->pluck('participant_type')->filter()->unique()->values()->all();
        foreach ($types as $type) {
            $subset = $participants->where('participant_type', $type);
            $reg = $subset->where('status', EventParticipant::STATUS_CONFIRMED)->count();
            $att = $subset->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)->count();
            $categoryAttendance[] = [
                'participant_type' => $type,
                'label' => EventParticipant::TYPES[$type] ?? $type,
                'registered' => $reg,
                'attended' => $att,
                'no_show' => max(0, $reg - $att),
                'attendance_rate_percent' => $reg > 0 ? round(($att / $reg) * 100, 2) : 0.0,
            ];
        }

        $eventCategoryAttendance = [];
        $eventCategories = $participants->pluck('event_category')->filter()->unique()->values()->all();
        foreach ($eventCategories as $category) {
            $subset = $participants->where('event_category', $category);
            $reg = $subset->where('status', EventParticipant::STATUS_CONFIRMED)->count();
            $att = $subset->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)->count();
            $eventCategoryAttendance[] = [
                'event_category' => $category,
                'registered' => $reg,
                'attended' => $att,
                'no_show' => max(0, $reg - $att),
                'attendance_rate_percent' => $reg > 0 ? round(($att / $reg) * 100, 2) : 0.0,
            ];
        }

        $gateBreakdown = [];
        foreach (EventEntryGate::where('event_id', $event->id)->orderBy('name')->get() as $gate) {
            $logs = EventAttendanceLog::where('event_id', $event->id)->where('gate_id', $gate->id);
            $gateBreakdown[] = [
                'gate_id' => $gate->id,
                'name' => $gate->name,
                'code' => $gate->code,
                'valid' => (clone $logs)->where('result', EventAttendanceLog::RESULT_VALID)->count(),
                'already_used' => (clone $logs)->where('result', EventAttendanceLog::RESULT_ALREADY_USED)->count(),
                'invalid' => (clone $logs)->where('result', EventAttendanceLog::RESULT_INVALID)->count(),
                'expired' => (clone $logs)->where('result', EventAttendanceLog::RESULT_EXPIRED)->count(),
                'total_scans' => (clone $logs)->count(),
            ];
        }

        return [
            'event_id' => $event->id,
            'total_registered' => $registered,
            'total_attended' => $attended,
            'no_show_count' => $noShow,
            'no_show_rate_percent' => $registered > 0 ? round(($noShow / $registered) * 100, 2) : 0.0,
            'attendance_rate_percent' => $registered > 0 ? round(($attended / $registered) * 100, 2) : 0.0,
            'entry_time_distribution' => $entryDistribution,
            'category_attendance' => $categoryAttendance,
            'event_category_attendance' => $eventCategoryAttendance,
            'gate_breakdown' => $gateBreakdown,
            'peak_time' => $this->peakIntervals($validLogs->pluck('scanned_at'))[0] ?? null,
        ];
    }

    public function attendanceExportData(Event $event): array
    {
        $headers = [
            'Registration Number', 'Name', 'Participant Type', 'Category / Team', 'Class', 'Status',
            'Payment Status', 'Registered At', 'Attendance Status', 'Checked In At', 'Gate',
            'Pass Number', 'Pass Type', 'Seat Number',
        ];

        $rows = EventParticipant::where('event_id', $event->id)
            ->with(['entryPass:id,participant_id,pass_number,pass_type,seat_number'])
            ->orderBy('registered_at')
            ->get()
            ->map(function (EventParticipant $p) {
                $gateName = $p->check_in_gate_id
                    ? EventEntryGate::where('id', $p->check_in_gate_id)->value('name')
                    : null;

                return [
                    $p->registration_number,
                    $p->name,
                    EventParticipant::TYPES[$p->participant_type] ?? $p->participant_type,
                    $p->event_category ?: $p->team_name,
                    trim(($p->class_name ?? '').' '.($p->section_name ?? '')),
                    $p->status,
                    $p->payment_status,
                    $p->registered_at?->format('Y-m-d H:i'),
                    $p->attendance_status,
                    $p->checked_in_at?->format('Y-m-d H:i'),
                    $gateName,
                    $p->entryPass?->pass_number,
                    $p->entryPass?->pass_type,
                    $p->seat_number ?? $p->entryPass?->seat_number,
                ];
            })
            ->all();

        return ['headers' => $headers, 'rows' => $rows];
    }

    // ===== Helpers =====

    private function recordScan(
        Event $event,
        ?EventEntryGate $gate,
        ?EventEntryPass $pass,
        ?EventParticipant $participant,
        string $code,
        string $result,
        string $message,
        ?User $scanner,
        array $data,
        Carbon $scannedAt,
        bool $isOfflineSync,
        ?Carbon $offlineCapturedAt
    ): EventAttendanceLog {
        return EventAttendanceLog::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'gate_id' => $gate?->id,
            'gate_name' => $gate?->name,
            'participant_id' => $participant?->id,
            'pass_id' => $pass?->id,
            'scanned_code' => mb_substr($code, 0, 255),
            'result' => $result,
            'scanned_by' => $scanner?->id,
            'device_info' => isset($data['device_info']) ? mb_substr((string) $data['device_info'], 0, 255) : null,
            'photo_url' => $data['photo_url'] ?? null,
            'scanned_at' => $scannedAt,
            'is_offline_sync' => $isOfflineSync,
            'offline_captured_at' => $offlineCapturedAt,
            'message' => mb_substr($message, 0, 255),
        ])->load('participant');
    }

    private function logPayload(EventAttendanceLog $log): array
    {
        $log->loadMissing(['participant:id,registration_number,name,photo_url', 'pass:id,pass_number,pass_type']);

        return [
            'id' => $log->id,
            'gate_id' => $log->gate_id,
            'gate_name' => $log->gate_name,
            'participant_id' => $log->participant_id,
            'participant_name' => $log->participant?->name,
            'registration_number' => $log->participant?->registration_number,
            'pass_number' => $log->pass?->pass_number,
            'scanned_code' => $log->scanned_code,
            'result' => $log->result,
            'color' => EventAttendanceLog::COLORS[$log->result] ?? '#64748b',
            'message' => $log->message,
            'scanned_at' => $log->scanned_at?->toIso8601String(),
            'is_offline_sync' => $log->is_offline_sync,
            'offline_captured_at' => $log->offline_captured_at?->toIso8601String(),
        ];
    }

    private function attendanceCounts(Event $event): array
    {
        $event->loadMissing('registrationForm');
        $capacity = $event->registrationForm?->capacity_limit ?? $event->max_capacity;
        $registered = EventParticipant::where('event_id', $event->id)->where('status', EventParticipant::STATUS_CONFIRMED)->count();
        $attended = EventParticipant::where('event_id', $event->id)->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)->count();

        return [
            'total_registered' => $registered,
            'total_attended' => $attended,
            'capacity' => $capacity,
            'capacity_utilization_percent' => $capacity ? round(($attended / (int) $capacity) * 100, 2) : 0.0,
        ];
    }

    private function peakIntervals($times): array
    {
        $buckets = [];
        foreach ($times as $time) {
            if (! $time) {
                continue;
            }
            $ts = $time instanceof Carbon ? $time->timestamp : Carbon::parse($time)->timestamp;
            $bucket = (int) (floor($ts / 900) * 900);
            $buckets[$bucket] = ($buckets[$bucket] ?? 0) + 1;
        }
        ksort($buckets);

        $intervals = [];
        foreach ($buckets as $bucket => $count) {
            $start = Carbon::createFromTimestamp($bucket);
            $intervals[] = [
                'start' => $start->toIso8601String(),
                'label' => $start->format('h:i A').' - '.$start->copy()->addMinutes(15)->format('h:i A'),
                'count' => $count,
            ];
        }

        return $intervals;
    }
}
