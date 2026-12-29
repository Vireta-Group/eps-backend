<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniContact;
use App\Models\AlumniNewsletter;
use App\Models\AlumniNewsletterArticle;
use App\Models\AlumniNewsletterEvent;
use App\Models\AlumniNewsletterRecipient;
use App\Models\AlumniNewsletterShare;
use App\Models\AlumniNewsletterSubscription;
use App\Models\AlumniPortalNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AlumniNewsletterService
{
    use AlumniHelpers;

    public function meta(): array
    {
        return [
            'frequencies' => $this->keyOptions(AlumniNewsletter::FREQUENCIES),
            'statuses' => $this->keyOptions(AlumniNewsletter::STATUSES),
            'sections' => $this->keyOptions(AlumniNewsletter::SECTIONS),
            'social_platforms' => AlumniNewsletterShare::PLATFORMS,
            'recipient_statuses' => $this->keyOptions(AlumniNewsletterRecipient::STATUSES),
            'event_types' => $this->keyOptions(AlumniNewsletterEvent::TYPES),
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniNewsletter::where('tenant_id', $tenantId);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['frequency'])) {
            $query->where('frequency', $filters['frequency']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('summary', 'ilike', '%'.$search.'%')
                    ->orWhere('edition_label', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniNewsletter $newsletter) => $this->newsletterPayload($newsletter, true, false));
    }

    public function publicArchive(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniNewsletter::where('tenant_id', $tenantId)
            ->where('status', AlumniNewsletter::STATUS_PUBLISHED);
        if (! empty($filters['frequency'])) {
            $query->where('frequency', $filters['frequency']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('summary', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniNewsletter $newsletter) => $this->newsletterPayload($newsletter, false, false));
    }

    public function store(string $tenantId, array $data, User $actor): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $this->fail('Newsletter title is required.', 'title');
        }
        if (mb_strlen($title) > 200) {
            $this->fail('Newsletter title must not exceed 200 characters.', 'title');
        }
        $frequency = (string) ($data['frequency'] ?? AlumniNewsletter::FREQUENCY_MONTHLY);
        if (! isset(AlumniNewsletter::FREQUENCIES[$frequency])) {
            $this->fail('Newsletter frequency must be monthly, quarterly or special occasion.', 'frequency');
        }
        $status = (string) ($data['status'] ?? AlumniNewsletter::STATUS_DRAFT);
        if (! isset(AlumniNewsletter::STATUSES[$status])) {
            $this->fail('Newsletter status is invalid.', 'status');
        }

        $newsletter = AlumniNewsletter::create([
            'tenant_id' => $tenantId,
            'title' => $title,
            'slug' => $this->uniqueSlug($tenantId, $title),
            'edition_label' => $data['edition_label'] ?? null,
            'issue_number' => isset($data['issue_number']) && $data['issue_number'] !== '' ? (int) $data['issue_number'] : null,
            'frequency' => $frequency,
            'school_news' => $data['school_news'] ?? null,
            'success_stories' => $data['success_stories'] ?? null,
            'upcoming_events' => $data['upcoming_events'] ?? null,
            'new_initiatives' => $data['new_initiatives'] ?? null,
            'donation_updates' => $data['donation_updates'] ?? null,
            'job_opportunities' => $data['job_opportunities'] ?? null,
            'featured_alumni' => $data['featured_alumni'] ?? null,
            'batch_spotlight' => $data['batch_spotlight'] ?? null,
            'nostalgia_section' => $data['nostalgia_section'] ?? null,
            'subject' => $data['subject'] ?? null,
            'summary' => $data['summary'] ?? null,
            'status' => $status,
            'scheduled_at' => ! empty($data['scheduled_at']) ? Carbon::parse($data['scheduled_at']) : null,
            'published_at' => $status === AlumniNewsletter::STATUS_PUBLISHED ? now() : null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
            'metadata' => is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_newsletter_created', 'alumni_newsletter', $newsletter->id, null, [
            'title' => $newsletter->title,
            'frequency' => $newsletter->frequency,
            'status' => $newsletter->status,
        ]);

        return $this->show($tenantId, $newsletter->id);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $newsletter = $this->findNewsletter($tenantId, $id);
        $old = $newsletter->only(['title', 'frequency', 'status', 'edition_label', 'issue_number', 'scheduled_at']);

        $attributes = [];
        $fields = [
            'title', 'edition_label', 'summary', 'subject', 'school_news', 'success_stories',
            'upcoming_events', 'new_initiatives', 'donation_updates', 'job_opportunities',
            'featured_alumni', 'batch_spotlight', 'nostalgia_section',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '' || mb_strlen($title) > 200) {
                $this->fail('Newsletter title must be between 1 and 200 characters.', 'title');
            }
            $attributes['title'] = $title;
        }
        if (array_key_exists('frequency', $data)) {
            if (! isset(AlumniNewsletter::FREQUENCIES[(string) $data['frequency']])) {
                $this->fail('Newsletter frequency must be monthly, quarterly or special occasion.', 'frequency');
            }
            $attributes['frequency'] = (string) $data['frequency'];
        }
        if (array_key_exists('status', $data)) {
            if (! isset(AlumniNewsletter::STATUSES[(string) $data['status']])) {
                $this->fail('Newsletter status is invalid.', 'status');
            }
            $attributes['status'] = (string) $data['status'];
            if ($attributes['status'] === AlumniNewsletter::STATUS_PUBLISHED && ! $newsletter->published_at) {
                $attributes['published_at'] = now();
            }
        }
        if (array_key_exists('issue_number', $data)) {
            $attributes['issue_number'] = $data['issue_number'] !== null && $data['issue_number'] !== '' ? (int) $data['issue_number'] : null;
        }
        if (array_key_exists('scheduled_at', $data)) {
            $attributes['scheduled_at'] = ! empty($data['scheduled_at']) ? Carbon::parse($data['scheduled_at']) : null;
        }
        if (array_key_exists('metadata', $data)) {
            $attributes['metadata'] = is_array($data['metadata']) ? $data['metadata'] : null;
        }
        $attributes['updated_by'] = $actor->id;
        $newsletter->update($attributes);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_newsletter_updated', 'alumni_newsletter', $newsletter->id, $old, $newsletter->fresh()->only(['title', 'frequency', 'status', 'edition_label', 'issue_number', 'scheduled_at']));

        return $this->show($tenantId, $newsletter->id);
    }

    public function delete(string $tenantId, string $id, User $actor): array
    {
        $newsletter = $this->findNewsletter($tenantId, $id);
        $old = ['title' => $newsletter->title, 'slug' => $newsletter->slug, 'status' => $newsletter->status];
        $newsletter->delete();

        $this->alumniLogAudit($tenantId, $actor, 'alumni_newsletter_deleted', 'alumni_newsletter', $id, $old, null);

        return ['deleted' => true, 'id' => $id];
    }

    public function show(string $tenantId, string $id): array
    {
        $newsletter = $this->findNewsletter($tenantId, $id);
        $newsletter->load(['articles' => fn ($q) => $q->orderBy('position')->orderBy('created_at')]);

        return $this->newsletterPayload($newsletter, true, true);
    }

    public function publicShow(string $tenantId, string $identifier): array
    {
        $newsletter = $this->findPublicNewsletter($tenantId, $identifier);
        $newsletter->load(['articles' => fn ($q) => $q->orderBy('position')->orderBy('created_at')]);

        return $this->newsletterPayload($newsletter, false, true);
    }

    public function articles(string $tenantId, string $newsletterId): array
    {
        $newsletter = $this->findNewsletter($tenantId, $newsletterId);

        return AlumniNewsletterArticle::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletter->id)
            ->orderBy('position')
            ->orderBy('created_at')
            ->get()
            ->map(fn (AlumniNewsletterArticle $article) => $this->articlePayload($article))
            ->values()
            ->all();
    }

    public function storeArticle(string $tenantId, string $newsletterId, array $data, User $actor): array
    {
        $newsletter = $this->findNewsletter($tenantId, $newsletterId);
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $this->fail('Article title is required.', 'title');
        }
        $section = (string) ($data['section'] ?? '');
        if (! isset(AlumniNewsletter::SECTIONS[$section])) {
            $this->fail('Article section is invalid.', 'section');
        }
        $article = AlumniNewsletterArticle::create([
            'tenant_id' => $tenantId,
            'newsletter_id' => $newsletter->id,
            'title' => $title,
            'slug' => $this->uniqueArticleSlug($newsletter->id, $title),
            'section' => $section,
            'excerpt' => $data['excerpt'] ?? null,
            'body' => $data['body'] ?? null,
            'image_url' => $data['image_url'] ?? null,
            'link_url' => $data['link_url'] ?? null,
            'position' => isset($data['position']) ? (int) $data['position'] : 0,
            'is_featured' => $this->boolValue($data['is_featured'] ?? false),
        ]);
        $newsletter->update(['updated_by' => $actor->id]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_newsletter_article_added', 'alumni_newsletter_article', $article->id, null, [
            'newsletter_id' => $newsletter->id,
            'title' => $article->title,
            'section' => $article->section,
        ]);

        return $this->articlePayload($article);
    }

    public function updateArticle(string $tenantId, string $newsletterId, string $articleId, array $data, User $actor): array
    {
        $newsletter = $this->findNewsletter($tenantId, $newsletterId);
        $article = $this->findArticle($tenantId, $newsletter->id, $articleId);
        $old = $article->only(['title', 'section', 'position', 'is_featured']);

        $attributes = [];
        foreach (['title', 'excerpt', 'body', 'image_url', 'link_url'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '') {
                $this->fail('Article title is required.', 'title');
            }
            $attributes['title'] = $title;
        }
        if (array_key_exists('section', $data)) {
            if (! isset(AlumniNewsletter::SECTIONS[(string) $data['section']])) {
                $this->fail('Article section is invalid.', 'section');
            }
            $attributes['section'] = (string) $data['section'];
        }
        if (array_key_exists('position', $data)) {
            $attributes['position'] = (int) $data['position'];
        }
        if (array_key_exists('is_featured', $data)) {
            $attributes['is_featured'] = $this->boolValue($data['is_featured']);
        }
        $article->update($attributes);
        $newsletter->update(['updated_by' => $actor->id]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_newsletter_article_updated', 'alumni_newsletter_article', $article->id, $old, $article->fresh()->only(['title', 'section', 'position', 'is_featured']));

        return $this->articlePayload($article->fresh());
    }

    public function deleteArticle(string $tenantId, string $newsletterId, string $articleId, User $actor): array
    {
        $newsletter = $this->findNewsletter($tenantId, $newsletterId);
        $article = $this->findArticle($tenantId, $newsletter->id, $articleId);
        $old = $this->articlePayload($article);
        $article->delete();

        $this->alumniLogAudit($tenantId, $actor, 'alumni_newsletter_article_deleted', 'alumni_newsletter_article', $articleId, $old, null);

        return ['deleted' => true, 'id' => $articleId];
    }

    /**
     * Distribute the newsletter to all active alumni with email or portal account.
     * Recipient creation and notification dispatch are chunked for large batches.
     */
    public function send(string $tenantId, string $newsletterId, User $actor): array
    {
        $newsletter = $this->findNewsletter($tenantId, $newsletterId);
        if ($newsletter->sent_at !== null) {
            $this->fail('This newsletter has already been sent.', 'status');
        }
        $tenant = Tenant::find($tenantId);
        $schoolName = $tenant?->name_en ?: ($tenant?->name ?: config('app.name'));
        $newsletterUrl = $this->newsletterUrl($newsletter);
        $unsubscribedEmails = AlumniNewsletterSubscription::where('tenant_id', $tenantId)
            ->where('is_subscribed', false)
            ->pluck('email')
            ->map(fn ($email) => strtolower((string) $email))
            ->all();
        $unsubscribedLookup = array_fill_keys($unsubscribedEmails, true);

        $recipientCount = 0;
        $skippedCount = 0;
        Alumni::where('tenant_id', $tenantId)
            ->where('status', '!=', Alumni::STATUS_DECEASED)
            ->orderBy('id')
            ->chunkById(100, function ($alumniList) use ($tenantId, $newsletter, $unsubscribedLookup, &$recipientCount, &$skippedCount) {
                foreach ($alumniList as $alumni) {
                    $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
                    $email = $contact?->email_personal ?: $contact?->email_professional;
                    $email = $email ? strtolower(trim($email)) : null;
                    $account = AlumniAccount::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
                    if (! $email && ! $account) {
                        continue;
                    }
                    $existing = $email
                        ? AlumniNewsletterRecipient::where('tenant_id', $tenantId)->where('newsletter_id', $newsletter->id)->where('email', $email)->first()
                        : AlumniNewsletterRecipient::where('tenant_id', $tenantId)->where('newsletter_id', $newsletter->id)->where('alumni_id', $alumni->id)->first();
                    if ($existing) {
                        continue;
                    }
                    $unsubscribed = $email && isset($unsubscribedLookup[$email]);
                    AlumniNewsletterRecipient::create([
                        'tenant_id' => $tenantId,
                        'newsletter_id' => $newsletter->id,
                        'alumni_id' => $alumni->id,
                        'account_id' => $account?->id,
                        'name' => $alumni->full_name_en ?: ($alumni->full_name_bn ?: $account?->email),
                        'email' => $email,
                        'status' => $unsubscribed ? AlumniNewsletterRecipient::STATUS_SKIPPED : AlumniNewsletterRecipient::STATUS_PENDING,
                        'unsubscribed_at' => $unsubscribed ? now() : null,
                        'tracking_token' => Str::random(40),
                    ]);
                    $recipientCount++;
                    if ($unsubscribed) {
                        $skippedCount++;
                    }
                }
            });

        $sentCount = 0;
        $failedCount = 0;
        $variablesBase = [
            'school_name' => $schoolName,
            'date' => now()->toDateString(),
            'subject' => (string) ($newsletter->subject ?: $newsletter->title),
            'message' => (string) ($newsletter->summary ?: $newsletter->title),
            'newsletter_title' => $newsletter->title,
            'newsletter_summary' => (string) ($newsletter->summary ?: Str::limit((string) ($newsletter->school_news ?: ''), 200, '...')),
            'newsletter_frequency' => AlumniNewsletter::FREQUENCIES[$newsletter->frequency] ?? $newsletter->frequency,
            'newsletter_url' => $newsletterUrl,
            'newsletter_edition' => (string) ($newsletter->edition_label ?: ($newsletter->issue_number ? 'Issue #'.$newsletter->issue_number : '')),
        ];

        AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletter->id)
            ->whereIn('status', [AlumniNewsletterRecipient::STATUS_PENDING, AlumniNewsletterRecipient::STATUS_FAILED])
            ->orderBy('id')
            ->chunkById(100, function ($recipients) use ($tenantId, $newsletter, $variablesBase, $schoolName, $newsletterUrl, &$sentCount, &$failedCount) {
                foreach ($recipients as $recipient) {
                    $result = $this->dispatchNewsletterRecipient($recipient, $newsletter, $variablesBase, $schoolName, $newsletterUrl);
                    if ($result === AlumniNewsletterRecipient::STATUS_SENT) {
                        $sentCount++;
                    } else {
                        $failedCount++;
                    }
                }
            });

        $newsletter->update([
            'status' => AlumniNewsletter::STATUS_PUBLISHED,
            'published_at' => $newsletter->published_at ?? now(),
            'sent_at' => now(),
            'updated_by' => $actor->id,
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_newsletter_sent', 'alumni_newsletter', $newsletter->id, null, [
            'newsletter_title' => $newsletter->title,
            'recipient_count' => $recipientCount,
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'skipped_count' => $skippedCount,
        ]);

        return [
            'newsletter' => $this->show($tenantId, $newsletter->id),
            'recipient_count' => $recipientCount,
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'skipped_count' => $skippedCount,
        ];
    }

    public function recipients(string $tenantId, string $newsletterId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $newsletter = $this->findNewsletter($tenantId, $newsletterId);
        $query = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletter->id);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'ilike', '%'.$search.'%')
                    ->orWhere('email', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniNewsletterRecipient $recipient) => $this->recipientPayload($recipient));
    }

    public function analyticsOverview(string $tenantId): array
    {
        $sent = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where('status', AlumniNewsletterRecipient::STATUS_SENT)
            ->count();
        $opened = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->whereNotNull('opened_at')
            ->count();
        $clicked = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where('click_count', '>', 0)
            ->count();
        $unsubscribed = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where(function ($q) {
                $q->where('status', AlumniNewsletterRecipient::STATUS_UNSUBSCRIBED)
                    ->orWhereNotNull('unsubscribed_at');
            })
            ->count();
        $newsletterCount = AlumniNewsletter::where('tenant_id', $tenantId)->count();
        $publishedCount = AlumniNewsletter::where('tenant_id', $tenantId)
            ->where('status', AlumniNewsletter::STATUS_PUBLISHED)
            ->count();

        $mostRead = AlumniNewsletterArticle::where('tenant_id', $tenantId)
            ->orderByDesc('view_count')
            ->orderByDesc('click_count')
            ->limit(10)
            ->get()
            ->map(fn (AlumniNewsletterArticle $article) => $this->articlePayload($article))
            ->values()
            ->all();

        $eventRows = AlumniNewsletterEvent::where('tenant_id', $tenantId)
            ->selectRaw("TO_CHAR(created_at, 'YYYY-MM') as month, event_type, COUNT(*) as total")
            ->groupByRaw("TO_CHAR(created_at, 'YYYY-MM'), event_type")
            ->orderBy('month')
            ->get();
        $trendMap = [];
        foreach ($eventRows as $row) {
            $trendMap[$row->month][$row->event_type] = (int) $row->total;
        }
        ksort($trendMap);
        $engagementTrend = [];
        foreach ($trendMap as $month => $counts) {
            $engagementTrend[] = [
                'month' => $month,
                'opens' => (int) ($counts['open'] ?? 0),
                'clicks' => (int) ($counts['click'] ?? 0),
                'views' => (int) ($counts['view'] ?? 0),
                'shares' => (int) ($counts['share'] ?? 0),
                'unsubscribes' => (int) ($counts['unsubscribe'] ?? 0),
            ];
        }

        return [
            'newsletters_total' => $newsletterCount,
            'newsletters_published' => $publishedCount,
            'total_sent' => $sent,
            'unique_opens' => $opened,
            'unique_clicks' => $clicked,
            'open_rate' => $sent > 0 ? round($opened / $sent * 100, 2) : 0.0,
            'click_rate' => $sent > 0 ? round($clicked / $sent * 100, 2) : 0.0,
            'unsubscribe_count' => $unsubscribed,
            'most_read_articles' => $mostRead,
            'engagement_trend' => $engagementTrend,
        ];
    }

    public function newsletterAnalytics(string $tenantId, string $newsletterId): array
    {
        $newsletter = $this->findNewsletter($tenantId, $newsletterId);
        $recipients = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletter->id);
        $total = (clone $recipients)->count();
        $sent = (clone $recipients)->where('status', AlumniNewsletterRecipient::STATUS_SENT)->count();
        $opened = (clone $recipients)->whereNotNull('opened_at')->count();
        $clicked = (clone $recipients)->where('click_count', '>', 0)->count();
        $unsubscribed = (clone $recipients)->where(function ($q) {
            $q->where('status', AlumniNewsletterRecipient::STATUS_UNSUBSCRIBED)->orWhereNotNull('unsubscribed_at');
        })->count();
        $openEvents = AlumniNewsletterEvent::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletter->id)
            ->where('event_type', AlumniNewsletterEvent::TYPE_OPEN)
            ->count();
        $clickEvents = AlumniNewsletterEvent::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletter->id)
            ->where('event_type', AlumniNewsletterEvent::TYPE_CLICK)
            ->count();
        $shares = AlumniNewsletterShare::where('tenant_id', $tenantId)->where('newsletter_id', $newsletter->id)->count();
        $articles = AlumniNewsletterArticle::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletter->id)
            ->orderByDesc('view_count')
            ->orderByDesc('click_count')
            ->get()
            ->map(fn (AlumniNewsletterArticle $article) => $this->articlePayload($article))
            ->values()
            ->all();

        return [
            'newsletter' => $this->newsletterPayload($newsletter, true, false),
            'total_recipients' => $total,
            'sent_count' => $sent,
            'unique_opens' => $opened,
            'unique_clicks' => $clicked,
            'open_count' => $openEvents,
            'click_count' => $clickEvents,
            'open_rate' => $sent > 0 ? round($opened / $sent * 100, 2) : 0.0,
            'click_rate' => $sent > 0 ? round($clicked / $sent * 100, 2) : 0.0,
            'unsubscribe_count' => $unsubscribed,
            'share_count' => $shares,
            'most_read_articles' => $articles,
        ];
    }

    public function trackOpen(string $tenantId, string $newsletterId, array $data): array
    {
        $newsletter = $this->findPublicNewsletter($tenantId, $newsletterId);
        $token = trim((string) ($data['token'] ?? ''));
        if ($token === '') {
            $this->fail('Tracking token is required.', 'token');
        }
        $recipient = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletter->id)
            ->where('tracking_token', $token)
            ->first();
        if (! $recipient) {
            $this->fail('Tracking token is invalid.', 'token');
        }
        if ($recipient->opened_at === null) {
            $recipient->opened_at = now();
        }
        $recipient->open_count = (int) $recipient->open_count + 1;
        $recipient->save();

        AlumniNewsletterEvent::create([
            'tenant_id' => $tenantId,
            'newsletter_id' => $newsletter->id,
            'recipient_id' => $recipient->id,
            'alumni_id' => $recipient->alumni_id,
            'account_id' => $recipient->account_id,
            'event_type' => AlumniNewsletterEvent::TYPE_OPEN,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);

        return ['tracked' => true, 'recipient_id' => $recipient->id, 'open_count' => $recipient->open_count];
    }

    public function trackClick(string $tenantId, string $newsletterId, array $data): array
    {
        $newsletter = $this->findPublicNewsletter($tenantId, $newsletterId);
        $token = trim((string) ($data['token'] ?? ''));
        if ($token === '') {
            $this->fail('Tracking token is required.', 'token');
        }
        $recipient = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletter->id)
            ->where('tracking_token', $token)
            ->first();
        if (! $recipient) {
            $this->fail('Tracking token is invalid.', 'token');
        }
        $article = null;
        if (! empty($data['article_id'])) {
            $article = $this->findArticle($tenantId, $newsletter->id, (string) $data['article_id']);
            $article->increment('click_count');
        }
        $recipient->increment('click_count');

        AlumniNewsletterEvent::create([
            'tenant_id' => $tenantId,
            'newsletter_id' => $newsletter->id,
            'article_id' => $article?->id,
            'recipient_id' => $recipient->id,
            'alumni_id' => $recipient->alumni_id,
            'account_id' => $recipient->account_id,
            'event_type' => AlumniNewsletterEvent::TYPE_CLICK,
            'target_url' => $data['target_url'] ?? null,
            'platform' => $data['platform'] ?? null,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);

        return [
            'tracked' => true,
            'recipient_id' => $recipient->id,
            'article_id' => $article?->id,
            'click_count' => (int) $recipient->fresh()->click_count,
        ];
    }

    public function unsubscribe(string $tenantId, array $data): array
    {
        $token = trim((string) ($data['token'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $newsletterId = ! empty($data['newsletter_id']) ? (string) $data['newsletter_id'] : null;
        $reason = isset($data['reason']) && trim((string) $data['reason']) !== '' ? trim((string) $data['reason']) : null;

        $recipient = null;
        if ($token !== '') {
            $query = AlumniNewsletterRecipient::where('tenant_id', $tenantId)->where('tracking_token', $token);
            if ($newsletterId) {
                $query->where('newsletter_id', $newsletterId);
            }
            $recipient = $query->first();
            if ($recipient) {
                $email = $email ?: strtolower((string) $recipient->email);
            }
        }
        if (! $email) {
            $this->fail('Email address or unsubscribe token is required.', 'email');
        }
        if (! $recipient) {
            $recipient = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->orderByDesc('created_at')
                ->first();
        }

        $alumniId = $recipient?->alumni_id;
        $accountId = $recipient?->account_id;
        $now = now();

        AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->update([
                'status' => AlumniNewsletterRecipient::STATUS_UNSUBSCRIBED,
                'unsubscribed_at' => $now,
                'updated_at' => $now,
            ]);

        $subscription = AlumniNewsletterSubscription::where('tenant_id', $tenantId)
            ->where('email', $email)
            ->first();
        if ($subscription) {
            $subscription->update([
                'is_subscribed' => false,
                'unsubscribed_at' => $now,
                'unsubscribe_reason' => $reason,
                'alumni_id' => $subscription->alumni_id ?: $alumniId,
                'account_id' => $subscription->account_id ?: $accountId,
            ]);
        } else {
            $subscription = AlumniNewsletterSubscription::create([
                'tenant_id' => $tenantId,
                'alumni_id' => $alumniId,
                'account_id' => $accountId,
                'email' => $email,
                'is_subscribed' => false,
                'unsubscribed_at' => $now,
                'unsubscribe_reason' => $reason,
            ]);
        }

        if ($recipient && $recipient->newsletter_id) {
            AlumniNewsletterEvent::create([
                'tenant_id' => $tenantId,
                'newsletter_id' => $recipient->newsletter_id,
                'recipient_id' => $recipient->id,
                'alumni_id' => $recipient->alumni_id,
                'account_id' => $recipient->account_id,
                'event_type' => AlumniNewsletterEvent::TYPE_UNSUBSCRIBE,
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
                'metadata' => ['reason' => $reason],
            ]);
        }

        $old = ['is_subscribed' => true];
        $new = ['email' => $email, 'is_subscribed' => false, 'reason' => $reason];
        $this->alumniLogAudit($tenantId, null, 'alumni_newsletter_unsubscribed', 'alumni_newsletter_subscription', $subscription->id, $old, $new);

        return [
            'unsubscribed' => true,
            'email' => $email,
            'subscription' => $this->subscriptionPayload($subscription),
        ];
    }

    public function shareLinks(AlumniNewsletter $newsletter, ?string $message = null): array
    {
        $url = $this->newsletterUrl($newsletter);
        $text = $message !== null && trim($message) !== ''
            ? trim($message)
            : ($newsletter->summary ?: 'Read our alumni newsletter: '.$newsletter->title);
        $encodedUrl = rawurlencode($url);
        $encodedText = rawurlencode($text);

        return [
            'newsletter_url' => $url,
            'message' => $text,
            'platforms' => [
                'facebook' => 'https://www.facebook.com/sharer/sharer.php?u='.$encodedUrl.'&quote='.$encodedText,
                'twitter' => 'https://twitter.com/intent/tweet?url='.$encodedUrl.'&text='.$encodedText,
                'linkedin' => 'https://www.linkedin.com/sharing/share-offsite/?url='.$encodedUrl,
                'whatsapp' => 'https://wa.me/?text='.rawurlencode($text.' '.$url),
            ],
        ];
    }

    public function share(string $tenantId, string $newsletterId, array $data, User|AlumniAccount|null $actor = null): array
    {
        $newsletter = $this->findPublicNewsletter($tenantId, $newsletterId);
        $platform = strtolower(trim((string) ($data['platform'] ?? '')));
        if (! in_array($platform, AlumniNewsletterShare::PLATFORMS, true)) {
            $this->fail('Share platform must be facebook, twitter, linkedin or whatsapp.', 'platform');
        }
        $links = $this->shareLinks($newsletter, isset($data['message']) ? (string) $data['message'] : null);
        $share = AlumniNewsletterShare::create([
            'tenant_id' => $tenantId,
            'newsletter_id' => $newsletter->id,
            'platform' => $platform,
            'shared_by_alumni_id' => $actor instanceof AlumniAccount ? $actor->alumni_id : null,
            'shared_by_account_id' => $actor instanceof AlumniAccount ? $actor->id : null,
            'shared_by_user_id' => $actor instanceof User ? $actor->id : null,
            'ip_address' => request()?->ip(),
        ]);

        AlumniNewsletterEvent::create([
            'tenant_id' => $tenantId,
            'newsletter_id' => $newsletter->id,
            'alumni_id' => $actor instanceof AlumniAccount ? $actor->alumni_id : null,
            'account_id' => $actor instanceof AlumniAccount ? $actor->id : null,
            'event_type' => AlumniNewsletterEvent::TYPE_SHARE,
            'platform' => $platform,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_newsletter_shared', 'alumni_newsletter_share', $share->id, null, [
            'newsletter_id' => $newsletter->id,
            'platform' => $platform,
        ]);

        return [
            'share' => [
                'id' => $share->id,
                'platform' => $share->platform,
                'share_url' => $links['platforms'][$platform] ?? null,
                'created_at' => $share->created_at?->toIso8601String(),
            ],
            'platforms' => $links['platforms'],
            'newsletter_url' => $links['newsletter_url'],
            'message' => $links['message'],
            'share_count' => AlumniNewsletterShare::where('tenant_id', $tenantId)->where('newsletter_id', $newsletter->id)->count(),
        ];
    }

    public function subscriptions(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniNewsletterSubscription::where('tenant_id', $tenantId);
        if (isset($filters['is_subscribed']) && $filters['is_subscribed'] !== '') {
            $query->where('is_subscribed', $this->boolValue($filters['is_subscribed']));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where('email', 'ilike', '%'.$search.'%');
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniNewsletterSubscription $subscription) => $this->subscriptionPayload($subscription));
    }

    public function preferences(AlumniAccount $account): array
    {
        $email = $this->accountEmail($account);
        if (! $email) {
            $this->fail('No email address is linked with your alumni account.', 'email');
        }
        $subscription = AlumniNewsletterSubscription::where('tenant_id', $account->tenant_id)
            ->where('email', $email)
            ->first();

        return [
            'email' => $email,
            'is_subscribed' => $subscription ? (bool) $subscription->is_subscribed : true,
            'unsubscribed_at' => $subscription?->unsubscribed_at?->toIso8601String(),
            'unsubscribe_reason' => $subscription?->unsubscribe_reason,
            'subscription' => $subscription ? $this->subscriptionPayload($subscription) : null,
            'frequencies' => $this->keyOptions(AlumniNewsletter::FREQUENCIES),
        ];
    }

    public function updatePreferences(AlumniAccount $account, array $data): array
    {
        $email = $this->accountEmail($account);
        if (! $email) {
            $this->fail('No email address is linked with your alumni account.', 'email');
        }
        if (! array_key_exists('is_subscribed', $data)) {
            $this->fail('Subscription preference is required.', 'is_subscribed');
        }
        $isSubscribed = $this->boolValue($data['is_subscribed']);
        $reason = isset($data['reason']) && trim((string) $data['reason']) !== '' ? trim((string) $data['reason']) : null;
        $subscription = AlumniNewsletterSubscription::where('tenant_id', $account->tenant_id)
            ->where('email', $email)
            ->first();
        $old = ['is_subscribed' => $subscription ? (bool) $subscription->is_subscribed : true];
        $attributes = [
            'alumni_id' => $account->alumni_id,
            'account_id' => $account->id,
            'is_subscribed' => $isSubscribed,
            'unsubscribed_at' => $isSubscribed ? null : now(),
            'unsubscribe_reason' => $isSubscribed ? null : $reason,
        ];
        if ($subscription) {
            $subscription->update($attributes);
        } else {
            $subscription = AlumniNewsletterSubscription::create($attributes + [
                'tenant_id' => $account->tenant_id,
                'email' => $email,
            ]);
        }

        if (! $isSubscribed) {
            AlumniNewsletterRecipient::where('tenant_id', $account->tenant_id)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->update(['status' => AlumniNewsletterRecipient::STATUS_UNSUBSCRIBED, 'unsubscribed_at' => now(), 'updated_at' => now()]);
        }

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_newsletter_subscription_updated', 'alumni_newsletter_subscription', $subscription->id, $old, ['email' => $email, 'is_subscribed' => $isSubscribed]);

        return $this->preferences($account);
    }

    public function findNewsletter(string $tenantId, string $id): AlumniNewsletter
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $newsletter = AlumniNewsletter::where('tenant_id', $tenantId)->find($id);
        if (! $newsletter) {
            abort(404);
        }

        return $newsletter;
    }

    public function findPublicNewsletter(string $tenantId, string $identifier): AlumniNewsletter
    {
        $query = AlumniNewsletter::where('tenant_id', $tenantId)
            ->where('status', AlumniNewsletter::STATUS_PUBLISHED);
        if (Str::isUuid($identifier)) {
            $newsletter = (clone $query)->where('id', $identifier)->first();
        } else {
            $newsletter = (clone $query)->where('slug', $identifier)->first();
        }
        if (! $newsletter) {
            abort(404);
        }

        return $newsletter;
    }

    public function findArticle(string $tenantId, string $newsletterId, string $articleId): AlumniNewsletterArticle
    {
        if (! Str::isUuid($articleId)) {
            abort(404);
        }
        $article = AlumniNewsletterArticle::where('tenant_id', $tenantId)
            ->where('newsletter_id', $newsletterId)
            ->find($articleId);
        if (! $article) {
            abort(404);
        }

        return $article;
    }

    protected function dispatchNewsletterRecipient(
        AlumniNewsletterRecipient $recipient,
        AlumniNewsletter $newsletter,
        array $variablesBase,
        string $schoolName,
        string $newsletterUrl
    ): string {
        $variables = $variablesBase + ['alumni_name' => (string) ($recipient->name ?: 'Alumni')];
        $email = $recipient->email;
        $emailOk = false;
        if ($email) {
            $emailOk = $this->sendAlumniNotification($newsletter->tenant_id, 'alumni.newsletter', 'email', $variables, $email);
        }
        $account = $recipient->account_id
            ? AlumniAccount::where('tenant_id', $newsletter->tenant_id)->find($recipient->account_id)
            : null;
        $appOk = false;
        $pushSent = $this->sendAlumniNotification(
            $newsletter->tenant_id,
            'alumni.newsletter',
            'push',
            $variables,
            $email,
            null
        );
        $portalNotification = $this->notifyPortal(
            $account,
            'Newsletter: '.$newsletter->title,
            $variablesBase['newsletter_summary'] ?: $newsletter->title,
            AlumniPortalNotification::TYPE_NEWS,
            'alumni.newsletter',
            ['newsletter_id' => $newsletter->id, 'slug' => $newsletter->slug, 'url' => $newsletterUrl],
            $newsletterUrl,
            'alumni_newsletter',
            $newsletter->id
        );
        if ($pushSent || $portalNotification !== null) {
            $appOk = true;
        }
        $now = now();
        if ($emailOk || (! $email && $appOk)) {
            $recipient->update([
                'status' => AlumniNewsletterRecipient::STATUS_SENT,
                'email_sent_at' => $email ? $now : $recipient->email_sent_at,
                'app_notified_at' => $appOk ? $now : $recipient->app_notified_at,
                'error_message' => null,
            ]);

            return AlumniNewsletterRecipient::STATUS_SENT;
        }
        $recipient->update([
            'status' => AlumniNewsletterRecipient::STATUS_FAILED,
            'app_notified_at' => $appOk ? $now : $recipient->app_notified_at,
            'error_message' => 'Notification dispatch failed.',
        ]);

        return AlumniNewsletterRecipient::STATUS_FAILED;
    }

    protected function accountEmail(AlumniAccount $account): ?string
    {
        $email = $account->email ? strtolower(trim((string) $account->email)) : null;
        if ($email) {
            return $email;
        }
        $contact = AlumniContact::where('tenant_id', $account->tenant_id)
            ->where('alumni_id', $account->alumni_id)
            ->first();
        $contactEmail = $contact?->email_personal ?: $contact?->email_professional;

        return $contactEmail ? strtolower(trim((string) $contactEmail)) : null;
    }

    protected function newsletterUrl(AlumniNewsletter $newsletter): string
    {
        $tenant = $newsletter->relationLoaded('tenant') ? $newsletter->tenant : Tenant::find($newsletter->tenant_id);
        $identifier = $tenant?->slug ?: $newsletter->tenant_id;

        return rtrim((string) config('app.url'), '/').'/public/alumni/'.$identifier.'/engagement/newsletters/'.$newsletter->slug;
    }

    protected function newsletterPayload(AlumniNewsletter $newsletter, bool $admin = false, bool $withArticles = false): array
    {
        $recipientsQuery = AlumniNewsletterRecipient::where('tenant_id', $newsletter->tenant_id)
            ->where('newsletter_id', $newsletter->id);
        $totalRecipients = (clone $recipientsQuery)->count();
        $sentCount = (clone $recipientsQuery)->where('status', AlumniNewsletterRecipient::STATUS_SENT)->count();
        $openCount = (clone $recipientsQuery)->whereNotNull('opened_at')->count();
        $shareCount = AlumniNewsletterShare::where('tenant_id', $newsletter->tenant_id)
            ->where('newsletter_id', $newsletter->id)
            ->count();

        $payload = [
            'id' => $newsletter->id,
            'tenant_id' => $newsletter->tenant_id,
            'title' => $newsletter->title,
            'slug' => $newsletter->slug,
            'edition_label' => $newsletter->edition_label,
            'issue_number' => $newsletter->issue_number,
            'frequency' => $newsletter->frequency,
            'frequency_label' => AlumniNewsletter::FREQUENCIES[$newsletter->frequency] ?? $newsletter->frequency,
            'subject' => $newsletter->subject,
            'summary' => $newsletter->summary,
            'school_news' => $newsletter->school_news,
            'success_stories' => $newsletter->success_stories,
            'upcoming_events' => $newsletter->upcoming_events,
            'new_initiatives' => $newsletter->new_initiatives,
            'donation_updates' => $newsletter->donation_updates,
            'job_opportunities' => $newsletter->job_opportunities,
            'featured_alumni' => $newsletter->featured_alumni,
            'batch_spotlight' => $newsletter->batch_spotlight,
            'nostalgia_section' => $newsletter->nostalgia_section,
            'status' => $newsletter->status,
            'status_label' => AlumniNewsletter::STATUSES[$newsletter->status] ?? $newsletter->status,
            'published_at' => $newsletter->published_at?->toIso8601String(),
            'sent_at' => $newsletter->sent_at?->toIso8601String(),
            'newsletter_url' => $this->newsletterUrl($newsletter),
            'stats' => [
                'recipients' => $totalRecipients,
                'sent' => $sentCount,
                'opened' => $openCount,
                'open_rate' => $sentCount > 0 ? round($openCount / $sentCount * 100, 2) : 0.0,
                'shares' => $shareCount,
            ],
            'created_at' => $newsletter->created_at?->toIso8601String(),
        ];
        if ($admin) {
            $payload['scheduled_at'] = $newsletter->scheduled_at?->toIso8601String();
            $payload['created_by'] = $newsletter->created_by;
            $payload['updated_by'] = $newsletter->updated_by;
            $payload['metadata'] = $newsletter->metadata;
        }
        if ($withArticles) {
            $articles = $newsletter->relationLoaded('articles')
                ? $newsletter->articles
                : AlumniNewsletterArticle::where('tenant_id', $newsletter->tenant_id)
                    ->where('newsletter_id', $newsletter->id)
                    ->orderBy('position')
                    ->orderBy('created_at')
                    ->get();
            $payload['articles'] = $articles
                ->map(fn (AlumniNewsletterArticle $article) => $this->articlePayload($article))
                ->values()
                ->all();
        }

        return $payload;
    }

    protected function articlePayload(AlumniNewsletterArticle $article): array
    {
        return [
            'id' => $article->id,
            'newsletter_id' => $article->newsletter_id,
            'title' => $article->title,
            'slug' => $article->slug,
            'section' => $article->section,
            'section_label' => AlumniNewsletterArticle::SECTIONS[$article->section] ?? $article->section,
            'excerpt' => $article->excerpt,
            'body' => $article->body,
            'image_url' => $article->image_url,
            'link_url' => $article->link_url,
            'position' => (int) $article->position,
            'is_featured' => (bool) $article->is_featured,
            'view_count' => (int) $article->view_count,
            'click_count' => (int) $article->click_count,
            'created_at' => $article->created_at?->toIso8601String(),
        ];
    }

    protected function recipientPayload(AlumniNewsletterRecipient $recipient): array
    {
        return [
            'id' => $recipient->id,
            'newsletter_id' => $recipient->newsletter_id,
            'alumni_id' => $recipient->alumni_id,
            'account_id' => $recipient->account_id,
            'name' => $recipient->name,
            'email' => $recipient->email,
            'status' => $recipient->status,
            'status_label' => AlumniNewsletterRecipient::STATUSES[$recipient->status] ?? $recipient->status,
            'email_sent_at' => $recipient->email_sent_at?->toIso8601String(),
            'app_notified_at' => $recipient->app_notified_at?->toIso8601String(),
            'opened_at' => $recipient->opened_at?->toIso8601String(),
            'open_count' => (int) $recipient->open_count,
            'click_count' => (int) $recipient->click_count,
            'unsubscribed_at' => $recipient->unsubscribed_at?->toIso8601String(),
            'error_message' => $recipient->error_message,
        ];
    }

    protected function subscriptionPayload(AlumniNewsletterSubscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'alumni_id' => $subscription->alumni_id,
            'account_id' => $subscription->account_id,
            'email' => $subscription->email,
            'is_subscribed' => (bool) $subscription->is_subscribed,
            'unsubscribed_at' => $subscription->unsubscribed_at?->toIso8601String(),
            'unsubscribe_reason' => $subscription->unsubscribe_reason,
            'created_at' => $subscription->created_at?->toIso8601String(),
        ];
    }

    protected function uniqueSlug(string $tenantId, string $title): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'newsletter';
        }
        $base = Str::limit($base, 200, '');
        $slug = $base;
        $counter = 2;
        while (AlumniNewsletter::where('tenant_id', $tenantId)->where('slug', $slug)->exists()) {
            $suffix = '-'.$counter;
            $slug = Str::limit($base, 220 - strlen($suffix), '').$suffix;
            $counter++;
        }

        return $slug;
    }

    protected function uniqueArticleSlug(string $newsletterId, string $title): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'article';
        }
        $base = Str::limit($base, 200, '');
        $slug = $base;
        $counter = 2;
        while (AlumniNewsletterArticle::where('newsletter_id', $newsletterId)->where('slug', $slug)->exists()) {
            $suffix = '-'.$counter;
            $slug = Str::limit($base, 220 - strlen($suffix), '').$suffix;
            $counter++;
        }

        return $slug;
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
