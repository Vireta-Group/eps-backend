<?php

namespace App\Services\Alumni;

use App\Models\AccountingRestrictedFund;
use App\Models\AlumniAccount;
use App\Models\AlumniDonation;
use App\Models\AlumniDonationCampaign;
use App\Models\AlumniDonationCampaignMilestone;
use App\Models\AlumniDonationCampaignUpdate;
use App\Models\AlumniDonationShare;
use App\Models\User;
use App\Services\Accounting\AccountingIncomeService;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AlumniDonationCampaignService
{
    use AlumniHelpers;

    public function __construct(
        protected AccountingIncomeService $income
    ) {
    }

    public function meta(): array
    {
        return [
            'campaign_types' => $this->keyOptions(AlumniDonationCampaign::TYPES),
            'statuses' => $this->keyOptions(AlumniDonationCampaign::STATUSES),
            'recurring_types' => $this->keyOptions(AlumniDonationCampaign::RECURRING_TYPES),
            'recurring_frequencies' => $this->keyOptions(AlumniDonationCampaign::FREQUENCIES),
            'update_types' => $this->keyOptions(AlumniDonationCampaignUpdate::TYPES),
            'social_platforms' => AlumniDonationShare::PLATFORMS,
            'milestone_thresholds' => AlumniDonationCampaignMilestone::THRESHOLDS,
            'preset_amounts' => [500, 1000, 2000, 5000],
            'media_types' => [
                ['value' => 'image', 'label' => 'Image'],
                ['value' => 'video', 'label' => 'Video'],
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationCampaign::where('tenant_id', $tenantId)
            ->with(['accountingFund']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['campaign_type'])) {
            $query->where('campaign_type', $filters['campaign_type']);
        }
        if (isset($filters['is_featured']) && $filters['is_featured'] !== '') {
            $query->where('is_featured', filter_var($filters['is_featured'], FILTER_VALIDATE_BOOLEAN));
        }
        if (isset($filters['is_recurring']) && $filters['is_recurring'] !== '') {
            $query->where('is_recurring', filter_var($filters['is_recurring'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('description', 'ilike', '%'.$search.'%')
                    ->orWhere('slug', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('is_featured')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationCampaign $campaign) => $this->campaignPayload($campaign, true));
    }

    public function publicIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationCampaign::where('tenant_id', $tenantId)
            ->where('status', AlumniDonationCampaign::STATUS_ACTIVE);

        if (! empty($filters['campaign_type'])) {
            $query->where('campaign_type', $filters['campaign_type']);
        }
        if (isset($filters['is_recurring']) && $filters['is_recurring'] !== '') {
            $query->where('is_recurring', filter_var($filters['is_recurring'], FILTER_VALIDATE_BOOLEAN));
        }
        if (isset($filters['featured']) && $filters['featured'] !== '') {
            $query->where('is_featured', filter_var($filters['featured'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('description', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('is_featured')
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationCampaign $campaign) => $this->campaignPayload($campaign, false));
    }

    public function featured(string $tenantId, int $limit = 6): array
    {
        return AlumniDonationCampaign::where('tenant_id', $tenantId)
            ->where('status', AlumniDonationCampaign::STATUS_ACTIVE)
            ->where('is_featured', true)
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (AlumniDonationCampaign $campaign) => $this->campaignPayload($campaign, false))
            ->values()
            ->all();
    }

    public function recurringCampaigns(string $tenantId, int $limit = 20): array
    {
        return AlumniDonationCampaign::where('tenant_id', $tenantId)
            ->where('status', AlumniDonationCampaign::STATUS_ACTIVE)
            ->where('is_recurring', true)
            ->orderBy('title')
            ->limit($limit)
            ->get()
            ->map(fn (AlumniDonationCampaign $campaign) => $this->campaignPayload($campaign, false))
            ->values()
            ->all();
    }

    public function store(string $tenantId, array $data, User $actor): array
    {
        $this->validateCampaignData($data, true);
        $status = (string) ($data['status'] ?? AlumniDonationCampaign::STATUS_DRAFT);
        if (! isset(AlumniDonationCampaign::STATUSES[$status])) {
            $this->fail('Campaign status is invalid.', 'status');
        }
        $recurring = $this->boolValue($data['is_recurring'] ?? false);
        $recurringType = $data['recurring_type'] ?? null;
        $recurringFrequency = $data['recurring_frequency'] ?? null;
        if ($recurring) {
            if ($recurringType !== null && $recurringType !== '' && ! isset(AlumniDonationCampaign::RECURRING_TYPES[$recurringType])) {
                $this->fail('Recurring campaign type is invalid.', 'recurring_type');
            }
            if ($recurringType === AlumniDonationCampaign::RECURRING_ANNUAL_SCHOLARSHIP && ! $recurringFrequency) {
                $recurringFrequency = AlumniDonationCampaign::FREQUENCY_ANNUAL;
            }
            if ($recurringType === AlumniDonationCampaign::RECURRING_MONTHLY_OPERATING && ! $recurringFrequency) {
                $recurringFrequency = AlumniDonationCampaign::FREQUENCY_MONTHLY;
            }
            if ($recurringFrequency !== null && $recurringFrequency !== '' && ! isset(AlumniDonationCampaign::FREQUENCIES[$recurringFrequency])) {
                $this->fail('Recurring frequency must be monthly, quarterly or annual.', 'recurring_frequency');
            }
        }

        $slug = $this->uniqueSlug($tenantId, (string) $data['title']);
        $statusTimes = $this->statusTimestamps($status);

        $campaign = DB::transaction(function () use ($tenantId, $data, $actor, $slug, $status, $statusTimes, $recurring, $recurringType, $recurringFrequency) {
            $campaign = AlumniDonationCampaign::create([
                'tenant_id' => $tenantId,
                'title' => trim((string) $data['title']),
                'slug' => $slug,
                'campaign_type' => (string) $data['campaign_type'],
                'description' => $data['description'] ?? null,
                'story' => $data['story'] ?? null,
                'target_amount' => round((float) $data['target_amount'], 2),
                'raised_amount' => 0,
                'collected_amount' => 0,
                'donor_count' => 0,
                'start_date' => ! empty($data['start_date']) ? Carbon::parse($data['start_date'])->toDateString() : null,
                'end_date' => ! empty($data['end_date']) ? Carbon::parse($data['end_date'])->toDateString() : null,
                'cover_image_url' => $data['cover_image_url'] ?? null,
                'media_url' => $data['media_url'] ?? null,
                'media_type' => $data['media_type'] ?? null,
                'fund_usage_plan' => $data['fund_usage_plan'] ?? null,
                'custom_share_message' => $data['custom_share_message'] ?? null,
                'status' => $status,
                'is_featured' => $this->boolValue($data['is_featured'] ?? false),
                'is_recurring' => $recurring,
                'recurring_frequency' => $recurring ? $recurringFrequency : null,
                'recurring_type' => $recurring ? $recurringType : null,
                'published_at' => $statusTimes['published_at'],
                'paused_at' => $statusTimes['paused_at'],
                'completed_at' => $statusTimes['completed_at'],
                'cancelled_at' => $statusTimes['cancelled_at'],
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
                'metadata' => is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
            ]);

            $this->ensureCampaignFund($campaign, $actor->id);
            $this->donationAuditLog(
                $tenantId,
                $actor,
                'alumni_donation_campaign_created',
                'alumni_donation_campaign',
                $campaign->id,
                null,
                ['title' => $campaign->title, 'campaign_type' => $campaign->campaign_type, 'status' => $campaign->status],
                $campaign->id,
                null
            );

            return $campaign;
        });

        return $this->show($tenantId, $campaign->id);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findCampaign($tenantId, $id);
        $old = $campaign->only(['title', 'campaign_type', 'target_amount', 'status', 'is_featured', 'is_recurring', 'recurring_frequency', 'recurring_type', 'start_date', 'end_date']);
        $this->validateCampaignData($data, false, $campaign);

        $attributes = [];
        foreach (['title', 'campaign_type', 'description', 'story', 'cover_image_url', 'media_url', 'media_type', 'fund_usage_plan', 'custom_share_message', 'status', 'recurring_frequency', 'recurring_type'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        if (array_key_exists('target_amount', $data)) {
            $attributes['target_amount'] = round((float) $data['target_amount'], 2);
        }
        foreach (['is_featured', 'is_recurring'] as $boolField) {
            if (array_key_exists($boolField, $data)) {
                $attributes[$boolField] = $this->boolValue($data[$boolField]);
            }
        }
        foreach (['start_date', 'end_date'] as $dateField) {
            if (array_key_exists($dateField, $data)) {
                $attributes[$dateField] = ! empty($data[$dateField]) ? Carbon::parse($data[$dateField])->toDateString() : null;
            }
        }
        if (array_key_exists('metadata', $data)) {
            $attributes['metadata'] = is_array($data['metadata']) ? $data['metadata'] : null;
        }
        if (! empty($attributes['title'])) {
            $attributes['title'] = trim((string) $attributes['title']);
        }

        $newStatus = $attributes['status'] ?? $campaign->status;
        if (! isset(AlumniDonationCampaign::STATUSES[$newStatus])) {
            $this->fail('Campaign status is invalid.', 'status');
        }
        if ($newStatus !== $campaign->status) {
            $statusTimes = $this->statusTimestamps($newStatus);
            if ($newStatus === AlumniDonationCampaign::STATUS_ACTIVE) {
                $attributes['published_at'] = $campaign->published_at ?? now();
                $attributes['paused_at'] = null;
            } elseif ($newStatus === AlumniDonationCampaign::STATUS_PAUSED) {
                $attributes['paused_at'] = now();
            } elseif ($newStatus === AlumniDonationCampaign::STATUS_COMPLETED) {
                $attributes['completed_at'] = now();
            } elseif ($newStatus === AlumniDonationCampaign::STATUS_CANCELLED) {
                $attributes['cancelled_at'] = now();
            } elseif ($newStatus === AlumniDonationCampaign::STATUS_DRAFT) {
                $attributes['published_at'] = null;
            }
            unset($statusTimes);
        }
        $attributes['updated_by'] = $actor->id;

        $campaign->update($attributes);
        if (! $campaign->accounting_fund_id) {
            $this->ensureCampaignFund($campaign, $actor->id);
        }

        $campaign->refresh();
        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_campaign_updated',
            'alumni_donation_campaign',
            $campaign->id,
            $old,
            $campaign->only(['title', 'campaign_type', 'target_amount', 'status', 'is_featured', 'is_recurring', 'recurring_frequency', 'recurring_type', 'start_date', 'end_date']),
            $campaign->id,
            null
        );

        return $this->show($tenantId, $campaign->id);
    }

    public function show(string $tenantId, string $id): array
    {
        $campaign = $this->findCampaign($tenantId, $id);
        $campaign->load(['accountingFund', 'updates' => fn ($q) => $q->orderByDesc('created_at')->limit(20), 'milestones' => fn ($q) => $q->orderBy('milestone_percent')]);

        return $this->campaignPayload($campaign, true, true);
    }

    public function publicShow(string $tenantId, string $identifier): array
    {
        $campaign = $this->findPublicCampaign($tenantId, $identifier);
        $campaign->load(['updates' => fn ($q) => $q->where('is_published', true)->orderByDesc('published_at')->orderByDesc('created_at')->limit(20)]);

        return $this->campaignPayload($campaign, false, true);
    }

    public function updates(string $tenantId, string $campaignId, bool $publicOnly = false): array
    {
        $campaign = $publicOnly ? $this->findPublicCampaign($tenantId, $campaignId) : $this->findCampaign($tenantId, $campaignId);
        $query = AlumniDonationCampaignUpdate::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id);
        if ($publicOnly) {
            $query->where('is_published', true);
        }

        return $query->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (AlumniDonationCampaignUpdate $update) => $this->updatePayload($update))
            ->values()
            ->all();
    }

    public function storeUpdate(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findCampaign($tenantId, $campaignId);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $this->fail('Update title is required.', 'title');
        }
        if (mb_strlen($title) > 200) {
            $this->fail('Update title must not exceed 200 characters.', 'title');
        }
        $type = (string) ($data['update_type'] ?? AlumniDonationCampaignUpdate::TYPE_STORY);
        if (! isset(AlumniDonationCampaignUpdate::TYPES[$type])) {
            $this->fail('Update type is invalid.', 'update_type');
        }
        $isPublished = array_key_exists('is_published', $data) ? $this->boolValue($data['is_published']) : true;
        $update = AlumniDonationCampaignUpdate::create([
            'tenant_id' => $tenantId,
            'campaign_id' => $campaign->id,
            'title' => $title,
            'content' => $data['content'] ?? null,
            'update_type' => $type,
            'image_url' => $data['image_url'] ?? null,
            'video_url' => $data['video_url'] ?? null,
            'progress_amount' => isset($data['progress_amount']) ? round((float) $data['progress_amount'], 2) : null,
            'progress_percent' => isset($data['progress_percent']) ? (int) $data['progress_percent'] : null,
            'is_published' => $isPublished,
            'published_at' => $isPublished ? now() : null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
        if (isset($data['story']) && is_string($data['story']) && $data['story'] !== '' && $campaign->story !== $data['story']) {
            $campaign->update(['story' => $data['story'], 'updated_by' => $actor->id]);
        }

        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_campaign_update_added',
            'alumni_donation_campaign_update',
            $update->id,
            null,
            $this->updatePayload($update),
            $campaign->id
        );

        return $this->updatePayload($update);
    }

    public function deleteUpdate(string $tenantId, string $campaignId, string $updateId, User $actor): array
    {
        $campaign = $this->findCampaign($tenantId, $campaignId);
        if (! Str::isUuid($updateId)) {
            abort(404);
        }
        $update = AlumniDonationCampaignUpdate::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->find($updateId);
        if (! $update) {
            abort(404);
        }
        $old = $this->updatePayload($update);
        $update->delete();

        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_campaign_update_deleted',
            'alumni_donation_campaign_update',
            $updateId,
            $old,
            null,
            $campaign->id
        );

        return ['deleted' => true, 'id' => $updateId];
    }

    public function shareLinks(AlumniDonationCampaign $campaign, ?string $message = null): array
    {
        $url = $this->campaignUrl($campaign);
        $custom = $message !== null && trim($message) !== '' ? trim($message) : null;
        $shareMessage = $custom ?: ($campaign->custom_share_message ?: 'Support '.$campaign->title.' - '.Str::limit((string) ($campaign->description ?? ''), 120, '...'));
        $encodedUrl = rawurlencode($url);
        $encodedMessage = rawurlencode($shareMessage);

        return [
            'campaign_url' => $url,
            'message' => $shareMessage,
            'platforms' => [
                'facebook' => 'https://www.facebook.com/sharer/sharer.php?u='.$encodedUrl.'&quote='.$encodedMessage,
                'twitter' => 'https://twitter.com/intent/tweet?url='.$encodedUrl.'&text='.$encodedMessage,
                'whatsapp' => 'https://wa.me/?text='.rawurlencode($shareMessage.' '.$url),
            ],
        ];
    }

    public function share(
        string $tenantId,
        string $campaignId,
        array $data,
        User|AlumniAccount|null $actor = null,
        ?string $alumniId = null
    ): array {
        $campaign = $this->findCampaign($tenantId, $campaignId);
        $platform = strtolower(trim((string) ($data['platform'] ?? '')));
        if (! in_array($platform, AlumniDonationShare::PLATFORMS, true)) {
            $this->fail('Share platform must be facebook, twitter or whatsapp.', 'platform');
        }
        $links = $this->shareLinks($campaign, isset($data['message']) ? (string) $data['message'] : null);

        $share = AlumniDonationShare::create([
            'tenant_id' => $tenantId,
            'campaign_id' => $campaign->id,
            'platform' => $platform,
            'share_message' => $links['message'],
            'campaign_url' => $links['campaign_url'],
            'shared_by_alumni_id' => $actor instanceof AlumniAccount ? $actor->alumni_id : ($alumniId ?: null),
            'shared_by_account_id' => $actor instanceof AlumniAccount ? $actor->id : null,
            'shared_by_user_id' => $actor instanceof User ? $actor->id : null,
            'ip_address' => request()?->ip(),
        ]);

        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_share_recorded',
            'alumni_donation_share',
            $share->id,
            null,
            ['platform' => $platform, 'campaign_url' => $links['campaign_url']],
            $campaign->id,
            null,
            ['platform' => $platform]
        );

        return [
            'share' => [
                'id' => $share->id,
                'platform' => $share->platform,
                'share_message' => $share->share_message,
                'campaign_url' => $share->campaign_url,
                'share_url' => $links['platforms'][$platform] ?? null,
                'created_at' => $share->created_at?->toIso8601String(),
            ],
            'platforms' => $links['platforms'],
            'campaign_url' => $links['campaign_url'],
            'message' => $links['message'],
            'share_count' => AlumniDonationShare::where('tenant_id', $tenantId)->where('campaign_id', $campaign->id)->count(),
        ];
    }

    public function progress(AlumniDonationCampaign $campaign): array
    {
        $target = round((float) $campaign->target_amount, 2);
        $raised = round((float) ($campaign->raised_amount ?: $campaign->collected_amount), 2);
        $percent = $target > 0 ? round(min(100, ($raised / $target) * 100), 2) : 0.0;
        $daysRemaining = null;
        if ($campaign->end_date) {
            $end = Carbon::parse($campaign->end_date)->startOfDay();
            $days = (int) now()->startOfDay()->diffInDays($end, false);
            $daysRemaining = max(0, $days);
        }

        return [
            'raised_amount' => $raised,
            'collected_amount' => round((float) $campaign->collected_amount, 2),
            'target_amount' => $target,
            'completion_percent' => $percent,
            'progress_percent' => $percent,
            'remaining_amount' => max(0, round($target - $raised, 2)),
            'days_remaining' => $daysRemaining,
            'donor_count' => (int) $campaign->donor_count,
            'is_goal_reached' => $target > 0 && $raised >= $target,
        ];
    }

    public function accountingDonationType(string $campaignType): string
    {
        return match ($campaignType) {
            AlumniDonationCampaign::TYPE_SCHOLARSHIP,
            AlumniDonationCampaign::TYPE_POOR_STUDENT => 'scholarship_fund',
            AlumniDonationCampaign::TYPE_INFRASTRUCTURE,
            AlumniDonationCampaign::TYPE_LIBRARY,
            AlumniDonationCampaign::TYPE_SPORTS,
            AlumniDonationCampaign::TYPE_LABORATORY,
            AlumniDonationCampaign::TYPE_DISASTER_RELIEF => 'infrastructure_fund',
            default => 'custom_purpose',
        };
    }

    public function accountingFundType(string $campaignType): string
    {
        return match ($campaignType) {
            AlumniDonationCampaign::TYPE_SCHOLARSHIP,
            AlumniDonationCampaign::TYPE_POOR_STUDENT => AccountingRestrictedFund::TYPE_SCHOLARSHIP,
            AlumniDonationCampaign::TYPE_INFRASTRUCTURE,
            AlumniDonationCampaign::TYPE_LIBRARY,
            AlumniDonationCampaign::TYPE_SPORTS,
            AlumniDonationCampaign::TYPE_LABORATORY,
            AlumniDonationCampaign::TYPE_DISASTER_RELIEF => AccountingRestrictedFund::TYPE_INFRASTRUCTURE,
            default => AccountingRestrictedFund::TYPE_CUSTOM,
        };
    }

    public function ensureCampaignFund(AlumniDonationCampaign $campaign, ?string $actorId = null): AccountingRestrictedFund
    {
        if ($campaign->accounting_fund_id) {
            $existing = AccountingRestrictedFund::where('tenant_id', $campaign->tenant_id)
                ->where('id', $campaign->accounting_fund_id)
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        $name = trim('Alumni Campaign - '.$campaign->title);
        if (mb_strlen($name) > 200) {
            $name = mb_substr($name, 0, 200);
        }
        $fund = AccountingRestrictedFund::where('tenant_id', $campaign->tenant_id)
            ->where('name', $name)
            ->first();
        if (! $fund) {
            $fund = $this->income->createFund($campaign->tenant_id, [
                'name' => $name,
                'fund_type' => $this->accountingFundType($campaign->campaign_type),
                'purpose' => $campaign->fund_usage_plan ?: Str::limit((string) ($campaign->description ?? ''), 500, ''),
            ], $actorId ?? $campaign->created_by);
        }
        if ($campaign->accounting_fund_id !== $fund->id) {
            $campaign->forceFill(['accounting_fund_id' => $fund->id])->save();
        }

        return $fund;
    }

    /**
     * Check and celebrate 25/50/75/100% milestones. Each threshold is posted
     * once as a campaign update and dispatched to donors as notification.
     */
    public function processMilestones(AlumniDonationCampaign $campaign, ?User $actor = null): array
    {
        $campaign->refresh();
        $progress = $this->progress($campaign);
        $percent = (float) $progress['completion_percent'];
        $created = [];
        $tenant = $campaign->tenant;
        $schoolName = $tenant?->name_en ?: ($tenant?->name_bn ?: config('app.name'));
        $campaignUrl = $this->campaignUrl($campaign);

        foreach (AlumniDonationCampaignMilestone::THRESHOLDS as $threshold) {
            if ($percent < $threshold) {
                continue;
            }
            $exists = AlumniDonationCampaignMilestone::where('campaign_id', $campaign->id)
                ->where('milestone_percent', $threshold)
                ->exists();
            if ($exists) {
                continue;
            }

            $title = 'Milestone reached: '.$threshold.'% of campaign goal';
            $message = $campaign->title.' has raised '.number_format($progress['raised_amount'], 2).' of '.number_format($progress['target_amount'], 2).' ('.$threshold.'% milestone).';
            $update = AlumniDonationCampaignUpdate::create([
                'tenant_id' => $campaign->tenant_id,
                'campaign_id' => $campaign->id,
                'title' => $title,
                'content' => $message,
                'update_type' => AlumniDonationCampaignUpdate::TYPE_MILESTONE,
                'progress_amount' => $progress['raised_amount'],
                'progress_percent' => $threshold,
                'is_published' => true,
                'published_at' => now(),
                'created_by' => $actor?->id,
                'updated_by' => $actor?->id,
            ]);
            $milestone = AlumniDonationCampaignMilestone::create([
                'tenant_id' => $campaign->tenant_id,
                'campaign_id' => $campaign->id,
                'milestone_percent' => $threshold,
                'milestone_title' => $title,
                'message' => $message,
                'update_id' => $update->id,
                'notified_at' => now(),
                'created_by' => $actor?->id,
            ]);

            $variables = [
                'message' => $message,
                'school_name' => $schoolName,
                'campaign_title' => $campaign->title,
                'campaign_url' => $campaignUrl,
                'raised_amount' => number_format($progress['raised_amount'], 2),
                'target_amount' => number_format($progress['target_amount'], 2),
                'donor_count' => $progress['donor_count'],
                'milestone_percent' => $threshold,
                'milestone_title' => $title,
                'date' => now()->toDateString(),
            ];

            $notifiedEmails = [];
            $notifiedAccounts = [];
            AlumniDonation::where('tenant_id', $campaign->tenant_id)
                ->where('campaign_id', $campaign->id)
                ->where('status', AlumniDonation::PAYMENT_STATUS_PAID)
                ->whereNotNull('donor_email')
                ->select(['id', 'donor_name', 'donor_email', 'donor_mobile', 'account_id', 'is_anonymous'])
                ->chunkById(100, function ($donations) use ($campaign, $variables, $schoolName, $title, $message, $campaignUrl, &$notifiedEmails, &$notifiedAccounts) {
                    foreach ($donations as $donation) {
                        $email = strtolower((string) $donation->donor_email);
                        if ($email !== '' && ! isset($notifiedEmails[$email])) {
                            $notifiedEmails[$email] = true;
                            $donorVars = $variables + [
                                'alumni_name' => $donation->is_anonymous ? 'Anonymous Donor' : $donation->donor_name,
                            ];
                            $this->sendAlumniNotification(
                                $campaign->tenant_id,
                                'alumni.donation_milestone',
                                'email',
                                $donorVars,
                                $donation->donor_email,
                                $donation->donor_mobile
                            );
                            $this->sendAlumniNotification(
                                $campaign->tenant_id,
                                'alumni.donation_milestone',
                                'push',
                                $donorVars,
                                $donation->donor_email,
                                $donation->donor_mobile
                            );
                        }
                        if ($donation->account_id && ! isset($notifiedAccounts[$donation->account_id])) {
                            $notifiedAccounts[$donation->account_id] = true;
                            $account = AlumniAccount::find($donation->account_id);
                            $this->notifyPortal(
                                $account,
                                $title,
                                $message,
                                'system',
                                'alumni.donation_milestone',
                                ['campaign_id' => $campaign->id, 'milestone_percent' => $threshold],
                                $campaignUrl,
                                'alumni_donation_campaign',
                                $campaign->id
                            );
                        }
                    }
                });

            $this->donationAuditLog(
                $campaign->tenant_id,
                $actor,
                'alumni_donation_campaign_milestone',
                'alumni_donation_campaign_milestone',
                $milestone->id,
                null,
                ['milestone_percent' => $threshold, 'raised_amount' => $progress['raised_amount'], 'target_amount' => $progress['target_amount']],
                $campaign->id,
                null
            );
            $created[] = $this->milestonePayload($milestone);
        }

        return $created;
    }

    public function campaignPayload(AlumniDonationCampaign $campaign, bool $admin = false, bool $details = false): array
    {
        $links = $this->shareLinks($campaign);
        $payload = [
            'id' => $campaign->id,
            'tenant_id' => $campaign->tenant_id,
            'title' => $campaign->title,
            'slug' => $campaign->slug,
            'campaign_type' => $campaign->campaign_type,
            'campaign_type_label' => AlumniDonationCampaign::TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
            'description' => $campaign->description,
            'story' => $campaign->story,
            'target_amount' => (float) $campaign->target_amount,
            'raised_amount' => (float) $campaign->raised_amount,
            'collected_amount' => (float) $campaign->collected_amount,
            'donor_count' => (int) $campaign->donor_count,
            'start_date' => $campaign->start_date?->toDateString(),
            'end_date' => $campaign->end_date?->toDateString(),
            'cover_image_url' => $campaign->cover_image_url,
            'media_url' => $campaign->media_url,
            'media_type' => $campaign->media_type,
            'fund_usage_plan' => $campaign->fund_usage_plan,
            'custom_share_message' => $campaign->custom_share_message,
            'status' => $campaign->status,
            'status_label' => AlumniDonationCampaign::STATUSES[$campaign->status] ?? $campaign->status,
            'is_featured' => (bool) $campaign->is_featured,
            'is_recurring' => (bool) $campaign->is_recurring,
            'recurring_frequency' => $campaign->recurring_frequency,
            'recurring_type' => $campaign->recurring_type,
            'recurring_type_label' => $campaign->recurring_type ? (AlumniDonationCampaign::RECURRING_TYPES[$campaign->recurring_type] ?? $campaign->recurring_type) : null,
            'campaign_url' => $links['campaign_url'],
            'share_links' => $links['platforms'],
            'progress' => $this->progress($campaign),
            'published_at' => $campaign->published_at?->toIso8601String(),
            'created_at' => $campaign->created_at?->toIso8601String(),
            'updated_at' => $campaign->updated_at?->toIso8601String(),
        ];

        if ($admin) {
            $payload['accounting_fund_id'] = $campaign->accounting_fund_id;
            $payload['created_by'] = $campaign->created_by;
            $payload['updated_by'] = $campaign->updated_by;
            $payload['metadata'] = $campaign->metadata;
            $payload['paused_at'] = $campaign->paused_at?->toIso8601String();
            $payload['completed_at'] = $campaign->completed_at?->toIso8601String();
            $payload['cancelled_at'] = $campaign->cancelled_at?->toIso8601String();
        }

        if ($details) {
            $payload['updates'] = $campaign->relationLoaded('updates')
                ? $campaign->updates->map(fn (AlumniDonationCampaignUpdate $u) => $this->updatePayload($u))->values()->all()
                : $this->updates($campaign->tenant_id, $campaign->id, ! $admin);
            $payload['milestones'] = $campaign->relationLoaded('milestones')
                ? $campaign->milestones->map(fn (AlumniDonationCampaignMilestone $m) => $this->milestonePayload($m))->values()->all()
                : AlumniDonationCampaignMilestone::where('campaign_id', $campaign->id)->orderBy('milestone_percent')->get()->map(fn (AlumniDonationCampaignMilestone $m) => $this->milestonePayload($m))->values()->all();
            if ($admin) {
                $fund = $campaign->relationLoaded('accountingFund') ? $campaign->accountingFund : $campaign->accountingFund()->first();
                $payload['accounting_fund'] = $fund ? [
                    'id' => $fund->id,
                    'name' => $fund->name,
                    'fund_type' => $fund->fund_type,
                    'total_received' => (float) $fund->total_received,
                    'total_used' => (float) $fund->total_used,
                    'balance' => (float) $fund->balance,
                    'is_active' => (bool) $fund->is_active,
                ] : null;
            }
        }

        return $payload;
    }

    public function updatePayload(AlumniDonationCampaignUpdate $update): array
    {
        return [
            'id' => $update->id,
            'campaign_id' => $update->campaign_id,
            'title' => $update->title,
            'content' => $update->content,
            'update_type' => $update->update_type,
            'update_type_label' => AlumniDonationCampaignUpdate::TYPES[$update->update_type] ?? $update->update_type,
            'image_url' => $update->image_url,
            'video_url' => $update->video_url,
            'progress_amount' => $update->progress_amount !== null ? (float) $update->progress_amount : null,
            'progress_percent' => $update->progress_percent,
            'is_published' => (bool) $update->is_published,
            'published_at' => $update->published_at?->toIso8601String(),
            'created_at' => $update->created_at?->toIso8601String(),
            'updated_at' => $update->updated_at?->toIso8601String(),
        ];
    }

    public function milestonePayload(AlumniDonationCampaignMilestone $milestone): array
    {
        return [
            'id' => $milestone->id,
            'campaign_id' => $milestone->campaign_id,
            'milestone_percent' => (int) $milestone->milestone_percent,
            'milestone_title' => $milestone->milestone_title,
            'message' => $milestone->message,
            'update_id' => $milestone->update_id,
            'notified_at' => $milestone->notified_at?->toIso8601String(),
            'created_at' => $milestone->created_at?->toIso8601String(),
        ];
    }

    public function findCampaign(string $tenantId, string $id): AlumniDonationCampaign
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $campaign = AlumniDonationCampaign::where('tenant_id', $tenantId)->find($id);
        if (! $campaign) {
            abort(404);
        }

        return $campaign;
    }

    public function findPublicCampaign(string $tenantId, string $identifier): AlumniDonationCampaign
    {
        $query = AlumniDonationCampaign::where('tenant_id', $tenantId)
            ->whereIn('status', [
                AlumniDonationCampaign::STATUS_ACTIVE,
                AlumniDonationCampaign::STATUS_PAUSED,
                AlumniDonationCampaign::STATUS_COMPLETED,
            ]);
        if (Str::isUuid($identifier)) {
            $query->where('id', $identifier);
        } else {
            $query->where('slug', $identifier);
        }
        $campaign = $query->first();
        if (! $campaign) {
            abort(404);
        }

        return $campaign;
    }

    public function campaignUrl(AlumniDonationCampaign $campaign): string
    {
        return rtrim((string) config('app.url'), '/').'/alumni/donations/campaigns/'.$campaign->slug;
    }

    protected function validateCampaignData(array $data, bool $creating, ?AlumniDonationCampaign $existing = null): void
    {
        if ($creating || array_key_exists('title', $data)) {
            $title = trim((string) ($data['title'] ?? ''));
            if ($title === '') {
                $this->fail('Campaign title is required.', 'title');
            }
            if (mb_strlen($title) > 200) {
                $this->fail('Campaign title must not exceed 200 characters.', 'title');
            }
        }
        if ($creating || array_key_exists('campaign_type', $data)) {
            $type = (string) ($data['campaign_type'] ?? '');
            if (! isset(AlumniDonationCampaign::TYPES[$type])) {
                $this->fail('Campaign type is invalid.', 'campaign_type');
            }
        }
        if ($creating || array_key_exists('target_amount', $data)) {
            $target = (float) ($data['target_amount'] ?? 0);
            if ($target <= 0) {
                $this->fail('Target amount must be greater than zero.', 'target_amount');
            }
        }
        $start = array_key_exists('start_date', $data) ? $data['start_date'] : $existing?->start_date;
        $end = array_key_exists('end_date', $data) ? $data['end_date'] : $existing?->end_date;
        if ($start && $end) {
            $startDate = $start instanceof \DateTimeInterface ? Carbon::instance($start) : Carbon::parse($start);
            $endDate = $end instanceof \DateTimeInterface ? Carbon::instance($end) : Carbon::parse($end);
            if ($endDate->lt($startDate)) {
                $this->fail('End date must be after or equal to start date.', 'end_date');
            }
        }
        if (! empty($data['media_type']) && ! in_array($data['media_type'], ['image', 'video'], true)) {
            $this->fail('Media type must be image or video.', 'media_type');
        }
        if (array_key_exists('status', $data) && ! isset(AlumniDonationCampaign::STATUSES[(string) $data['status']])) {
            $this->fail('Campaign status is invalid.', 'status');
        }
    }

    protected function uniqueSlug(string $tenantId, string $title): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'campaign';
        }
        $base = Str::limit($base, 200, '');
        $slug = $base;
        $counter = 2;
        while (AlumniDonationCampaign::where('tenant_id', $tenantId)->where('slug', $slug)->exists()) {
            $suffix = '-'.$counter;
            $slug = Str::limit($base, 220 - strlen($suffix), '').$suffix;
            $counter++;
        }

        return $slug;
    }

    protected function statusTimestamps(string $status): array
    {
        return [
            'published_at' => $status === AlumniDonationCampaign::STATUS_ACTIVE ? now() : null,
            'paused_at' => $status === AlumniDonationCampaign::STATUS_PAUSED ? now() : null,
            'completed_at' => $status === AlumniDonationCampaign::STATUS_COMPLETED ? now() : null,
            'cancelled_at' => $status === AlumniDonationCampaign::STATUS_CANCELLED ? now() : null,
        ];
    }

    protected function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? false;
    }
}
