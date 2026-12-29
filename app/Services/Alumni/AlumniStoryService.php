<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniContact;
use App\Models\AlumniPortalNotification;
use App\Models\AlumniProfessionalProfile;
use App\Models\AlumniStoryComment;
use App\Models\AlumniStoryReaction;
use App\Models\AlumniStoryShare;
use App\Models\AlumniStoryView;
use App\Models\AlumniSuccessStory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class AlumniStoryService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniConnectionService $connections
    ) {
    }

    public function meta(): array
    {
        return [
            'privacy_settings' => $this->keyOptions(AlumniSuccessStory::PRIVACY_SETTINGS),
            'statuses' => $this->keyOptions(AlumniSuccessStory::STATUSES),
            'achievement_types' => $this->keyOptions(AlumniSuccessStory::ACHIEVEMENT_TYPES),
            'industries' => $this->keyOptions(AlumniSuccessStory::INDUSTRIES),
            'reaction_types' => $this->keyOptions(AlumniStoryReaction::TYPES),
            'share_platforms' => AlumniStoryShare::PLATFORMS,
            'comment_statuses' => $this->keyOptions(AlumniStoryComment::STATUSES),
        ];
    }

    // ===== Submission / Admin Review =====

    public function submit(string $tenantId, array $data, User|AlumniAccount|null $actor = null): array
    {
        $isAccount = $actor instanceof AlumniAccount;
        $isUser = $actor instanceof User;
        if (! $isAccount && ! $isUser) {
            $this->fail('A valid submitter is required.', 'submitter');
        }
        if ($isUser && ! $this->boolValue($data['alumni_permission_confirmed'] ?? false)) {
            $this->fail('Alumni permission confirmation is required when admin submits a story.', 'alumni_permission_confirmed');
        }
        $alumniId = $isAccount ? $actor->alumni_id : (string) ($data['alumni_id'] ?? '');
        if ($alumniId === '') {
            $this->fail('Alumni is required.', 'alumni_id');
        }
        $alumni = $this->findAlumni($tenantId, $alumniId);
        $alumni->loadMissing(['professionalProfile', 'contact']);

        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            $this->fail('Story title is required and must not exceed 200 characters.', 'title');
        }
        $privacy = (string) ($data['privacy_setting'] ?? AlumniSuccessStory::PRIVACY_FULL_STORY_PUBLIC);
        if (! isset(AlumniSuccessStory::PRIVACY_SETTINGS[$privacy])) {
            $this->fail('Privacy setting is invalid.', 'privacy_setting');
        }
        $industry = $this->validatedIndustry($data['industry'] ?? ($alumni->professionalProfile?->industry ?? null));
        $achievementType = $this->validatedAchievementType($data['achievement_type'] ?? null);
        $professional = $alumni->professionalProfile;
        $defaultPosition = trim(implode(' ', array_filter([
            $professional?->current_designation,
            $professional?->current_organization ? 'at '.$professional->current_organization : null,
        ])));
        $alumniName = trim((string) ($data['alumni_name'] ?? ($alumni->full_name_en ?: $alumni->full_name_bn ?: '')));
        if ($alumniName === '') {
            $this->fail('Alumni name is required.', 'alumni_name');
        }

        $story = AlumniSuccessStory::create([
            'tenant_id' => $tenantId,
            'alumni_id' => $alumni->id,
            'submitted_by_user_id' => $isUser ? $actor->id : null,
            'submitted_by_account_id' => $isAccount ? $actor->id : null,
            'submitter_type' => $isAccount ? 'alumni' : 'admin',
            'alumni_name' => $alumniName,
            'alumni_photo_url' => $data['alumni_photo_url'] ?? ($data['photo_url'] ?? $alumni->photo_url),
            'batch_year' => $this->intOrNull($data['batch_year'] ?? $alumni->graduation_year),
            'last_class' => $data['last_class'] ?? $alumni->last_class_name,
            'current_position' => $data['current_position'] ?? ($defaultPosition ?: null),
            'current_organization' => $data['current_organization'] ?? $professional?->current_organization,
            'title' => $title,
            'slug' => $this->uniqueSlug($tenantId, $title),
            'story_journey' => $this->nullableText($data['story_journey'] ?? null),
            'key_achievements' => $this->nullableText($data['key_achievements'] ?? null),
            'contribution_to_school' => $this->nullableText($data['contribution_to_school'] ?? null),
            'advice_for_students' => $this->nullableText($data['advice_for_students'] ?? null),
            'memorable_moments' => $this->nullableText($data['memorable_moments'] ?? null),
            'video_interview_url' => $this->nullableText($data['video_interview_url'] ?? null),
            'photo_gallery' => $this->normalizeGallery($data['photo_gallery'] ?? null),
            'quote' => $this->nullableText($data['quote'] ?? null),
            'industry' => $industry,
            'achievement_type' => $achievementType,
            'country' => $this->nullableText($data['country'] ?? ($professional?->work_country ?? null)),
            'location_city' => $this->nullableText($data['location_city'] ?? ($professional?->work_city ?? null)),
            'privacy_setting' => $privacy,
            'status' => AlumniSuccessStory::STATUS_PENDING_REVIEW,
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_submitted', 'alumni_success_story', $story->id, null, [
            'alumni_id' => $alumni->id,
            'title' => $story->title,
            'privacy_setting' => $story->privacy_setting,
            'submitter_type' => $story->submitter_type,
        ]);

        return $this->storyPayload($story->fresh()->load(['alumni', 'submitterAccount', 'reviewer']), 'admin', true);
    }

    public function update(string $tenantId, string $id, array $data, User|AlumniAccount|null $actor = null): array
    {
        $story = $this->findStory($tenantId, $id);
        $this->assertCanEdit($story, $actor);
        $old = $story->only(['title', 'privacy_setting', 'industry', 'achievement_type', 'status']);

        $attributes = [];
        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '' || mb_strlen($title) > 200) {
                $this->fail('Story title must be between 1 and 200 characters.', 'title');
            }
            $attributes['title'] = $title;
        }
        foreach ([
            'alumni_name', 'alumni_photo_url', 'last_class', 'current_position', 'current_organization',
            'story_journey', 'key_achievements', 'contribution_to_school', 'advice_for_students',
            'memorable_moments', 'video_interview_url', 'quote', 'country', 'location_city',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $value = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                $attributes[$field] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('batch_year', $data)) {
            $attributes['batch_year'] = $this->intOrNull($data['batch_year']);
        }
        if (array_key_exists('photo_gallery', $data)) {
            $attributes['photo_gallery'] = $this->normalizeGallery($data['photo_gallery']);
        }
        if (array_key_exists('privacy_setting', $data)) {
            if (! isset(AlumniSuccessStory::PRIVACY_SETTINGS[(string) $data['privacy_setting']])) {
                $this->fail('Privacy setting is invalid.', 'privacy_setting');
            }
            $attributes['privacy_setting'] = (string) $data['privacy_setting'];
        }
        if (array_key_exists('industry', $data)) {
            $attributes['industry'] = $this->validatedIndustry($data['industry']);
        }
        if (array_key_exists('achievement_type', $data)) {
            $attributes['achievement_type'] = $this->validatedAchievementType($data['achievement_type']);
        }
        if ($actor instanceof User && array_key_exists('status', $data)) {
            $status = (string) $data['status'];
            if (! isset(AlumniSuccessStory::STATUSES[$status])) {
                $this->fail('Story status is invalid.', 'status');
            }
            $attributes['status'] = $status;
            if ($status === AlumniSuccessStory::STATUS_PUBLISHED) {
                $attributes['published_at'] = $story->published_at ?? now();
                $attributes['reviewed_by'] = $actor->id;
                $attributes['reviewed_at'] = $story->reviewed_at ?? now();
            }
        }
        if ($actor instanceof AlumniAccount) {
            $attributes['status'] = AlumniSuccessStory::STATUS_PENDING_REVIEW;
            $attributes['rejection_reason'] = null;
            $attributes['revision_request_note'] = null;
            $attributes['review_note'] = null;
            $attributes['published_at'] = null;
            $attributes['is_featured'] = false;
        }
        if ($attributes === []) {
            $this->fail('No story fields were provided for update.', 'story');
        }
        $story->update($attributes);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_updated', 'alumni_success_story', $story->id, $old, $story->fresh()->only(['title', 'privacy_setting', 'industry', 'achievement_type', 'status']));

        return $this->storyPayload($story->fresh()->load(['alumni', 'submitterAccount', 'reviewer']), 'admin', true);
    }

    public function adminIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniSuccessStory::where('tenant_id', $tenantId)
            ->with(['alumni', 'submitterAccount', 'reviewer']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['is_featured']) && $filters['is_featured'] !== '') {
            $query->where('is_featured', $this->boolValue($filters['is_featured']));
        }
        if (! empty($filters['industry'])) {
            $query->where('industry', $filters['industry']);
        }
        if (! empty($filters['achievement_type'])) {
            $query->where('achievement_type', $filters['achievement_type']);
        }
        if (! empty($filters['batch_year'])) {
            $query->where('batch_year', (int) $filters['batch_year']);
        }
        if (! empty($filters['country'])) {
            $query->where('country', 'ilike', '%'.trim((string) $filters['country']).'%');
        }
        if (! empty($filters['submitter_type'])) {
            $query->where('submitter_type', $filters['submitter_type']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('alumni_name', 'ilike', '%'.$search.'%')
                    ->orWhere('current_organization', 'ilike', '%'.$search.'%')
                    ->orWhere('current_position', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniSuccessStory $story) => $this->storyPayload($story, 'admin', false));
    }

    public function adminShow(string $tenantId, string $id): array
    {
        $story = $this->findStory($tenantId, $id);
        $story->load(['alumni', 'submitterAccount', 'reviewer']);

        return $this->storyPayload($story, 'admin', true);
    }

    public function approve(string $tenantId, string $id, array $data, User $actor): array
    {
        $story = $this->findStory($tenantId, $id);
        $old = $story->only(['status', 'published_at', 'review_note']);
        $note = isset($data['review_note']) && trim((string) $data['review_note']) !== '' ? trim((string) $data['review_note']) : null;
        $story->update([
            'status' => AlumniSuccessStory::STATUS_PUBLISHED,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'published_at' => $story->published_at ?? now(),
            'review_note' => $note,
            'rejection_reason' => null,
            'revision_request_note' => null,
        ]);

        $this->notifyStoryStatus($story->fresh(), AlumniSuccessStory::STATUS_PUBLISHED, $note);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_approved', 'alumni_success_story', $story->id, $old, $story->fresh()->only(['status', 'published_at', 'review_note']));

        return $this->adminShow($tenantId, $story->id);
    }

    public function reject(string $tenantId, string $id, array $data, User $actor): array
    {
        $story = $this->findStory($tenantId, $id);
        $reason = trim((string) ($data['rejection_reason'] ?? $data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('Rejection reason is required.', 'rejection_reason');
        }
        $old = $story->only(['status', 'rejection_reason', 'review_note']);
        $story->update([
            'status' => AlumniSuccessStory::STATUS_REJECTED,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_note' => isset($data['review_note']) && trim((string) $data['review_note']) !== '' ? trim((string) $data['review_note']) : $reason,
            'rejection_reason' => $reason,
            'revision_request_note' => null,
        ]);

        $this->notifyStoryStatus($story->fresh(), AlumniSuccessStory::STATUS_REJECTED, $reason);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_rejected', 'alumni_success_story', $story->id, $old, $story->fresh()->only(['status', 'rejection_reason', 'review_note']));

        return $this->adminShow($tenantId, $story->id);
    }

    public function requestRevision(string $tenantId, string $id, array $data, User $actor): array
    {
        $story = $this->findStory($tenantId, $id);
        $note = trim((string) ($data['revision_request_note'] ?? $data['review_note'] ?? $data['note'] ?? ''));
        if ($note === '') {
            $this->fail('Revision request note is required.', 'revision_request_note');
        }
        $old = $story->only(['status', 'revision_request_note', 'review_note']);
        $story->update([
            'status' => AlumniSuccessStory::STATUS_REVISION_REQUESTED,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_note' => $note,
            'revision_request_note' => $note,
            'rejection_reason' => null,
        ]);

        $this->notifyStoryStatus($story->fresh(), AlumniSuccessStory::STATUS_REVISION_REQUESTED, $note);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_revision_requested', 'alumni_success_story', $story->id, $old, $story->fresh()->only(['status', 'revision_request_note', 'review_note']));

        return $this->adminShow($tenantId, $story->id);
    }

    public function feature(string $tenantId, string $id, array $data, User $actor): array
    {
        $story = $this->findStory($tenantId, $id);
        if ($story->status !== AlumniSuccessStory::STATUS_PUBLISHED) {
            $this->fail('Only published stories can be featured.', 'status');
        }
        $featured = array_key_exists('is_featured', $data) ? $this->boolValue($data['is_featured']) : true;
        $old = ['is_featured' => (bool) $story->is_featured];
        $story->update(['is_featured' => $featured]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_featured', 'alumni_success_story', $story->id, $old, ['is_featured' => $featured]);

        return $this->adminShow($tenantId, $story->id);
    }

    public function delete(string $tenantId, string $id, User $actor): array
    {
        $story = $this->findStory($tenantId, $id);
        $old = $this->storyPayload($story, 'admin', false);
        $story->delete();

        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_deleted', 'alumni_success_story', $id, $old, null);

        return ['deleted' => true, 'id' => $id];
    }

    // ===== Display =====

    public function publicIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniSuccessStory::where('tenant_id', $tenantId)
            ->where('status', AlumniSuccessStory::STATUS_PUBLISHED)
            ->where('privacy_setting', '!=', AlumniSuccessStory::PRIVACY_ALUMNI_NETWORK_ONLY);
        $this->applyFilters($query, $filters, 'public');

        return $query->orderByDesc('is_featured')
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniSuccessStory $story) => $this->storyPayload($story, 'public', false));
    }

    public function portalIndex(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniSuccessStory::where('tenant_id', $account->tenant_id)
            ->where('status', AlumniSuccessStory::STATUS_PUBLISHED);
        $this->applyFilters($query, $filters, 'alumni');

        return $query->orderByDesc('is_featured')
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniSuccessStory $story) => $this->storyPayload($story, 'alumni', false));
    }

    public function publicShow(string $tenantId, string $identifier, array $data = []): array
    {
        $story = $this->findPublishedStory($tenantId, $identifier, false);
        $this->recordView($story, null, $data);

        return $this->storyPayload($story->fresh(), 'public', true);
    }

    public function portalShow(AlumniAccount $account, string $identifier): array
    {
        $story = $this->findPublishedStory($account->tenant_id, $identifier, true);
        $this->recordView($story, $account, []);

        return $this->storyPayload($story->fresh(), 'alumni', true);
    }

    public function featured(string $tenantId, int $limit = 10): array
    {
        return AlumniSuccessStory::where('tenant_id', $tenantId)
            ->where('status', AlumniSuccessStory::STATUS_PUBLISHED)
            ->where('is_featured', true)
            ->where('privacy_setting', '!=', AlumniSuccessStory::PRIVACY_ALUMNI_NETWORK_ONLY)
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (AlumniSuccessStory $story) => $this->storyPayload($story, 'public', false))
            ->values()
            ->all();
    }

    public function mostRead(string $tenantId, int $limit = 10): array
    {
        return AlumniSuccessStory::where('tenant_id', $tenantId)
            ->where('status', AlumniSuccessStory::STATUS_PUBLISHED)
            ->where('privacy_setting', '!=', AlumniSuccessStory::PRIVACY_ALUMNI_NETWORK_ONLY)
            ->orderByDesc('view_count')
            ->orderByDesc('published_at')
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (AlumniSuccessStory $story) => $this->storyPayload($story, 'public', false))
            ->values()
            ->all();
    }

    // ===== Engagement =====

    public function react(string $tenantId, string $identifier, array $data, User|AlumniAccount|null $actor = null): array
    {
        $story = $this->findPublishedStory($tenantId, $identifier, $actor instanceof AlumniAccount);
        $type = (string) ($data['reaction_type'] ?? $data['type'] ?? AlumniStoryReaction::TYPE_LIKE);
        if (! isset(AlumniStoryReaction::TYPES[$type])) {
            $this->fail('Reaction type must be like, love, celebrate or support.', 'reaction_type');
        }
        $visitorToken = isset($data['visitor_token']) && trim((string) $data['visitor_token']) !== ''
            ? trim((string) $data['visitor_token'])
            : null;
        if (! $actor && $visitorToken === null) {
            $this->fail('Visitor token is required for anonymous reactions.', 'visitor_token');
        }

        $existingQuery = AlumniStoryReaction::where('tenant_id', $tenantId)
            ->where('story_id', $story->id);
        if ($actor instanceof AlumniAccount) {
            $existingQuery->where('account_id', $actor->id);
        } elseif ($actor instanceof User) {
            $existingQuery->where('user_id', $actor->id);
        } else {
            $existingQuery->where('visitor_token', $visitorToken);
        }
        $existing = $existingQuery->first();
        $removed = false;
        if ($existing) {
            if ($existing->reaction_type === $type) {
                $existing->delete();
                $removed = true;
                $reaction = null;
            } else {
                $existing->update(['reaction_type' => $type]);
                $reaction = $existing->fresh();
            }
        } else {
            $reaction = AlumniStoryReaction::create([
                'tenant_id' => $tenantId,
                'story_id' => $story->id,
                'alumni_id' => $actor instanceof AlumniAccount ? $actor->alumni_id : null,
                'account_id' => $actor instanceof AlumniAccount ? $actor->id : null,
                'user_id' => $actor instanceof User ? $actor->id : null,
                'visitor_token' => $actor ? null : $visitorToken,
                'reaction_type' => $type,
            ]);
        }

        $counts = $this->reactionCounts($story->id);
        $story->update(['like_count' => $counts['total']]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_reacted', 'alumni_story_reaction', $reaction?->id ?? $story->id, null, [
            'story_id' => $story->id,
            'reaction_type' => $type,
            'removed' => $removed,
        ]);

        return [
            'reacted' => ! $removed,
            'removed' => $removed,
            'reaction' => $reaction ? $this->reactionPayload($reaction) : null,
            'reaction_counts' => $counts['counts'],
            'total_reactions' => $counts['total'],
            'like_count' => $counts['total'],
        ];
    }

    public function comments(string $tenantId, string $identifier, int $perPage = 25, User|AlumniAccount|null $actor = null): LengthAwarePaginator
    {
        $story = $this->findPublishedStory($tenantId, $identifier, $actor instanceof AlumniAccount);

        return AlumniStoryComment::where('tenant_id', $tenantId)
            ->where('story_id', $story->id)
            ->where('status', AlumniStoryComment::STATUS_PUBLISHED)
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniStoryComment $comment) => $this->commentPayload($comment, $actor instanceof User));
    }

    public function comment(string $tenantId, string $identifier, array $data, User|AlumniAccount|null $actor = null): array
    {
        $story = $this->findPublishedStory($tenantId, $identifier, $actor instanceof AlumniAccount);
        if ($story->privacy_setting === AlumniSuccessStory::PRIVACY_ALUMNI_NETWORK_ONLY && ! $actor instanceof AlumniAccount) {
            $this->fail('This story is available to the alumni network only.', 'story');
        }
        $text = trim((string) ($data['comment'] ?? $data['body'] ?? ''));
        if ($text === '') {
            $this->fail('Comment is required.', 'comment');
        }
        if (mb_strlen($text) > 3000) {
            $this->fail('Comment must not exceed 3000 characters.', 'comment');
        }
        $authorName = isset($data['author_name']) && trim((string) $data['author_name']) !== ''
            ? trim((string) $data['author_name'])
            : null;
        if ($actor instanceof AlumniAccount) {
            $alumni = $this->findAlumni($tenantId, $actor->alumni_id);
            $authorName = $authorName ?: ($alumni->full_name_en ?: $alumni->full_name_bn ?: $actor->email);
        } elseif ($actor instanceof User) {
            $authorName = $authorName ?: ($actor->name_en ?: ($actor->name_bn ?: $actor->email));
        }
        if ($authorName === null || $authorName === '') {
            $this->fail('Your name is required.', 'author_name');
        }

        $comment = AlumniStoryComment::create([
            'tenant_id' => $tenantId,
            'story_id' => $story->id,
            'alumni_id' => $actor instanceof AlumniAccount ? $actor->alumni_id : null,
            'account_id' => $actor instanceof AlumniAccount ? $actor->id : null,
            'user_id' => $actor instanceof User ? $actor->id : null,
            'author_name' => $authorName,
            'comment' => $text,
            'status' => AlumniStoryComment::STATUS_PUBLISHED,
        ]);
        $publishedCount = AlumniStoryComment::where('tenant_id', $tenantId)
            ->where('story_id', $story->id)
            ->where('status', AlumniStoryComment::STATUS_PUBLISHED)
            ->count();
        $story->update(['comment_count' => $publishedCount]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_commented', 'alumni_story_comment', $comment->id, null, [
            'story_id' => $story->id,
            'author_name' => $authorName,
        ]);

        return [
            'comment' => $this->commentPayload($comment->fresh(), $actor instanceof User),
            'comment_count' => $publishedCount,
        ];
    }

    public function deleteComment(string $tenantId, string $commentId, User|AlumniAccount|null $actor = null): array
    {
        if (! Str::isUuid($commentId)) {
            abort(404);
        }
        $comment = AlumniStoryComment::where('tenant_id', $tenantId)->find($commentId);
        if (! $comment) {
            abort(404);
        }
        if ($actor instanceof AlumniAccount) {
            if ($comment->account_id !== $actor->id && $comment->alumni_id !== $actor->alumni_id) {
                $this->fail('You do not have permission to hide this comment.', 'comment');
            }
        } elseif (! $actor instanceof User) {
            $this->fail('A valid actor is required to hide a comment.', 'actor');
        }
        $old = ['status' => $comment->status];
        $comment->update(['status' => AlumniStoryComment::STATUS_HIDDEN]);

        $publishedCount = AlumniStoryComment::where('tenant_id', $tenantId)
            ->where('story_id', $comment->story_id)
            ->where('status', AlumniStoryComment::STATUS_PUBLISHED)
            ->count();
        AlumniSuccessStory::where('tenant_id', $tenantId)
            ->where('id', $comment->story_id)
            ->update(['comment_count' => $publishedCount]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_comment_hidden', 'alumni_story_comment', $comment->id, $old, ['status' => $comment->status]);

        return [
            'deleted' => true,
            'hidden' => true,
            'id' => $comment->id,
            'comment' => $this->commentPayload($comment->fresh(), $actor instanceof User),
            'comment_count' => $publishedCount,
        ];
    }

    public function shareLinks(AlumniSuccessStory $story, ?string $message = null): array
    {
        $url = $this->storyUrl($story);
        $text = $message !== null && trim($message) !== ''
            ? trim($message)
            : ($story->quote ?: 'Read this inspiring alumni success story: '.$story->title);
        $encodedUrl = rawurlencode($url);
        $encodedText = rawurlencode($text);

        return [
            'story_url' => $url,
            'message' => $text,
            'platforms' => [
                'facebook' => 'https://www.facebook.com/sharer/sharer.php?u='.$encodedUrl.'&quote='.$encodedText,
                'twitter' => 'https://twitter.com/intent/tweet?url='.$encodedUrl.'&text='.$encodedText,
                'linkedin' => 'https://www.linkedin.com/sharing/share-offsite/?url='.$encodedUrl,
                'whatsapp' => 'https://wa.me/?text='.rawurlencode($text.' '.$url),
            ],
        ];
    }

    public function share(string $tenantId, string $identifier, array $data, User|AlumniAccount|null $actor = null): array
    {
        $story = $this->findPublishedStory($tenantId, $identifier, $actor instanceof AlumniAccount);
        if ($story->privacy_setting === AlumniSuccessStory::PRIVACY_ALUMNI_NETWORK_ONLY && ! $actor instanceof AlumniAccount) {
            $this->fail('This story is available to the alumni network only.', 'story');
        }
        $platform = strtolower(trim((string) ($data['platform'] ?? '')));
        if (! in_array($platform, AlumniStoryShare::PLATFORMS, true)) {
            $this->fail('Share platform must be facebook, twitter, linkedin or whatsapp.', 'platform');
        }
        $links = $this->shareLinks($story, isset($data['message']) ? (string) $data['message'] : null);
        $share = AlumniStoryShare::create([
            'tenant_id' => $tenantId,
            'story_id' => $story->id,
            'platform' => $platform,
            'shared_by_alumni_id' => $actor instanceof AlumniAccount ? $actor->alumni_id : null,
            'shared_by_account_id' => $actor instanceof AlumniAccount ? $actor->id : null,
            'shared_by_user_id' => $actor instanceof User ? $actor->id : null,
            'ip_address' => request()?->ip(),
        ]);
        $story->increment('share_count');

        $this->alumniLogAudit($tenantId, $actor, 'alumni_story_shared', 'alumni_story_share', $share->id, null, [
            'story_id' => $story->id,
            'platform' => $platform,
        ]);

        return [
            'share' => $this->sharePayload($share),
            'platforms' => $links['platforms'],
            'story_url' => $links['story_url'],
            'message' => $links['message'],
            'share_count' => (int) $story->fresh()->share_count,
        ];
    }

    public function connectRequest(AlumniAccount $account, string $identifier, array $data = []): array
    {
        $story = $this->findPublishedStory($account->tenant_id, $identifier, true);
        if (! $story->alumni_id) {
            $this->fail('This story is not linked with an alumni profile.', 'story');
        }
        if ($story->alumni_id === $account->alumni_id) {
            $this->fail('You cannot send a connection request to yourself.', 'story');
        }
        $message = isset($data['message']) && trim((string) $data['message']) !== ''
            ? trim((string) $data['message'])
            : 'I found your success story inspiring and would like to connect.';
        $connection = $this->connections->request($account, [
            'alumni_id' => $story->alumni_id,
            'message' => $message,
        ]);

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_story_connect_requested', 'alumni_success_story', $story->id, null, [
            'story_id' => $story->id,
            'target_alumni_id' => $story->alumni_id,
        ]);

        return [
            'story' => [
                'id' => $story->id,
                'title' => $story->title,
                'slug' => $story->slug,
            ],
            'target_alumni_id' => $story->alumni_id,
            'connection' => $connection,
        ];
    }

    public function storyEngagement(string $tenantId, string $id): array
    {
        $story = $this->findStory($tenantId, $id);
        $counts = $this->reactionCounts($story->id);
        $commentRows = AlumniStoryComment::where('tenant_id', $tenantId)
            ->where('story_id', $story->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get();
        $commentBreakdown = [];
        foreach ($commentRows as $row) {
            $commentBreakdown[(string) $row->status] = (int) $row->total;
        }
        $shareRows = AlumniStoryShare::where('tenant_id', $tenantId)
            ->where('story_id', $story->id)
            ->selectRaw('platform, COUNT(*) as total')
            ->groupBy('platform')
            ->get();
        $shareBreakdown = [];
        foreach ($shareRows as $row) {
            $shareBreakdown[(string) $row->platform] = (int) $row->total;
        }
        $uniqueViews = AlumniStoryView::where('tenant_id', $tenantId)
            ->where('story_id', $story->id)
            ->whereNotNull('visitor_token')
            ->distinct()
            ->count('visitor_token');

        return [
            'story' => [
                'id' => $story->id,
                'title' => $story->title,
                'slug' => $story->slug,
                'status' => $story->status,
                'privacy_setting' => $story->privacy_setting,
                'is_featured' => (bool) $story->is_featured,
                'published_at' => $story->published_at?->toIso8601String(),
            ],
            'view_count' => (int) $story->view_count,
            'unique_visitor_views' => $uniqueViews,
            'like_count' => $counts['total'],
            'reaction_counts' => $counts['counts'],
            'comment_count' => (int) $story->comment_count,
            'comment_breakdown' => $commentBreakdown,
            'share_count' => (int) $story->share_count,
            'share_breakdown' => $shareBreakdown,
            'views_recorded' => AlumniStoryView::where('tenant_id', $tenantId)->where('story_id', $story->id)->count(),
        ];
    }

    // ===== Finders =====

    public function findStory(string $tenantId, string $id): AlumniSuccessStory
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $story = AlumniSuccessStory::where('tenant_id', $tenantId)->find($id);
        if (! $story) {
            abort(404);
        }

        return $story;
    }

    public function findPublishedStory(string $tenantId, string $identifier, bool $allowNetworkOnly = false): AlumniSuccessStory
    {
        $query = AlumniSuccessStory::where('tenant_id', $tenantId)
            ->where('status', AlumniSuccessStory::STATUS_PUBLISHED);
        if (! $allowNetworkOnly) {
            $query->where('privacy_setting', '!=', AlumniSuccessStory::PRIVACY_ALUMNI_NETWORK_ONLY);
        }
        if (Str::isUuid($identifier)) {
            $story = (clone $query)->where('id', $identifier)->first();
        } else {
            $story = (clone $query)->where('slug', $identifier)->first();
        }
        if (! $story) {
            abort(404);
        }

        return $story;
    }

    // ===== Helpers =====

    protected function assertCanEdit(AlumniSuccessStory $story, User|AlumniAccount|null $actor): void
    {
        if ($actor instanceof User) {
            return;
        }
        if ($actor instanceof AlumniAccount) {
            if ($story->alumni_id === $actor->alumni_id || $story->submitted_by_account_id === $actor->id) {
                return;
            }
            $this->fail('You do not have permission to update this story.', 'story');
        }
        $this->fail('A valid actor is required to update this story.', 'actor');
    }

    protected function applyFilters($query, array $filters, string $viewer): void
    {
        if (! empty($filters['industry'])) {
            $query->where('industry', $filters['industry']);
        }
        if (! empty($filters['achievement_type'])) {
            $query->where('achievement_type', $filters['achievement_type']);
        }
        if (! empty($filters['batch_year'])) {
            $query->where('batch_year', (int) $filters['batch_year']);
        }
        if (! empty($filters['country'])) {
            $query->where('country', 'ilike', '%'.trim((string) $filters['country']).'%');
        }
        if (isset($filters['is_featured']) && $filters['is_featured'] !== '') {
            $query->where('is_featured', $this->boolValue($filters['is_featured']));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('alumni_name', 'ilike', '%'.$search.'%')
                    ->orWhere('current_organization', 'ilike', '%'.$search.'%')
                    ->orWhere('current_position', 'ilike', '%'.$search.'%');
                if ($viewer !== 'public') {
                    $q->orWhere('story_journey', 'ilike', '%'.$search.'%')
                        ->orWhere('key_achievements', 'ilike', '%'.$search.'%');
                }
            });
        }
    }

    protected function recordView(AlumniSuccessStory $story, ?AlumniAccount $account, array $data): void
    {
        AlumniStoryView::create([
            'tenant_id' => $story->tenant_id,
            'story_id' => $story->id,
            'alumni_id' => $account?->alumni_id,
            'account_id' => $account?->id,
            'visitor_token' => isset($data['visitor_token']) && trim((string) $data['visitor_token']) !== ''
                ? trim((string) $data['visitor_token'])
                : null,
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent() ? Str::limit((string) request()?->userAgent(), 500, '') : null,
        ]);
        $story->increment('view_count');
    }

    protected function notifyStoryStatus(AlumniSuccessStory $story, string $status, ?string $note): void
    {
        $tenant = Tenant::find($story->tenant_id);
        $schoolName = $tenant?->name_en ?: ($tenant?->name ?: config('app.name'));
        $label = AlumniSuccessStory::STATUSES[$status] ?? $status;
        $email = null;
        $account = null;
        if ($story->submitted_by_account_id) {
            $account = AlumniAccount::where('tenant_id', $story->tenant_id)->find($story->submitted_by_account_id);
            $email = $account?->email;
        }
        if (! $account && $story->alumni_id) {
            $account = AlumniAccount::where('tenant_id', $story->tenant_id)
                ->where('alumni_id', $story->alumni_id)
                ->first();
            $email = $email ?: $account?->email;
        }
        if (! $email && $story->alumni_id) {
            $contact = AlumniContact::where('tenant_id', $story->tenant_id)->where('alumni_id', $story->alumni_id)->first();
            $email = $contact?->email_personal ?: $contact?->email_professional;
        }
        $url = $this->storyUrl($story);
        $message = 'Your success story status is now '.$label.'.'.($note ? ' Note: '.$note : '');
        $variables = [
            'alumni_name' => $story->alumni_name,
            'story_title' => $story->title,
            'story_status' => $label,
            'review_note' => (string) ($note ?? ''),
            'story_url' => $url,
            'message' => $message,
            'school_name' => $schoolName,
            'date' => now()->toDateString(),
        ];
        if ($email) {
            $this->sendAlumniNotification($story->tenant_id, 'alumni.story_status', 'email', $variables, $email);
        }
        $this->notifyPortal(
            $account,
            'Success story '.$label,
            $message,
            AlumniPortalNotification::TYPE_NEWS,
            'alumni.story_status',
            ['story_id' => $story->id, 'slug' => $story->slug, 'status' => $status, 'url' => $url],
            $url,
            'alumni_success_story',
            $story->id
        );
    }

    protected function storyUrl(AlumniSuccessStory $story): string
    {
        $tenant = Tenant::find($story->tenant_id);
        $identifier = $tenant?->slug ?: $story->tenant_id;

        return rtrim((string) config('app.url'), '/').'/public/alumni/'.$identifier.'/engagement/stories/'.$story->slug;
    }

    protected function storyPayload(AlumniSuccessStory $story, string $viewer = 'admin', bool $withDetails = false): array
    {
        $privacy = (string) $story->privacy_setting;
        $restricted = false;
        if ($viewer === 'public' && in_array($privacy, [
            AlumniSuccessStory::PRIVACY_NAME_ONLY_PUBLIC,
            AlumniSuccessStory::PRIVACY_ALUMNI_NETWORK_ONLY,
        ], true)) {
            $restricted = true;
        }
        $counts = $this->reactionCounts($story->id);

        $payload = [
            'id' => $story->id,
            'tenant_id' => $story->tenant_id,
            'alumni_id' => $viewer === 'public' && $restricted ? null : $story->alumni_id,
            'alumni_name' => $story->alumni_name,
            'title' => $story->title,
            'slug' => $story->slug,
            'batch_year' => $story->batch_year,
            'industry' => $story->industry,
            'industry_label' => $story->industry ? (AlumniSuccessStory::INDUSTRIES[$story->industry] ?? $story->industry) : null,
            'achievement_type' => $story->achievement_type,
            'achievement_type_label' => $story->achievement_type ? (AlumniSuccessStory::ACHIEVEMENT_TYPES[$story->achievement_type] ?? $story->achievement_type) : null,
            'privacy_setting' => $privacy,
            'privacy_setting_label' => AlumniSuccessStory::PRIVACY_SETTINGS[$privacy] ?? $privacy,
            'content_restricted' => $restricted,
            'is_featured' => (bool) $story->is_featured,
            'status' => $viewer === 'admin' ? $story->status : (string) $story->status,
            'status_label' => AlumniSuccessStory::STATUSES[$story->status] ?? $story->status,
            'published_at' => $story->published_at?->toIso8601String(),
            'view_count' => (int) $story->view_count,
            'like_count' => (int) $story->like_count,
            'comment_count' => (int) $story->comment_count,
            'share_count' => (int) $story->share_count,
            'reaction_counts' => $counts['counts'],
            'story_url' => $this->storyUrl($story),
        ];

        if ($restricted) {
            $payload['restriction_message'] = $privacy === AlumniSuccessStory::PRIVACY_NAME_ONLY_PUBLIC
                ? 'Only the alumni name is public. Sign in to the alumni portal to read the full story.'
                : 'This story is available to the alumni network only.';
        } else {
            $payload += [
                'alumni_photo_url' => $story->alumni_photo_url,
                'last_class' => $story->last_class,
                'current_position' => $story->current_position,
                'current_organization' => $story->current_organization,
                'story_journey' => $story->story_journey,
                'key_achievements' => $story->key_achievements,
                'contribution_to_school' => $story->contribution_to_school,
                'advice_for_students' => $story->advice_for_students,
                'memorable_moments' => $story->memorable_moments,
                'video_interview_url' => $story->video_interview_url,
                'photo_gallery' => $story->photo_gallery ?? [],
                'quote' => $story->quote,
                'country' => $story->country,
                'location_city' => $story->location_city,
            ];
        }

        if ($viewer === 'admin') {
            $payload += [
                'submitted_by_user_id' => $story->submitted_by_user_id,
                'submitted_by_account_id' => $story->submitted_by_account_id,
                'submitter_type' => $story->submitter_type,
                'review_note' => $story->review_note,
                'rejection_reason' => $story->rejection_reason,
                'revision_request_note' => $story->revision_request_note,
                'reviewed_by' => $story->reviewed_by,
                'reviewed_at' => $story->reviewed_at?->toIso8601String(),
                'created_at' => $story->created_at?->toIso8601String(),
            ];
            if ($story->relationLoaded('submitterAccount') && $story->submitterAccount) {
                $payload['submitter'] = [
                    'account_id' => $story->submitterAccount->id,
                    'email' => $story->submitterAccount->email,
                ];
            }
        }

        if ($withDetails) {
            $payload['share_links'] = $this->shareLinks($story);
            $commentQuery = AlumniStoryComment::where('tenant_id', $story->tenant_id)
                ->where('story_id', $story->id);
            if ($viewer !== 'admin') {
                $commentQuery->where('status', AlumniStoryComment::STATUS_PUBLISHED);
            }
            $payload['comments'] = $commentQuery
                ->orderByDesc('created_at')
                ->limit(20)
                ->get()
                ->map(fn (AlumniStoryComment $comment) => $this->commentPayload($comment, $viewer === 'admin'))
                ->values()
                ->all();
            if ($viewer === 'admin') {
                $shareRows = AlumniStoryShare::where('tenant_id', $story->tenant_id)
                    ->where('story_id', $story->id)
                    ->selectRaw('platform, COUNT(*) as total')
                    ->groupBy('platform')
                    ->get();
                $shareBreakdown = [];
                foreach ($shareRows as $row) {
                    $shareBreakdown[(string) $row->platform] = (int) $row->total;
                }
                $payload['share_breakdown'] = $shareBreakdown;
                $payload['views_recorded'] = AlumniStoryView::where('tenant_id', $story->tenant_id)->where('story_id', $story->id)->count();
            }
        }

        return $payload;
    }

    protected function reactionPayload(AlumniStoryReaction $reaction): array
    {
        return [
            'id' => $reaction->id,
            'story_id' => $reaction->story_id,
            'reaction_type' => $reaction->reaction_type,
            'reaction_type_label' => AlumniStoryReaction::TYPES[$reaction->reaction_type] ?? $reaction->reaction_type,
            'created_at' => $reaction->created_at?->toIso8601String(),
        ];
    }

    protected function commentPayload(AlumniStoryComment $comment, bool $admin = false): array
    {
        $payload = [
            'id' => $comment->id,
            'story_id' => $comment->story_id,
            'author_name' => $comment->author_name,
            'comment' => $comment->comment,
            'status' => $comment->status,
            'status_label' => AlumniStoryComment::STATUSES[$comment->status] ?? $comment->status,
            'created_at' => $comment->created_at?->toIso8601String(),
        ];
        if ($admin) {
            $payload['alumni_id'] = $comment->alumni_id;
            $payload['account_id'] = $comment->account_id;
            $payload['user_id'] = $comment->user_id;
        }

        return $payload;
    }

    protected function sharePayload(AlumniStoryShare $share): array
    {
        return [
            'id' => $share->id,
            'story_id' => $share->story_id,
            'platform' => $share->platform,
            'shared_by_alumni_id' => $share->shared_by_alumni_id,
            'shared_by_account_id' => $share->shared_by_account_id,
            'created_at' => $share->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{counts: array<string, int>, total: int}
     */
    protected function reactionCounts(string $storyId): array
    {
        $counts = array_fill_keys(array_keys(AlumniStoryReaction::TYPES), 0);
        $rows = AlumniStoryReaction::where('story_id', $storyId)
            ->selectRaw('reaction_type, COUNT(*) as total')
            ->groupBy('reaction_type')
            ->get();
        $total = 0;
        foreach ($rows as $row) {
            $key = (string) $row->reaction_type;
            $value = (int) $row->total;
            $counts[$key] = $value;
            $total += $value;
        }

        return ['counts' => $counts, 'total' => $total];
    }

    protected function validatedIndustry(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $industry = (string) $value;
        if (! isset(AlumniSuccessStory::INDUSTRIES[$industry])) {
            $this->fail('Industry is invalid.', 'industry');
        }

        return $industry;
    }

    protected function validatedAchievementType(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $type = (string) $value;
        if (! isset(AlumniSuccessStory::ACHIEVEMENT_TYPES[$type])) {
            $this->fail('Achievement type is invalid.', 'achievement_type');
        }

        return $type;
    }

    protected function normalizeGallery(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : array_map('trim', explode(',', $value));
        }
        if (! is_array($value)) {
            return null;
        }
        $items = [];
        foreach ($value as $item) {
            if (is_string($item) && trim($item) !== '') {
                $items[] = trim($item);
            } elseif (is_array($item) && ! empty($item['url']) && is_string($item['url']) && trim($item['url']) !== '') {
                $items[] = trim($item['url']);
            }
        }

        return $items === [] ? null : array_values(array_unique($items));
    }

    protected function nullableText(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = is_string($value) ? trim($value) : $value;

        return $text === '' ? null : $text;
    }

    protected function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    protected function uniqueSlug(string $tenantId, string $title): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'story';
        }
        $base = Str::limit($base, 200, '');
        $slug = $base;
        $counter = 2;
        while (AlumniSuccessStory::where('tenant_id', $tenantId)->where('slug', $slug)->exists()) {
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
