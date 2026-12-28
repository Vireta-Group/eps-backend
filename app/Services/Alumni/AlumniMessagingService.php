<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniBatch;
use App\Models\AlumniMessage;
use App\Models\AlumniMessageThread;
use App\Models\AlumniPortalNotification;
use App\Models\AlumniThreadParticipant;
use App\Models\Tenant;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class AlumniMessagingService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniPrivacyService $privacy
    ) {
    }

    public function meta(AlumniAccount $account): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $threadIds = AlumniThreadParticipant::where('tenant_id', $account->tenant_id)
            ->where('alumni_id', $viewer->id)
            ->where('status', AlumniThreadParticipant::STATUS_ACTIVE)
            ->pluck('thread_id')
            ->all();

        $batch = $viewer->batch_id ? AlumniBatch::where('tenant_id', $account->tenant_id)->find($viewer->batch_id) : null;

        return [
            'feature' => 'Alumni Messaging',
            'thread_types' => $this->keyOptions(AlumniMessageThread::TYPES),
            'request_statuses' => $this->keyOptions(AlumniMessageThread::REQUEST_STATUSES),
            'attachment' => [
                'fields' => ['attachment_url', 'attachment_name', 'attachment_type', 'attachment_size'],
                'url_required' => true,
                'max_name_length' => 255,
            ],
            'batch_group' => $batch ? [
                'available' => true,
                'batch_id' => $batch->id,
                'batch_name' => $batch->name,
            ] : [
                'available' => false,
                'batch_id' => null,
                'batch_name' => null,
            ],
            'direct_message_rules' => [
                'connected_alumni' => 'Message thread is created immediately.',
                'non_connected_alumni' => 'A message request is sent; the recipient must accept before replying.',
            ],
            'stats' => [
                'threads' => count($threadIds),
                'unread_messages' => $this->unreadCount($account),
                'pending_requests' => AlumniMessageThread::where('tenant_id', $account->tenant_id)
                    ->where('thread_type', AlumniMessageThread::TYPE_DIRECT)
                    ->where('request_status', AlumniMessageThread::REQUEST_PENDING)
                    ->where('requested_by_alumni_id', '!=', $viewer->id)
                    ->whereHas('participants', fn ($q) => $q->where('alumni_id', $viewer->id))
                    ->count(),
            ],
        ];
    }

    public function threads(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $participantThreadIds = AlumniThreadParticipant::where('tenant_id', $account->tenant_id)
            ->where('alumni_id', $viewer->id)
            ->pluck('thread_id')
            ->all();

        $query = AlumniMessageThread::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($participantThreadIds, $viewer) {
                if ($participantThreadIds !== []) {
                    $q->whereIn('id', $participantThreadIds);
                }
                if ($viewer->batch_id) {
                    $q->orWhere(function ($inner) use ($viewer) {
                        $inner->where('thread_type', AlumniMessageThread::TYPE_BATCH)
                            ->where('batch_id', $viewer->batch_id);
                    });
                }
            })
            ->with(['batch:id,name,graduation_year', 'participants']);

        if (! empty($filters['thread_type']) && array_key_exists((string) $filters['thread_type'], AlumniMessageThread::TYPES)) {
            $query->where('thread_type', $filters['thread_type']);
        }
        if (! empty($filters['request_status']) && array_key_exists((string) $filters['request_status'], AlumniMessageThread::REQUEST_STATUSES)) {
            $query->where('request_status', $filters['request_status']);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', "%{$search}%")
                    ->orWhere('last_message_preview', 'ilike', "%{$search}%");
            });
        }
        if (empty($filters['include_declined']) || ! filter_var($filters['include_declined'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where(function ($q) {
                $q->where('request_status', '!=', AlumniMessageThread::REQUEST_DECLINED)
                    ->orWhereNull('request_status');
            });
        }

        $paginator = $query->orderByDesc('last_message_at')
            ->orderByDesc('updated_at')
            ->paginate($perPage);

        $threadIds = $paginator->getCollection()->pluck('id')->all();
        $messages = $this->latestMessagesFor($threadIds);
        $otherMap = $this->directCounterpartsFor($viewer, $paginator->getCollection());
        $participantMap = AlumniThreadParticipant::where('tenant_id', $account->tenant_id)
            ->where('alumni_id', $viewer->id)
            ->whereIn('thread_id', $threadIds)
            ->get()
            ->keyBy('thread_id');

        return $paginator->through(function (AlumniMessageThread $thread) use ($viewer, $participantMap, $messages, $otherMap) {
            $participant = $participantMap->get($thread->id);

            return $this->threadPayload(
                $thread,
                $viewer,
                $participant,
                $messages[$thread->id] ?? null,
                $otherMap[$thread->id] ?? null,
                $this->unreadForThread($thread, $participant)
            );
        });
    }

    public function show(AlumniAccount $account, string $threadId, int $perPage = 50): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $thread = $this->findThread($account->tenant_id, $threadId);
        $this->assertCanAccess($thread, $viewer);
        $participant = $this->ensureParticipant($thread, $viewer);

        $messages = AlumniMessage::where('tenant_id', $account->tenant_id)
            ->where('thread_id', $thread->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(fn (AlumniMessage $message) => $this->messagePayload($message, $viewer, $account->tenant_id));

        $other = $this->directCounterpart($thread, $viewer);
        $latest = AlumniMessage::where('tenant_id', $account->tenant_id)
            ->where('thread_id', $thread->id)
            ->orderByDesc('created_at')
            ->first();

        return [
            'thread' => $this->threadPayload(
                $thread,
                $viewer,
                $participant,
                $latest,
                $other,
                $this->unreadForThread($thread, $participant)
            ),
            'messages' => $messages,
        ];
    }

    public function startDirect(AlumniAccount $account, array $data): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $targetId = (string) ($data['alumni_id'] ?? $data['recipient_alumni_id'] ?? '');
        if ($targetId === '') {
            $this->fail('Alumni ID is required.', 'alumni_id');
        }
        $target = $this->findAlumni($account->tenant_id, $targetId);
        if ($target->id === $viewer->id) {
            $this->fail('You cannot start a conversation with yourself.', 'alumni_id');
        }
        if ($target->status === Alumni::STATUS_DECEASED) {
            $this->fail('A message cannot be sent to this alumni.', 'alumni_id');
        }

        $ids = [$viewer->id, $target->id];
        sort($ids, SORT_STRING);
        $directKey = 'direct:'.$ids[0].':'.$ids[1];
        $connected = $this->privacy->isConnected($target, $viewer);

        $thread = AlumniMessageThread::where('tenant_id', $account->tenant_id)
            ->where('direct_key', $directKey)
            ->first();

        $created = false;
        if (! $thread) {
            $thread = AlumniMessageThread::create([
                'tenant_id' => $account->tenant_id,
                'thread_type' => AlumniMessageThread::TYPE_DIRECT,
                'direct_key' => $directKey,
                'title' => null,
                'created_by_alumni_id' => $viewer->id,
                'request_status' => $connected ? AlumniMessageThread::REQUEST_ACCEPTED : AlumniMessageThread::REQUEST_PENDING,
                'requested_by_alumni_id' => $connected ? null : $viewer->id,
            ]);
            $created = true;
        } elseif (
            ! $connected
            && $thread->request_status === AlumniMessageThread::REQUEST_DECLINED
        ) {
            $thread->forceFill([
                'request_status' => AlumniMessageThread::REQUEST_PENDING,
                'requested_by_alumni_id' => $viewer->id,
            ])->save();
        } elseif (! $connected && $thread->request_status === AlumniMessageThread::REQUEST_ACCEPTED) {
            // Previously accepted request; keep the thread accepted.
        }

        $this->ensureParticipantRow($thread, $viewer, AlumniThreadParticipant::ROLE_OWNER);
        $this->ensureParticipantRow($thread, $target, AlumniThreadParticipant::ROLE_MEMBER);

        if ($created) {
            $this->alumniLogAudit($account->tenant_id, $account, 'alumni_message_thread_started', 'alumni_message_thread', $thread->id, null, [
                'thread_type' => $thread->thread_type,
                'recipient_alumni_id' => $target->id,
                'request_status' => $thread->request_status,
            ]);
        }

        $body = trim((string) ($data['body'] ?? $data['message'] ?? ''));
        $attachment = $this->attachmentFromData($data);
        if (
            $thread->thread_type === AlumniMessageThread::TYPE_DIRECT
            && $thread->request_status === AlumniMessageThread::REQUEST_PENDING
            && $thread->requested_by_alumni_id !== null
            && $thread->requested_by_alumni_id !== $viewer->id
            && ($body !== '' || $attachment !== null)
        ) {
            $this->fail('This alumni has already sent you a message request. Accept it before replying.', 'alumni_id');
        }
        if ($body !== '' || $attachment !== null) {
            $payload = [
                'body' => $body !== '' ? $body : null,
            ] + ($attachment ?? []);
            $this->createMessage($account, $thread->fresh(), $viewer, $payload);
            $thread->refresh();
        } elseif ($thread->request_status === AlumniMessageThread::REQUEST_PENDING && $thread->requested_by_alumni_id === $viewer->id) {
            $this->notifyMessageRequest($account, $thread, $viewer, $target, $body, $attachment);
        }

        $participant = AlumniThreadParticipant::where('thread_id', $thread->id)->where('alumni_id', $viewer->id)->first();
        $latest = AlumniMessage::where('tenant_id', $account->tenant_id)->where('thread_id', $thread->id)->orderByDesc('created_at')->first();

        return [
            'thread' => $this->threadPayload(
                $thread->fresh(),
                $viewer,
                $participant,
                $latest,
                $target,
                $this->unreadForThread($thread, $participant)
            ),
            'created' => $created,
        ];
    }

    public function startBatch(AlumniAccount $account, array $data = []): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $batchId = (string) ($data['batch_id'] ?? $viewer->batch_id ?? '');
        if ($batchId === '') {
            $this->fail('You do not belong to an alumni batch, so a batch group chat cannot be started.', 'batch_id');
        }
        if (! Str::isUuid($batchId)) {
            abort(404);
        }
        $batch = AlumniBatch::where('tenant_id', $account->tenant_id)->find($batchId);
        if (! $batch) {
            abort(404);
        }
        if ($viewer->batch_id !== $batch->id) {
            $this->fail('You can only start the group chat for your own batch.', 'batch_id');
        }

        $directKey = 'batch:'.$batch->id;
        $thread = AlumniMessageThread::where('tenant_id', $account->tenant_id)
            ->where('direct_key', $directKey)
            ->first();
        $created = false;
        if (! $thread) {
            $thread = AlumniMessageThread::create([
                'tenant_id' => $account->tenant_id,
                'thread_type' => AlumniMessageThread::TYPE_BATCH,
                'direct_key' => $directKey,
                'batch_id' => $batch->id,
                'title' => $batch->name ?: 'Batch Group Chat',
                'created_by_alumni_id' => $viewer->id,
                'request_status' => AlumniMessageThread::REQUEST_ACCEPTED,
                'requested_by_alumni_id' => null,
            ]);
            $created = true;
        }

        $this->ensureParticipantRow($thread, $viewer, AlumniThreadParticipant::ROLE_OWNER);

        if ($created) {
            $this->alumniLogAudit($account->tenant_id, $account, 'alumni_message_thread_started', 'alumni_message_thread', $thread->id, null, [
                'thread_type' => $thread->thread_type,
                'batch_id' => $batch->id,
            ]);
        }

        $body = trim((string) ($data['body'] ?? $data['message'] ?? ''));
        $attachment = $this->attachmentFromData($data);
        if ($body !== '' || $attachment !== null) {
            $payload = ['body' => $body !== '' ? $body : null] + ($attachment ?? []);
            $this->createMessage($account, $thread->fresh(), $viewer, $payload);
            $thread->refresh();
        }

        $participant = AlumniThreadParticipant::where('thread_id', $thread->id)->where('alumni_id', $viewer->id)->first();
        $latest = AlumniMessage::where('tenant_id', $account->tenant_id)->where('thread_id', $thread->id)->orderByDesc('created_at')->first();

        return [
            'thread' => $this->threadPayload(
                $thread->fresh(),
                $viewer,
                $participant,
                $latest,
                null,
                $this->unreadForThread($thread, $participant)
            ),
            'created' => $created,
        ];
    }

    public function sendMessage(AlumniAccount $account, string $threadId, array $data): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $thread = $this->findThread($account->tenant_id, $threadId);
        $this->assertCanAccess($thread, $viewer);
        $participant = $this->ensureParticipant($thread, $viewer);

        if ($thread->request_status === AlumniMessageThread::REQUEST_DECLINED) {
            $this->fail('This message request was declined. A new request may be started by the sender.', 'thread');
        }
        if (
            $thread->thread_type === AlumniMessageThread::TYPE_DIRECT
            && $thread->request_status === AlumniMessageThread::REQUEST_PENDING
            && $thread->requested_by_alumni_id !== $viewer->id
        ) {
            $this->fail('Accept this message request before replying.', 'thread');
        }

        $body = trim((string) ($data['body'] ?? $data['message'] ?? ''));
        $attachment = $this->attachmentFromData($data);
        if ($body === '' && $attachment === null) {
            $this->fail('A message body or attachment is required.', 'body');
        }

        $message = $this->createMessage($account, $thread, $viewer, ['body' => $body !== '' ? $body : null] + ($attachment ?? []));

        $participant->forceFill(['last_read_at' => now()])->save();

        return [
            'message' => $this->messagePayload($message, $viewer, $account->tenant_id),
            'thread' => $this->threadPayload(
                $thread->fresh(),
                $viewer,
                $participant->fresh(),
                $message,
                $thread->thread_type === AlumniMessageThread::TYPE_DIRECT ? $this->directCounterpart($thread, $viewer) : null,
                0
            ),
        ];
    }

    public function markRead(AlumniAccount $account, string $threadId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $thread = $this->findThread($account->tenant_id, $threadId);
        $this->assertCanAccess($thread, $viewer);
        $participant = $this->ensureParticipant($thread, $viewer);
        $participant->forceFill(['last_read_at' => now()])->save();

        return [
            'thread_id' => $thread->id,
            'unread_count' => 0,
            'unread_messages' => 0,
            'marked_read_at' => now()->toIso8601String(),
        ];
    }

    public function acceptRequest(AlumniAccount $account, string $threadId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $thread = $this->findThread($account->tenant_id, $threadId);
        $this->assertCanAccess($thread, $viewer);
        if ($thread->thread_type !== AlumniMessageThread::TYPE_DIRECT) {
            $this->fail('Only direct message requests can be accepted.', 'thread');
        }
        if ($thread->request_status !== AlumniMessageThread::REQUEST_PENDING) {
            $this->fail('This thread has no pending message request.', 'request_status');
        }
        if ($thread->requested_by_alumni_id === $viewer->id) {
            $this->fail('Only the recipient can accept this message request.', 'thread');
        }

        $thread->forceFill(['request_status' => AlumniMessageThread::REQUEST_ACCEPTED])->save();
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_message_request_accepted', 'alumni_message_thread', $thread->id, [
            'request_status' => AlumniMessageThread::REQUEST_PENDING,
        ], [
            'request_status' => AlumniMessageThread::REQUEST_ACCEPTED,
        ]);

        $requester = Alumni::where('tenant_id', $account->tenant_id)->find($thread->requested_by_alumni_id);
        $requesterAccount = $requester ? AlumniAccount::where('tenant_id', $account->tenant_id)->where('alumni_id', $requester->id)->first() : null;
        $this->notifyPortal(
            $requesterAccount,
            'Message Request Accepted',
            $viewer->full_name_en.' accepted your message request.',
            AlumniPortalNotification::TYPE_MESSAGE,
            'alumni.message_request_accepted',
            ['thread_id' => $thread->id, 'alumni_id' => $viewer->id],
            '/alumni/portal/messages/'.$thread->id,
            'alumni_message_thread',
            $thread->id
        );

        $participant = $this->ensureParticipant($thread, $viewer);

        return [
            'thread' => $this->threadPayload($thread->fresh(), $viewer, $participant, null, $requester, 0),
            'message' => 'Message request accepted.',
        ];
    }

    public function declineRequest(AlumniAccount $account, string $threadId): array
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $thread = $this->findThread($account->tenant_id, $threadId);
        $this->assertCanAccess($thread, $viewer);
        if ($thread->thread_type !== AlumniMessageThread::TYPE_DIRECT) {
            $this->fail('Only direct message requests can be declined.', 'thread');
        }
        if ($thread->request_status !== AlumniMessageThread::REQUEST_PENDING) {
            $this->fail('This thread has no pending message request.', 'request_status');
        }
        if ($thread->requested_by_alumni_id === $viewer->id) {
            $this->fail('Only the recipient can decline this message request.', 'thread');
        }

        $thread->forceFill(['request_status' => AlumniMessageThread::REQUEST_DECLINED])->save();
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_message_request_declined', 'alumni_message_thread', $thread->id, [
            'request_status' => AlumniMessageThread::REQUEST_PENDING,
        ], [
            'request_status' => AlumniMessageThread::REQUEST_DECLINED,
        ]);

        return [
            'thread_id' => $thread->id,
            'request_status' => $thread->request_status,
            'message' => 'Message request declined.',
        ];
    }

    public function unreadCount(AlumniAccount $account): int
    {
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);

        $threads = AlumniMessageThread::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($viewer) {
                $q->whereHas('participants', function ($pq) use ($viewer) {
                    $pq->where('alumni_id', $viewer->id)->where('status', AlumniThreadParticipant::STATUS_ACTIVE);
                });
                if ($viewer->batch_id) {
                    $q->orWhere(function ($inner) use ($viewer) {
                        $inner->where('thread_type', AlumniMessageThread::TYPE_BATCH)
                            ->where('batch_id', $viewer->batch_id);
                    });
                }
            })
            ->with(['participants' => fn ($q) => $q->where('alumni_id', $viewer->id)])
            ->get();

        $total = 0;
        foreach ($threads as $thread) {
            $participant = $thread->participants->first();
            $total += $this->unreadForThread($thread, $participant);
        }

        return $total;
    }

    public function unreadSummary(AlumniAccount $account): array
    {
        return [
            'unread_messages' => $this->unreadCount($account),
            'messages' => $this->unreadCount($account),
        ];
    }

    protected function createMessage(AlumniAccount $account, AlumniMessageThread $thread, Alumni $sender, array $data): AlumniMessage
    {
        $message = AlumniMessage::create([
            'tenant_id' => $account->tenant_id,
            'thread_id' => $thread->id,
            'sender_alumni_id' => $sender->id,
            'body' => $data['body'] ?? null,
            'attachment_url' => $data['attachment_url'] ?? null,
            'attachment_name' => $data['attachment_name'] ?? null,
            'attachment_type' => $data['attachment_type'] ?? null,
            'attachment_size' => $data['attachment_size'] ?? null,
        ]);

        $preview = $message->body !== null && trim((string) $message->body) !== ''
            ? trim((string) $message->body)
            : ($message->attachment_name ?: 'Attachment');
        $thread->forceFill([
            'last_message_at' => $message->created_at ?? now(),
            'last_message_preview' => Str::limit($preview, 160, ''),
        ])->save();

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_message_sent', 'alumni_message', $message->id, null, [
            'thread_id' => $thread->id,
            'thread_type' => $thread->thread_type,
            'has_attachment' => $message->attachment_url !== null,
        ]);

        $this->notifyRecipients($account, $thread->fresh(), $sender, $message);

        return $message;
    }

    protected function notifyMessageRequest(
        AlumniAccount $account,
        AlumniMessageThread $thread,
        Alumni $sender,
        Alumni $target,
        string $body,
        ?array $attachment
    ): void {
        $targetAccount = AlumniAccount::where('tenant_id', $account->tenant_id)->where('alumni_id', $target->id)->first();
        $preview = $body !== '' ? Str::limit($body, 160, '') : ($attachment['attachment_name'] ?? 'Attachment');
        $this->notifyPortal(
            $targetAccount,
            'New Message Request',
            $sender->full_name_en.' wants to send you a message: '.$preview,
            AlumniPortalNotification::TYPE_MESSAGE,
            'alumni.new_message',
            ['thread_id' => $thread->id, 'sender_alumni_id' => $sender->id, 'is_request' => true],
            '/alumni/portal/messages/'.$thread->id,
            'alumni_message_thread',
            $thread->id
        );

        if ($targetAccount && filled($targetAccount->email)) {
            $tenant = Tenant::find($account->tenant_id);
            $baseUrl = rtrim((string) config('app.url'), '/');
            $this->sendAlumniNotification($account->tenant_id, 'alumni.new_message', 'email', [
                'alumni_name' => $target->full_name_en,
                'alumni_id' => $target->alumni_id,
                'sender_name' => $sender->full_name_en,
                'message_preview' => $preview,
                'thread_title' => $sender->full_name_en.' - Message Request',
                'profile_url' => $baseUrl.'/alumni/portal/messages/'.$thread->id,
                'message' => $sender->full_name_en.' sent you a message request on the alumni portal.',
                'school_name' => $tenant?->name ?: config('app.name'),
                'date' => now()->toDateString(),
            ], (string) $targetAccount->email);
        }
    }

    protected function notifyRecipients(AlumniAccount $account, AlumniMessageThread $thread, Alumni $sender, AlumniMessage $message): void
    {
        $preview = $message->body !== null && trim((string) $message->body) !== ''
            ? Str::limit(trim((string) $message->body), 160, '')
            : ($message->attachment_name ?: 'Attachment');
        $threadTitle = $thread->title ?: ($thread->thread_type === AlumniMessageThread::TYPE_BATCH
            ? ($thread->batch()->value('name') ?: 'Batch Group Chat')
            : $sender->full_name_en);
        $tenant = Tenant::find($account->tenant_id);
        $schoolName = $tenant?->name ?: config('app.name');
        $baseUrl = rtrim((string) config('app.url'), '/');
        $isRequest = $thread->thread_type === AlumniMessageThread::TYPE_DIRECT
            && $thread->request_status === AlumniMessageThread::REQUEST_PENDING;

        AlumniThreadParticipant::where('tenant_id', $account->tenant_id)
            ->where('thread_id', $thread->id)
            ->where('alumni_id', '!=', $sender->id)
            ->where('status', AlumniThreadParticipant::STATUS_ACTIVE)
            ->with(['alumni.batch:id,name'])
            ->chunkById(100, function ($participants) use ($account, $thread, $sender, $message, $preview, $threadTitle, $schoolName, $baseUrl, $isRequest) {
                $alumniIds = $participants->pluck('alumni_id')->all();
                $accounts = AlumniAccount::where('tenant_id', $account->tenant_id)
                    ->whereIn('alumni_id', $alumniIds)
                    ->whereIn('account_status', [AlumniAccount::STATUS_ACTIVE, AlumniAccount::STATUS_DELETION_REQUESTED])
                    ->get()
                    ->keyBy('alumni_id');

                foreach ($participants as $participant) {
                    $recipientAccount = $accounts->get($participant->alumni_id);
                    if (! $recipientAccount) {
                        continue;
                    }
                    $recipient = $participant->alumni;
                    if (! $recipient) {
                        continue;
                    }
                    $this->notifyPortal(
                        $recipientAccount,
                        $isRequest ? 'New Message Request' : 'New Message from '.$sender->full_name_en,
                        $preview,
                        AlumniPortalNotification::TYPE_MESSAGE,
                        'alumni.new_message',
                        [
                            'thread_id' => $thread->id,
                            'message_id' => $message->id,
                            'sender_alumni_id' => $sender->id,
                            'thread_type' => $thread->thread_type,
                            'is_request' => $isRequest,
                        ],
                        '/alumni/portal/messages/'.$thread->id,
                        'alumni_message',
                        $message->id
                    );

                    if (filled($recipientAccount->email)) {
                        $this->sendAlumniNotification($account->tenant_id, 'alumni.new_message', 'email', [
                            'alumni_name' => $recipient->full_name_en,
                            'alumni_id' => $recipient->alumni_id,
                            'sender_name' => $sender->full_name_en,
                            'message_preview' => $preview,
                            'thread_title' => $threadTitle,
                            'profile_url' => $baseUrl.'/alumni/portal/messages/'.$thread->id,
                            'message' => $sender->full_name_en.' sent you a new message on the alumni portal.',
                            'school_name' => $schoolName,
                            'date' => now()->toDateString(),
                        ], (string) $recipientAccount->email);
                    }
                }
            });
    }

    protected function attachmentFromData(array $data): ?array
    {
        $url = trim((string) ($data['attachment_url'] ?? ''));
        if ($url === '') {
            return null;
        }
        $attachment = [
            'attachment_url' => $url,
            'attachment_name' => isset($data['attachment_name']) ? trim((string) $data['attachment_name']) : null,
            'attachment_type' => isset($data['attachment_type']) ? trim((string) $data['attachment_type']) : null,
            'attachment_size' => isset($data['attachment_size']) && is_numeric($data['attachment_size']) ? (int) $data['attachment_size'] : null,
        ];
        if ($attachment['attachment_name'] === null || $attachment['attachment_name'] === '') {
            $path = parse_url($url, PHP_URL_PATH);
            $attachment['attachment_name'] = $path ? basename((string) $path) : 'Attachment';
        }

        return $attachment;
    }

    protected function latestMessagesFor(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }
        $messages = AlumniMessage::whereIn('thread_id', $threadIds)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('thread_id')
            ->map(fn ($rows) => $rows->first());

        return $messages->all();
    }

    protected function directCounterpartsFor(Alumni $viewer, $threads): array
    {
        $directThreads = $threads->filter(fn (AlumniMessageThread $thread) => $thread->thread_type === AlumniMessageThread::TYPE_DIRECT);
        if ($directThreads->isEmpty()) {
            return [];
        }
        $threadIds = $directThreads->pluck('id')->all();
        $rows = AlumniThreadParticipant::whereIn('thread_id', $threadIds)
            ->where('alumni_id', '!=', $viewer->id)
            ->get()
            ->groupBy('thread_id');
        $otherIds = [];
        foreach ($rows as $group) {
            foreach ($group as $row) {
                $otherIds[] = $row->alumni_id;
            }
        }
        $otherIds = array_values(array_unique($otherIds));
        $alumni = Alumni::whereIn('id', $otherIds)
            ->with(['batch:id,name,graduation_year', 'professionalProfile'])
            ->get()
            ->keyBy('id');

        $result = [];
        foreach ($rows as $threadId => $group) {
            $otherId = $group->first()->alumni_id;
            $record = $alumni->get($otherId);
            if ($record) {
                $result[$threadId] = $this->alumniSummary($record, $viewer);
            }
        }

        return $result;
    }

    protected function directCounterpart(AlumniMessageThread $thread, Alumni $viewer): ?Alumni
    {
        if ($thread->thread_type !== AlumniMessageThread::TYPE_DIRECT) {
            return null;
        }
        $otherId = AlumniThreadParticipant::where('thread_id', $thread->id)
            ->where('alumni_id', '!=', $viewer->id)
            ->value('alumni_id');
        if (! $otherId) {
            return null;
        }

        return Alumni::where('tenant_id', $viewer->tenant_id)->find($otherId);
    }

    protected function threadPayload(
        AlumniMessageThread $thread,
        Alumni $viewer,
        ?AlumniThreadParticipant $participant,
        ?AlumniMessage $latest,
        ?Alumni $other,
        int $unread
    ): array {
        $thread->loadMissing(['batch:id,name,graduation_year']);
        $participantCount = AlumniThreadParticipant::where('thread_id', $thread->id)
            ->where('status', AlumniThreadParticipant::STATUS_ACTIVE)
            ->count();
        $isPending = $thread->request_status === AlumniMessageThread::REQUEST_PENDING;
        $isRequester = $thread->requested_by_alumni_id === $viewer->id;
        $canReply = $thread->request_status !== AlumniMessageThread::REQUEST_DECLINED
            && (! $isPending || $isRequester);
        $title = $thread->title;
        if (! $title && $thread->thread_type === AlumniMessageThread::TYPE_DIRECT && $other) {
            $title = $other->full_name_en;
        }
        if (! $title && $thread->batch) {
            $title = $thread->batch->name;
        }

        return [
            'id' => $thread->id,
            'thread_type' => $thread->thread_type,
            'thread_type_label' => AlumniMessageThread::TYPES[$thread->thread_type] ?? $thread->thread_type,
            'title' => $title,
            'batch' => $thread->batch ? [
                'id' => $thread->batch->id,
                'name' => $thread->batch->name,
                'graduation_year' => $thread->batch->graduation_year,
            ] : null,
            'request_status' => $thread->request_status,
            'request_status_label' => AlumniMessageThread::REQUEST_STATUSES[$thread->request_status] ?? $thread->request_status,
            'requested_by_alumni_id' => $thread->requested_by_alumni_id,
            'is_pending_request' => $isPending,
            'is_requester' => $isRequester,
            'is_request_recipient' => $isPending && ! $isRequester && $thread->requested_by_alumni_id !== null,
            'can_send' => $canReply,
            'can_accept_request' => $isPending && $thread->thread_type === AlumniMessageThread::TYPE_DIRECT && ! $isRequester,
            'can_decline_request' => $isPending && $thread->thread_type === AlumniMessageThread::TYPE_DIRECT && ! $isRequester,
            'other_alumni' => $thread->thread_type === AlumniMessageThread::TYPE_DIRECT && $other
                ? $this->alumniSummary($other, $viewer)
                : null,
            'participants_count' => $participantCount,
            'last_message_at' => $thread->last_message_at?->toIso8601String(),
            'last_message_preview' => $thread->last_message_preview,
            'last_message' => $latest ? [
                'id' => $latest->id,
                'sender_alumni_id' => $latest->sender_alumni_id,
                'body' => $latest->body,
                'attachment_name' => $latest->attachment_name,
                'created_at' => $latest->created_at?->toIso8601String(),
            ] : null,
            'last_read_at' => $participant?->last_read_at?->toIso8601String(),
            'is_muted' => $participant?->muted_until !== null && now()->lessThan($participant->muted_until),
            'unread_count' => $unread,
            'created_at' => $thread->created_at?->toIso8601String(),
        ];
    }

    protected function messagePayload(AlumniMessage $message, Alumni $viewer, string $tenantId): array
    {
        $sender = Alumni::where('tenant_id', $tenantId)
            ->with(['batch:id,name,graduation_year', 'professionalProfile'])
            ->find($message->sender_alumni_id);

        return [
            'id' => $message->id,
            'thread_id' => $message->thread_id,
            'sender' => $sender ? $this->alumniSummary($sender, $viewer) : null,
            'is_mine' => $message->sender_alumni_id === $viewer->id,
            'body' => $message->body,
            'attachment' => $message->attachment_url ? [
                'url' => $message->attachment_url,
                'name' => $message->attachment_name,
                'type' => $message->attachment_type,
                'size' => $message->attachment_size,
            ] : null,
            'attachment_url' => $message->attachment_url,
            'attachment_name' => $message->attachment_name,
            'attachment_type' => $message->attachment_type,
            'attachment_size' => $message->attachment_size,
            'edited_at' => $message->edited_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    protected function alumniSummary(Alumni $alumni, Alumni $viewer): array
    {
        $map = $this->privacy->privacyMap($alumni);
        $connected = $this->privacy->isConnected($alumni, $viewer);
        $can = fn (string $field) => $this->privacy->canViewField($alumni, $field, $viewer, $connected, false, $map);
        $professional = $alumni->professionalProfile;

        return [
            'id' => $alumni->id,
            'alumni_code' => $alumni->alumni_id,
            'full_name_en' => $alumni->full_name_en,
            'full_name_bn' => $alumni->full_name_bn,
            'photo_url' => $can('photo') ? $alumni->photo_url : null,
            'batch' => $alumni->batch ? [
                'id' => $alumni->batch->id,
                'name' => $alumni->batch->name,
                'graduation_year' => $alumni->batch->graduation_year,
            ] : null,
            'current_designation' => $can('current_job') ? $professional?->current_designation : null,
            'current_organization' => $can('current_job') ? $professional?->current_organization : null,
        ];
    }

    protected function unreadForThread(AlumniMessageThread $thread, ?AlumniThreadParticipant $participant): int
    {
        $query = AlumniMessage::where('tenant_id', $thread->tenant_id)
            ->where('thread_id', $thread->id);
        if (! $participant) {
            if ($thread->thread_type === AlumniMessageThread::TYPE_BATCH && $thread->request_status === AlumniMessageThread::REQUEST_ACCEPTED) {
                return 0;
            }

            return 0;
        }
        if ($participant->last_read_at) {
            $query->where('created_at', '>', $participant->last_read_at);
        }

        return $query->count();
    }

    protected function assertCanAccess(AlumniMessageThread $thread, Alumni $viewer): void
    {
        $isParticipant = AlumniThreadParticipant::where('thread_id', $thread->id)
            ->where('alumni_id', $viewer->id)
            ->exists();
        if ($isParticipant) {
            return;
        }
        if (
            $thread->thread_type === AlumniMessageThread::TYPE_BATCH
            && $viewer->batch_id !== null
            && $thread->batch_id === $viewer->batch_id
        ) {
            return;
        }
        abort(404);
    }

    protected function ensureParticipant(AlumniMessageThread $thread, Alumni $viewer): AlumniThreadParticipant
    {
        $participant = AlumniThreadParticipant::where('thread_id', $thread->id)
            ->where('alumni_id', $viewer->id)
            ->first();
        if ($participant) {
            if ($participant->status !== AlumniThreadParticipant::STATUS_ACTIVE) {
                $participant->forceFill(['status' => AlumniThreadParticipant::STATUS_ACTIVE, 'joined_at' => $participant->joined_at ?? now()])->save();
            }

            return $participant;
        }

        $role = $thread->created_by_alumni_id === $viewer->id
            ? AlumniThreadParticipant::ROLE_OWNER
            : AlumniThreadParticipant::ROLE_MEMBER;

        return AlumniThreadParticipant::create([
            'tenant_id' => $thread->tenant_id,
            'thread_id' => $thread->id,
            'alumni_id' => $viewer->id,
            'role' => $role,
            'status' => AlumniThreadParticipant::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
    }

    protected function ensureParticipantRow(AlumniMessageThread $thread, Alumni $alumni, string $role): AlumniThreadParticipant
    {
        $participant = AlumniThreadParticipant::where('thread_id', $thread->id)
            ->where('alumni_id', $alumni->id)
            ->first();
        if ($participant) {
            if ($participant->status !== AlumniThreadParticipant::STATUS_ACTIVE) {
                $participant->forceFill(['status' => AlumniThreadParticipant::STATUS_ACTIVE, 'joined_at' => $participant->joined_at ?? now()])->save();
            }

            return $participant;
        }

        return AlumniThreadParticipant::create([
            'tenant_id' => $thread->tenant_id,
            'thread_id' => $thread->id,
            'alumni_id' => $alumni->id,
            'role' => $role,
            'status' => AlumniThreadParticipant::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
    }

    protected function findThread(string $tenantId, string $id): AlumniMessageThread
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $thread = AlumniMessageThread::where('tenant_id', $tenantId)->find($id);
        if (! $thread) {
            abort(404);
        }

        return $thread;
    }
}
