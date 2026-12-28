<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniCampaignRecipient;
use App\Models\AlumniContact;
use App\Models\AlumniMassUpdateCampaign;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class AlumniCampaignService
{
    use AlumniHelpers;

    public function meta(string $tenantId): array
    {
        $base = AlumniMassUpdateCampaign::where('tenant_id', $tenantId);

        return [
            'feature' => 'Alumni Mass Update Request (Letter/Email Campaign)',
            'channels' => $this->keyOptions(AlumniMassUpdateCampaign::CHANNELS),
            'scopes' => $this->keyOptions(AlumniMassUpdateCampaign::SCOPES),
            'statuses' => $this->keyOptions(AlumniMassUpdateCampaign::STATUSES),
            'alumni_statuses' => $this->keyOptions(Alumni::STATUSES),
            'stats' => [
                'total_campaigns' => (clone $base)->count(),
                'draft' => (clone $base)->where('status', AlumniMassUpdateCampaign::STATUS_DRAFT)->count(),
                'scheduled' => (clone $base)->where('status', AlumniMassUpdateCampaign::STATUS_SCHEDULED)->count(),
                'sent' => (clone $base)->where('status', AlumniMassUpdateCampaign::STATUS_SENT)->count(),
                'cancelled' => (clone $base)->where('status', AlumniMassUpdateCampaign::STATUS_CANCELLED)->count(),
                'total_recipients' => AlumniCampaignRecipient::where('tenant_id', $tenantId)->count(),
            ],
        ];
    }

    public function index(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniMassUpdateCampaign::where('tenant_id', $tenantId)->with('batch');

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', "%{$search}%")
                    ->orWhere('subject', 'ilike', "%{$search}%");
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['channel'])) {
            $query->where('channel', $filters['channel']);
        }
        if (! empty($filters['target_scope'])) {
            $query->where('target_scope', $filters['target_scope']);
        }
        if (! empty($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniMassUpdateCampaign $campaign) => $this->campaignPayload($campaign));
    }

    public function show(string $tenantId, string $id): array
    {
        $campaign = $this->findMassCampaign($tenantId, $id);
        $payload = $this->campaignPayload($campaign);
        $payload['preview_target_count'] = $this->targetQuery($tenantId, $campaign)->count();
        $payload['recipients'] = AlumniCampaignRecipient::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->orderBy('recipient_name')
            ->limit(200)
            ->get()
            ->map(fn (AlumniCampaignRecipient $recipient) => $this->recipientPayload($recipient))
            ->values()
            ->all();

        return $payload;
    }

    public function recipients(string $tenantId, string $id, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $campaign = $this->findMassCampaign($tenantId, $id);
        $query = AlumniCampaignRecipient::where('tenant_id', $tenantId)->where('campaign_id', $campaign->id);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('recipient_name', 'ilike', "%{$search}%")
                    ->orWhere('recipient_email', 'ilike', "%{$search}%")
                    ->orWhere('recipient_mobile', 'ilike', "%{$search}%");
            });
        }

        return $query->orderBy('recipient_name')
            ->paginate($perPage)
            ->through(fn (AlumniCampaignRecipient $recipient) => $this->recipientPayload($recipient));
    }

    public function store(string $tenantId, array $data, User $actor): array
    {
        $normalized = $this->validatePayload($tenantId, $data);
        $campaign = AlumniMassUpdateCampaign::create($normalized + [
            'tenant_id' => $tenantId,
            'campaign_type' => AlumniMassUpdateCampaign::TYPE_MASS_UPDATE,
            'status' => AlumniMassUpdateCampaign::STATUS_DRAFT,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_campaign_created', 'alumni_mass_update_campaign', $campaign->id, null, [
            'title' => $campaign->title,
            'channel' => $campaign->channel,
            'target_scope' => $campaign->target_scope,
            'batch_id' => $campaign->batch_id,
            'status_filter' => $campaign->status_filter,
        ]);

        return $this->show($tenantId, $campaign->id);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findMassCampaign($tenantId, $id);
        if (! in_array($campaign->status, [AlumniMassUpdateCampaign::STATUS_DRAFT, AlumniMassUpdateCampaign::STATUS_SCHEDULED], true)) {
            $this->fail('Only draft or scheduled campaigns can be updated.', 'status');
        }

        $merged = [
            'title' => array_key_exists('title', $data) ? $data['title'] : $campaign->title,
            'subject' => array_key_exists('subject', $data) ? $data['subject'] : $campaign->subject,
            'message' => array_key_exists('message', $data) ? $data['message'] : $campaign->message,
            'channel' => array_key_exists('channel', $data) ? $data['channel'] : $campaign->channel,
            'target_scope' => array_key_exists('target_scope', $data) ? $data['target_scope'] : $campaign->target_scope,
            'batch_id' => array_key_exists('batch_id', $data) ? $data['batch_id'] : $campaign->batch_id,
            'status_filter' => array_key_exists('status_filter', $data) ? $data['status_filter'] : $campaign->status_filter,
            'scheduled_at' => array_key_exists('scheduled_at', $data) ? $data['scheduled_at'] : $campaign->scheduled_at,
        ];
        $normalized = $this->validatePayload($tenantId, $merged);

        $old = $campaign->only(['title', 'subject', 'message', 'channel', 'target_scope', 'batch_id', 'status_filter', 'scheduled_at']);
        $normalized['updated_by'] = $actor->id;
        $campaign->update($normalized);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_campaign_updated', 'alumni_mass_update_campaign', $campaign->id, $old, $campaign->fresh()->only(array_keys($old)));

        return $this->show($tenantId, $campaign->id);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatePayload(string $tenantId, array $data): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $this->fail('Campaign title is required.', 'title');
        }
        $message = trim((string) ($data['message'] ?? ''));
        if ($message === '') {
            $this->fail('Campaign message is required.', 'message');
        }
        $channel = $data['channel'] ?? AlumniMassUpdateCampaign::CHANNEL_EMAIL;
        if (! array_key_exists($channel, AlumniMassUpdateCampaign::CHANNELS)) {
            $this->fail('Invalid campaign channel. Use email, letter or both.', 'channel');
        }
        $scope = $data['target_scope'] ?? AlumniMassUpdateCampaign::SCOPE_ALL;
        if (! array_key_exists($scope, AlumniMassUpdateCampaign::SCOPES)) {
            $this->fail('Invalid campaign target scope.', 'target_scope');
        }

        $batchId = $data['batch_id'] ?? null;
        $statusFilter = $data['status_filter'] ?? null;
        if ($scope === AlumniMassUpdateCampaign::SCOPE_BATCH) {
            if (! filled($batchId)) {
                $this->fail('A batch is required for the batch target scope.', 'batch_id');
            }
            $batchId = $this->findBatch($tenantId, (string) $batchId)->id;
        } elseif ($batchId) {
            $batchId = $this->findBatch($tenantId, (string) $batchId)->id;
        }
        if ($scope === AlumniMassUpdateCampaign::SCOPE_STATUS) {
            if (! filled($statusFilter) || ! array_key_exists((string) $statusFilter, Alumni::STATUSES)) {
                $this->fail('A valid alumni status is required for the status target scope.', 'status_filter');
            }
        } else {
            $statusFilter = filled($statusFilter) && array_key_exists((string) $statusFilter, Alumni::STATUSES)
                ? (string) $statusFilter
                : null;
        }

        $scheduledAt = $data['scheduled_at'] ?? null;
        if ($scheduledAt !== null && $scheduledAt !== '') {
            $scheduledAt = \Illuminate\Support\Carbon::parse($scheduledAt);
        } else {
            $scheduledAt = null;
        }

        return [
            'batch_id' => $batchId,
            'title' => $title,
            'subject' => filled($data['subject'] ?? null) ? trim((string) $data['subject']) : null,
            'message' => $message,
            'channel' => $channel,
            'target_scope' => $scope,
            'status_filter' => $statusFilter,
            'scheduled_at' => $scheduledAt,
        ];
    }

    protected function targetQuery(string $tenantId, AlumniMassUpdateCampaign $campaign)
    {
        $query = Alumni::where('tenant_id', $tenantId)
            ->where('status', '!=', Alumni::STATUS_DECEASED);

        if ($campaign->batch_id) {
            $query->where('batch_id', $campaign->batch_id);
        }

        switch ($campaign->target_scope) {
            case AlumniMassUpdateCampaign::SCOPE_BATCH:
                if ($campaign->batch_id) {
                    $query->where('batch_id', $campaign->batch_id);
                }
                break;
            case AlumniMassUpdateCampaign::SCOPE_STATUS:
                if ($campaign->status_filter) {
                    $query->where('status', $campaign->status_filter);
                }
                break;
            case AlumniMassUpdateCampaign::SCOPE_INCOMPLETE_PROFILE:
                $query->where('profile_completion_label', Alumni::COMPLETION_INCOMPLETE);
                break;
            case AlumniMassUpdateCampaign::SCOPE_UNVERIFIED_CONTACT:
                $query->whereNull('contact_verified_at');
                break;
        }

        return $query;
    }

    public function send(string $tenantId, string $id, User $actor): array
    {
        $campaign = $this->findMassCampaign($tenantId, $id);
        if (! in_array($campaign->status, [AlumniMassUpdateCampaign::STATUS_DRAFT, AlumniMassUpdateCampaign::STATUS_SCHEDULED], true)) {
            $this->fail('Only draft or scheduled campaigns can be sent.', 'status');
        }

        $tenant = Tenant::find($tenantId);
        $schoolName = $tenant?->name ?? config('app.name');
        $campaign->loadMissing('batch');
        $batchName = $campaign->batch?->name ?? '';

        $totals = ['recipients' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0];

        DB::transaction(function () use ($tenantId, $campaign, $actor, $schoolName, $batchName, &$totals) {
            AlumniCampaignRecipient::where('tenant_id', $tenantId)
                ->where('campaign_id', $campaign->id)
                ->delete();

            $targets = $this->targetQuery($tenantId, $campaign)->with('contact')->orderBy('full_name_en')->get();

            foreach ($targets as $alumni) {
                /** @var AlumniContact|null $contact */
                $contact = $alumni->contact;
                $email = $contact?->email_personal ?: $contact?->email_professional;
                $mobile = $contact?->mobile_primary;
                $hasEmail = filled($email);
                $isEmailChannel = $campaign->channel === AlumniMassUpdateCampaign::CHANNEL_EMAIL;
                $isLetterChannel = $campaign->channel === AlumniMassUpdateCampaign::CHANNEL_LETTER;
                $isBothChannel = $campaign->channel === AlumniMassUpdateCampaign::CHANNEL_BOTH;

                $totals['recipients']++;
                $delivery = [];
                $status = AlumniCampaignRecipient::STATUS_SENT;
                $error = null;
                $metadata = ['channel_mode' => $campaign->channel, 'alumni_code' => $alumni->alumni_id];

                if ($isLetterChannel) {
                    $delivery[] = 'letter_print';
                } else {
                    if ($hasEmail) {
                        $variables = [
                            'alumni_name' => $alumni->full_name_en,
                            'alumni_id' => $alumni->alumni_id,
                            'school_student_id' => $alumni->school_student_id,
                            'batch_name' => $batchName,
                            'campaign_title' => $campaign->title,
                            'subject' => (string) ($campaign->subject ?? $campaign->title),
                            'message' => $campaign->message,
                            'school_name' => $schoolName,
                            'date' => now()->toDateString(),
                            'time' => now()->toTimeString(),
                        ];
                        $queued = $this->sendAlumniNotification(
                            $tenantId,
                            'alumni.mass_update_request',
                            'email',
                            $variables,
                            $email
                        );
                        if ($queued) {
                            $delivery[] = 'email';
                        } else {
                            $metadata['email_error'] = 'Notification could not be queued.';
                            if ($isEmailChannel) {
                                $status = AlumniCampaignRecipient::STATUS_FAILED;
                                $error = 'Notification could not be queued.';
                            }
                        }
                    } elseif ($isEmailChannel) {
                        $status = AlumniCampaignRecipient::STATUS_SKIPPED;
                        $error = 'No email address available.';
                    } else {
                        $metadata['email_error'] = 'No email address available.';
                    }
                    if ($isBothChannel) {
                        $delivery[] = 'letter_print';
                    }
                    if ($isBothChannel && $delivery === []) {
                        $delivery[] = 'letter_print';
                    }
                }

                $metadata['delivery'] = $delivery;

                AlumniCampaignRecipient::create([
                    'tenant_id' => $tenantId,
                    'campaign_id' => $campaign->id,
                    'alumni_id' => $alumni->id,
                    'recipient_name' => $alumni->full_name_en,
                    'recipient_email' => $email,
                    'recipient_mobile' => $mobile,
                    'channel' => $campaign->channel,
                    'status' => $status,
                    'sent_at' => $status === AlumniCampaignRecipient::STATUS_SENT ? now() : null,
                    'error_message' => $error,
                    'metadata' => $metadata,
                ]);

                if ($status === AlumniCampaignRecipient::STATUS_SENT) {
                    $totals['sent']++;
                } elseif ($status === AlumniCampaignRecipient::STATUS_FAILED) {
                    $totals['failed']++;
                } else {
                    $totals['skipped']++;
                }
            }

            $campaign->update([
                'status' => AlumniMassUpdateCampaign::STATUS_SENT,
                'recipient_count' => $totals['recipients'],
                'sent_count' => $totals['sent'],
                'failed_count' => $totals['failed'],
                'sent_at' => now(),
                'updated_by' => $actor->id,
            ]);
        });

        $campaign->refresh();
        $this->alumniLogAudit($tenantId, $actor, 'alumni_campaign_sent', 'alumni_mass_update_campaign', $campaign->id, null, [
            'title' => $campaign->title,
            'channel' => $campaign->channel,
            'recipient_count' => $totals['recipients'],
            'sent_count' => $totals['sent'],
            'failed_count' => $totals['failed'],
            'skipped_count' => $totals['skipped'],
        ]);

        try {
            app(NotificationEngine::class)->trigger($tenantId, 'alumni.mass_update_campaign_sent', [
                'campaign_title' => $campaign->title,
                'channel' => $campaign->channel,
                'recipient_count' => (string) $totals['recipients'],
                'sent_count' => (string) $totals['sent'],
                'failed_count' => (string) $totals['failed'],
                'skipped_count' => (string) $totals['skipped'],
                'message' => 'Mass update campaign sent: '.$campaign->title.'.',
            ]);
        } catch (\Throwable) {
            // Notification failure must not affect campaign delivery.
        }

        $payload = $this->show($tenantId, $campaign->id);
        $payload['summary'] = $totals;

        return $payload;
    }

    public function cancel(string $tenantId, string $id, User $actor): array
    {
        $campaign = $this->findMassCampaign($tenantId, $id);
        if (! in_array($campaign->status, [AlumniMassUpdateCampaign::STATUS_DRAFT, AlumniMassUpdateCampaign::STATUS_SCHEDULED], true)) {
            $this->fail('Only draft or scheduled campaigns can be cancelled.', 'status');
        }
        $oldStatus = $campaign->status;
        $campaign->update([
            'status' => AlumniMassUpdateCampaign::STATUS_CANCELLED,
            'updated_by' => $actor->id,
        ]);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_campaign_cancelled', 'alumni_mass_update_campaign', $campaign->id, ['status' => $oldStatus], ['status' => AlumniMassUpdateCampaign::STATUS_CANCELLED]);

        return $this->show($tenantId, $campaign->id);
    }

    public function letterPrint(string $tenantId, string $id): array
    {
        $campaign = $this->findMassCampaign($tenantId, $id);

        $payload = $this->campaignPayload($campaign);
        $payload['print_html'] = $this->letterPrintHtml($campaign);

        return $payload;
    }

    protected function letterPrintHtml(AlumniMassUpdateCampaign $campaign): string
    {
        $tenant = Tenant::find($campaign->tenant_id);
        $schoolName = $tenant?->name ?? config('app.name');
        $campaign->loadMissing('batch');
        $batchName = $campaign->batch?->name ?? '';

        $recipients = AlumniCampaignRecipient::where('tenant_id', $campaign->tenant_id)
            ->where('campaign_id', $campaign->id)
            ->orderBy('recipient_name')
            ->get();

        $title = e($campaign->subject ?: $campaign->title);
        $sections = '';
        if ($recipients->isEmpty()) {
            $sections = '<section class="letter"><p>'.nl2br(e($campaign->message)).'</p></section>';
        } else {
            foreach ($recipients as $recipient) {
                $replacements = [
                    '{alumni_name}' => $recipient->recipient_name ?? '',
                    '{alumni_id}' => $recipient->metadata['alumni_code'] ?? '',
                    '{batch_name}' => $batchName,
                    '{school_name}' => (string) $schoolName,
                    '{date}' => now()->toDateString(),
                ];
                $message = str_replace(array_keys($replacements), array_values($replacements), (string) $campaign->message);
                $sections .= '<section class="letter">'
                    .'<header><h2>'.e($schoolName).'</h2><p><strong>'.e($campaign->title).'</strong></p></header>'
                    .'<p class="meta"><strong>To:</strong> '.e($recipient->recipient_name ?? '').' ('.e($recipient->metadata['alumni_code'] ?? '').')'
                    .($batchName !== '' ? ' — '.e($batchName) : '').'</p>'
                    .'<div class="body">'.nl2br(e($message)).'</div>'
                    .'<footer><p>'.e($schoolName).'</p><p>'.e(now()->toDateString()).'</p></footer>'
                    .'</section>';
            }
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$title.'</title>'
            .'<style>body{font-family:Arial,sans-serif;margin:0;padding:24px;color:#111;background:#f5f5f5}'
            .'section.letter{background:#fff;max-width:760px;margin:0 auto 24px;padding:32px;border:1px solid #ddd;page-break-after:always}'
            .'section.letter:last-child{page-break-after:auto}'
            .'header h2{margin:0 0 4px;font-size:20px}header p{margin:0 0 16px;color:#555}'
            .'p.meta{font-size:13px;color:#333;margin-bottom:20px}.body{font-size:15px;line-height:1.7}'
            .'footer{margin-top:32px;font-size:13px;color:#555}</style>'
            .'</head><body>'.$sections.'</body></html>';
    }

    public function campaignPayload(AlumniMassUpdateCampaign $campaign): array
    {
        $campaign->loadMissing('batch');
        $counts = AlumniCampaignRecipient::where('tenant_id', $campaign->tenant_id)
            ->where('campaign_id', $campaign->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'id' => $campaign->id,
            'tenant_id' => $campaign->tenant_id,
            'batch_id' => $campaign->batch_id,
            'batch' => $campaign->batch ? [
                'id' => $campaign->batch->id,
                'name' => $campaign->batch->name,
                'graduation_year' => $campaign->batch->graduation_year,
            ] : null,
            'title' => $campaign->title,
            'subject' => $campaign->subject,
            'message' => $campaign->message,
            'channel' => $campaign->channel,
            'channel_label' => AlumniMassUpdateCampaign::CHANNELS[$campaign->channel] ?? $campaign->channel,
            'campaign_type' => $campaign->campaign_type,
            'target_scope' => $campaign->target_scope,
            'target_scope_label' => AlumniMassUpdateCampaign::SCOPES[$campaign->target_scope] ?? $campaign->target_scope,
            'status_filter' => $campaign->status_filter,
            'status_filter_label' => $campaign->status_filter ? (Alumni::STATUSES[$campaign->status_filter] ?? $campaign->status_filter) : null,
            'status' => $campaign->status,
            'status_label' => AlumniMassUpdateCampaign::STATUSES[$campaign->status] ?? $campaign->status,
            'recipient_count' => (int) $campaign->recipient_count,
            'sent_count' => (int) $campaign->sent_count,
            'failed_count' => (int) $campaign->failed_count,
            'skipped_count' => (int) ($counts[AlumniCampaignRecipient::STATUS_SKIPPED] ?? 0),
            'pending_count' => (int) ($counts[AlumniCampaignRecipient::STATUS_PENDING] ?? 0),
            'scheduled_at' => $campaign->scheduled_at?->toIso8601String(),
            'sent_at' => $campaign->sent_at?->toIso8601String(),
            'supports_letter_print' => in_array($campaign->channel, [AlumniMassUpdateCampaign::CHANNEL_LETTER, AlumniMassUpdateCampaign::CHANNEL_BOTH], true),
            'created_by' => $campaign->created_by,
            'created_at' => $campaign->created_at?->toIso8601String(),
            'updated_at' => $campaign->updated_at?->toIso8601String(),
        ];
    }

    public function recipientPayload(AlumniCampaignRecipient $recipient): array
    {
        return [
            'id' => $recipient->id,
            'campaign_id' => $recipient->campaign_id,
            'alumni_id' => $recipient->alumni_id,
            'recipient_name' => $recipient->recipient_name,
            'recipient_email' => $recipient->recipient_email,
            'recipient_mobile' => $recipient->recipient_mobile,
            'channel' => $recipient->channel,
            'status' => $recipient->status,
            'status_label' => AlumniCampaignRecipient::STATUSES[$recipient->status] ?? $recipient->status,
            'sent_at' => $recipient->sent_at?->toIso8601String(),
            'error_message' => $recipient->error_message,
            'metadata' => $recipient->metadata,
        ];
    }
}
