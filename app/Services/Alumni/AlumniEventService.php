<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniBatch;
use App\Models\AlumniContact;
use App\Models\AlumniEvent;
use App\Models\AlumniEventInvitee;
use App\Models\AlumniPortalNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class AlumniEventService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniBadgeService $badges
    ) {
    }

    public function meta(string $tenantId): array
    {
        $base = AlumniEvent::where('tenant_id', $tenantId);

        return [
            'feature' => 'Alumni Event Invitation & RSVP',
            'event_types' => $this->keyOptions(AlumniEvent::TYPES),
            'targets' => $this->keyOptions(AlumniEvent::TARGETS),
            'statuses' => $this->keyOptions(AlumniEvent::STATUSES),
            'rsvp_options' => collect(AlumniEventInvitee::RSVP_STATUSES)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
                ->values()->all(),
            'rsvp_statuses' => collect(AlumniEventInvitee::RSVP_ALL_STATUSES)
                ->map(fn ($label, $value) => ['value' => $value, 'label' => $label])
                ->values()->all(),
            'invitation_statuses' => [
                ['value' => AlumniEventInvitee::INVITATION_PENDING, 'label' => 'Pending'],
                ['value' => AlumniEventInvitee::INVITATION_SENT, 'label' => 'Sent'],
                ['value' => AlumniEventInvitee::INVITATION_FAILED, 'label' => 'Failed'],
            ],
            'delivery_channels' => ['email', 'portal_notification'],
            'stats' => [
                'total_events' => (clone $base)->count(),
                'draft' => (clone $base)->where('status', AlumniEvent::STATUS_DRAFT)->count(),
                'active' => (clone $base)->where('status', AlumniEvent::STATUS_ACTIVE)->count(),
                'completed' => (clone $base)->where('status', AlumniEvent::STATUS_COMPLETED)->count(),
                'cancelled' => (clone $base)->where('status', AlumniEvent::STATUS_CANCELLED)->count(),
                'upcoming_active' => (clone $base)->where('status', AlumniEvent::STATUS_ACTIVE)->where('start_at', '>=', now())->count(),
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniEvent::where('tenant_id', $tenantId)
            ->with(['batch:id,name,graduation_year'])
            ->withCount([
                'invitees',
                'invitees as rsvp_yes_count' => fn ($q) => $q->where('rsvp_status', AlumniEventInvitee::RSVP_YES),
                'invitees as rsvp_maybe_count' => fn ($q) => $q->where('rsvp_status', AlumniEventInvitee::RSVP_MAYBE),
                'invitees as rsvp_no_count' => fn ($q) => $q->where('rsvp_status', AlumniEventInvitee::RSVP_NO),
                'invitees as rsvp_pending_count' => fn ($q) => $q->where('rsvp_status', AlumniEventInvitee::RSVP_PENDING),
                'invitees as email_sent_count' => fn ($q) => $q->whereNotNull('email_sent_at'),
                'invitees as app_notified_count' => fn ($q) => $q->whereNotNull('app_notified_at'),
            ]);

        if (! empty($filters['status']) && array_key_exists((string) $filters['status'], AlumniEvent::STATUSES)) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['event_type']) && array_key_exists((string) $filters['event_type'], AlumniEvent::TYPES)) {
            $query->where('event_type', $filters['event_type']);
        }
        if (! empty($filters['target_type']) && array_key_exists((string) $filters['target_type'], AlumniEvent::TARGETS)) {
            $query->where('target_type', $filters['target_type']);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', "%{$search}%")
                    ->orWhere('venue', 'ilike', "%{$search}%")
                    ->orWhere('description', 'ilike', "%{$search}%");
            });
        }
        if (! empty($filters['upcoming']) && filter_var($filters['upcoming'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('start_at', '>=', now());
        }
        if (! empty($filters['past']) && filter_var($filters['past'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('start_at', '<', now());
        }

        return $query->orderByDesc('start_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(function (AlumniEvent $event) {
                $event->setAttribute('rsvp_yes_count', (int) ($event->rsvp_yes_count ?? 0));
                $event->setAttribute('rsvp_maybe_count', (int) ($event->rsvp_maybe_count ?? 0));
                $event->setAttribute('rsvp_no_count', (int) ($event->rsvp_no_count ?? 0));
                $event->setAttribute('rsvp_pending_count', (int) ($event->rsvp_pending_count ?? 0));
                $event->setAttribute('email_sent_count', (int) ($event->email_sent_count ?? 0));
                $event->setAttribute('app_notified_count', (int) ($event->app_notified_count ?? 0));

                return $this->eventPayload($event, true);
            });
    }

    public function show(string $tenantId, string $eventId): array
    {
        $event = $this->findEvent($tenantId, $eventId);
        $event->load([
            'batch:id,name,graduation_year',
            'invitees' => fn ($q) => $q->orderByDesc('invited_at')->limit(25),
            'invitees.alumni:id,alumni_id,full_name_en,full_name_bn,photo_url,graduation_year,batch_id',
        ]);

        $stats = $this->eventStats($event);

        return [
            'event' => $this->eventPayload($event, true, $stats),
            'stats' => $stats,
            'recent_invitees' => $event->invitees
                ->map(fn (AlumniEventInvitee $invitee) => $this->inviteePayload($invitee, $event))
                ->values()->all(),
        ];
    }

    public function store(string $tenantId, array $data, User $actor): array
    {
        $this->validateEventData($data, null);
        $attributes = $this->eventAttributes($data, $tenantId);
        $attributes['created_by'] = $actor->id;
        $attributes['updated_by'] = $actor->id;
        if (! isset($attributes['status'])) {
            $attributes['status'] = AlumniEvent::STATUS_DRAFT;
        }

        $event = AlumniEvent::create($attributes);
        $new = $this->eventPayload($event->fresh(), true);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_event_created', 'alumni_event', $event->id, null, $new);

        return [
            'event' => $new,
            'stats' => $this->eventStats($event->fresh()),
        ];
    }

    public function update(string $tenantId, string $eventId, array $data, User $actor): array
    {
        $event = $this->findEvent($tenantId, $eventId);
        if (in_array($event->status, [AlumniEvent::STATUS_COMPLETED, AlumniEvent::STATUS_CANCELLED], true)) {
            $this->fail('Completed or cancelled events cannot be updated.', 'status');
        }
        $this->validateEventData($data, $event);
        $old = $this->eventPayload($event, true);
        $attributes = $this->eventAttributes($data, $tenantId, $event);
        $attributes['updated_by'] = $actor->id;

        $event->update($attributes);
        $new = $this->eventPayload($event->fresh(), true);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_event_updated', 'alumni_event', $event->id, $old, $new);

        return [
            'event' => $new,
            'stats' => $this->eventStats($event->fresh()),
        ];
    }

    public function sendInvitations(string $tenantId, string $eventId, array $data, User $actor): array
    {
        $event = $this->findEvent($tenantId, $eventId);
        if (in_array($event->status, [AlumniEvent::STATUS_COMPLETED, AlumniEvent::STATUS_CANCELLED], true)) {
            $this->fail('Invitations cannot be sent for a completed or cancelled event.', 'status');
        }
        if ($event->start_at && now()->greaterThan($event->start_at)) {
            $this->fail('Invitations cannot be sent for an event that has already started.', 'start_at');
        }
        if ($event->target_type === AlumniEvent::TARGET_BATCH && ! $event->target_batch_id) {
            $this->fail('A target batch is required for this event.', 'target_batch_id');
        }
        if ($event->target_type === AlumniEvent::TARGET_LOCATION && ! filled($event->target_location)) {
            $this->fail('A target location is required for this event.', 'target_location');
        }
        if ($event->target_type === AlumniEvent::TARGET_INDUSTRY && ! filled($event->target_industry)) {
            $this->fail('A target industry is required for this event.', 'target_industry');
        }

        $tenant = Tenant::find($tenantId);
        $schoolName = $tenant?->name ?: config('app.name');
        $baseUrl = rtrim((string) config('app.url'), '/');
        $eventTypeLabel = AlumniEvent::TYPES[$event->event_type] ?? $event->event_type;
        $eventDate = $event->start_at?->toDateString();
        $eventTime = $event->start_at?->format('h:i A');
        $venue = $event->venue ?: ($event->venue_address ?: '');
        $deadline = $event->rsvp_deadline?->toDateTimeString();
        $messageText = trim((string) ($event->invitation_message ?? ''));
        $profileUrl = $baseUrl.'/alumni/portal/events/'.$event->id;

        $created = 0;
        $skipped = 0;
        $emailSent = 0;
        $appNotified = 0;
        $failed = 0;

        $this->targetedAlumniQuery($tenantId, $event)
            ->with(['professionalProfile'])
            ->chunkById(100, function ($alumniChunk) use (
                $event,
                $tenantId,
                $schoolName,
                $baseUrl,
                $eventTypeLabel,
                $eventDate,
                $eventTime,
                $venue,
                $deadline,
                $messageText,
                $profileUrl,
                &$created,
                &$skipped,
                &$emailSent,
                &$appNotified,
                &$failed
            ) {
                $alumniIds = $alumniChunk->pluck('id')->all();
                $existing = AlumniEventInvitee::where('event_id', $event->id)
                    ->whereIn('alumni_id', $alumniIds)
                    ->pluck('alumni_id')
                    ->flip();
                $accounts = AlumniAccount::where('tenant_id', $tenantId)
                    ->whereIn('alumni_id', $alumniIds)
                    ->get()
                    ->keyBy('alumni_id');
                $contacts = AlumniContact::where('tenant_id', $tenantId)
                    ->whereIn('alumni_id', $alumniIds)
                    ->get()
                    ->keyBy('alumni_id');

                foreach ($alumniChunk as $alumni) {
                    if ($existing->has($alumni->id)) {
                        $skipped++;
                        continue;
                    }
                    $account = $accounts->get($alumni->id);
                    $contact = $contacts->get($alumni->id);
                    $email = $account?->email ?: ($contact?->email_personal ?: $contact?->email_professional);
                    $mobile = $account?->mobile ?: $contact?->mobile_primary;

                    $invitee = AlumniEventInvitee::create([
                        'tenant_id' => $tenantId,
                        'event_id' => $event->id,
                        'alumni_id' => $alumni->id,
                        'account_id' => $account?->id,
                        'invitee_name' => $alumni->full_name_en,
                        'invitee_email' => $email ?: null,
                        'invitee_mobile' => $mobile ?: null,
                        'invitation_status' => AlumniEventInvitee::INVITATION_PENDING,
                        'invited_at' => now(),
                        'rsvp_status' => AlumniEventInvitee::RSVP_PENDING,
                    ]);
                    $created++;

                    $sentEmail = false;
                    if (filled($email)) {
                        $sentEmail = $this->sendAlumniNotification($tenantId, 'alumni.event_invitation', 'email', [
                            'alumni_name' => $alumni->full_name_en,
                            'alumni_id' => $alumni->alumni_id,
                            'event_title' => $event->title,
                            'event_type' => $eventTypeLabel,
                            'event_date' => (string) $eventDate,
                            'event_time' => (string) $eventTime,
                            'event_venue' => (string) $venue,
                            'rsvp_deadline' => (string) ($deadline ?? ''),
                            'profile_url' => $profileUrl,
                            'message' => $messageText !== '' ? $messageText : 'You are invited to attend "'.$event->title.'".',
                            'school_name' => $schoolName,
                            'date' => now()->toDateString(),
                        ], (string) $email);
                        if ($sentEmail) {
                            $emailSent++;
                        }
                    }

                    $notified = false;
                    if ($account) {
                        $notification = $this->notifyPortal(
                            $account,
                            'Event Invitation: '.$event->title,
                            $messageText !== '' ? $messageText : 'You are invited to attend this alumni event.',
                            AlumniPortalNotification::TYPE_EVENT,
                            'alumni.event_invitation',
                            [
                                'event_id' => $event->id,
                                'event_type' => $event->event_type,
                                'start_at' => $event->start_at?->toIso8601String(),
                                'venue' => $venue,
                                'rsvp_deadline' => $event->rsvp_deadline?->toIso8601String(),
                            ],
                            '/alumni/portal/events/'.$event->id,
                            'alumni_event',
                            $event->id
                        );
                        $notified = $notification !== null;
                        if ($notified) {
                            $appNotified++;
                        }
                    }

                    $update = [];
                    if ($sentEmail) {
                        $update['email_sent_at'] = now();
                    }
                    if ($notified) {
                        $update['app_notified_at'] = now();
                    }
                    $update['invitation_status'] = ($sentEmail || $notified)
                        ? AlumniEventInvitee::INVITATION_SENT
                        : AlumniEventInvitee::INVITATION_FAILED;
                    if ($update['invitation_status'] === AlumniEventInvitee::INVITATION_FAILED) {
                        $failed++;
                    }
                    $invitee->forceFill($update)->save();
                }
            });

        $event->forceFill([
            'invitation_sent_at' => now(),
            'status' => $event->status === AlumniEvent::STATUS_DRAFT ? AlumniEvent::STATUS_ACTIVE : $event->status,
            'updated_by' => $actor->id,
        ])->save();

        $summary = [
            'event_id' => $event->id,
            'invited_count' => $created,
            'skipped_count' => $skipped,
            'email_sent_count' => $emailSent,
            'app_notified_count' => $appNotified,
            'failed_count' => $failed,
            'target_type' => $event->target_type,
            'target_type_label' => AlumniEvent::TARGETS[$event->target_type] ?? $event->target_type,
        ];

        $this->alumniLogAudit($tenantId, $actor, 'alumni_event_invited', 'alumni_event', $event->id, null, $summary);

        return [
            'summary' => $summary,
            'event' => $this->eventPayload($event->fresh(), true),
            'stats' => $this->eventStats($event->fresh()),
        ];
    }

    public function sendReminders(string $tenantId, string $eventId, array $data, User $actor): array
    {
        $event = $this->findEvent($tenantId, $eventId);
        if (in_array($event->status, [AlumniEvent::STATUS_COMPLETED, AlumniEvent::STATUS_CANCELLED], true)) {
            $this->fail('Reminders cannot be sent for a completed or cancelled event.', 'status');
        }
        if ($event->start_at && now()->greaterThan($event->start_at)) {
            $this->fail('Reminders cannot be sent for an event that has already started.', 'start_at');
        }

        $tenant = Tenant::find($tenantId);
        $schoolName = $tenant?->name ?: config('app.name');
        $baseUrl = rtrim((string) config('app.url'), '/');
        $eventTypeLabel = AlumniEvent::TYPES[$event->event_type] ?? $event->event_type;
        $eventDate = $event->start_at?->toDateString();
        $eventTime = $event->start_at?->format('h:i A');
        $venue = $event->venue ?: ($event->venue_address ?: '');
        $deadline = $event->rsvp_deadline?->toDateTimeString();
        $profileUrl = $baseUrl.'/alumni/portal/events/'.$event->id;

        $targetStatuses = [AlumniEventInvitee::RSVP_PENDING];
        if (! empty($data['include_maybe']) && filter_var($data['include_maybe'], FILTER_VALIDATE_BOOLEAN)) {
            $targetStatuses[] = AlumniEventInvitee::RSVP_MAYBE;
        }

        $sent = 0;
        $emailSent = 0;
        $appNotified = 0;
        $skipped = 0;

        AlumniEventInvitee::where('tenant_id', $tenantId)
            ->where('event_id', $event->id)
            ->whereIn('rsvp_status', $targetStatuses)
            ->with(['alumni:id,alumni_id,full_name_en,full_name_bn,photo_url,graduation_year,batch_id'])
            ->chunkById(100, function ($invitees) use (
                $event,
                $tenantId,
                $schoolName,
                $eventTypeLabel,
                $eventDate,
                $eventTime,
                $venue,
                $deadline,
                $profileUrl,
                &$sent,
                &$emailSent,
                &$appNotified,
                &$skipped
            ) {
                $alumniIds = $invitees->pluck('alumni_id')->all();
                $accounts = AlumniAccount::where('tenant_id', $tenantId)
                    ->whereIn('alumni_id', $alumniIds)
                    ->get()
                    ->keyBy('alumni_id');

                foreach ($invitees as $invitee) {
                    $alumni = $invitee->alumni;
                    if (! $alumni) {
                        $skipped++;
                        continue;
                    }
                    $account = $accounts->get($invitee->alumni_id) ?? ($invitee->account_id ? AlumniAccount::where('tenant_id', $tenantId)->find($invitee->account_id) : null);
                    $email = $invitee->invitee_email ?: $account?->email;

                    $variables = [
                        'alumni_name' => $alumni->full_name_en,
                        'alumni_id' => $alumni->alumni_id,
                        'event_title' => $event->title,
                        'event_type' => $eventTypeLabel,
                        'event_date' => (string) $eventDate,
                        'event_time' => (string) $eventTime,
                        'event_venue' => (string) $venue,
                        'rsvp_deadline' => (string) ($deadline ?? ''),
                        'rsvp_status' => AlumniEventInvitee::RSVP_ALL_STATUSES[$invitee->rsvp_status] ?? $invitee->rsvp_status,
                        'profile_url' => $profileUrl,
                        'message' => 'Reminder: please confirm your RSVP for "'.$event->title.'".',
                        'school_name' => $schoolName,
                        'date' => now()->toDateString(),
                    ];

                    $didEmail = false;
                    if (filled($email)) {
                        $didEmail = $this->sendAlumniNotification($tenantId, 'alumni.event_rsvp_reminder', 'email', $variables, (string) $email);
                        if ($didEmail) {
                            $emailSent++;
                        }
                    }
                    $didPortal = false;
                    if ($account) {
                        $didPortal = $this->notifyPortal(
                            $account,
                            'RSVP Reminder: '.$event->title,
                            'Please confirm your RSVP for this event'.($event->rsvp_deadline ? ' before '.$event->rsvp_deadline->toDateTimeString() : '').'.',
                            AlumniPortalNotification::TYPE_EVENT,
                            'alumni.event_rsvp_reminder',
                            [
                                'event_id' => $event->id,
                                'rsvp_deadline' => $event->rsvp_deadline?->toIso8601String(),
                            ],
                            '/alumni/portal/events/'.$event->id,
                            'alumni_event',
                            $event->id
                        ) !== null;
                        if ($didPortal) {
                            $appNotified++;
                        }
                    }

                    $invitee->forceFill([
                        'reminder_count' => (int) $invitee->reminder_count + 1,
                        'last_reminder_at' => now(),
                    ])->save();
                    $sent++;
                }
            });

        $event->forceFill([
            'reminder_sent_at' => now(),
            'reminder_count' => (int) $event->reminder_count + 1,
            'updated_by' => $actor->id,
        ])->save();

        $summary = [
            'event_id' => $event->id,
            'reminders_sent' => $sent,
            'email_sent_count' => $emailSent,
            'app_notified_count' => $appNotified,
            'skipped_count' => $skipped,
            'reminder_count' => (int) $event->fresh()->reminder_count,
        ];

        $this->alumniLogAudit($tenantId, $actor, 'alumni_event_reminder_sent', 'alumni_event', $event->id, null, $summary);

        return [
            'summary' => $summary,
            'event' => $this->eventPayload($event->fresh(), true),
            'stats' => $this->eventStats($event->fresh()),
        ];
    }

    public function complete(string $tenantId, string $eventId, array $data, User $actor): array
    {
        $event = $this->findEvent($tenantId, $eventId);
        if ($event->status === AlumniEvent::STATUS_COMPLETED) {
            $this->fail('This event is already completed.', 'status');
        }
        if ($event->status === AlumniEvent::STATUS_CANCELLED) {
            $this->fail('A cancelled event cannot be completed.', 'status');
        }
        $old = ['status' => $event->status];
        $event->forceFill([
            'status' => AlumniEvent::STATUS_COMPLETED,
            'completed_at' => now(),
            'updated_by' => $actor->id,
        ])->save();
        $this->alumniLogAudit($tenantId, $actor, 'alumni_event_completed', 'alumni_event', $event->id, $old, [
            'status' => AlumniEvent::STATUS_COMPLETED,
            'completed_at' => $event->completed_at?->toIso8601String(),
        ]);

        return [
            'event' => $this->eventPayload($event->fresh(), true),
            'stats' => $this->eventStats($event->fresh()),
        ];
    }

    public function cancel(string $tenantId, string $eventId, array $data, User $actor): array
    {
        $event = $this->findEvent($tenantId, $eventId);
        if ($event->status === AlumniEvent::STATUS_CANCELLED) {
            $this->fail('This event is already cancelled.', 'status');
        }
        if ($event->status === AlumniEvent::STATUS_COMPLETED) {
            $this->fail('A completed event cannot be cancelled.', 'status');
        }
        $reason = isset($data['reason']) && trim((string) $data['reason']) !== ''
            ? trim((string) $data['reason'])
            : (isset($data['cancel_reason']) ? trim((string) $data['cancel_reason']) : null);
        $old = ['status' => $event->status];
        $event->forceFill([
            'status' => AlumniEvent::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancel_reason' => $reason,
            'updated_by' => $actor->id,
        ])->save();
        $this->alumniLogAudit($tenantId, $actor, 'alumni_event_cancelled', 'alumni_event', $event->id, $old, [
            'status' => AlumniEvent::STATUS_CANCELLED,
            'cancel_reason' => $reason,
        ]);

        return [
            'event' => $this->eventPayload($event->fresh(), true),
            'stats' => $this->eventStats($event->fresh()),
            'message' => 'Event cancelled.',
        ];
    }

    public function invitees(string $tenantId, string $eventId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $event = $this->findEvent($tenantId, $eventId);
        $query = AlumniEventInvitee::where('tenant_id', $tenantId)
            ->where('event_id', $event->id)
            ->with(['alumni:id,alumni_id,full_name_en,full_name_bn,photo_url,graduation_year,batch_id', 'alumni.batch:id,name,graduation_year']);

        if (! empty($filters['rsvp_status']) && array_key_exists((string) $filters['rsvp_status'], AlumniEventInvitee::RSVP_ALL_STATUSES)) {
            $query->where('rsvp_status', $filters['rsvp_status']);
        }
        if (! empty($filters['invitation_status'])) {
            $query->where('invitation_status', $filters['invitation_status']);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('invitee_name', 'ilike', "%{$search}%")
                    ->orWhere('invitee_email', 'ilike', "%{$search}%")
                    ->orWhere('invitee_mobile', 'ilike', "%{$search}%")
                    ->orWhereHas('alumni', function ($aq) use ($search) {
                        $aq->where('full_name_en', 'ilike', "%{$search}%")
                            ->orWhere('full_name_bn', 'ilike', "%{$search}%")
                            ->orWhere('alumni_id', 'ilike', "%{$search}%");
                    });
            });
        }

        return $query->orderByDesc('invited_at')
            ->orderBy('invitee_name')
            ->paginate($perPage)
            ->through(fn (AlumniEventInvitee $invitee) => $this->inviteePayload($invitee, $event));
    }

    public function portalIndex(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $query = AlumniEvent::where('tenant_id', $account->tenant_id)
            ->whereHas('invitees', fn ($q) => $q->where('alumni_id', $viewer->id))
            ->with([
                'batch:id,name,graduation_year',
                'invitees' => fn ($q) => $q->where('alumni_id', $viewer->id),
            ])
            ->withCount([
                'invitees',
                'invitees as rsvp_yes_count' => fn ($q) => $q->where('rsvp_status', AlumniEventInvitee::RSVP_YES),
                'invitees as rsvp_maybe_count' => fn ($q) => $q->where('rsvp_status', AlumniEventInvitee::RSVP_MAYBE),
                'invitees as rsvp_no_count' => fn ($q) => $q->where('rsvp_status', AlumniEventInvitee::RSVP_NO),
                'invitees as rsvp_pending_count' => fn ($q) => $q->where('rsvp_status', AlumniEventInvitee::RSVP_PENDING),
            ]);

        if (! empty($filters['status']) && array_key_exists((string) $filters['status'], AlumniEvent::STATUSES)) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['event_type']) && array_key_exists((string) $filters['event_type'], AlumniEvent::TYPES)) {
            $query->where('event_type', $filters['event_type']);
        }
        $rsvpFilter = (string) ($filters['rsvp_status'] ?? '');
        if ($rsvpFilter !== '' && array_key_exists($rsvpFilter, AlumniEventInvitee::RSVP_ALL_STATUSES)) {
            $query->whereHas('invitees', function ($q) use ($viewer, $rsvpFilter) {
                $q->where('alumni_id', $viewer->id)->where('rsvp_status', $rsvpFilter);
            });
        }
        if (! empty($filters['upcoming']) && filter_var($filters['upcoming'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereIn('status', [AlumniEvent::STATUS_ACTIVE, AlumniEvent::STATUS_DRAFT])->where('start_at', '>=', now());
        }
        if (! empty($filters['past']) && filter_var($filters['past'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('start_at', '<', now());
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', "%{$search}%")
                    ->orWhere('venue', 'ilike', "%{$search}%");
            });
        }

        $upcoming = ! empty($filters['upcoming']) && filter_var($filters['upcoming'], FILTER_VALIDATE_BOOLEAN);
        $query->orderBy('start_at', $upcoming ? 'asc' : 'desc');

        return $query->paginate($perPage)->through(function (AlumniEvent $event) use ($viewer) {
            $invitee = $event->invitees->first();
            $stats = [
                'invited_count' => (int) ($event->invitees_count ?? 0),
                'rsvp_yes' => (int) ($event->rsvp_yes_count ?? 0),
                'rsvp_maybe' => (int) ($event->rsvp_maybe_count ?? 0),
                'rsvp_no' => (int) ($event->rsvp_no_count ?? 0),
                'rsvp_pending' => (int) ($event->rsvp_pending_count ?? 0),
            ];

            return $this->eventPayload($event, false, $stats, $invitee);
        });
    }

    public function portalShow(AlumniAccount $account, string $eventId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $event = $this->findEvent($account->tenant_id, $eventId);
        $event->load('batch:id,name,graduation_year');

        $invitee = AlumniEventInvitee::where('tenant_id', $account->tenant_id)
            ->where('event_id', $event->id)
            ->where('alumni_id', $viewer->id)
            ->first();
        if (! $invitee && empty($event->invitation_sent_at)) {
            $this->fail('You are not invited to this event.', 'event');
        }
        if (! $invitee && ! $this->matchesTarget($viewer, $event)) {
            $this->fail('You are not invited to this event.', 'event');
        }

        $stats = $this->eventStats($event);

        return [
            'event' => $this->eventPayload($event, false, $stats, $invitee),
            'my_rsvp' => $invitee ? $this->inviteePayload($invitee, $event) : null,
            'stats' => [
                'invited_count' => $stats['invited_count'],
                'rsvp_yes' => $stats['rsvp_yes'],
                'rsvp_maybe' => $stats['rsvp_maybe'],
                'rsvp_no' => $stats['rsvp_no'],
                'rsvp_pending' => $stats['rsvp_pending'],
            ],
        ];
    }

    public function rsvp(AlumniAccount $account, string $eventId, array $data): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $event = $this->findEvent($account->tenant_id, $eventId);
        if ($event->status === AlumniEvent::STATUS_CANCELLED) {
            $this->fail('This event has been cancelled.', 'event');
        }
        if ($event->status === AlumniEvent::STATUS_COMPLETED) {
            $this->fail('This event is already completed.', 'event');
        }
        if ($event->status === AlumniEvent::STATUS_DRAFT) {
            $this->fail('RSVP is not open for this event yet.', 'event');
        }
        if ($event->rsvp_deadline && now()->greaterThan($event->rsvp_deadline)) {
            $this->fail('The RSVP deadline has passed for this event.', 'rsvp_deadline');
        }

        $status = (string) ($data['rsvp_status'] ?? $data['status'] ?? '');
        if (! array_key_exists($status, AlumniEventInvitee::RSVP_STATUSES)) {
            $this->fail('RSVP status must be yes, maybe or no.', 'rsvp_status');
        }
        $note = isset($data['rsvp_note']) && trim((string) $data['rsvp_note']) !== ''
            ? trim((string) $data['rsvp_note'])
            : (isset($data['note']) && trim((string) $data['note']) !== '' ? trim((string) $data['note']) : null);

        $invitee = AlumniEventInvitee::where('tenant_id', $account->tenant_id)
            ->where('event_id', $event->id)
            ->where('alumni_id', $viewer->id)
            ->first();
        if (! $invitee) {
            if (! $this->matchesTarget($viewer, $event)) {
                $this->fail('You are not invited to this event.', 'event');
            }
            $contact = AlumniContact::where('tenant_id', $account->tenant_id)->where('alumni_id', $viewer->id)->first();
            $invitee = AlumniEventInvitee::create([
                'tenant_id' => $account->tenant_id,
                'event_id' => $event->id,
                'alumni_id' => $viewer->id,
                'account_id' => $account->id,
                'invitee_name' => $viewer->full_name_en,
                'invitee_email' => $account->email ?: $contact?->email_personal,
                'invitee_mobile' => $account->mobile ?: $contact?->mobile_primary,
                'invitation_status' => AlumniEventInvitee::INVITATION_SENT,
                'invited_at' => now(),
                'rsvp_status' => AlumniEventInvitee::RSVP_PENDING,
            ]);
        }

        $oldStatus = $invitee->rsvp_status;
        $old = $this->inviteePayload($invitee, $event);
        $changed = $oldStatus !== $status;
        $attributes = [
            'rsvp_status' => $status,
            'rsvp_note' => $note,
            'rsvp_responded_at' => now(),
        ];
        if ($changed && $oldStatus !== AlumniEventInvitee::RSVP_PENDING) {
            $attributes['rsvp_change_count'] = (int) $invitee->rsvp_change_count + 1;
        }
        $invitee->forceFill($attributes)->save();
        $new = $this->inviteePayload($invitee->fresh(), $event);

        if ($changed) {
            $label = $oldStatus === AlumniEventInvitee::RSVP_PENDING ? 'alumni_event_rsvp_submitted' : 'alumni_event_rsvp_changed';
            $this->alumniLogAudit($account->tenant_id, $account, $label, 'alumni_event_invitee', $invitee->id, $old, $new);
        }

        try {
            $this->badges->syncBadges($viewer->fresh());
        } catch (\Throwable) {
            // Badge sync must never block RSVP submission.
        }

        $stats = $this->eventStats($event->fresh());

        return [
            'invitee' => $new,
            'my_rsvp' => $new,
            'event' => $this->eventPayload($event->fresh(), false, $stats, $invitee->fresh()),
            'stats' => [
                'rsvp_yes' => $stats['rsvp_yes'],
                'rsvp_maybe' => $stats['rsvp_maybe'],
                'rsvp_no' => $stats['rsvp_no'],
                'rsvp_pending' => $stats['rsvp_pending'],
            ],
            'message' => $changed
                ? 'Your RSVP has been recorded.'
                : 'Your RSVP was already recorded with the same status.',
        ];
    }

    public function eventPayload(AlumniEvent $event, bool $withAdminStats = false, ?array $stats = null, ?AlumniEventInvitee $viewerInvitee = null): array
    {
        $event->loadMissing('batch:id,name,graduation_year');
        $payload = [
            'id' => $event->id,
            'title' => $event->title,
            'description' => $event->description,
            'event_type' => $event->event_type,
            'event_type_label' => AlumniEvent::TYPES[$event->event_type] ?? $event->event_type,
            'start_at' => $event->start_at?->toIso8601String(),
            'end_at' => $event->end_at?->toIso8601String(),
            'event_date' => $event->start_at?->toDateString(),
            'event_time' => $event->start_at?->format('h:i A'),
            'venue' => $event->venue,
            'venue_address' => $event->venue_address,
            'cover_image_url' => $event->cover_image_url,
            'target_type' => $event->target_type,
            'target_type_label' => AlumniEvent::TARGETS[$event->target_type] ?? $event->target_type,
            'target_batch_id' => $event->target_batch_id,
            'target_batch' => $event->batch ? [
                'id' => $event->batch->id,
                'name' => $event->batch->name,
                'graduation_year' => $event->batch->graduation_year,
            ] : null,
            'target_location' => $event->target_location,
            'target_industry' => $event->target_industry,
            'rsvp_deadline' => $event->rsvp_deadline?->toIso8601String(),
            'status' => $event->status,
            'status_label' => AlumniEvent::STATUSES[$event->status] ?? $event->status,
            'invitation_message' => $event->invitation_message,
            'invitation_sent_at' => $event->invitation_sent_at?->toIso8601String(),
            'reminder_sent_at' => $event->reminder_sent_at?->toIso8601String(),
            'reminder_count' => (int) $event->reminder_count,
            'completed_at' => $event->completed_at?->toIso8601String(),
            'cancelled_at' => $event->cancelled_at?->toIso8601String(),
            'cancel_reason' => $event->cancel_reason,
            'created_by' => $event->created_by,
            'updated_by' => $event->updated_by,
            'created_at' => $event->created_at?->toIso8601String(),
            'updated_at' => $event->updated_at?->toIso8601String(),
        ];

        $isPast = $event->start_at !== null && now()->greaterThan($event->start_at);
        $deadlinePassed = $event->rsvp_deadline !== null && now()->greaterThan($event->rsvp_deadline);
        $canRsvp = $event->status === AlumniEvent::STATUS_ACTIVE && ! $deadlinePassed && ! $isPast;

        if ($withAdminStats || $stats !== null) {
            $stats ??= $this->eventStats($event);
            $payload['stats'] = $stats;
        }

        if (! $withAdminStats || $viewerInvitee !== null) {
            $payload['is_past'] = $isPast;
            $payload['rsvp_deadline_passed'] = $deadlinePassed;
            $payload['can_rsvp'] = $canRsvp;
            $payload['my_rsvp_status'] = $viewerInvitee?->rsvp_status;
            $payload['my_rsvp_status_label'] = $viewerInvitee
                ? (AlumniEventInvitee::RSVP_ALL_STATUSES[$viewerInvitee->rsvp_status] ?? $viewerInvitee->rsvp_status)
                : null;
            $payload['my_rsvp_note'] = $viewerInvitee?->rsvp_note;
            $payload['my_rsvp_responded_at'] = $viewerInvitee?->rsvp_responded_at?->toIso8601String();
        }

        return $payload;
    }

    public function inviteePayload(AlumniEventInvitee $invitee, ?AlumniEvent $event = null): array
    {
        $invitee->loadMissing(['alumni:id,alumni_id,full_name_en,full_name_bn,photo_url,graduation_year,batch_id', 'alumni.batch:id,name,graduation_year']);
        $alumni = $invitee->alumni;

        return [
            'id' => $invitee->id,
            'event_id' => $invitee->event_id,
            'alumni_id' => $invitee->alumni_id,
            'account_id' => $invitee->account_id,
            'invitee_name' => $invitee->invitee_name,
            'invitee_email' => $invitee->invitee_email,
            'invitee_mobile' => $invitee->invitee_mobile,
            'alumni' => $alumni ? [
                'id' => $alumni->id,
                'alumni_code' => $alumni->alumni_id,
                'full_name_en' => $alumni->full_name_en,
                'full_name_bn' => $alumni->full_name_bn,
                'photo_url' => $alumni->photo_url,
                'graduation_year' => $alumni->graduation_year,
                'batch' => $alumni->batch ? [
                    'id' => $alumni->batch->id,
                    'name' => $alumni->batch->name,
                    'graduation_year' => $alumni->batch->graduation_year,
                ] : null,
            ] : null,
            'invitation_status' => $invitee->invitation_status,
            'invitation_status_label' => [
                AlumniEventInvitee::INVITATION_PENDING => 'Pending',
                AlumniEventInvitee::INVITATION_SENT => 'Sent',
                AlumniEventInvitee::INVITATION_FAILED => 'Failed',
            ][$invitee->invitation_status] ?? $invitee->invitation_status,
            'invited_at' => $invitee->invited_at?->toIso8601String(),
            'email_sent_at' => $invitee->email_sent_at?->toIso8601String(),
            'app_notified_at' => $invitee->app_notified_at?->toIso8601String(),
            'rsvp_status' => $invitee->rsvp_status,
            'rsvp_status_label' => AlumniEventInvitee::RSVP_ALL_STATUSES[$invitee->rsvp_status] ?? $invitee->rsvp_status,
            'rsvp_note' => $invitee->rsvp_note,
            'rsvp_responded_at' => $invitee->rsvp_responded_at?->toIso8601String(),
            'rsvp_change_count' => (int) $invitee->rsvp_change_count,
            'reminder_count' => (int) $invitee->reminder_count,
            'last_reminder_at' => $invitee->last_reminder_at?->toIso8601String(),
            'event' => $event ? [
                'id' => $event->id,
                'title' => $event->title,
                'event_type' => $event->event_type,
                'start_at' => $event->start_at?->toIso8601String(),
            ] : null,
        ];
    }

    public function eventStats(AlumniEvent $event): array
    {
        $base = AlumniEventInvitee::where('tenant_id', $event->tenant_id)->where('event_id', $event->id);

        $invited = (clone $base)->count();
        $yes = (clone $base)->where('rsvp_status', AlumniEventInvitee::RSVP_YES)->count();
        $maybe = (clone $base)->where('rsvp_status', AlumniEventInvitee::RSVP_MAYBE)->count();
        $no = (clone $base)->where('rsvp_status', AlumniEventInvitee::RSVP_NO)->count();
        $pending = (clone $base)->where('rsvp_status', AlumniEventInvitee::RSVP_PENDING)->count();
        $responded = $yes + $maybe + $no;

        return [
            'invited_count' => $invited,
            'rsvp_yes' => $yes,
            'rsvp_maybe' => $maybe,
            'rsvp_no' => $no,
            'rsvp_pending' => $pending,
            'rsvp_responded' => $responded,
            'response_rate_percent' => $invited > 0 ? (int) round($responded / $invited * 100) : 0,
            'attending_count' => $yes,
            'email_sent_count' => (clone $base)->whereNotNull('email_sent_at')->count(),
            'app_notified_count' => (clone $base)->whereNotNull('app_notified_at')->count(),
        ];
    }

    protected function validateEventData(array $data, ?AlumniEvent $existing): void
    {
        if (! $existing || array_key_exists('title', $data)) {
            if (trim((string) ($data['title'] ?? '')) === '') {
                $this->fail('Event title is required.', 'title');
            }
            if (mb_strlen(trim((string) $data['title'])) > 200) {
                $this->fail('Event title may not be longer than 200 characters.', 'title');
            }
        }
        $type = (string) ($data['event_type'] ?? $existing?->event_type ?? '');
        if (! array_key_exists($type, AlumniEvent::TYPES)) {
            $this->fail('A valid event type is required.', 'event_type');
        }
        if (! $existing || array_key_exists('start_at', $data)) {
            $raw = (string) ($data['start_at'] ?? '');
            if ($raw === '' || strtotime($raw) === false) {
                $this->fail('A valid event start date and time is required.', 'start_at');
            }
        }
        if (array_key_exists('end_at', $data) && filled($data['end_at'])) {
            $start = strtotime((string) ($data['start_at'] ?? $existing?->start_at?->toDateTimeString() ?? ''));
            $end = strtotime((string) $data['end_at']);
            if ($end === false || ($start !== false && $end < $start)) {
                $this->fail('Event end time must be after the start time.', 'end_at');
            }
        }
        if (array_key_exists('rsvp_deadline', $data) && filled($data['rsvp_deadline'])) {
            $deadline = strtotime((string) $data['rsvp_deadline']);
            $start = strtotime((string) ($data['start_at'] ?? $existing?->start_at?->toDateTimeString() ?? ''));
            if ($deadline === false) {
                $this->fail('A valid RSVP deadline is required.', 'rsvp_deadline');
            }
            if ($start !== false && $deadline > $start) {
                $this->fail('RSVP deadline must be on or before the event start time.', 'rsvp_deadline');
            }
        }
        $target = (string) ($data['target_type'] ?? $existing?->target_type ?? AlumniEvent::TARGET_ALL);
        if (! array_key_exists($target, AlumniEvent::TARGETS)) {
            $this->fail('A valid target audience is required.', 'target_type');
        }
        if ($target === AlumniEvent::TARGET_BATCH) {
            $batchId = (string) ($data['target_batch_id'] ?? $existing?->target_batch_id ?? '');
            if ($batchId === '') {
                $this->fail('A target batch is required.', 'target_batch_id');
            }
            if (Str::isUuid($batchId)) {
                $exists = AlumniBatch::where('tenant_id', $existing?->tenant_id ?? '')->find($batchId);
                if ($existing && ! $exists) {
                    $this->fail('The selected target batch is invalid.', 'target_batch_id');
                }
            }
        }
        if ($target === AlumniEvent::TARGET_LOCATION) {
            $location = trim((string) ($data['target_location'] ?? $existing?->target_location ?? ''));
            if ($location === '') {
                $this->fail('A target location is required.', 'target_location');
            }
        }
        if ($target === AlumniEvent::TARGET_INDUSTRY) {
            $industry = trim((string) ($data['target_industry'] ?? $existing?->target_industry ?? ''));
            if ($industry === '') {
                $this->fail('A target industry is required.', 'target_industry');
            }
        }
        if (array_key_exists('status', $data) && $data['status'] !== null) {
            $status = (string) $data['status'];
            $allowed = [AlumniEvent::STATUS_DRAFT, AlumniEvent::STATUS_ACTIVE];
            if ($existing) {
                $allowed = array_keys(AlumniEvent::STATUSES);
            }
            if (! in_array($status, $allowed, true)) {
                $this->fail('A valid event status is required.', 'status');
            }
        }
    }

    protected function eventAttributes(array $data, string $tenantId, ?AlumniEvent $existing = null): array
    {
        $fields = [
            'title', 'description', 'event_type', 'venue', 'venue_address', 'cover_image_url',
            'target_type', 'target_location', 'target_industry', 'status', 'invitation_message', 'cancel_reason',
        ];
        $attributes = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field];
            }
        }
        if (! $existing || array_key_exists('start_at', $data)) {
            $attributes['start_at'] = date('Y-m-d H:i:s', strtotime((string) $data['start_at']));
        }
        if (array_key_exists('end_at', $data)) {
            $attributes['end_at'] = filled($data['end_at']) ? date('Y-m-d H:i:s', strtotime((string) $data['end_at'])) : null;
        }
        if (array_key_exists('rsvp_deadline', $data)) {
            $attributes['rsvp_deadline'] = filled($data['rsvp_deadline']) ? date('Y-m-d H:i:s', strtotime((string) $data['rsvp_deadline'])) : null;
        }
        $target = (string) ($attributes['target_type'] ?? $existing?->target_type ?? AlumniEvent::TARGET_ALL);
        if (array_key_exists('target_batch_id', $data) || $target !== AlumniEvent::TARGET_BATCH) {
            $attributes['target_batch_id'] = $target === AlumniEvent::TARGET_BATCH
                ? ($data['target_batch_id'] ?? $existing?->target_batch_id)
                : null;
        }
        if ($target !== AlumniEvent::TARGET_LOCATION && array_key_exists('target_type', $attributes)) {
            $attributes['target_location'] = null;
        }
        if ($target !== AlumniEvent::TARGET_INDUSTRY && array_key_exists('target_type', $attributes)) {
            $attributes['target_industry'] = null;
        }
        if ($target === AlumniEvent::TARGET_BATCH) {
            $batchId = (string) ($attributes['target_batch_id'] ?? $existing?->target_batch_id ?? '');
            if (! Str::isUuid($batchId) || ! AlumniBatch::where('tenant_id', $tenantId)->whereKey($batchId)->exists()) {
                $this->fail('The selected target batch is invalid.', 'target_batch_id');
            }
        }

        return $attributes;
    }

    protected function targetedAlumniQuery(string $tenantId, AlumniEvent $event): Builder
    {
        $query = Alumni::where('tenant_id', $tenantId)
            ->where('status', '!=', Alumni::STATUS_DECEASED);

        if ($event->target_type === AlumniEvent::TARGET_BATCH) {
            $query->where('batch_id', $event->target_batch_id);
        } elseif ($event->target_type === AlumniEvent::TARGET_LOCATION) {
            $location = trim((string) $event->target_location);
            $query->where(function ($q) use ($location) {
                $q->whereHas('locations', function ($lq) use ($location) {
                    $lq->where('country', 'ilike', "%{$location}%")
                        ->orWhere('division_state', 'ilike', "%{$location}%")
                        ->orWhere('city_district', 'ilike', "%{$location}%")
                        ->orWhere('area', 'ilike', "%{$location}%");
                })->orWhereHas('professionalProfile', function ($pq) use ($location) {
                    $pq->where('work_city', 'ilike', "%{$location}%")
                        ->orWhere('work_country', 'ilike', "%{$location}%");
                });
            });
        } elseif ($event->target_type === AlumniEvent::TARGET_INDUSTRY) {
            $industry = trim((string) $event->target_industry);
            $query->whereHas('professionalProfile', function ($pq) use ($industry) {
                $pq->where('industry', $industry)
                    ->orWhere('industry_custom', 'ilike', "%{$industry}%");
            });
        }

        return $query;
    }

    protected function matchesTarget(Alumni $alumni, AlumniEvent $event): bool
    {
        return $this->targetedAlumniQuery($alumni->tenant_id, $event)
            ->whereKey($alumni->id)
            ->exists();
    }

    protected function findEvent(string $tenantId, string $id): AlumniEvent
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $event = AlumniEvent::where('tenant_id', $tenantId)->find($id);
        if (! $event) {
            abort(404);
        }

        return $event;
    }
}
