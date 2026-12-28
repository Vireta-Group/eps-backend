<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniBadge;
use App\Models\AlumniConnection;
use App\Models\AlumniEvent;
use App\Models\AlumniEventInvitee;
use App\Models\AlumniNewsUpdate;
use App\Models\AlumniPortalNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class AlumniPortalService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniPortalAuthService $auth,
        protected AlumniPrivacyService $privacy,
        protected AlumniMessagingService $messages,
        protected AlumniEventService $events
    ) {
    }

    public function dashboard(AlumniAccount $account): array
    {
        $account->loadMissing('alumni');
        $viewer = $this->findAlumni($account->tenant_id, $account->alumni_id);
        $viewer->loadMissing(['batch:id,name,graduation_year', 'contact', 'professionalProfile', 'locations']);

        $completion = $this->completionBreakdown($viewer);
        $missing = array_values(array_map(
            fn ($item) => ['key' => $item['key'], 'label' => $item['label'], 'weight' => $item['weight']],
            array_filter($completion['breakdown'], fn ($item) => ! $item['completed'])
        ));
        $connectionIds = $this->acceptedConnectionIds($viewer);

        $sameBatchIds = [];
        if ($viewer->batch_id) {
            $sameBatchIds = Alumni::where('tenant_id', $viewer->tenant_id)
                ->where('batch_id', $viewer->batch_id)
                ->where('id', '!=', $viewer->id)
                ->where('status', '!=', Alumni::STATUS_DECEASED)
                ->pluck('id')
                ->all();
        }
        $networkIds = array_values(array_unique(array_merge($connectionIds, $sameBatchIds)));

        $upcomingEvents = [];
        $eventRows = AlumniEvent::where('tenant_id', $account->tenant_id)
            ->where('status', AlumniEvent::STATUS_ACTIVE)
            ->where('start_at', '>=', now())
            ->whereHas('invitees', fn ($q) => $q->where('alumni_id', $viewer->id))
            ->with([
                'batch:id,name,graduation_year',
                'invitees' => fn ($q) => $q->where('alumni_id', $viewer->id),
            ])
            ->orderBy('start_at')
            ->limit(5)
            ->get();
        foreach ($eventRows as $event) {
            $invitee = $event->invitees->first();
            $upcomingEvents[] = $this->events->eventPayload($event, false, null, $invitee);
        }

        $recentNews = $this->visibleNewsQuery($account->tenant_id)
            ->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->limit(5)
            ->get()
            ->map(fn (AlumniNewsUpdate $news) => $this->newsPayload($news, false))
            ->values()->all();

        $newAlumni = $this->newAlumniPayload($viewer, $connectionIds);
        $birthdays = $this->birthdayReminders($viewer, $networkIds, $connectionIds);
        $jobs = $this->jobOpportunities($account->tenant_id);
        $donations = $this->donationCampaigns($account->tenant_id);

        $threadsPaginator = $this->messages->threads($account, [], 5);
        $unreadMessages = $this->messages->unreadCount($account);

        $pendingConnections = AlumniConnection::where('tenant_id', $account->tenant_id)
            ->where('status', AlumniConnection::STATUS_PENDING)
            ->where('addressee_alumni_id', $viewer->id)
            ->count();
        $totalConnections = AlumniConnection::where('tenant_id', $account->tenant_id)
            ->where('status', AlumniConnection::STATUS_ACCEPTED)
            ->where(function ($q) use ($viewer) {
                $q->where('requester_alumni_id', $viewer->id)->orWhere('addressee_alumni_id', $viewer->id);
            })
            ->count();

        $unreadNotifications = AlumniPortalNotification::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->where('is_read', false)
            ->count();
        $activeBadges = AlumniBadge::where('tenant_id', $account->tenant_id)
            ->where('alumni_id', $viewer->id)
            ->where('status', AlumniBadge::STATUS_ACTIVE)
            ->count();

        return [
            'greeting' => $this->greeting(),
            'feature' => 'Alumni Portal Dashboard',
            'account' => $this->auth->accountPayload($account),
            'batch' => $viewer->batch ? [
                'id' => $viewer->batch->id,
                'name' => $viewer->batch->name,
                'graduation_year' => $viewer->batch->graduation_year,
            ] : null,
            'profile_completion' => [
                'profile_completion_percent' => $completion['percent'],
                'profile_completion_label' => $completion['label'],
                'profile_completion_label_text' => Alumni::COMPLETION_LABELS[$completion['label']] ?? $completion['label'],
                'is_profile_complete' => $completion['is_complete'],
                'stored_percent' => (int) $viewer->profile_completion_percent,
                'breakdown' => $completion['breakdown'],
                'completed_fields' => array_values(array_map(
                    fn ($item) => ['key' => $item['key'], 'label' => $item['label']],
                    array_filter($completion['breakdown'], fn ($item) => $item['completed'])
                )),
                'missing_fields' => $missing,
                'prompt' => $completion['is_complete']
                    ? null
                    : 'Complete your profile to reach 100% and unlock all alumni network features.',
                'profile_url' => '/alumni/portal/profile',
            ],
            'recent_news' => $recentNews,
            'upcoming_events' => $upcomingEvents,
            'new_alumni' => $newAlumni,
            'birthday_reminders' => $birthdays,
            'job_opportunities' => $jobs,
            'donation_campaigns' => $donations,
            'messages' => [
                'unread_count' => $unreadMessages,
                'recent_threads' => $threadsPaginator->items(),
                'url' => '/alumni/portal/messages',
            ],
            'connections' => [
                'total_connections' => $totalConnections,
                'pending_requests' => $pendingConnections,
                'url' => '/alumni/portal/connections',
            ],
            'notifications' => [
                'unread_count' => $unreadNotifications,
                'url' => '/alumni/portal/notifications',
            ],
            'badges' => [
                'active_count' => $activeBadges,
                'url' => '/alumni/portal/badges',
            ],
        ];
    }

    public function newsMeta(AlumniAccount $account): array
    {
        return [
            'feature' => 'Alumni News & Updates',
            'categories' => $this->keyOptions(AlumniNewsUpdate::CATEGORIES),
            'stats' => [
                'total' => $this->visibleNewsQuery($account->tenant_id)->count(),
                'unread_notifications' => AlumniPortalNotification::where('tenant_id', $account->tenant_id)
                    ->where('account_id', $account->id)
                    ->where('is_read', false)
                    ->count(),
            ],
        ];
    }

    public function newsIndex(AlumniAccount $account, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = $this->visibleNewsQuery($account->tenant_id);
        if (! empty($filters['category']) && array_key_exists((string) $filters['category'], AlumniNewsUpdate::CATEGORIES)) {
            $query->where('category', $filters['category']);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', "%{$search}%")
                    ->orWhere('summary', 'ilike', "%{$search}%")
                    ->orWhere('content', 'ilike', "%{$search}%");
            });
        }

        return $query->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniNewsUpdate $news) => $this->newsPayload($news, false));
    }

    public function newsShow(AlumniAccount $account, string $newsId): array
    {
        $news = $this->findVisibleNews($account->tenant_id, $newsId);

        return [
            'news' => $this->newsPayload($news, true),
        ];
    }

    public function notifications(AlumniAccount $account, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $query = AlumniPortalNotification::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id);

        if (array_key_exists('is_read', $filters) && $filters['is_read'] !== '' && $filters['is_read'] !== null) {
            $query->where('is_read', filter_var($filters['is_read'], FILTER_VALIDATE_BOOLEAN));
        } elseif (! empty($filters['unread_only']) && filter_var($filters['unread_only'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('is_read', false);
        }
        if (! empty($filters['notification_type'])) {
            $query->where('notification_type', $filters['notification_type']);
        }
        if (! empty($filters['event_key'])) {
            $query->where('event_key', $filters['event_key']);
        }

        return $query->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->through(fn (AlumniPortalNotification $notification) => $this->notificationPayload($notification));
    }

    public function notificationSummary(AlumniAccount $account): array
    {
        $base = AlumniPortalNotification::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id);

        return [
            'total' => (clone $base)->count(),
            'unread' => (clone $base)->where('is_read', false)->count(),
            'read' => (clone $base)->where('is_read', true)->count(),
        ];
    }

    public function readNotification(AlumniAccount $account, string $notificationId): array
    {
        if (! Str::isUuid($notificationId)) {
            abort(404);
        }
        $notification = AlumniPortalNotification::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->find($notificationId);
        if (! $notification) {
            abort(404);
        }
        if (! $notification->is_read) {
            $notification->forceFill(['is_read' => true, 'read_at' => now()])->save();
        }

        return $this->notificationPayload($notification->fresh());
    }

    public function readAllNotifications(AlumniAccount $account): array
    {
        $updated = AlumniPortalNotification::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now()]);

        return [
            'updated_count' => $updated,
            'unread_count' => 0,
            'message' => 'All notifications marked as read.',
        ];
    }

    public function adminNewsMeta(string $tenantId): array
    {
        $base = AlumniNewsUpdate::where('tenant_id', $tenantId);

        return [
            'feature' => 'Alumni News & Updates Management',
            'categories' => $this->keyOptions(AlumniNewsUpdate::CATEGORIES),
            'stats' => [
                'total' => (clone $base)->count(),
                'published' => (clone $base)->where('is_published', true)->count(),
                'draft' => (clone $base)->where('is_published', false)->count(),
                'pinned' => (clone $base)->where('is_pinned', true)->count(),
                'expired' => (clone $base)->whereNotNull('expires_at')->where('expires_at', '<', now())->count(),
            ],
        ];
    }

    public function adminNewsIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniNewsUpdate::where('tenant_id', $tenantId);
        if (! empty($filters['category']) && array_key_exists((string) $filters['category'], AlumniNewsUpdate::CATEGORIES)) {
            $query->where('category', $filters['category']);
        }
        if (array_key_exists('is_published', $filters) && $filters['is_published'] !== '' && $filters['is_published'] !== null) {
            $query->where('is_published', filter_var($filters['is_published'], FILTER_VALIDATE_BOOLEAN));
        }
        if (array_key_exists('is_pinned', $filters) && $filters['is_pinned'] !== '' && $filters['is_pinned'] !== null) {
            $query->where('is_pinned', filter_var($filters['is_pinned'], FILTER_VALIDATE_BOOLEAN));
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', "%{$search}%")
                    ->orWhere('summary', 'ilike', "%{$search}%")
                    ->orWhere('content', 'ilike', "%{$search}%");
            });
        }

        return $query->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniNewsUpdate $news) => $this->newsPayload($news, true));
    }

    public function adminNewsShow(string $tenantId, string $newsId): array
    {
        $news = $this->findNews($tenantId, $newsId);

        return ['news' => $this->newsPayload($news, true)];
    }

    public function adminNewsStore(string $tenantId, array $data, User $actor): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $this->fail('Title is required.', 'title');
        }
        if (mb_strlen($title) > 200) {
            $this->fail('Title may not be longer than 200 characters.', 'title');
        }
        $category = (string) ($data['category'] ?? 'news');
        if (! array_key_exists($category, AlumniNewsUpdate::CATEGORIES)) {
            $this->fail('A valid news category is required.', 'category');
        }
        $isPublished = array_key_exists('is_published', $data) ? filter_var($data['is_published'], FILTER_VALIDATE_BOOLEAN) : true;
        $isPinned = array_key_exists('is_pinned', $data) ? filter_var($data['is_pinned'], FILTER_VALIDATE_BOOLEAN) : false;
        $publishedAt = filled($data['published_at'] ?? null) ? date('Y-m-d H:i:s', strtotime((string) $data['published_at'])) : ($isPublished ? now() : null);
        $expiresAt = filled($data['expires_at'] ?? null) ? date('Y-m-d H:i:s', strtotime((string) $data['expires_at'])) : null;
        if ($expiresAt !== null && strtotime($expiresAt) === false) {
            $this->fail('A valid expiry date is required.', 'expires_at');
        }

        $news = AlumniNewsUpdate::create([
            'tenant_id' => $tenantId,
            'title' => $title,
            'summary' => $data['summary'] ?? null,
            'content' => $data['content'] ?? null,
            'category' => $category,
            'cover_image_url' => $data['cover_image_url'] ?? null,
            'link_url' => $data['link_url'] ?? null,
            'is_published' => $isPublished,
            'is_pinned' => $isPinned,
            'published_at' => $publishedAt,
            'expires_at' => $expiresAt,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $payload = $this->newsPayload($news->fresh(), true);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_news_created', 'alumni_news', $news->id, null, $payload);

        return ['news' => $payload];
    }

    public function adminNewsUpdate(string $tenantId, string $newsId, array $data, User $actor): array
    {
        $news = $this->findNews($tenantId, $newsId);
        $old = $this->newsPayload($news, true);

        $update = [];
        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '') {
                $this->fail('Title is required.', 'title');
            }
            if (mb_strlen($title) > 200) {
                $this->fail('Title may not be longer than 200 characters.', 'title');
            }
            $update['title'] = $title;
        }
        if (array_key_exists('category', $data)) {
            $category = (string) $data['category'];
            if (! array_key_exists($category, AlumniNewsUpdate::CATEGORIES)) {
                $this->fail('A valid news category is required.', 'category');
            }
            $update['category'] = $category;
        }
        foreach (['summary', 'content', 'cover_image_url', 'link_url'] as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        if (array_key_exists('is_published', $data)) {
            $update['is_published'] = filter_var($data['is_published'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('is_pinned', $data)) {
            $update['is_pinned'] = filter_var($data['is_pinned'], FILTER_VALIDATE_BOOLEAN);
        }
        if (array_key_exists('published_at', $data)) {
            if (filled($data['published_at'])) {
                $timestamp = strtotime((string) $data['published_at']);
                if ($timestamp === false) {
                    $this->fail('A valid publish date is required.', 'published_at');
                }
                $update['published_at'] = date('Y-m-d H:i:s', $timestamp);
            } else {
                $update['published_at'] = null;
            }
        }
        if (array_key_exists('expires_at', $data)) {
            if (filled($data['expires_at'])) {
                $timestamp = strtotime((string) $data['expires_at']);
                if ($timestamp === false) {
                    $this->fail('A valid expiry date is required.', 'expires_at');
                }
                $update['expires_at'] = date('Y-m-d H:i:s', $timestamp);
            } else {
                $update['expires_at'] = null;
            }
        }
        $publishing = array_key_exists('is_published', $update) ? $update['is_published'] : (bool) $news->is_published;
        $publishedAt = array_key_exists('published_at', $update) ? $update['published_at'] : $news->published_at;
        if ($publishing && $publishedAt === null) {
            $update['published_at'] = now();
        }

        if ($update !== []) {
            $update['updated_by'] = $actor->id;
            $news->update($update);
        }
        $new = $this->newsPayload($news->fresh(), true);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_news_updated', 'alumni_news', $news->id, $old, $new);

        return ['news' => $new];
    }

    public function adminNewsDelete(string $tenantId, string $newsId, User $actor): array
    {
        $news = $this->findNews($tenantId, $newsId);
        $old = $this->newsPayload($news, true);
        $news->delete();
        $this->alumniLogAudit($tenantId, $actor, 'alumni_news_deleted', 'alumni_news', $newsId, $old, null);

        return [
            'deleted' => true,
            'news_id' => $newsId,
            'message' => 'News/update deleted successfully.',
        ];
    }

    public function deletionRequests(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniAccount::where('tenant_id', $tenantId)
            ->with(['alumni:id,alumni_id,full_name_en,full_name_bn,photo_url,graduation_year,batch_id', 'alumni.batch:id,name,graduation_year']);

        $status = (string) ($filters['status'] ?? '');
        if ($status !== '' && array_key_exists($status, AlumniAccount::STATUSES)) {
            $query->where('account_status', $status);
        } else {
            $query->where(function ($q) {
                $q->where('account_status', AlumniAccount::STATUS_DELETED)
                    ->orWhereNotNull('deletion_requested_at');
            });
        }
        if (! empty($filters['pending_only']) && filter_var($filters['pending_only'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('account_status', AlumniAccount::STATUS_DELETION_REQUESTED);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('email', 'ilike', "%{$search}%")
                    ->orWhere('mobile', 'ilike', "%{$search}%")
                    ->orWhereHas('alumni', function ($aq) use ($search) {
                        $aq->where('full_name_en', 'ilike', "%{$search}%")
                            ->orWhere('full_name_bn', 'ilike', "%{$search}%")
                            ->orWhere('alumni_id', 'ilike', "%{$search}%");
                    });
            });
        }

        return $query->orderByDesc('deletion_requested_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniAccount $account) => $this->adminAccountPayload($account));
    }

    public function reviewDeletion(string $tenantId, string $accountId, array $data, User $actor): array
    {
        $account = $this->findAccount($tenantId, $accountId);
        if ($account->account_status !== AlumniAccount::STATUS_DELETION_REQUESTED && $account->deletion_requested_at === null) {
            $this->fail('This alumni account has no pending deletion request.', 'status');
        }
        $decision = strtolower(trim((string) ($data['decision'] ?? $data['action'] ?? '')));
        if (! in_array($decision, ['approve', 'approved', 'reject', 'rejected'], true)) {
            $this->fail('Decision must be approve or reject.', 'decision');
        }
        $approve = in_array($decision, ['approve', 'approved'], true);
        $notes = $data['notes'] ?? $data['review_notes'] ?? $data['admin_notes'] ?? null;
        $old = [
            'account_status' => $account->account_status,
            'deletion_requested_at' => $account->deletion_requested_at?->toIso8601String(),
            'deletion_reason' => $account->deletion_reason,
        ];

        if ($approve) {
            $account->forceFill([
                'account_status' => AlumniAccount::STATUS_DELETED,
                'deletion_reviewed_at' => now(),
                'deletion_reviewed_by' => $actor->id,
                'deletion_review_notes' => $notes,
            ])->save();
            $account->tokens()->delete();

            $new = [
                'account_status' => AlumniAccount::STATUS_DELETED,
                'deletion_reviewed_at' => $account->deletion_reviewed_at?->toIso8601String(),
                'deletion_reviewed_by' => $actor->id,
                'deletion_review_notes' => $notes,
            ];
            $this->alumniLogAudit($tenantId, $actor, 'alumni_portal_deletion_approved', 'alumni_account', $account->id, $old, $new);

            return [
                'account' => $this->adminAccountPayload($account->fresh()),
                'decision' => 'approved',
                'message' => 'Account deletion request approved. The alumni portal account has been marked as deleted.',
            ];
        }

        $account->forceFill([
            'account_status' => AlumniAccount::STATUS_ACTIVE,
            'deletion_requested_at' => null,
            'deletion_reason' => null,
            'deletion_reviewed_at' => now(),
            'deletion_reviewed_by' => $actor->id,
            'deletion_review_notes' => $notes,
        ])->save();

        $new = [
            'account_status' => AlumniAccount::STATUS_ACTIVE,
            'deletion_reviewed_at' => $account->deletion_reviewed_at?->toIso8601String(),
            'deletion_reviewed_by' => $actor->id,
            'deletion_review_notes' => $notes,
        ];
        $this->alumniLogAudit($tenantId, $actor, 'alumni_portal_deletion_rejected', 'alumni_account', $account->id, $old, $new);
        $this->notifyPortal(
            $account,
            'Deletion Request Rejected',
            'Your alumni account deletion request was reviewed and rejected. Your account remains active.',
            AlumniPortalNotification::TYPE_ACCOUNT,
            'alumni.account_deletion_rejected',
            ['review_notes' => $notes],
            '/alumni/portal/account/security',
            'alumni_account',
            $account->id
        );

        return [
            'account' => $this->adminAccountPayload($account->fresh()),
            'decision' => 'rejected',
            'message' => 'Account deletion request rejected. The alumni account remains active.',
        ];
    }

    public function adminAccounts(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniAccount::where('tenant_id', $tenantId)
            ->with(['alumni:id,alumni_id,full_name_en,full_name_bn,photo_url,graduation_year,batch_id', 'alumni.batch:id,name,graduation_year']);

        if (! empty($filters['status']) && array_key_exists((string) $filters['status'], AlumniAccount::STATUSES)) {
            $query->where('account_status', $filters['status']);
        }
        if (! empty($filters['two_factor']) && filter_var($filters['two_factor'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('two_factor_enabled', true);
        }
        if (! empty($filters['pending_deletion']) && filter_var($filters['pending_deletion'], FILTER_VALIDATE_BOOLEAN)) {
            $query->where('account_status', AlumniAccount::STATUS_DELETION_REQUESTED);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('email', 'ilike', "%{$search}%")
                    ->orWhere('mobile', 'ilike', "%{$search}%")
                    ->orWhereHas('alumni', function ($aq) use ($search) {
                        $aq->where('full_name_en', 'ilike', "%{$search}%")
                            ->orWhere('full_name_bn', 'ilike', "%{$search}%")
                            ->orWhere('alumni_id', 'ilike', "%{$search}%");
                    });
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniAccount $account) => $this->adminAccountPayload($account));
    }

    public function adminAccountShow(string $tenantId, string $accountId): array
    {
        $account = $this->findAccount($tenantId, $accountId);
        $account->load(['alumni.batch:id,name,graduation_year', 'alumni.contact', 'alumni.professionalProfile']);
        $recentLogins = $this->auth->loginHistory($account, 10);

        return [
            'account' => $this->adminAccountPayload($account),
            'security' => $this->auth->securityOverview($account),
            'recent_logins' => $recentLogins->items(),
            'badges' => AlumniBadge::where('tenant_id', $tenantId)
                ->where('alumni_id', $account->alumni_id)
                ->where('status', AlumniBadge::STATUS_ACTIVE)
                ->orderByDesc('awarded_at')
                ->get()
                ->map(fn (AlumniBadge $badge) => [
                    'id' => $badge->id,
                    'badge_type' => $badge->badge_type,
                    'badge_name' => $badge->badge_name,
                    'badge_description' => $badge->badge_description,
                    'awarded_at' => $badge->awarded_at?->toIso8601String(),
                ])->values()->all(),
        ];
    }

    public function adminResendActivation(string $tenantId, string $accountId, User $actor): array
    {
        $account = $this->findAccount($tenantId, $accountId);
        $result = $this->auth->resendActivation($account, $actor);

        return [
            'account_id' => $account->id,
            'activation' => $result,
            'message' => $result['sent'] ? 'Activation email/OTP sent successfully.' : 'Activation could not be sent.',
        ];
    }

    public function adminDeletionMeta(string $tenantId): array
    {
        $base = AlumniAccount::where('tenant_id', $tenantId);

        return [
            'feature' => 'Alumni Portal Account Administration',
            'account_statuses' => $this->keyOptions(AlumniAccount::STATUSES),
            'login_methods' => $this->keyOptions(AlumniAccount::LOGIN_METHODS),
            'stats' => [
                'total_accounts' => (clone $base)->count(),
                'pending_activation' => (clone $base)->where('account_status', AlumniAccount::STATUS_PENDING_ACTIVATION)->count(),
                'active' => (clone $base)->where('account_status', AlumniAccount::STATUS_ACTIVE)->count(),
                'deactivated' => (clone $base)->where('account_status', AlumniAccount::STATUS_DEACTIVATED)->count(),
                'deletion_requested' => (clone $base)->where('account_status', AlumniAccount::STATUS_DELETION_REQUESTED)->count(),
                'deleted' => (clone $base)->where('account_status', AlumniAccount::STATUS_DELETED)->count(),
                'two_factor_enabled' => (clone $base)->where('two_factor_enabled', true)->count(),
            ],
        ];
    }

    protected function visibleNewsQuery(string $tenantId)
    {
        return AlumniNewsUpdate::where('tenant_id', $tenantId)
            ->where('is_published', true)
            ->where(function ($q) {
                $q->whereNull('published_at')->orWhere('published_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>=', now());
            });
    }

    protected function findVisibleNews(string $tenantId, string $id): AlumniNewsUpdate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $news = $this->visibleNewsQuery($tenantId)->find($id);
        if (! $news) {
            abort(404);
        }

        return $news;
    }

    protected function findNews(string $tenantId, string $id): AlumniNewsUpdate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $news = AlumniNewsUpdate::where('tenant_id', $tenantId)->find($id);
        if (! $news) {
            abort(404);
        }

        return $news;
    }

    protected function findAccount(string $tenantId, string $id): AlumniAccount
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $account = AlumniAccount::where('tenant_id', $tenantId)->find($id);
        if (! $account) {
            abort(404);
        }

        return $account;
    }

    protected function newsPayload(AlumniNewsUpdate $news, bool $admin = false): array
    {
        $isExpired = $news->expires_at !== null && now()->greaterThan($news->expires_at);
        $payload = [
            'id' => $news->id,
            'title' => $news->title,
            'summary' => $news->summary,
            'category' => $news->category,
            'category_label' => AlumniNewsUpdate::CATEGORIES[$news->category] ?? $news->category,
            'cover_image_url' => $news->cover_image_url,
            'link_url' => $news->link_url,
            'is_published' => (bool) $news->is_published,
            'is_pinned' => (bool) $news->is_pinned,
            'published_at' => $news->published_at?->toIso8601String(),
            'expires_at' => $news->expires_at?->toIso8601String(),
            'is_expired' => $isExpired,
            'created_at' => $news->created_at?->toIso8601String(),
            'updated_at' => $news->updated_at?->toIso8601String(),
        ];
        if ($admin) {
            $payload['content'] = $news->content;
            $payload['created_by'] = $news->created_by;
            $payload['updated_by'] = $news->updated_by;
        } else {
            $payload['content'] = $news->content;
        }

        return $payload;
    }

    protected function notificationPayload(AlumniPortalNotification $notification): array
    {
        return [
            'id' => $notification->id,
            'event_key' => $notification->event_key,
            'title' => $notification->title,
            'body' => $notification->body,
            'notification_type' => $notification->notification_type,
            'related_type' => $notification->related_type,
            'related_id' => $notification->related_id,
            'action_url' => $notification->action_url,
            'data' => $notification->data,
            'is_read' => (bool) $notification->is_read,
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }

    protected function adminAccountPayload(AlumniAccount $account): array
    {
        $account->loadMissing(['alumni.batch:id,name,graduation_year']);
        $alumni = $account->alumni;

        return [
            'id' => $account->id,
            'tenant_id' => $account->tenant_id,
            'alumni_id' => $account->alumni_id,
            'email' => $account->email,
            'mobile' => $account->mobile,
            'account_status' => $account->account_status,
            'account_status_label' => AlumniAccount::STATUSES[$account->account_status] ?? $account->account_status,
            'email_verified_at' => $account->email_verified_at?->toIso8601String(),
            'mobile_verified_at' => $account->mobile_verified_at?->toIso8601String(),
            'two_factor_enabled' => (bool) $account->two_factor_enabled,
            'two_factor_method' => $account->two_factor_method,
            'two_factor_method_label' => AlumniAccount::TWO_FACTOR_METHODS[$account->two_factor_method] ?? null,
            'google_linked' => filled($account->google_id),
            'facebook_linked' => filled($account->facebook_id),
            'last_login_at' => $account->last_login_at?->toIso8601String(),
            'last_login_ip' => $account->last_login_ip,
            'last_login_method' => $account->last_login_method,
            'last_login_method_label' => AlumniAccount::LOGIN_METHODS[$account->last_login_method] ?? null,
            'failed_login_count' => (int) $account->failed_login_count,
            'locked_until' => $account->locked_until?->toIso8601String(),
            'activation_sent_at' => $account->activation_sent_at?->toIso8601String(),
            'activated_at' => $account->activated_at?->toIso8601String(),
            'deactivated_at' => $account->deactivated_at?->toIso8601String(),
            'deactivation_reason' => $account->deactivation_reason,
            'deletion_requested_at' => $account->deletion_requested_at?->toIso8601String(),
            'deletion_reason' => $account->deletion_reason,
            'deletion_reviewed_at' => $account->deletion_reviewed_at?->toIso8601String(),
            'deletion_reviewed_by' => $account->deletion_reviewed_by,
            'deletion_review_notes' => $account->deletion_review_notes,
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
            'created_at' => $account->created_at?->toIso8601String(),
            'updated_at' => $account->updated_at?->toIso8601String(),
        ];
    }

    protected function acceptedConnectionIds(Alumni $viewer): array
    {
        $rows = AlumniConnection::where('tenant_id', $viewer->tenant_id)
            ->where('status', AlumniConnection::STATUS_ACCEPTED)
            ->where(function ($q) use ($viewer) {
                $q->where('requester_alumni_id', $viewer->id)->orWhere('addressee_alumni_id', $viewer->id);
            })
            ->get(['requester_alumni_id', 'addressee_alumni_id']);

        $ids = [];
        foreach ($rows as $row) {
            $ids[] = $row->requester_alumni_id === $viewer->id ? $row->addressee_alumni_id : $row->requester_alumni_id;
        }

        return array_values(array_unique($ids));
    }

    protected function newAlumniPayload(Alumni $viewer, array $connectionIds): array
    {
        $rows = Alumni::where('tenant_id', $viewer->tenant_id)
            ->where('id', '!=', $viewer->id)
            ->where('status', '!=', Alumni::STATUS_DECEASED)
            ->with(['batch:id,name,graduation_year', 'professionalProfile', 'locations'])
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();
        $maps = $this->privacy->privacyMapsFor($rows);

        return $rows->map(function (Alumni $record) use ($viewer, $connectionIds, $maps) {
            $map = $maps[$record->id] ?? [];
            $connected = in_array($record->id, $connectionIds, true);
            $can = fn (string $field) => $this->privacy->canViewField($record, $field, $viewer, $connected, false, $map);

            return [
                'id' => $record->id,
                'alumni_code' => $record->alumni_id,
                'full_name_en' => $record->full_name_en,
                'full_name_bn' => $record->full_name_bn,
                'photo_url' => $can('photo') ? $record->photo_url : null,
                'graduation_year' => $record->graduation_year,
                'batch' => $record->batch ? [
                    'id' => $record->batch->id,
                    'name' => $record->batch->name,
                    'graduation_year' => $record->batch->graduation_year,
                ] : null,
                'current_designation' => $can('current_job') ? $record->professionalProfile?->current_designation : null,
                'current_organization' => $can('current_job') ? $record->professionalProfile?->current_organization : null,
                'joined_at' => $record->created_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    protected function birthdayReminders(Alumni $viewer, array $networkIds, array $connectionIds): array
    {
        if ($networkIds === []) {
            return [];
        }
        $today = Carbon::today();
        $dayKeys = [];
        for ($i = 0; $i < 14; $i++) {
            $dayKeys[] = $today->copy()->addDays($i)->format('m-d');
        }
        $placeholders = implode(',', array_fill(0, count($dayKeys), '?'));

        $rows = Alumni::where('tenant_id', $viewer->tenant_id)
            ->whereIn('id', $networkIds)
            ->where('status', '!=', Alumni::STATUS_DECEASED)
            ->whereNotNull('date_of_birth')
            ->whereRaw("TO_CHAR(date_of_birth, 'MM-DD') IN ({$placeholders})", $dayKeys)
            ->with(['batch:id,name,graduation_year', 'professionalProfile', 'locations'])
            ->limit(50)
            ->get();
        if ($rows->isEmpty()) {
            return [];
        }
        $maps = $this->privacy->privacyMapsFor($rows);
        $items = [];
        foreach ($rows as $record) {
            $map = $maps[$record->id] ?? [];
            $connected = in_array($record->id, $connectionIds, true);
            if (! $this->privacy->canViewField($record, 'date_of_birth', $viewer, $connected, false, $map)) {
                continue;
            }
            $dob = $record->date_of_birth;
            if (! $dob) {
                continue;
            }
            $next = Carbon::create($today->year, $dob->month, $dob->day)->startOfDay();
            if ($next->lt($today)) {
                $next->addYear();
            }
            $daysUntil = (int) $today->diffInDays($next);
            if ($daysUntil < 0 || $daysUntil > 13) {
                continue;
            }
            $canPhoto = $this->privacy->canViewField($record, 'photo', $viewer, $connected, false, $map);
            $items[] = [
                'id' => $record->id,
                'alumni_code' => $record->alumni_id,
                'full_name_en' => $record->full_name_en,
                'full_name_bn' => $record->full_name_bn,
                'photo_url' => $canPhoto ? $record->photo_url : null,
                'batch' => $record->batch ? [
                    'id' => $record->batch->id,
                    'name' => $record->batch->name,
                    'graduation_year' => $record->batch->graduation_year,
                ] : null,
                'date_of_birth' => $dob->toDateString(),
                'birthday_date' => $next->toDateString(),
                'days_until' => $daysUntil,
                'is_today' => $daysUntil === 0,
                'relation' => in_array($record->id, $connectionIds, true) ? 'connection' : 'batch',
                'sort_key' => $daysUntil * 100000 + strlen((string) $record->full_name_en),
            ];
        }
        usort($items, fn ($a, $b) => $a['sort_key'] <=> $b['sort_key']);
        foreach ($items as &$item) {
            unset($item['sort_key']);
        }
        unset($item);

        return array_slice($items, 0, 15);
    }

    protected function jobOpportunities(string $tenantId): array
    {
        try {
            if (! Schema::hasTable('job_posts')) {
                return [];
            }
            $query = DB::table('job_posts')->where('tenant_id', $tenantId);
            if (Schema::hasColumn('job_posts', 'is_active')) {
                $query->where('is_active', true);
            }
            if (Schema::hasColumn('job_posts', 'application_deadline')) {
                $query->where(function ($q) {
                    $q->whereNull('application_deadline')->orWhere('application_deadline', '>=', now()->toDateString());
                });
            }
            if (Schema::hasColumn('job_posts', 'created_at')) {
                $query->orderByDesc('created_at');
            }
            $rows = $query->limit(5)->get();

            return $rows->map(function ($row) {
                $r = (array) $row;

                return [
                    'id' => $r['id'] ?? null,
                    'job_title' => $r['job_title'] ?? null,
                    'job_type' => $r['job_type'] ?? null,
                    'department_id' => $r['department_id'] ?? null,
                    'vacancies' => $r['vacancies'] ?? null,
                    'location' => $r['location'] ?? null,
                    'salary_min' => $r['salary_min'] ?? null,
                    'salary_max' => $r['salary_max'] ?? null,
                    'application_deadline' => $r['application_deadline'] ?? null,
                    'created_at' => isset($r['created_at']) ? (string) $r['created_at'] : null,
                ];
            })->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    protected function donationCampaigns(string $tenantId): array
    {
        try {
            if (! Schema::hasTable('alumni_donation_campaigns')) {
                return [];
            }
            $rows = DB::table('alumni_donation_campaigns')
                ->where('tenant_id', $tenantId)
                ->orderByDesc('created_at')
                ->limit(5)
                ->get();

            return $rows->map(function ($row) {
                $r = (array) $row;

                return [
                    'id' => $r['id'] ?? null,
                    'title' => $r['title'] ?? ($r['name'] ?? null),
                    'campaign_type' => $r['campaign_type'] ?? null,
                    'description' => $r['description'] ?? null,
                    'target_amount' => $r['target_amount'] ?? null,
                    'raised_amount' => $r['raised_amount'] ?? ($r['collected_amount'] ?? null),
                    'start_date' => $r['start_date'] ?? null,
                    'end_date' => $r['end_date'] ?? null,
                    'status' => $r['status'] ?? null,
                    'cover_image_url' => $r['cover_image_url'] ?? null,
                ];
            })->values()->all();
        } catch (\Throwable) {
            return [];
        }
    }

    protected function greeting(): string
    {
        $hour = (int) now()->format('H');

        if ($hour < 12) {
            return 'Good morning';
        }
        if ($hour < 17) {
            return 'Good afternoon';
        }

        return 'Good evening';
    }
}
