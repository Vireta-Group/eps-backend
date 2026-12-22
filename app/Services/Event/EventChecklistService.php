<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventChecklist;
use App\Models\EventChecklistItem;
use App\Models\EventChecklistTemplate;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventChecklistService
{
    /**
     * Default pre-event (20 items), event day (13 items) and post-event (8 items)
     * checklists as described in Module 15 (Event Planning -> Checklist).
     */
    public const DEFAULTS = [
        EventChecklist::TYPE_PRE_EVENT => [
            'title' => 'Pre-event Checklist',
            'sections' => [
                'Venue & Setup' => [
                    'Venue Booking Confirmed',
                    'Venue Layout Plan Ready',
                    'Stage Setup Complete',
                    'Sound System Tested',
                    'Lighting Arranged',
                    'Decoration Complete',
                    'Seating Arrangement Done',
                    'Signage & Banner Placed',
                ],
                'Logistics' => [
                    'Invitation Sent',
                    'RSVP Tracked',
                    'Transport Arranged',
                    'Food Order Confirmed',
                    'Prize & Trophy Ready',
                    'Certificate Printed',
                    'Photography Booked',
                    'Security Arranged',
                ],
                'Communication' => [
                    'Notice Published',
                    'SMS Sent',
                    'Social Media Posted',
                    'Program Brochure Printed',
                ],
            ],
        ],
        EventChecklist::TYPE_EVENT_DAY => [
            'title' => 'Event Day Checklist',
            'sections' => [
                'Opening' => [
                    'Registration Desk Ready',
                    'Volunteer Briefed',
                    'Guest Reception Ready',
                    'MC Briefed',
                    'Sound Check Done',
                ],
                'During' => [
                    'Attendance Taken',
                    'Photography Running',
                    'Food Service Ready',
                    'Medical Team Present',
                    'Security Active',
                ],
                'Closing' => [
                    'Prize Distribution Complete',
                    'Vote of Thanks Done',
                    'Venue Cleanup Arranged',
                ],
            ],
        ],
        EventChecklist::TYPE_POST_EVENT => [
            'title' => 'Post-event Checklist',
            'sections' => [
                'Post-event' => [
                    'Venue Cleanup & Return',
                    'Rented Equipment Return',
                    'Vendor Payment Done',
                    'Photo/Video Archive',
                    'Feedback Collected',
                    'Financial Report Submitted',
                    'Event Report Written',
                    'Thank You Messages Sent',
                ],
            ],
        ],
    ];

    public function __construct(
        protected NotificationEngine $notifications
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public function seedDefaults(Event $event): Collection
    {
        $created = collect();

        foreach (self::DEFAULTS as $type => $definition) {
            $exists = EventChecklist::where('event_id', $event->id)
                ->where('checklist_type', $type)
                ->exists();
            if ($exists) {
                continue;
            }

            $checklist = EventChecklist::create([
                'tenant_id' => $event->tenant_id,
                'event_id' => $event->id,
                'title' => $definition['title'],
                'checklist_type' => $type,
                'created_by' => $event->created_by,
            ]);

            $order = 0;
            foreach ($definition['sections'] as $section => $items) {
                foreach ($items as $title) {
                    EventChecklistItem::create([
                        'tenant_id' => $event->tenant_id,
                        'checklist_id' => $checklist->id,
                        'event_id' => $event->id,
                        'section' => $section,
                        'title' => $title,
                        'sort_order' => ++$order,
                    ]);
                }
            }

            $created->push($checklist);
        }

        return $created;
    }

    public function createChecklist(Event $event, User $user, array $data): EventChecklist
    {
        $type = $data['checklist_type'] ?? EventChecklist::TYPE_CUSTOM;
        $items = $data['items'] ?? null;

        if (! empty($data['template_id'])) {
            $template = EventChecklistTemplate::where('tenant_id', $event->tenant_id)
                ->where('id', $data['template_id'])
                ->first();
            if (! $template) {
                $this->fail('template_id', 'Checklist template not found.');
            }
            $items = $items ?: ($template->items ?? []);
            $data['title'] = $data['title'] ?? $template->name;
            $type = $data['checklist_type'] ?? $template->checklist_type;
        }

        if (empty($data['title'])) {
            $this->fail('title', 'Checklist title is required.');
        }

        return DB::transaction(function () use ($event, $user, $data, $type, $items) {
            $checklist = EventChecklist::create([
                'tenant_id' => $event->tenant_id,
                'event_id' => $event->id,
                'template_id' => $data['template_id'] ?? null,
                'title' => $data['title'],
                'checklist_type' => $type,
                'description' => $data['description'] ?? null,
                'created_by' => $user->id,
            ]);

            $order = 0;
            foreach ((array) ($items ?? []) as $item) {
                if (empty($item['title'])) {
                    continue;
                }
                $this->storeItem($checklist, $event, $item, ++$order, $user);
            }

            return $checklist->load('items');
        });
    }

    public function updateChecklist(EventChecklist $checklist, array $data): EventChecklist
    {
        $checklist->update(array_filter([
            'title' => $data['title'] ?? null,
            'description' => $data['description'] ?? null,
            'checklist_type' => $data['checklist_type'] ?? null,
        ], fn ($value) => $value !== null));

        return $checklist->fresh(['items']);
    }

    public function deleteChecklist(EventChecklist $checklist): void
    {
        $checklist->delete();
    }

    public function addItem(EventChecklist $checklist, User $user, array $data): EventChecklistItem
    {
        if (empty($data['title'])) {
            $this->fail('title', 'Checklist item title is required.');
        }

        $nextOrder = (int) EventChecklistItem::where('checklist_id', $checklist->id)->max('sort_order') + 1;
        $event = Event::findOrFail($checklist->event_id);

        return $this->storeItem($checklist, $event, $data, $nextOrder, $user);
    }

    private function storeItem(EventChecklist $checklist, Event $event, array $data, int $order, User $actor): EventChecklistItem
    {
        $responsibleId = $data['responsible_person_id'] ?? null;
        $responsibleName = $data['responsible_person_name'] ?? null;

        if ($responsibleId && ! $responsibleName) {
            $responsibleName = User::where('tenant_id', $event->tenant_id)
                ->where('id', $responsibleId)
                ->value('name_en');
            if (! $responsibleName) {
                $this->fail('responsible_person_id', 'Responsible person not found in this school.');
            }
        }

        return EventChecklistItem::create([
            'tenant_id' => $event->tenant_id,
            'checklist_id' => $checklist->id,
            'event_id' => $event->id,
            'section' => $data['section'] ?? null,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'responsible_person_id' => $responsibleId,
            'responsible_person_name' => $responsibleName,
            'due_date' => $data['due_date'] ?? null,
            'notes' => $data['notes'] ?? null,
            'sort_order' => $data['sort_order'] ?? $order,
        ]);
    }

    public function updateItem(EventChecklistItem $item, User $user, array $data): EventChecklistItem
    {
        $updates = [];

        if (array_key_exists('section', $data)) {
            $updates['section'] = $data['section'];
        }
        if (! empty($data['title'])) {
            $updates['title'] = $data['title'];
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = $data['description'];
        }
        if (array_key_exists('due_date', $data)) {
            $updates['due_date'] = $data['due_date'];
        }
        if (array_key_exists('notes', $data)) {
            $updates['notes'] = $data['notes'];
        }
        if (array_key_exists('responsible_person_id', $data)) {
            $updates['responsible_person_id'] = $data['responsible_person_id'];
            $updates['responsible_person_name'] = $data['responsible_person_name'] ?? null;
            if ($data['responsible_person_id'] && empty($data['responsible_person_name'])) {
                $name = User::where('tenant_id', $item->tenant_id)
                    ->where('id', $data['responsible_person_id'])
                    ->value('name_en');
                if (! $name) {
                    $this->fail('responsible_person_id', 'Responsible person not found in this school.');
                }
                $updates['responsible_person_name'] = $name;
            }
        } elseif (array_key_exists('responsible_person_name', $data)) {
            $updates['responsible_person_name'] = $data['responsible_person_name'];
        }
        if (array_key_exists('is_completed', $data)) {
            $updates['is_completed'] = (bool) $data['is_completed'];
            $updates['completed_at'] = $data['is_completed'] ? now() : null;
            $updates['completed_by'] = $data['is_completed'] ? $user->id : null;
        }

        $item->update($updates);

        return $item->fresh();
    }

    public function toggleItem(EventChecklistItem $item, User $user, ?bool $completed = null, ?string $notes = null): EventChecklistItem
    {
        $target = $completed ?? ! $item->is_completed;

        $updates = [
            'is_completed' => $target,
            'completed_at' => $target ? now() : null,
            'completed_by' => $target ? $user->id : null,
        ];
        if ($notes !== null) {
            $updates['notes'] = $notes;
        }

        $item->update($updates);

        return $item->fresh();
    }

    public function deleteItem(EventChecklistItem $item): void
    {
        $item->delete();
    }

    public function listChecklists(Event $event): array
    {
        $checklists = EventChecklist::where('event_id', $event->id)
            ->with(['items.responsiblePerson:id,name_en,name_bn'])
            ->orderByRaw("CASE checklist_type WHEN 'pre_event' THEN 1 WHEN 'event_day' THEN 2 WHEN 'post_event' THEN 3 ELSE 4 END")
            ->orderBy('created_at')
            ->get();

        $data = $checklists->map(fn (EventChecklist $checklist) => $this->checklistPayload($checklist))->all();

        return [
            'event_id' => $event->id,
            'overall' => $this->overallStats($data),
            'checklists' => $data,
        ];
    }

    public function summary(Event $event): array
    {
        $result = $this->listChecklists($event);
        $incomplete = [];

        foreach ($result['checklists'] as $checklist) {
            foreach ($checklist['items'] as $item) {
                if (! $item['is_completed']) {
                    $incomplete[] = [
                        'checklist_id' => $checklist['id'],
                        'checklist_title' => $checklist['title'],
                        'checklist_type' => $checklist['checklist_type'],
                        'item_id' => $item['id'],
                        'section' => $item['section'],
                        'title' => $item['title'],
                        'responsible_person_name' => $item['responsible_person_name'],
                        'due_date' => $item['due_date'],
                    ];
                }
            }
        }

        return [
            'event_id' => $event->id,
            'overall' => $result['overall'],
            'checklists' => array_map(fn (array $c) => [
                'id' => $c['id'],
                'title' => $c['title'],
                'checklist_type' => $c['checklist_type'],
                'total_items' => $c['total_items'],
                'completed_items' => $c['completed_items'],
                'incomplete_items' => $c['incomplete_items'],
                'completion_percent' => $c['completion_percent'],
                'has_incomplete' => $c['has_incomplete'],
            ], $result['checklists']),
            'incomplete_items' => $incomplete,
            'incomplete_count' => count($incomplete),
        ];
    }

    private function checklistPayload(EventChecklist $checklist): array
    {
        $items = $checklist->items->map(fn (EventChecklistItem $item) => [
            'id' => $item->id,
            'section' => $item->section,
            'title' => $item->title,
            'description' => $item->description,
            'responsible_person_id' => $item->responsible_person_id,
            'responsible_person_name' => $item->responsible_person_name
                ?? $item->responsiblePerson?->name_en,
            'due_date' => $item->due_date?->toIso8601String(),
            'is_completed' => (bool) $item->is_completed,
            'completed_at' => $item->completed_at?->toIso8601String(),
            'completed_by' => $item->completed_by,
            'notes' => $item->notes,
            'sort_order' => $item->sort_order,
        ])->values()->all();

        $total = count($items);
        $completed = count(array_filter($items, fn (array $item) => $item['is_completed']));

        return [
            'id' => $checklist->id,
            'event_id' => $checklist->event_id,
            'template_id' => $checklist->template_id,
            'title' => $checklist->title,
            'checklist_type' => $checklist->checklist_type,
            'description' => $checklist->description,
            'total_items' => $total,
            'completed_items' => $completed,
            'incomplete_items' => $total - $completed,
            'completion_percent' => $total > 0 ? round(($completed / $total) * 100, 2) : 0.0,
            'has_incomplete' => $completed < $total,
            'last_alert_at' => $checklist->last_alert_at?->toIso8601String(),
            'items' => $items,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $checklists
     */
    private function overallStats(array $checklists): array
    {
        $total = array_sum(array_column($checklists, 'total_items'));
        $completed = array_sum(array_column($checklists, 'completed_items'));

        return [
            'total_items' => $total,
            'completed_items' => $completed,
            'incomplete_items' => $total - $completed,
            'completion_percent' => $total > 0 ? round(($completed / $total) * 100, 2) : 0.0,
            'checklist_count' => count($checklists),
        ];
    }

    public function saveAsTemplate(EventChecklist $checklist, User $user, array $data): EventChecklistTemplate
    {
        if (empty($data['name'])) {
            $this->fail('name', 'Template name is required.');
        }

        $items = $checklist->items()->orderBy('sort_order')->get()->map(fn (EventChecklistItem $item) => [
            'section' => $item->section,
            'title' => $item->title,
            'description' => $item->description,
            'sort_order' => $item->sort_order,
        ])->values()->all();

        return EventChecklistTemplate::create([
            'tenant_id' => $checklist->tenant_id,
            'name' => $data['name'],
            'checklist_type' => $data['checklist_type'] ?? $checklist->checklist_type,
            'description' => $data['description'] ?? $checklist->description,
            'items' => $items,
            'is_system' => false,
            'created_by' => $user->id,
        ]);
    }

    public function listTemplates(string $tenantId): Collection
    {
        return EventChecklistTemplate::where('tenant_id', $tenantId)
            ->orderByDesc('created_at')
            ->get();
    }

    public function createTemplate(string $tenantId, User $user, array $data): EventChecklistTemplate
    {
        if (empty($data['name'])) {
            $this->fail('name', 'Template name is required.');
        }

        $items = [];
        foreach ((array) ($data['items'] ?? []) as $index => $item) {
            if (empty($item['title'])) {
                continue;
            }
            $items[] = [
                'section' => $item['section'] ?? null,
                'title' => $item['title'],
                'description' => $item['description'] ?? null,
                'sort_order' => $item['sort_order'] ?? ($index + 1),
            ];
        }

        return EventChecklistTemplate::create([
            'tenant_id' => $tenantId,
            'name' => $data['name'],
            'checklist_type' => $data['checklist_type'] ?? EventChecklist::TYPE_CUSTOM,
            'description' => $data['description'] ?? null,
            'items' => $items,
            'is_system' => false,
            'created_by' => $user->id,
        ]);
    }

    public function updateTemplate(EventChecklistTemplate $template, array $data): EventChecklistTemplate
    {
        $updates = [];
        if (! empty($data['name'])) {
            $updates['name'] = $data['name'];
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = $data['description'];
        }
        if (! empty($data['checklist_type'])) {
            $updates['checklist_type'] = $data['checklist_type'];
        }
        if (array_key_exists('items', $data) && is_array($data['items'])) {
            $items = [];
            foreach ($data['items'] as $index => $item) {
                if (empty($item['title'])) {
                    continue;
                }
                $items[] = [
                    'section' => $item['section'] ?? null,
                    'title' => $item['title'],
                    'description' => $item['description'] ?? null,
                    'sort_order' => $item['sort_order'] ?? ($index + 1),
                ];
            }
            $updates['items'] = $items;
        }

        $template->update($updates);

        return $template->fresh();
    }

    public function deleteTemplate(EventChecklistTemplate $template): void
    {
        $template->delete();
    }

    /**
     * Alert for incomplete checklists (used by scheduler command and manual trigger).
     */
    public function notifyIncomplete(?string $tenantId = null): array
    {
        $query = Event::whereNotIn('status', [Event::STATUS_CANCELLED, Event::STATUS_COMPLETED]);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $results = [];
        foreach ($query->get() as $event) {
            $sent = $this->notifyEventChecklists($event, false);
            if ($sent !== []) {
                $results[$event->id] = $sent;
            }
        }

        return [
            'events_checked' => $query->count(),
            'events_alerted' => count($results),
            'alerts' => $results,
        ];
    }

    public function notifyIncompleteForEvent(Event $event, bool $ignoreSchedule = true): array
    {
        return $this->notifyEventChecklists($event, $ignoreSchedule);
    }

    private function notifyEventChecklists(Event $event, bool $ignoreSchedule): array
    {
        $now = Carbon::now();
        $start = $event->start_at;
        $end = $event->end_at ?? $event->start_at;

        $applicableTypes = [];

        if ($ignoreSchedule) {
            $applicableTypes = [
                EventChecklist::TYPE_PRE_EVENT,
                EventChecklist::TYPE_EVENT_DAY,
                EventChecklist::TYPE_POST_EVENT,
            ];
        } else {
            if ($start && $start->between($now->copy()->subHour(), $now->copy()->addDays(3))) {
                $applicableTypes[] = EventChecklist::TYPE_PRE_EVENT;
            }
            if ($event->status === Event::STATUS_ACTIVE
                || ($start && $start->isSameDay($now))
                || ($start && $start->isPast() && $end && $end->isFuture())) {
                $applicableTypes[] = EventChecklist::TYPE_EVENT_DAY;
            }
            if ($end && $end->isPast() && $end->greaterThanOrEqualTo($now->copy()->subDays(7))) {
                $applicableTypes[] = EventChecklist::TYPE_POST_EVENT;
            }
        }

        if ($applicableTypes === []) {
            return [];
        }

        $checklists = EventChecklist::where('event_id', $event->id)
            ->whereIn('checklist_type', $applicableTypes)
            ->with('items')
            ->get();

        $alerts = [];

        foreach ($checklists as $checklist) {
            $total = $checklist->items->count();
            if ($total === 0) {
                continue;
            }
            if (! $ignoreSchedule && $checklist->last_alert_at && $checklist->last_alert_at->isToday()) {
                continue;
            }

            $incomplete = $checklist->items->where('is_completed', false);
            if ($incomplete->isEmpty()) {
                continue;
            }

            $completed = $total - $incomplete->count();
            $percent = round(($completed / $total) * 100, 2);

            $userIds = array_values(array_unique(array_filter(array_merge(
                [$event->organizer_id, $event->created_by],
                $incomplete->pluck('responsible_person_id')->all()
            ))));

            $variables = [
                'event_name' => $event->name_en,
                'event_code' => $event->code,
                'checklist_title' => $checklist->title,
                'checklist_type' => $checklist->checklist_type,
                'completion_percent' => number_format($percent, 2),
                'completed_items' => (string) $completed,
                'total_items' => (string) $total,
                'incomplete_count' => (string) $incomplete->count(),
                'message' => sprintf(
                    '%s (%s): %d of %d items incomplete (%s%% complete).',
                    $checklist->title,
                    $event->name_en,
                    $incomplete->count(),
                    $total,
                    number_format($percent, 2)
                ),
            ];

            $context = $userIds !== [] ? ['user_ids' => $userIds] : [];

            try {
                $this->notifications->trigger((string) $event->tenant_id, 'event.checklist.incomplete', $variables, $context);
            } catch (\Throwable $e) {
                // Notification failure must not block checklist flow.
            }

            $checklist->update(['last_alert_at' => now()]);

            $alerts[] = [
                'checklist_id' => $checklist->id,
                'checklist_title' => $checklist->title,
                'checklist_type' => $checklist->checklist_type,
                'incomplete_count' => $incomplete->count(),
                'completion_percent' => $percent,
            ];
        }

        return $alerts;
    }
}
