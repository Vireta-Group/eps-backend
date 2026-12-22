<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventApprovalLog;
use App\Models\EventBudget;
use App\Models\EventBudgetItem;
use App\Models\EventChecklist;
use App\Models\EventChecklistItem;
use App\Models\EventCommitteeMember;
use App\Models\EventMilestone;
use App\Models\EventTask;
use App\Models\EventTaskDependency;
use App\Models\EventVolunteerRole;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventPlanningService
{
    public function __construct(
        protected EventTimelineService $timeline,
        protected EventChecklistService $checklists
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public function generateCode(string $tenantId): string
    {
        $prefix = 'EVT-'.now()->format('Y').'-';

        do {
            $codes = Event::where('tenant_id', $tenantId)
                ->where('code', 'like', $prefix.'%')
                ->pluck('code');
            $max = 0;
            foreach ($codes as $code) {
                $number = (int) substr((string) $code, strlen($prefix));
                if ($number > $max) {
                    $max = $number;
                }
            }
            $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
            $exists = Event::where('tenant_id', $tenantId)->where('code', $candidate)->exists();
            if ($exists) {
                $max++;
                $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
            }
        } while ($exists);

        return $candidate;
    }

    public function listEvents(string $tenantId, array $filters = []): LengthAwarePaginator
    {
        $query = Event::where('tenant_id', $tenantId)
            ->with([
                'organizer:id,name_en,name_bn,email,phone',
                'departmentHead:id,name_en,name_bn',
            ])
            ->withCount(['committeeMembers', 'tasks', 'checklists', 'milestones'])
            ->withExists(['budget as has_budget']);

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($q) use ($search) {
                $q->where('name_en', 'like', '%'.$search.'%')
                    ->orWhere('name_bn', 'like', '%'.$search.'%')
                    ->orWhere('code', 'like', '%'.$search.'%')
                    ->orWhere('organizer_name', 'like', '%'.$search.'%');
            });
        }
        foreach (['status', 'approval_status', 'event_type', 'category', 'scale', 'visibility'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['from'])) {
            $query->where('start_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }
        if (! empty($filters['to'])) {
            $query->where('start_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }

        $sortBy = $filters['sort_by'] ?? 'start_at';
        $sortDir = strtolower($filters['sort_dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        if (! in_array($sortBy, ['start_at', 'created_at', 'name_en', 'code', 'status'], true)) {
            $sortBy = 'start_at';
        }

        return $query->orderBy($sortBy, $sortDir)
            ->paginate($filters['per_page'] ?? 20);
    }

    public function showEvent(Event $event): Event
    {
        return $event->load([
            'organizer:id,name_en,name_bn,email,phone',
            'creator:id,name_en,name_bn',
            'departmentHead:id,name_en,name_bn',
            'committeeMembers.user:id,name_en,name_bn,email,phone',
            'approvalLogs.actor:id,name_en',
            'budget.items',
            'budget.revisions',
            'milestones',
            'checklists.items',
            'volunteerRoles',
        ]);
    }

    public function createEvent(string $tenantId, User $user, array $data): Event
    {
        $startAt = Carbon::parse($data['start_at']);
        $endAt = isset($data['end_at']) && $data['end_at'] !== null
            ? Carbon::parse($data['end_at'])
            : $startAt->copy()->addHour();

        if ($endAt->lessThan($startAt)) {
            $this->fail('end_at', 'End date must be after or equal to start date.');
        }

        $organizer = $this->resolveOrganizer($tenantId, $data, $user);
        $isMultiDay = array_key_exists('is_multi_day', $data)
            ? (bool) $data['is_multi_day']
            : $startAt->toDateString() !== $endAt->toDateString();

        return DB::transaction(function () use ($tenantId, $user, $data, $startAt, $endAt, $organizer, $isMultiDay) {
            $event = Event::create([
                'tenant_id' => $tenantId,
                'name_en' => $data['name_en'],
                'name_bn' => $data['name_bn'] ?? null,
                'code' => $this->generateCode($tenantId),
                'event_type' => $data['event_type'],
                'category' => $data['category'],
                'scale' => $data['scale'] ?? 'internal',
                'description' => $data['description'] ?? null,
                'objectives' => $data['objectives'] ?? null,
                'expected_outcome' => $data['expected_outcome'] ?? null,
                'start_at' => $startAt,
                'end_at' => $endAt,
                'is_multi_day' => $isMultiDay,
                'venue_type' => $data['venue_type'] ?? 'school',
                'venue_room' => $data['venue_room'] ?? null,
                'venue_name' => $data['venue_name'] ?? null,
                'venue_address' => $data['venue_address'] ?? null,
                'online_platform' => $data['online_platform'] ?? null,
                'online_link' => $data['online_link'] ?? null,
                'expected_attendees' => $data['expected_attendees'] ?? null,
                'max_capacity' => $data['max_capacity'] ?? null,
                'organizer_id' => $organizer['id'],
                'organizer_name' => $organizer['name'],
                'status' => Event::STATUS_DRAFT,
                'approval_status' => Event::APPROVAL_DRAFT,
                'visibility' => $data['visibility'] ?? 'private',
                'cover_image' => $data['cover_image'] ?? null,
                'banner_image' => $data['banner_image'] ?? null,
                'banner_design' => $data['banner_design'] ?? null,
                'created_by' => $user->id,
            ]);

            if (! empty($data['committee_members']) && is_array($data['committee_members'])) {
                $this->syncCommitteeMembers($event, $data['committee_members']);
            }

            $this->timeline->seedDefaultMilestones($event);

            if (! ($data['skip_default_checklists'] ?? false)) {
                $this->checklists->seedDefaults($event);
            }

            return $event;
        });
    }

    public function updateEvent(Event $event, User $user, array $data): Event
    {
        if ($event->isLocked()) {
            $this->fail('event', 'Completed or cancelled events cannot be edited.');
        }

        $startAt = array_key_exists('start_at', $data) && $data['start_at'] !== null
            ? Carbon::parse($data['start_at'])
            : $event->start_at;
        $endAt = array_key_exists('end_at', $data) && $data['end_at'] !== null
            ? Carbon::parse($data['end_at'])
            : $event->end_at;

        if ($startAt && $endAt && $endAt->lessThan($startAt)) {
            $this->fail('end_at', 'End date must be after or equal to start date.');
        }

        $updates = [];
        $fields = [
            'name_en', 'name_bn', 'event_type', 'category', 'scale', 'description', 'objectives',
            'expected_outcome', 'venue_type', 'venue_room', 'venue_name', 'venue_address',
            'online_platform', 'online_link', 'expected_attendees', 'max_capacity', 'visibility',
            'cover_image', 'banner_image', 'banner_design',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (array_key_exists('start_at', $data) && $data['start_at'] !== null) {
            $updates['start_at'] = $startAt;
        }
        if (array_key_exists('end_at', $data) && $data['end_at'] !== null) {
            $updates['end_at'] = $endAt;
        }
        if (array_key_exists('is_multi_day', $data)) {
            $updates['is_multi_day'] = (bool) $data['is_multi_day'];
        } elseif ((array_key_exists('start_at', $data) || array_key_exists('end_at', $data)) && $startAt && $endAt) {
            $updates['is_multi_day'] = $startAt->toDateString() !== $endAt->toDateString();
        }

        if (array_key_exists('organizer_id', $data) || array_key_exists('organizer_name', $data)) {
            $organizer = $this->resolveOrganizer($event->tenant_id, [
                'organizer_id' => $data['organizer_id'] ?? $event->organizer_id,
                'organizer_name' => $data['organizer_name'] ?? $event->organizer_name,
            ], $user);
            $updates['organizer_id'] = $organizer['id'];
            $updates['organizer_name'] = $organizer['name'];
        }

        return DB::transaction(function () use ($event, $updates, $data) {
            if ($updates !== []) {
                $event->update($updates);
            }
            if (array_key_exists('committee_members', $data) && is_array($data['committee_members'])) {
                $this->syncCommitteeMembers($event, $data['committee_members']);
            }

            return $event->fresh();
        });
    }

    public function deleteEvent(Event $event): void
    {
        $event->delete();
    }

    private function resolveOrganizer(string $tenantId, array $data, User $actor): array
    {
        if (! empty($data['organizer_id'])) {
            $user = User::where('tenant_id', $tenantId)->where('id', $data['organizer_id'])->first();
            if (! $user) {
                $this->fail('organizer_id', 'Organizer not found in this school.');
            }

            return ['id' => $user->id, 'name' => $data['organizer_name'] ?? $user->name_en];
        }

        return [
            'id' => $actor->id,
            'name' => $data['organizer_name'] ?? $actor->name_en,
        ];
    }

    // ── Committee ────────────────────────────────────────────────────────

    public function syncCommitteeMembers(Event $event, array $members): void
    {
        EventCommitteeMember::where('event_id', $event->id)->delete();

        foreach ($members as $member) {
            if (empty($member['name']) && empty($member['user_id'])) {
                continue;
            }
            $this->createCommitteeRow($event, $member);
        }
    }

    private function createCommitteeRow(Event $event, array $member): EventCommitteeMember
    {
        $userId = $member['user_id'] ?? null;
        $name = $member['name'] ?? null;
        $phone = $member['phone'] ?? null;
        $email = $member['email'] ?? null;

        if ($userId) {
            $user = User::where('tenant_id', $event->tenant_id)->where('id', $userId)->first();
            if (! $user) {
                $this->fail('committee_members', 'Committee member user not found in this school.');
            }
            $name = $name ?: $user->name_en;
            $phone = $phone ?: $user->phone;
            $email = $email ?: $user->email;
        }

        if (! $name) {
            $this->fail('committee_members', 'Each committee member needs a name.');
        }

        return EventCommitteeMember::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'user_id' => $userId,
            'name' => $name,
            'role' => $member['role'] ?? null,
            'phone' => $phone,
            'email' => $email,
            'responsibilities' => $member['responsibilities'] ?? null,
            'is_lead' => (bool) ($member['is_lead'] ?? false),
        ]);
    }

    public function addCommitteeMember(Event $event, array $data): EventCommitteeMember
    {
        if (empty($data['name']) && empty($data['user_id'])) {
            $this->fail('name', 'Committee member name is required.');
        }

        return $this->createCommitteeRow($event, $data);
    }

    public function updateCommitteeMember(EventCommitteeMember $member, array $data): EventCommitteeMember
    {
        $updates = [];
        foreach (['name', 'role', 'phone', 'email', 'responsibilities'] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }
        if (array_key_exists('is_lead', $data)) {
            $updates['is_lead'] = (bool) $data['is_lead'];
        }
        if (array_key_exists('user_id', $data)) {
            if ($data['user_id'] !== null) {
                $user = User::where('tenant_id', $member->tenant_id)->where('id', $data['user_id'])->first();
                if (! $user) {
                    $this->fail('user_id', 'Committee member user not found in this school.');
                }
                $updates['user_id'] = $user->id;
                $updates['name'] = $updates['name'] ?? $user->name_en;
                $updates['phone'] = $updates['phone'] ?? $user->phone;
                $updates['email'] = $updates['email'] ?? $user->email;
            } else {
                $updates['user_id'] = null;
            }
        }

        $member->update($updates);

        return $member->fresh();
    }

    public function deleteCommitteeMember(EventCommitteeMember $member): void
    {
        $member->delete();
    }

    // ── Approval Workflow ────────────────────────────────────────────────

    public function submitForApproval(Event $event, User $user, array $data = []): Event
    {
        if (! in_array($event->approval_status, [Event::APPROVAL_DRAFT, Event::APPROVAL_REJECTED], true)) {
            $this->fail('approval_status', 'Only draft or returned events can be submitted for approval.');
        }
        if ($event->status !== Event::STATUS_DRAFT) {
            $this->fail('status', 'Only draft events can be submitted for approval.');
        }

        $updates = [
            'approval_status' => Event::APPROVAL_PENDING_REVIEW,
            'submitted_by' => $user->id,
            'submitted_at' => now(),
            'rejection_reason' => null,
            'rejected_by' => null,
            'rejected_at' => null,
            'department_head_reviewed_by' => null,
            'department_head_reviewed_at' => null,
            'department_head_comments' => null,
        ];

        if (! empty($data['department_head_id'])) {
            $head = User::where('tenant_id', $event->tenant_id)->where('id', $data['department_head_id'])->first();
            if (! $head) {
                $this->fail('department_head_id', 'Department head not found in this school.');
            }
            $updates['department_head_id'] = $head->id;
        }

        $event->update($updates);
        $this->log($event, EventApprovalLog::ACTION_SUBMITTED, $user, $data['note'] ?? null);

        return $event->fresh();
    }

    public function departmentReview(Event $event, User $user, bool $forward, ?string $comments = null): Event
    {
        if ($event->approval_status !== Event::APPROVAL_PENDING_REVIEW) {
            $this->fail('approval_status', 'Event is not pending department head review.');
        }

        if ($forward) {
            $event->update([
                'approval_status' => Event::APPROVAL_DEPARTMENT_APPROVED,
                'department_head_id' => $event->department_head_id ?? $user->id,
                'department_head_reviewed_by' => $user->id,
                'department_head_reviewed_at' => now(),
                'department_head_comments' => $comments,
            ]);
            $this->log($event, EventApprovalLog::ACTION_DEPARTMENT_FORWARDED, $user, $comments);
        } else {
            $reason = $comments ?: 'Rejected by department head review.';
            $event->update([
                'approval_status' => Event::APPROVAL_REJECTED,
                'status' => Event::STATUS_DRAFT,
                'department_head_id' => $event->department_head_id ?? $user->id,
                'department_head_reviewed_by' => $user->id,
                'department_head_reviewed_at' => now(),
                'department_head_comments' => $comments,
                'rejected_by' => $user->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);
            $this->log($event, EventApprovalLog::ACTION_DEPARTMENT_REJECTED, $user, $comments);
        }

        return $event->fresh();
    }

    public function approveEvent(Event $event, User $user, ?string $comments = null): Event
    {
        if ($event->approval_status !== Event::APPROVAL_DEPARTMENT_APPROVED) {
            $this->fail('approval_status', 'Event must be reviewed and forwarded by the department head before final approval.');
        }

        $event->update([
            'approval_status' => Event::APPROVAL_APPROVED,
            'status' => Event::STATUS_PLANNING,
            'approved_by' => $user->id,
            'approved_at' => now(),
            'approval_comments' => $comments,
            'rejection_reason' => null,
            'rejected_by' => null,
            'rejected_at' => null,
        ]);
        $this->log($event, EventApprovalLog::ACTION_APPROVED, $user, $comments);

        return $event->fresh();
    }

    public function rejectEvent(Event $event, User $user, string $reason): Event
    {
        if (! in_array($event->approval_status, [Event::APPROVAL_PENDING_REVIEW, Event::APPROVAL_DEPARTMENT_APPROVED], true)) {
            $this->fail('approval_status', 'Only events pending review can be rejected.');
        }
        if (trim($reason) === '') {
            $this->fail('reason', 'Rejection reason is required.');
        }

        $event->update([
            'approval_status' => Event::APPROVAL_REJECTED,
            'status' => Event::STATUS_DRAFT,
            'rejected_by' => $user->id,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ]);
        $this->log($event, EventApprovalLog::ACTION_REJECTED, $user, $reason);

        return $event->fresh();
    }

    public function updateStatus(Event $event, User $user, array $data): Event
    {
        $status = $data['status'] ?? null;
        if (! in_array($status, Event::STATUSES, true)) {
            $this->fail('status', 'Invalid event status.');
        }
        if ($status === Event::STATUS_APPROVED && $event->approval_status !== Event::APPROVAL_APPROVED) {
            $this->fail('status', 'Use the event approval workflow to move an event to approved.');
        }

        $updates = ['status' => $status];
        $meta = ['from' => $event->status, 'to' => $status];

        if ($status === Event::STATUS_CANCELLED) {
            if (empty($data['cancelled_reason'])) {
                $this->fail('cancelled_reason', 'Cancellation reason is required.');
            }
            $updates['cancelled_reason'] = $data['cancelled_reason'];
            $meta['reason'] = $data['cancelled_reason'];
        }
        if ($status === Event::STATUS_POSTPONED) {
            if (empty($data['postponed_reason'])) {
                $this->fail('postponed_reason', 'Postponement reason is required.');
            }
            $updates['postponed_reason'] = $data['postponed_reason'];
            $meta['reason'] = $data['postponed_reason'];
            if (! empty($data['new_start_at'])) {
                $newStart = Carbon::parse($data['new_start_at']);
                $newEnd = ! empty($data['new_end_at'])
                    ? Carbon::parse($data['new_end_at'])
                    : $newStart->copy()->addHour();
                if ($newEnd->lessThan($newStart)) {
                    $this->fail('new_end_at', 'New end date must be after or equal to new start date.');
                }
                $updates['postponed_to'] = $newStart;
                $updates['start_at'] = $newStart;
                $updates['end_at'] = $newEnd;
                $updates['is_multi_day'] = $newStart->toDateString() !== $newEnd->toDateString();
                $meta['postponed_to'] = $newStart->toIso8601String();
            }
        }

        $event->update($updates);
        $this->log($event, EventApprovalLog::ACTION_STATUS_CHANGED, $user, $data['note'] ?? null, $meta);

        return $event->fresh();
    }

    private function log(Event $event, string $action, User $actor, ?string $comments = null, array $metadata = []): EventApprovalLog
    {
        $role = $actor->roles()->value('slug');

        return EventApprovalLog::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'action' => $action,
            'actor_id' => $actor->id,
            'actor_name' => $actor->name_en,
            'actor_role' => $role ?: $actor->user_type,
            'comments' => $comments,
            'metadata' => $metadata !== [] ? $metadata : null,
        ]);
    }

    // ── Duplication ──────────────────────────────────────────────────────

    public function duplicateEvent(Event $source, User $user, array $data): Event
    {
        $source->loadMissing(['budget.items', 'tasks.dependencies', 'checklists.items', 'volunteerRoles']);

        $startAt = Carbon::parse($data['start_at']);
        $endAt = isset($data['end_at']) && $data['end_at'] !== null
            ? Carbon::parse($data['end_at'])
            : $startAt->copy()->addHour();
        if ($endAt->lessThan($startAt)) {
            $this->fail('end_at', 'End date must be after or equal to start date.');
        }

        $copyBudget = (bool) ($data['copy_budget_structure'] ?? false);
        $copyTasks = (bool) ($data['copy_tasks'] ?? false);
        $copyChecklist = (bool) ($data['copy_checklist'] ?? false);
        $copyVolunteerRoles = (bool) ($data['copy_volunteer_roles'] ?? false);

        $delta = 0;
        if ($source->start_at) {
            $delta = $startAt->timestamp - $source->start_at->timestamp;
        }

        $result = DB::transaction(function () use (
            $source, $user, $data, $startAt, $endAt, $copyBudget, $copyTasks, $copyChecklist, $copyVolunteerRoles, $delta
        ) {
            $new = $this->createEvent($source->tenant_id, $user, [
                'name_en' => $data['name_en'] ?? ('Copy of '.$source->name_en),
                'name_bn' => $data['name_bn'] ?? $source->name_bn,
                'event_type' => $data['event_type'] ?? $source->event_type,
                'category' => $data['category'] ?? $source->category,
                'scale' => $data['scale'] ?? $source->scale,
                'description' => $data['description'] ?? $source->description,
                'objectives' => $data['objectives'] ?? $source->objectives,
                'expected_outcome' => $data['expected_outcome'] ?? $source->expected_outcome,
                'start_at' => $startAt,
                'end_at' => $endAt,
                'is_multi_day' => $startAt->toDateString() !== $endAt->toDateString(),
                'venue_type' => $data['venue_type'] ?? $source->venue_type,
                'venue_room' => $data['venue_room'] ?? $source->venue_room,
                'venue_name' => $data['venue_name'] ?? $source->venue_name,
                'venue_address' => $data['venue_address'] ?? $source->venue_address,
                'online_platform' => $data['online_platform'] ?? $source->online_platform,
                'online_link' => $data['online_link'] ?? $source->online_link,
                'expected_attendees' => $data['expected_attendees'] ?? $source->expected_attendees,
                'max_capacity' => $data['max_capacity'] ?? $source->max_capacity,
                'organizer_id' => $data['organizer_id'] ?? ($source->organizer_id ?? $user->id),
                'organizer_name' => $data['organizer_name'] ?? $source->organizer_name,
                'visibility' => $data['visibility'] ?? $source->visibility,
                'cover_image' => $source->cover_image,
                'banner_image' => $source->banner_image,
                'banner_design' => $source->banner_design,
                'skip_default_checklists' => $copyChecklist,
            ]);

            $new->update(['duplicated_from_id' => $source->id]);

            $copied = [
                'budget_items' => 0,
                'tasks' => 0,
                'checklists' => 0,
                'checklist_items' => 0,
                'volunteer_roles' => 0,
            ];

            if ($copyChecklist) {
                if ($source->checklists->isNotEmpty()) {
                    EventChecklist::where('event_id', $new->id)->delete();
                    foreach ($source->checklists as $checklist) {
                        $newChecklist = EventChecklist::create([
                            'tenant_id' => $new->tenant_id,
                            'event_id' => $new->id,
                            'title' => $checklist->title,
                            'checklist_type' => $checklist->checklist_type,
                            'description' => $checklist->description,
                            'created_by' => $user->id,
                        ]);
                        $copied['checklists']++;
                        foreach ($checklist->items as $item) {
                            EventChecklistItem::create([
                                'tenant_id' => $new->tenant_id,
                                'checklist_id' => $newChecklist->id,
                                'event_id' => $new->id,
                                'section' => $item->section,
                                'title' => $item->title,
                                'description' => $item->description,
                                'responsible_person_id' => $item->responsible_person_id,
                                'responsible_person_name' => $item->responsible_person_name,
                                'due_date' => $item->due_date ? $item->due_date->copy()->addSeconds($delta) : null,
                                'sort_order' => $item->sort_order,
                            ]);
                            $copied['checklist_items']++;
                        }
                    }
                }
            }

            if ($copyBudget && $source->budget) {
                $newBudget = EventBudget::create([
                    'tenant_id' => $new->tenant_id,
                    'event_id' => $new->id,
                    'title' => $source->budget->title,
                    'currency' => $source->budget->currency,
                    'contingency_percent' => $source->budget->contingency_percent,
                    'status' => EventBudget::STATUS_DRAFT,
                    'notes' => $source->budget->notes,
                    'created_by' => $user->id,
                ]);
                $estimated = 0.0;
                foreach ($source->budget->items as $item) {
                    EventBudgetItem::create([
                        'tenant_id' => $new->tenant_id,
                        'budget_id' => $newBudget->id,
                        'event_id' => $new->id,
                        'category' => $item->category,
                        'sub_item_name' => $item->sub_item_name,
                        'description' => $item->description,
                        'estimated_amount' => $item->estimated_amount,
                        'approved_amount' => null,
                        'actual_amount' => 0,
                        'sort_order' => $item->sort_order,
                        'notes' => $item->notes,
                    ]);
                    $estimated += (float) $item->estimated_amount;
                    $copied['budget_items']++;
                }
                $newBudget->update([
                    'total_estimated' => round($estimated, 2),
                    'total_approved' => round($estimated, 2),
                ]);
            }

            if ($copyTasks && $source->tasks->isNotEmpty()) {
                $taskMap = [];
                foreach ($source->tasks as $task) {
                    $newTask = EventTask::create([
                        'tenant_id' => $new->tenant_id,
                        'event_id' => $new->id,
                        'title' => $task->title,
                        'description' => $task->description,
                        'category' => $task->category,
                        'priority' => $task->priority,
                        'assigned_to_type' => $task->assigned_to_type,
                        'assigned_to_id' => $task->assigned_to_id,
                        'assigned_to_name' => $task->assigned_to_name,
                        'due_at' => $task->due_at ? $task->due_at->copy()->addSeconds($delta) : null,
                        'estimated_hours' => $task->estimated_hours,
                        'resources_needed' => $task->resources_needed,
                        'budget_allocation' => $task->budget_allocation,
                        'status' => EventTask::STATUS_NOT_STARTED,
                        'sort_order' => $task->sort_order,
                        'created_by' => $user->id,
                    ]);
                    $taskMap[$task->id] = $newTask->id;
                    $copied['tasks']++;
                }
                foreach ($source->tasks as $task) {
                    foreach ($task->dependencies as $dependency) {
                        if (isset($taskMap[$dependency->id], $taskMap[$task->id])) {
                            EventTaskDependency::create([
                                'tenant_id' => $new->tenant_id,
                                'task_id' => $taskMap[$task->id],
                                'depends_on_task_id' => $taskMap[$dependency->id],
                            ]);
                        }
                    }
                }
            }

            if ($copyVolunteerRoles && $source->volunteerRoles->isNotEmpty()) {
                foreach ($source->volunteerRoles as $role) {
                    EventVolunteerRole::create([
                        'tenant_id' => $new->tenant_id,
                        'event_id' => $new->id,
                        'name' => $role->name,
                        'responsibilities' => $role->responsibilities,
                        'required_skills' => $role->required_skills,
                        'number_needed' => $role->number_needed,
                        'shift' => $role->shift,
                        'location' => $role->location,
                        'supervisor_id' => $role->supervisor_id,
                        'supervisor_name' => $role->supervisor_name,
                        'dress_code' => $role->dress_code,
                        'special_instructions' => $role->special_instructions,
                        'sort_order' => $role->sort_order,
                        'created_by' => $user->id,
                    ]);
                    $copied['volunteer_roles']++;
                }
            }

            $this->log($new, EventApprovalLog::ACTION_DUPLICATED, $user, 'Duplicated from '.$source->code, [
                'source_event_id' => $source->id,
                'source_code' => $source->code,
                'copied' => $copied,
            ]);

            return ['event' => $new, 'copied' => $copied];
        });

        return $result['event']->load(['budget.items', 'tasks', 'checklists.items', 'volunteerRoles']);
    }

    // ── Calendar / Stats ─────────────────────────────────────────────────

    public function calendar(string $tenantId, array $filters = []): array
    {
        if (! empty($filters['month'])) {
            $from = Carbon::parse($filters['month'].'-01')->startOfMonth();
            $to = $from->copy()->endOfMonth();
        } elseif (! empty($filters['from']) || ! empty($filters['to'])) {
            $from = ! empty($filters['from']) ? Carbon::parse($filters['from'])->startOfDay() : now()->startOfMonth();
            $to = ! empty($filters['to']) ? Carbon::parse($filters['to'])->endOfDay() : $from->copy()->addMonths(2)->endOfMonth();
        } else {
            $from = now()->startOfMonth();
            $to = $from->copy()->addMonths(2)->endOfMonth();
        }

        $events = Event::where('tenant_id', $tenantId)
            ->where(function ($q) {
                $q->where('approval_status', Event::APPROVAL_APPROVED)
                    ->orWhereIn('status', [
                        Event::STATUS_PLANNING,
                        Event::STATUS_APPROVED,
                        Event::STATUS_ACTIVE,
                        Event::STATUS_COMPLETED,
                    ]);
            })
            ->where('start_at', '<=', $to)
            ->where(function ($q) use ($from) {
                $q->where('end_at', '>=', $from)
                    ->orWhere(function ($q2) use ($from) {
                        $q2->whereNull('end_at')->where('start_at', '>=', $from);
                    });
            })
            ->when(! empty($filters['event_type']), fn ($q) => $q->where('event_type', $filters['event_type']))
            ->when(! empty($filters['category']), fn ($q) => $q->where('category', $filters['category']))
            ->orderBy('start_at')
            ->get();

        $days = [];
        foreach ($events as $event) {
            $cursor = $event->start_at->copy()->startOfDay();
            $last = ($event->end_at ?? $event->start_at)->copy()->startOfDay();
            $guard = 0;
            while ($cursor->lessThanOrEqualTo($last) && $guard < 62) {
                $key = $cursor->toDateString();
                $days[$key][] = [
                    'id' => $event->id,
                    'code' => $event->code,
                    'name_en' => $event->name_en,
                    'name_bn' => $event->name_bn,
                    'event_type' => $event->event_type,
                    'category' => $event->category,
                    'status' => $event->status,
                    'approval_status' => $event->approval_status,
                    'visibility' => $event->visibility,
                    'start_at' => $event->start_at?->toIso8601String(),
                    'end_at' => $event->end_at?->toIso8601String(),
                    'venue_type' => $event->venue_type,
                    'venue_room' => $event->venue_room,
                    'venue_name' => $event->venue_name,
                ];
                $cursor->addDay();
                $guard++;
            }
        }
        ksort($days);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'event_count' => $events->count(),
            'days' => $days,
            'events' => $events->map(fn (Event $event) => [
                'id' => $event->id,
                'code' => $event->code,
                'name_en' => $event->name_en,
                'name_bn' => $event->name_bn,
                'event_type' => $event->event_type,
                'category' => $event->category,
                'status' => $event->status,
                'approval_status' => $event->approval_status,
                'start_at' => $event->start_at?->toIso8601String(),
                'end_at' => $event->end_at?->toIso8601String(),
                'is_multi_day' => (bool) $event->is_multi_day,
                'venue_type' => $event->venue_type,
            ])->values()->all(),
        ];
    }

    public function stats(string $tenantId): array
    {
        $events = Event::where('tenant_id', $tenantId)->get();

        $byStatus = array_fill_keys(Event::STATUSES, 0);
        $byApproval = array_fill_keys(Event::APPROVAL_STATUSES, 0);
        $byType = [];
        $now = now();
        $upcoming = 0;
        $ongoing = 0;

        foreach ($events as $event) {
            $byStatus[$event->status] = ($byStatus[$event->status] ?? 0) + 1;
            $byApproval[$event->approval_status] = ($byApproval[$event->approval_status] ?? 0) + 1;
            $byType[$event->event_type] = ($byType[$event->event_type] ?? 0) + 1;

            $end = $event->end_at ?? $event->start_at;
            if (! in_array($event->status, [Event::STATUS_CANCELLED, Event::STATUS_COMPLETED], true)) {
                if ($event->start_at && $event->start_at->isFuture()) {
                    $upcoming++;
                } elseif ($event->start_at && $event->start_at->lessThanOrEqualTo($now)
                    && $end && $end->greaterThanOrEqualTo($now)) {
                    $ongoing++;
                }
            }
        }

        $typeBreakdown = [];
        foreach ($byType as $type => $count) {
            $typeBreakdown[] = [
                'event_type' => $type,
                'label' => Event::TYPES[$type] ?? $type,
                'count' => $count,
            ];
        }
        usort($typeBreakdown, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        return [
            'total_events' => $events->count(),
            'upcoming' => $upcoming,
            'ongoing' => $ongoing,
            'by_status' => $byStatus,
            'by_approval_status' => $byApproval,
            'by_type' => $typeBreakdown,
            'pending_approval' => $byApproval[Event::APPROVAL_PENDING_REVIEW] ?? 0,
        ];
    }
}
