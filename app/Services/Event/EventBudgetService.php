<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventBudget;
use App\Models\EventBudgetItem;
use App\Models\EventBudgetRevision;
use App\Models\EventMilestone;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventBudgetService
{
    /**
     * Default event budget categories & sub-items (Module 15 -> Budget Planning).
     */
    public const DEFAULT_STRUCTURE = [
        'venue_decoration' => [
            'label' => 'Venue & Decoration',
            'items' => ['Venue Rent', 'Stage Setup', 'Decoration Materials', 'Lighting & Sound', 'Flower & Backdrop'],
        ],
        'food_refreshment' => [
            'label' => 'Food & Refreshment',
            'items' => ['Meal/Snacks', 'Water & Beverages', 'Catering Service'],
        ],
        'prize_award' => [
            'label' => 'Prize & Award',
            'items' => ['Trophy & Medal', 'Certificate Printing', 'Cash Prize', 'Gift Items'],
        ],
        'marketing_promotion' => [
            'label' => 'Marketing & Promotion',
            'items' => ['Banner & Poster Printing', 'Invitation Card', 'Social Media', 'Photography & Videography'],
        ],
        'equipment_technology' => [
            'label' => 'Equipment & Technology',
            'items' => ['Sound System Rent', 'Projector/LED Screen', 'Camera/Video', 'PA System'],
        ],
        'transport' => [
            'label' => 'Transport',
            'items' => ['Guest Transport', 'Equipment Transport', 'Participant Transport'],
        ],
        'human_resource' => [
            'label' => 'Human Resource',
            'items' => ['External Artist/Speaker Fee', 'Security Service', 'MC/Anchor Fee', 'Technical Staff'],
        ],
        'miscellaneous' => [
            'label' => 'Miscellaneous',
            'items' => ['Contingency', 'Stationery', 'Other'],
        ],
    ];

    public const CATEGORY_COLORS = [
        'venue_decoration' => '#2563eb',
        'food_refreshment' => '#16a34a',
        'prize_award' => '#d97706',
        'marketing_promotion' => '#9333ea',
        'equipment_technology' => '#0891b2',
        'transport' => '#dc2626',
        'human_resource' => '#4f46e5',
        'miscellaneous' => '#64748b',
    ];

    public function __construct(
        protected NotificationEngine $notifications
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public function defaultItems(): array
    {
        $items = [];
        $order = 0;
        foreach (self::DEFAULT_STRUCTURE as $category => $definition) {
            foreach ($definition['items'] as $subItem) {
                $items[] = [
                    'category' => $category,
                    'sub_item_name' => $subItem,
                    'description' => null,
                    'estimated_amount' => 0,
                    'sort_order' => ++$order,
                ];
            }
        }

        return $items;
    }

    public function showBudget(Event $event): ?array
    {
        $budget = EventBudget::where('event_id', $event->id)
            ->with(['items', 'revisions' => fn ($q) => $q->orderByDesc('revision_number')])
            ->first();

        if (! $budget) {
            return null;
        }

        return [
            'budget' => $budget,
            'overview' => $this->buildOverview($event, $budget),
        ];
    }

    public function saveBudget(Event $event, User $user, array $data): EventBudget
    {
        $budget = EventBudget::where('event_id', $event->id)->first();

        if ($budget) {
            if ($budget->status === EventBudget::STATUS_SUBMITTED) {
                $this->fail('budget', 'Budget is under review and cannot be edited. Ask admin to reject or complete the review.');
            }
            if ($budget->status === EventBudget::STATUS_APPROVED) {
                $this->fail('budget', 'Approved budget is locked. Submit a budget revision request for changes.');
            }
        }

        $items = $data['items'] ?? null;
        $useDefault = (bool) ($data['use_default_structure'] ?? false);

        if ($useDefault && empty($items)) {
            $items = $this->defaultItems();
        }

        if ($items === null) {
            if (! $budget) {
                if (! $useDefault) {
                    $this->fail('items', 'Budget items are required. Provide items or set use_default_structure.');
                }
                $items = $this->defaultItems();
            } else {
                $items = $budget->items->map(fn (EventBudgetItem $item) => [
                    'category' => $item->category,
                    'sub_item_name' => $item->sub_item_name,
                    'description' => $item->description,
                    'estimated_amount' => (float) $item->estimated_amount,
                    'approved_amount' => $item->approved_amount !== null ? (float) $item->approved_amount : null,
                    'notes' => $item->notes,
                    'sort_order' => $item->sort_order,
                ])->all();
            }
        }

        if (! is_array($items) || $items === []) {
            $this->fail('items', 'At least one budget item is required.');
        }

        $contingencyPercent = array_key_exists('contingency_percent', $data)
            ? ($data['contingency_percent'] !== null ? (float) $data['contingency_percent'] : null)
            : ($budget?->contingency_percent !== null ? (float) $budget->contingency_percent : null);

        if ($contingencyPercent !== null && ($contingencyPercent < 5 || $contingencyPercent > 10)) {
            $this->fail('contingency_percent', 'Contingency percent must be between 5 and 10.');
        }

        $normalized = $this->normalizeItems($items, $contingencyPercent);

        return DB::transaction(function () use ($event, $user, $budget, $data, $normalized, $contingencyPercent) {
            if (! $budget) {
                $budget = EventBudget::create([
                    'tenant_id' => $event->tenant_id,
                    'event_id' => $event->id,
                    'title' => $data['title'] ?? $event->name_en.' Budget',
                    'currency' => $data['currency'] ?? 'BDT',
                    'contingency_percent' => $contingencyPercent,
                    'status' => EventBudget::STATUS_DRAFT,
                    'notes' => $data['notes'] ?? null,
                    'created_by' => $user->id,
                ]);
            } else {
                $budget->update([
                    'title' => $data['title'] ?? $budget->title,
                    'currency' => $data['currency'] ?? $budget->currency,
                    'contingency_percent' => $contingencyPercent,
                    'notes' => array_key_exists('notes', $data) ? $data['notes'] : $budget->notes,
                    'status' => EventBudget::STATUS_DRAFT,
                    'rejection_reason' => null,
                    'rejected_by' => null,
                    'rejected_at' => null,
                ]);
            }

            EventBudgetItem::where('budget_id', $budget->id)->delete();
            $this->insertItems($budget, $event, $normalized);
            $this->recalculate($budget);

            return $budget->fresh(['items', 'revisions']);
        });
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function normalizeItems(array $items, ?float $contingencyPercent): array
    {
        $normalized = [];
        $order = 0;

        foreach (array_values($items) as $item) {
            $category = $item['category'] ?? null;
            if (! $category || ! array_key_exists($category, self::DEFAULT_STRUCTURE)) {
                $this->fail('items', 'Invalid budget category: '.($category ?? 'empty').'.');
            }
            $name = trim((string) ($item['sub_item_name'] ?? ''));
            if ($name === '') {
                $this->fail('items', 'Each budget item needs a sub-item name.');
            }
            $estimated = (float) ($item['estimated_amount'] ?? 0);
            if ($estimated < 0) {
                $this->fail('items', 'Estimated amount cannot be negative.');
            }
            $approved = array_key_exists('approved_amount', $item) && $item['approved_amount'] !== null
                ? (float) $item['approved_amount']
                : null;
            if ($approved !== null && $approved < 0) {
                $this->fail('items', 'Approved amount cannot be negative.');
            }

            $normalized[] = [
                'category' => $category,
                'sub_item_name' => $name,
                'description' => $item['description'] ?? null,
                'estimated_amount' => round($estimated, 2),
                'approved_amount' => $approved !== null ? round($approved, 2) : null,
                'actual_amount' => round((float) ($item['actual_amount'] ?? 0), 2),
                'notes' => $item['notes'] ?? null,
                'sort_order' => isset($item['sort_order']) ? (int) $item['sort_order'] : ++$order,
            ];
        }

        if ($contingencyPercent !== null) {
            $otherTotal = 0.0;
            foreach ($normalized as $index => $item) {
                if (str_contains(strtolower($item['sub_item_name']), 'contingency')) {
                    continue;
                }
                $otherTotal += (float) $item['estimated_amount'];
            }
            $contingencyAmount = round($otherTotal * $contingencyPercent / 100, 2);
            $found = false;
            foreach ($normalized as $index => $item) {
                if (str_contains(strtolower($item['sub_item_name']), 'contingency')) {
                    $normalized[$index]['estimated_amount'] = $contingencyAmount;
                    $found = true;
                }
            }
            if (! $found) {
                $normalized[] = [
                    'category' => 'miscellaneous',
                    'sub_item_name' => 'Contingency',
                    'description' => 'Auto calculated contingency ('.$contingencyPercent.'%)',
                    'estimated_amount' => $contingencyAmount,
                    'approved_amount' => null,
                    'actual_amount' => 0,
                    'notes' => null,
                    'sort_order' => count($normalized) + 1,
                ];
            }
        }

        return $normalized;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function insertItems(EventBudget $budget, Event $event, array $items): void
    {
        foreach ($items as $item) {
            EventBudgetItem::create([
                'tenant_id' => $event->tenant_id,
                'budget_id' => $budget->id,
                'event_id' => $event->id,
                'category' => $item['category'],
                'sub_item_name' => $item['sub_item_name'],
                'description' => $item['description'] ?? null,
                'estimated_amount' => $item['estimated_amount'] ?? 0,
                'approved_amount' => $item['approved_amount'] ?? null,
                'actual_amount' => $item['actual_amount'] ?? 0,
                'sort_order' => $item['sort_order'] ?? 0,
                'notes' => $item['notes'] ?? null,
            ]);
        }
    }

    public function recalculate(EventBudget $budget): EventBudget
    {
        $items = EventBudgetItem::where('budget_id', $budget->id)->get();
        $estimated = 0.0;
        $approved = 0.0;
        $used = 0.0;

        foreach ($items as $item) {
            $estimated += (float) $item->estimated_amount;
            $approved += $item->effectiveApproved();
            $used += (float) $item->actual_amount;
        }

        $budget->update([
            'total_estimated' => round($estimated, 2),
            'total_approved' => round($approved, 2),
            'total_used' => round($used, 2),
        ]);

        return $budget->fresh();
    }

    public function submitBudget(Event $event, User $user): EventBudget
    {
        $budget = $this->requireBudget($event);

        if (! $budget->isEditable()) {
            $this->fail('budget', 'Only draft or rejected budgets can be submitted for approval.');
        }

        $this->recalculate($budget);
        $budget->refresh();

        if ($budget->items()->count() === 0) {
            $this->fail('items', 'Add at least one budget item before submitting.');
        }
        if ((float) $budget->total_estimated <= 0) {
            $this->fail('total_estimated', 'Estimated budget total must be greater than zero before submission.');
        }

        $budget->update([
            'status' => EventBudget::STATUS_SUBMITTED,
            'submitted_by' => $user->id,
            'submitted_at' => now(),
            'rejection_reason' => null,
            'rejected_by' => null,
            'rejected_at' => null,
        ]);

        return $budget->fresh(['items', 'revisions']);
    }

    public function reviewBudget(Event $event, User $user, array $data): EventBudget
    {
        $budget = $this->requireBudget($event);

        if ($budget->status !== EventBudget::STATUS_SUBMITTED) {
            $this->fail('budget', 'Only submitted budgets can be reviewed or negotiated.');
        }

        return DB::transaction(function () use ($budget, $user, $data) {
            foreach ((array) ($data['items'] ?? []) as $item) {
                if (empty($item['id'])) {
                    continue;
                }
                $budgetItem = EventBudgetItem::where('budget_id', $budget->id)
                    ->where('id', $item['id'])
                    ->first();
                if (! $budgetItem) {
                    $this->fail('items', 'Budget item not found for review.');
                }
                $updates = [];
                if (array_key_exists('approved_amount', $item)) {
                    if ($item['approved_amount'] !== null && (float) $item['approved_amount'] < 0) {
                        $this->fail('items', 'Approved amount cannot be negative.');
                    }
                    $updates['approved_amount'] = $item['approved_amount'] !== null
                        ? round((float) $item['approved_amount'], 2)
                        : null;
                }
                if (array_key_exists('estimated_amount', $item) && $item['estimated_amount'] !== null) {
                    if ((float) $item['estimated_amount'] < 0) {
                        $this->fail('items', 'Estimated amount cannot be negative.');
                    }
                    $updates['estimated_amount'] = round((float) $item['estimated_amount'], 2);
                }
                if (array_key_exists('notes', $item)) {
                    $updates['notes'] = $item['notes'];
                }
                if ($updates !== []) {
                    $budgetItem->update($updates);
                }
            }

            $budget->update([
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'review_notes' => $data['review_notes'] ?? $data['comments'] ?? $budget->review_notes,
            ]);

            $this->recalculate($budget);

            return $budget->fresh(['items', 'revisions']);
        });
    }

    public function approveBudget(Event $event, User $user, ?string $comments = null): EventBudget
    {
        $budget = $this->requireBudget($event);

        if ($budget->status !== EventBudget::STATUS_SUBMITTED) {
            $this->fail('budget', 'Only submitted budgets can be approved.');
        }

        return DB::transaction(function () use ($event, $budget, $user, $comments) {
            foreach (EventBudgetItem::where('budget_id', $budget->id)->get() as $item) {
                if ($item->approved_amount === null) {
                    $item->update(['approved_amount' => $item->estimated_amount]);
                }
            }

            $this->recalculate($budget);

            $budget->update([
                'status' => EventBudget::STATUS_APPROVED,
                'approved_by' => $user->id,
                'approved_at' => now(),
                'locked_by' => $user->id,
                'locked_at' => now(),
                'review_notes' => $comments ?? $budget->review_notes,
                'rejection_reason' => null,
            ]);

            EventMilestone::where('event_id', $event->id)
                ->where('milestone_type', 'budget_approved')
                ->where('status', EventMilestone::STATUS_PENDING)
                ->update([
                    'status' => EventMilestone::STATUS_COMPLETED,
                    'completed_at' => now(),
                ]);

            return $budget->fresh(['items', 'revisions']);
        });
    }

    public function rejectBudget(Event $event, User $user, string $reason): EventBudget
    {
        $budget = $this->requireBudget($event);

        if ($budget->status !== EventBudget::STATUS_SUBMITTED) {
            $this->fail('budget', 'Only submitted budgets can be rejected.');
        }

        $budget->update([
            'status' => EventBudget::STATUS_REJECTED,
            'rejected_by' => $user->id,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ]);

        return $budget->fresh(['items', 'revisions']);
    }

    public function requestRevision(Event $event, User $user, array $data): EventBudgetRevision
    {
        $budget = $this->requireBudget($event);

        if ($budget->status !== EventBudget::STATUS_APPROVED) {
            $this->fail('budget', 'Budget revisions are allowed only after the budget is approved.');
        }

        $pending = EventBudgetRevision::where('budget_id', $budget->id)
            ->where('status', EventBudgetRevision::STATUS_PENDING)
            ->exists();
        if ($pending) {
            $this->fail('revision', 'A budget revision is already pending approval.');
        }

        $items = $data['items'] ?? null;
        if (! is_array($items) || $items === []) {
            $this->fail('items', 'Revision items are required.');
        }
        if (empty($data['reason'])) {
            $this->fail('reason', 'Revision reason is required.');
        }

        $contingencyPercent = $budget->contingency_percent !== null ? (float) $budget->contingency_percent : null;
        $normalized = $this->normalizeItems($items, $contingencyPercent);

        $previousSnapshot = EventBudgetItem::where('budget_id', $budget->id)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (EventBudgetItem $item) => [
                'category' => $item->category,
                'sub_item_name' => $item->sub_item_name,
                'description' => $item->description,
                'estimated_amount' => (float) $item->estimated_amount,
                'approved_amount' => $item->approved_amount !== null ? (float) $item->approved_amount : null,
                'actual_amount' => (float) $item->actual_amount,
                'sort_order' => $item->sort_order,
                'notes' => $item->notes,
            ])->all();

        $newTotal = 0.0;
        foreach ($normalized as $item) {
            $newTotal += $item['approved_amount'] !== null ? (float) $item['approved_amount'] : (float) $item['estimated_amount'];
        }
        $previousTotal = (float) $budget->total_approved;

        return EventBudgetRevision::create([
            'tenant_id' => $event->tenant_id,
            'budget_id' => $budget->id,
            'event_id' => $event->id,
            'revision_number' => $budget->revision_count + 1,
            'reason' => $data['reason'],
            'change_summary' => $data['change_summary'] ?? null,
            'previous_total' => round($previousTotal, 2),
            'new_total' => round($newTotal, 2),
            'difference' => round($newTotal - $previousTotal, 2),
            'previous_snapshot' => $previousSnapshot,
            'proposed_snapshot' => $normalized,
            'status' => EventBudgetRevision::STATUS_PENDING,
            'requested_by' => $user->id,
            'requested_at' => now(),
        ]);
    }

    public function approveRevision(Event $event, EventBudgetRevision $revision, User $user, ?string $comments = null): EventBudgetRevision
    {
        if ($revision->event_id !== $event->id) {
            abort(404);
        }
        if ($revision->status !== EventBudgetRevision::STATUS_PENDING) {
            $this->fail('revision', 'Only pending revisions can be approved.');
        }

        $budget = $this->requireBudget($event);

        DB::transaction(function () use ($event, $budget, $revision, $user, $comments) {
            EventBudgetItem::where('budget_id', $budget->id)->delete();
            $this->insertItems($budget, $event, $revision->proposed_snapshot ?? []);
            $this->recalculate($budget);

            $budget->update([
                'revision_count' => $revision->revision_number,
                'locked_by' => $user->id,
                'locked_at' => now(),
            ]);

            $revision->update([
                'status' => EventBudgetRevision::STATUS_APPROVED,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
                'review_comments' => $comments,
            ]);
        });

        return $revision->fresh();
    }

    public function rejectRevision(Event $event, EventBudgetRevision $revision, User $user, ?string $comments = null): EventBudgetRevision
    {
        if ($revision->event_id !== $event->id) {
            abort(404);
        }
        if ($revision->status !== EventBudgetRevision::STATUS_PENDING) {
            $this->fail('revision', 'Only pending revisions can be rejected.');
        }

        $revision->update([
            'status' => EventBudgetRevision::STATUS_REJECTED,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
            'review_comments' => $comments,
        ]);

        return $revision->fresh();
    }

    public function buildOverview(Event $event, EventBudget $budget): array
    {
        $items = EventBudgetItem::where('budget_id', $budget->id)->orderBy('sort_order')->get();

        $categories = [];
        $totalEstimated = 0.0;
        $totalApproved = 0.0;
        $totalUsed = 0.0;
        $warnings = [];

        foreach (self::DEFAULT_STRUCTURE as $category => $definition) {
            $categoryItems = $items->where('category', $category);
            $estimated = 0.0;
            $approved = 0.0;
            $used = 0.0;
            foreach ($categoryItems as $item) {
                $estimated += (float) $item->estimated_amount;
                $approved += $item->effectiveApproved();
                $used += (float) $item->actual_amount;
            }

            $available = round($approved - $used, 2);
            $usedPercent = $approved > 0
                ? round($used / $approved * 100, 2)
                : ($used > 0 ? 100.0 : 0.0);

            $row = [
                'category' => $category,
                'label' => $definition['label'],
                'color' => self::CATEGORY_COLORS[$category] ?? '#64748b',
                'item_count' => $categoryItems->count(),
                'estimated_amount' => round($estimated, 2),
                'approved_amount' => round($approved, 2),
                'used_amount' => round($used, 2),
                'available_amount' => $available,
                'used_percent' => $usedPercent,
                'over_budget' => $used > $approved && $approved >= 0 && $used > 0,
                'warning' => $usedPercent >= EventBudget::WARNING_THRESHOLD,
                'status' => $usedPercent > 100 ? 'over_budget' : ($usedPercent >= 90 ? 'warning' : 'safe'),
            ];

            if ($row['warning']) {
                $warnings[] = $row;
            }

            $categories[] = $row;
            $totalEstimated += $estimated;
            $totalApproved += $approved;
            $totalUsed += $used;
        }

        $totalEstimated = round($totalEstimated, 2);
        $totalApproved = round($totalApproved, 2);
        $totalUsed = round($totalUsed, 2);
        $totalAvailable = round($totalApproved - $totalUsed, 2);
        $totalUsedPercent = $totalApproved > 0
            ? round($totalUsed / $totalApproved * 100, 2)
            : ($totalUsed > 0 ? 100.0 : 0.0);

        $pie = [];
        foreach ($categories as $row) {
            $pie[] = [
                'category' => $row['category'],
                'label' => $row['label'],
                'color' => $row['color'],
                'amount' => $row['approved_amount'],
                'percentage' => $totalApproved > 0
                    ? round($row['approved_amount'] / $totalApproved * 100, 2)
                    : 0.0,
            ];
        }

        return [
            'event_id' => $event->id,
            'budget_id' => $budget->id,
            'status' => $budget->status,
            'currency' => $budget->currency,
            'is_locked' => $budget->isLocked(),
            'totals' => [
                'estimated_amount' => $totalEstimated,
                'approved_amount' => $totalApproved,
                'used_amount' => $totalUsed,
                'available_amount' => $totalAvailable,
                'used_percent' => $totalUsedPercent,
                'variance_amount' => round($totalApproved - $totalEstimated, 2),
            ],
            'categories' => $categories,
            'pie_chart' => $pie,
            'warning_threshold' => EventBudget::WARNING_THRESHOLD,
            'warnings' => $warnings,
            'has_warning' => $warnings !== [] || $totalUsedPercent >= EventBudget::WARNING_THRESHOLD,
            'over_budget' => $totalUsed > $totalApproved && $totalUsed > 0,
            'pending_revisions' => EventBudgetRevision::where('budget_id', $budget->id)
                ->where('status', EventBudgetRevision::STATUS_PENDING)
                ->count(),
            'items' => $items->map(fn (EventBudgetItem $item) => [
                'id' => $item->id,
                'category' => $item->category,
                'category_label' => self::DEFAULT_STRUCTURE[$item->category]['label'] ?? $item->category,
                'sub_item_name' => $item->sub_item_name,
                'description' => $item->description,
                'estimated_amount' => (float) $item->estimated_amount,
                'approved_amount' => $item->approved_amount !== null ? (float) $item->approved_amount : null,
                'effective_approved_amount' => $item->effectiveApproved(),
                'actual_amount' => (float) $item->actual_amount,
                'available_amount' => round($item->effectiveApproved() - (float) $item->actual_amount, 2),
                'sort_order' => $item->sort_order,
                'notes' => $item->notes,
            ])->values()->all(),
        ];
    }

    public function overview(Event $event): array
    {
        $budget = EventBudget::where('event_id', $event->id)->first();
        if (! $budget) {
            $this->fail('budget', 'No budget has been created for this event yet.');
        }

        $overview = $this->buildOverview($event, $budget);
        $budget->update([
            'total_estimated' => $overview['totals']['estimated_amount'],
            'total_approved' => $overview['totals']['approved_amount'],
            'total_used' => $overview['totals']['used_amount'],
        ]);

        return $overview;
    }

    public function revisions(Event $event): array
    {
        $budget = $this->requireBudget($event);

        return EventBudgetRevision::where('budget_id', $budget->id)
            ->orderByDesc('revision_number')
            ->get()
            ->map(fn (EventBudgetRevision $revision) => $this->revisionPayload($revision))
            ->values()
            ->all();
    }

    private function revisionPayload(EventBudgetRevision $revision): array
    {
        return [
            'id' => $revision->id,
            'budget_id' => $revision->budget_id,
            'event_id' => $revision->event_id,
            'revision_number' => $revision->revision_number,
            'reason' => $revision->reason,
            'change_summary' => $revision->change_summary,
            'previous_total' => (float) $revision->previous_total,
            'new_total' => (float) $revision->new_total,
            'difference' => (float) $revision->difference,
            'previous_snapshot' => $revision->previous_snapshot,
            'proposed_snapshot' => $revision->proposed_snapshot,
            'status' => $revision->status,
            'requested_by' => $revision->requested_by,
            'requested_at' => $revision->requested_at?->toIso8601String(),
            'reviewed_by' => $revision->reviewed_by,
            'reviewed_at' => $revision->reviewed_at?->toIso8601String(),
            'review_comments' => $revision->review_comments,
        ];
    }

    private function requireBudget(Event $event): EventBudget
    {
        $budget = EventBudget::where('event_id', $event->id)->first();
        if (! $budget) {
            $this->fail('budget', 'No budget has been created for this event yet.');
        }

        return $budget;
    }

    /**
     * Trigger over-budget warning notification at 90% usage (Phase 4 expense entries
     * update actual_amount and the scheduler re-checks thresholds).
     */
    public function checkBudgetWarnings(?string $tenantId = null): array
    {
        $query = EventBudget::where('status', EventBudget::STATUS_APPROVED);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $notified = [];
        $reset = 0;

        foreach ($query->with(['event', 'items'])->get() as $budget) {
            $approved = 0.0;
            $used = 0.0;
            foreach ($budget->items as $item) {
                $approved += $item->effectiveApproved();
                $used += (float) $item->actual_amount;
            }
            $usage = $approved > 0 ? ($used / $approved) * 100 : ($used > 0 ? 100.0 : 0.0);
            $event = $budget->event;
            if (! $event) {
                continue;
            }

            if ($usage >= EventBudget::WARNING_THRESHOLD) {
                if ($budget->warning_notified_at === null) {
                    $variables = [
                        'event_name' => $event->name_en,
                        'event_code' => $event->code,
                        'budget_title' => $budget->title ?? ($event->name_en.' Budget'),
                        'approved_amount' => number_format($approved, 2),
                        'used_amount' => number_format($used, 2),
                        'available_amount' => number_format($approved - $used, 2),
                        'usage_percent' => number_format($usage, 2),
                        'threshold' => (string) EventBudget::WARNING_THRESHOLD,
                        'message' => sprintf(
                            '%s budget usage has reached %s%% (approved %s, used %s).',
                            $event->name_en,
                            number_format($usage, 2),
                            number_format($approved, 2),
                            number_format($used, 2)
                        ),
                    ];
                    try {
                        $this->notifications->trigger((string) $budget->tenant_id, 'event.budget.warning', $variables, []);
                    } catch (\Throwable $e) {
                        // Notification failure must not block budget alerts.
                    }
                    $budget->update(['warning_notified_at' => now()]);
                    $notified[] = [
                        'budget_id' => $budget->id,
                        'event_id' => $event->id,
                        'usage_percent' => round($usage, 2),
                    ];
                }
                $budget->update([
                    'total_estimated' => round((float) $budget->items->sum('estimated_amount'), 2),
                    'total_approved' => round($approved, 2),
                    'total_used' => round($used, 2),
                ]);
            } elseif ($budget->warning_notified_at !== null) {
                $budget->update(['warning_notified_at' => null]);
                $reset++;
            }
        }

        return [
            'notified_count' => count($notified),
            'notified' => $notified,
            'reset_count' => $reset,
        ];
    }
}
