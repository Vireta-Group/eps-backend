<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventBudget;
use App\Models\EventBudgetItem;
use App\Models\EventExpense;
use App\Models\EventOtherIncome;
use App\Models\EventParticipant;
use App\Models\EventPettyCash;
use App\Models\EventPettyCashTransaction;
use App\Models\EventTicketOrder;
use App\Models\EventTicketOrderItem;
use App\Models\EventTicketRefund;
use App\Models\EventVarianceAnalysis;
use App\Models\EventVendor;
use App\Models\EventVendorDispute;
use App\Models\EventVendorPayment;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventExpenseService
{
    public const VENDOR_CATEGORY_BUDGET_MAP = [
        'sound_light' => 'equipment_technology',
        'catering' => 'food_refreshment',
        'decoration' => 'venue_decoration',
        'photography' => 'marketing_promotion',
        'printing' => 'marketing_promotion',
        'transport' => 'transport',
        'custom' => 'miscellaneous',
    ];

    public const STATUS_COLORS = [
        'safe' => '#16a34a',
        'caution' => '#eab308',
        'warning' => '#f97316',
        'over_budget' => '#dc2626',
    ];

    public function __construct(
        protected NotificationEngine $notifications,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function round2(float $value): float
    {
        return round($value, 2);
    }

    private function nextNumber(string $modelClass, string $tenantId, string $column, string $prefix, int $pad = 4): string
    {
        $numbers = $modelClass::where('tenant_id', $tenantId)
            ->where($column, 'like', $prefix.'%')->pluck($column);
        $max = 0;
        foreach ($numbers as $number) {
            $suffix = substr((string) $number, strlen($prefix));
            $seq = (int) $suffix;
            if ($seq > $max) {
                $max = $seq;
            }
        }
        $candidate = $prefix.str_pad((string) ($max + 1), $pad, '0', STR_PAD_LEFT);
        while ($modelClass::where('tenant_id', $tenantId)->where($column, $candidate)->exists()) {
            $max++;
            $candidate = $prefix.str_pad((string) ($max + 1), $pad, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function statusForPercent(float $percent): array
    {
        if ($percent >= 100) {
            return ['key' => 'over_budget', 'label' => 'Over Budget', 'color' => self::STATUS_COLORS['over_budget']];
        }
        if ($percent > 90) {
            return ['key' => 'warning', 'label' => 'Warning', 'color' => self::STATUS_COLORS['warning']];
        }
        if ($percent > 70) {
            return ['key' => 'caution', 'label' => 'Caution', 'color' => self::STATUS_COLORS['caution']];
        }

        return ['key' => 'safe', 'label' => 'Safe', 'color' => self::STATUS_COLORS['safe']];
    }

    private function categoryLabel(string $category): string
    {
        return EventBudgetService::DEFAULT_STRUCTURE[$category]['label'] ?? ucwords(str_replace('_', ' ', $category));
    }

    private function categoryColor(string $category): string
    {
        return EventBudgetService::CATEGORY_COLORS[$category] ?? '#64748b';
    }

    private function derivePhase(Event $event, string $date): string
    {
        $day = Carbon::parse($date)->startOfDay();
        $start = $event->start_at ? $event->start_at->copy()->startOfDay() : now()->startOfDay();
        $end = $event->end_at ? $event->end_at->copy()->endOfDay() : $start->copy()->endOfDay();
        if ($day->lt($start)) {
            return 'pre_event';
        }
        if ($day->lte($end)) {
            return 'event_day';
        }

        return 'post_event';
    }

    // ===== Budget vs Actual & Variance =====

    public function budgetVsActual(Event $event): array
    {
        $budget = EventBudget::where('event_id', $event->id)->with('items')->first();
        $approvedExpenses = EventExpense::where('event_id', $event->id)
            ->where('approval_status', EventExpense::STATUS_APPROVED)->get();
        $pendingExpenses = EventExpense::where('event_id', $event->id)
            ->where('approval_status', EventExpense::STATUS_PENDING)->get();

        $actualByCategory = [];
        foreach ($approvedExpenses as $expense) {
            $actualByCategory[$expense->category] = ($actualByCategory[$expense->category] ?? 0) + (float) $expense->amount;
        }
        $pendingByCategory = [];
        foreach ($pendingExpenses as $expense) {
            $pendingByCategory[$expense->category] = ($pendingByCategory[$expense->category] ?? 0) + (float) $expense->amount;
        }

        $categories = array_keys(EventBudgetService::DEFAULT_STRUCTURE);
        foreach (array_keys($actualByCategory + $pendingByCategory) as $cat) {
            if (! in_array($cat, $categories, true)) {
                $categories[] = $cat;
            }
        }
        if ($budget) {
            foreach ($budget->items as $item) {
                if (! in_array($item->category, $categories, true)) {
                    $categories[] = $item->category;
                }
            }
        }

        $rows = [];
        $totalBudget = 0.0;
        $totalActual = 0.0;
        foreach ($categories as $category) {
            $items = $budget ? $budget->items->where('category', $category)->values() : collect();
            $budgetAmount = 0.0;
            foreach ($items as $item) {
                $budgetAmount += $item->effectiveApproved();
            }
            $actualAmount = $this->round2($actualByCategory[$category] ?? 0.0);
            $pendingAmount = $this->round2($pendingByCategory[$category] ?? 0.0);
            if ($budgetAmount <= 0 && $actualAmount <= 0 && $pendingAmount <= 0 && $items->isEmpty()) {
                continue;
            }
            $budgetAmount = $this->round2($budgetAmount);
            $remaining = $this->round2($budgetAmount - $actualAmount);
            $percent = $budgetAmount > 0 ? $this->round2(($actualAmount / $budgetAmount) * 100) : ($actualAmount > 0 ? 100.0 : 0.0);
            $status = $this->statusForPercent($percent);
            $itemRows = $items->map(function (EventBudgetItem $item) use ($approvedExpenses) {
                $actual = $approvedExpenses->where('budget_item_id', $item->id)->sum('amount');
                $itemBudget = $this->round2($item->effectiveApproved());
                $itemActual = $this->round2((float) $actual);
                $itemPercent = $itemBudget > 0 ? $this->round2(($itemActual / $itemBudget) * 100) : ($itemActual > 0 ? 100.0 : 0.0);

                return [
                    'id' => $item->id,
                    'sub_item_name' => $item->sub_item_name,
                    'budget_amount' => $itemBudget,
                    'actual_amount' => $itemActual,
                    'remaining' => $this->round2($itemBudget - $itemActual),
                    'percent_used' => $itemPercent,
                    'status' => $this->statusForPercent($itemPercent),
                ];
            })->all();

            $rows[] = [
                'category' => $category,
                'label' => $this->categoryLabel($category),
                'color' => $this->categoryColor($category),
                'budget_amount' => $budgetAmount,
                'actual_amount' => $actualAmount,
                'pending_amount' => $pendingAmount,
                'remaining' => $remaining,
                'percent_used' => $percent,
                'status' => $status,
                'items' => $itemRows,
            ];
            $totalBudget += $budgetAmount;
            $totalActual += $actualAmount;
        }

        $totalBudget = $this->round2($totalBudget);
        $totalActual = $this->round2($totalActual);
        $totalPercent = $totalBudget > 0 ? $this->round2(($totalActual / $totalBudget) * 100) : ($totalActual > 0 ? 100.0 : 0.0);

        return [
            'event' => [
                'id' => $event->id,
                'name_en' => $event->name_en,
                'code' => $event->code,
                'currency' => $budget?->currency ?? 'BDT',
            ],
            'budget_id' => $budget?->id,
            'budget_status' => $budget?->status,
            'has_budget' => (bool) $budget,
            'rows' => $rows,
            'totals' => [
                'budget_amount' => $totalBudget,
                'actual_amount' => $totalActual,
                'pending_amount' => $this->round2((float) $pendingExpenses->sum('amount')),
                'remaining' => $this->round2($totalBudget - $totalActual),
                'percent_used' => $totalPercent,
                'status' => $this->statusForPercent($totalPercent),
            ],
            'color_legend' => [
                ['range' => '0-70%', 'label' => 'Safe', 'color' => self::STATUS_COLORS['safe']],
                ['range' => '71-90%', 'label' => 'Caution', 'color' => self::STATUS_COLORS['caution']],
                ['range' => '91-100%', 'label' => 'Warning', 'color' => self::STATUS_COLORS['warning']],
                ['range' => '100%+', 'label' => 'Over Budget', 'color' => self::STATUS_COLORS['over_budget']],
            ],
        ];
    }

    public function computedVarianceRows(Event $event): array
    {
        $comparison = $this->budgetVsActual($event);
        $rows = [];
        foreach ($comparison['rows'] as $row) {
            $budget = (float) $row['budget_amount'];
            $actual = (float) $row['actual_amount'];
            $variance = $this->round2($budget - $actual);
            $percent = $budget > 0 ? $this->round2(($variance / $budget) * 100) : ($actual > 0 ? -100.0 : 0.0);
            if ($actual > $budget) {
                $type = EventVarianceAnalysis::TYPE_OVER_BUDGET;
            } elseif ($actual < $budget) {
                $type = EventVarianceAnalysis::TYPE_UNDER_BUDGET;
            } else {
                $type = EventVarianceAnalysis::TYPE_ON_BUDGET;
            }
            $rows[] = [
                'category' => $row['category'],
                'label' => $row['label'],
                'color' => $row['color'],
                'budget_amount' => $budget,
                'actual_amount' => $actual,
                'variance_amount' => $variance,
                'variance_percent' => $percent,
                'variance_type' => $type,
            ];
        }

        return $rows;
    }

    public function varianceReport(Event $event): array
    {
        $computed = $this->computedVarianceRows($event);
        $saved = EventVarianceAnalysis::where('event_id', $event->id)->get();
        foreach ($computed as &$row) {
            $record = $saved->first(fn (EventVarianceAnalysis $a) => $a->category === $row['category'] && $a->budget_item_id === null);
            $row['analysis_id'] = $record?->id;
            $row['variance_reason'] = $record?->variance_reason;
            $row['lesson_learned'] = $record?->lesson_learned;
            $row['action_plan'] = $record?->action_plan;
            $row['recorded_at'] = $record?->updated_at?->toIso8601String();
        }
        unset($row);

        $totalBudget = array_sum(array_column($computed, 'budget_amount'));
        $totalActual = array_sum(array_column($computed, 'actual_amount'));

        return [
            'event_id' => $event->id,
            'rows' => $computed,
            'analyses' => $saved->map(fn (EventVarianceAnalysis $a) => $this->variancePayload($a))->values()->all(),
            'totals' => [
                'budget_amount' => $this->round2($totalBudget),
                'actual_amount' => $this->round2($totalActual),
                'variance_amount' => $this->round2($totalBudget - $totalActual),
                'variance_percent' => $totalBudget > 0 ? $this->round2((($totalBudget - $totalActual) / $totalBudget) * 100) : 0.0,
            ],
        ];
    }

    public function variancePayload(EventVarianceAnalysis $analysis): array
    {
        return [
            'id' => $analysis->id,
            'event_id' => $analysis->event_id,
            'budget_item_id' => $analysis->budget_item_id,
            'category' => $analysis->category,
            'label' => $this->categoryLabel($analysis->category),
            'budget_amount' => (float) $analysis->budget_amount,
            'actual_amount' => (float) $analysis->actual_amount,
            'variance_amount' => (float) $analysis->variance_amount,
            'variance_percent' => (float) $analysis->variance_percent,
            'variance_type' => $analysis->variance_type,
            'variance_reason' => $analysis->variance_reason,
            'lesson_learned' => $analysis->lesson_learned,
            'action_plan' => $analysis->action_plan,
            'recorded_by' => $analysis->recorded_by,
            'created_at' => $analysis->created_at?->toIso8601String(),
            'updated_at' => $analysis->updated_at?->toIso8601String(),
        ];
    }

    public function saveVariance(Event $event, array $data, User $actor): EventVarianceAnalysis
    {
        $category = $data['category'] ?? null;
        $budgetItemId = $data['budget_item_id'] ?? null;
        if (! $category && ! $budgetItemId) {
            $this->fail('category', 'Category is required.');
        }
        if ($budgetItemId) {
            $item = EventBudgetItem::where('event_id', $event->id)->find($budgetItemId);
            if (! $item) {
                $this->fail('budget_item_id', 'Budget item not found for this event.');
            }
            $category = $item->category;
            $budget = $this->round2($item->effectiveApproved());
            $actual = $this->round2((float) EventExpense::where('event_id', $event->id)
                ->where('approval_status', EventExpense::STATUS_APPROVED)
                ->where('budget_item_id', $item->id)->sum('amount'));
        } else {
            $comparison = $this->budgetVsActual($event);
            $row = collect($comparison['rows'])->firstWhere('category', $category);
            if (! $row) {
                $budget = 0.0;
                $actual = $this->round2((float) EventExpense::where('event_id', $event->id)
                    ->where('approval_status', EventExpense::STATUS_APPROVED)
                    ->where('category', $category)->sum('amount'));
            } else {
                $budget = (float) $row['budget_amount'];
                $actual = (float) $row['actual_amount'];
            }
        }

        $variance = $this->round2($budget - $actual);
        $percent = $budget > 0 ? $this->round2(($variance / $budget) * 100) : ($actual > 0 ? -100.0 : 0.0);
        $type = $actual > $budget ? EventVarianceAnalysis::TYPE_OVER_BUDGET : ($actual < $budget ? EventVarianceAnalysis::TYPE_UNDER_BUDGET : EventVarianceAnalysis::TYPE_ON_BUDGET);

        $analysis = EventVarianceAnalysis::updateOrCreate(
            [
                'event_id' => $event->id,
                'category' => $category,
                'budget_item_id' => $budgetItemId,
            ],
            [
                'tenant_id' => $event->tenant_id,
                'budget_amount' => $budget,
                'actual_amount' => $actual,
                'variance_amount' => $variance,
                'variance_percent' => $percent,
                'variance_type' => $type,
                'variance_reason' => $data['variance_reason'] ?? null,
                'lesson_learned' => $data['lesson_learned'] ?? null,
                'action_plan' => $data['action_plan'] ?? null,
                'recorded_by' => $actor->id,
            ]
        );

        return $analysis->fresh();
    }

    public function deleteVariance(EventVarianceAnalysis $analysis): void
    {
        $analysis->delete();
    }

    // ===== Expense Records =====

    public function listExpenses(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventExpense::where('event_id', $event->id)
            ->with(['vendor:id,name,category', 'budgetItem:id,sub_item_name,category', 'approver:id,name_en,name_bn', 'creator:id,name_en,name_bn', 'pettyCash:id,title'])
            ->orderByDesc('expense_date')->orderByDesc('created_at');
        if (! empty($filters['approval_status'])) {
            $query->where('approval_status', $filters['approval_status']);
        }
        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (! empty($filters['payment_method'])) {
            $query->where('payment_method', $filters['payment_method']);
        }
        if (! empty($filters['expense_phase'])) {
            $query->where('expense_phase', $filters['expense_phase']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('expense_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('expense_date', '<=', $filters['date_to']);
        }
        if (isset($filters['is_petty_cash'])) {
            $query->where('is_petty_cash', (bool) $filters['is_petty_cash']);
        }
        if (! empty($filters['petty_cash_id'])) {
            $query->where('petty_cash_id', $filters['petty_cash_id']);
        }
        if (! empty($filters['vendor_id'])) {
            $query->where('vendor_id', $filters['vendor_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('expense_number', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%')
                    ->orWhere('paid_to', 'like', '%'.$search.'%')
                    ->orWhere('invoice_number', 'like', '%'.$search.'%');
            });
        }
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventExpense $expense) => $this->expensePayload($expense));

        return $paginator;
    }

    public function expensePayload(EventExpense $expense): array
    {
        $expense->loadMissing(['vendor:id,name,category', 'budgetItem:id,sub_item_name,category', 'approver:id,name_en,name_bn', 'creator:id,name_en,name_bn', 'pettyCash:id,title']);

        return [
            'id' => $expense->id,
            'event_id' => $expense->event_id,
            'expense_number' => $expense->expense_number,
            'expense_date' => $expense->expense_date?->toDateString(),
            'category' => $expense->category,
            'category_label' => $this->categoryLabel($expense->category),
            'sub_category' => $expense->sub_category,
            'description' => $expense->description,
            'amount' => (float) $expense->amount,
            'payment_method' => $expense->payment_method,
            'payment_method_label' => EventExpense::PAYMENT_METHODS[$expense->payment_method] ?? $expense->payment_method,
            'paid_to' => $expense->paid_to,
            'payee_type' => $expense->payee_type,
            'vendor_id' => $expense->vendor_id,
            'vendor_name' => $expense->vendor?->name,
            'invoice_receipt_path' => $expense->invoice_receipt_path,
            'invoice_number' => $expense->invoice_number,
            'budget_item_id' => $expense->budget_item_id,
            'budget_item_name' => $expense->budgetItem?->sub_item_name,
            'approval_status' => $expense->approval_status,
            'approved_by' => $expense->approved_by,
            'approver_name' => $expense->approver?->name_en ?? $expense->approver?->name_bn,
            'approved_at' => $expense->approved_at?->toIso8601String(),
            'rejection_reason' => $expense->rejection_reason,
            'paid_by' => $expense->paid_by,
            'is_petty_cash' => (bool) $expense->is_petty_cash,
            'petty_cash_id' => $expense->petty_cash_id,
            'petty_cash_title' => $expense->pettyCash?->title,
            'expense_phase' => $expense->expense_phase,
            'expense_phase_label' => EventExpense::PHASES[$expense->expense_phase] ?? $expense->expense_phase,
            'notes' => $expense->notes,
            'created_by' => $expense->created_by,
            'creator_name' => $expense->creator?->name_en ?? $expense->creator?->name_bn,
            'created_at' => $expense->created_at?->toIso8601String(),
        ];
    }

    private function resolveBudgetItem(Event $event, string $category, ?string $subCategory, ?string $description, ?string $budgetItemId): ?EventBudgetItem
    {
        if ($budgetItemId) {
            $item = EventBudgetItem::where('event_id', $event->id)->find($budgetItemId);
            if (! $item) {
                $this->fail('budget_item_id', 'Budget item not found for this event.');
            }
            if ($item->category !== $category) {
                $this->fail('budget_item_id', 'Budget item does not belong to the selected category.');
            }

            return $item;
        }
        $needle = strtolower(trim((string) ($subCategory ?: $description)));
        if ($needle === '') {
            return null;
        }
        $items = EventBudgetItem::where('event_id', $event->id)->where('category', $category)->get();
        foreach ($items as $item) {
            $name = strtolower($item->sub_item_name);
            if ($name === $needle || str_contains($needle, $name) || str_contains($name, $needle)) {
                return $item;
            }
        }

        return null;
    }

    public function createExpense(Event $event, array $data, User $actor): EventExpense
    {
        $category = $data['category'];
        if (! array_key_exists($category, EventBudgetService::DEFAULT_STRUCTURE)) {
            $this->fail('category', 'Invalid expense category.');
        }
        $budgetItem = $this->resolveBudgetItem(
            $event,
            $category,
            $data['sub_category'] ?? null,
            $data['description'] ?? null,
            $data['budget_item_id'] ?? null
        );

        $vendor = null;
        if (! empty($data['vendor_id'])) {
            $vendor = EventVendor::where('event_id', $event->id)->find($data['vendor_id']);
            if (! $vendor) {
                $this->fail('vendor_id', 'Vendor not found for this event.');
            }
            if ($vendor->is_blacklisted) {
                $this->fail('vendor_id', 'This vendor is blacklisted.');
            }
        }

        $isPettyCash = (bool) ($data['is_petty_cash'] ?? false);
        $pettyCash = null;
        if ($isPettyCash || ! empty($data['petty_cash_id'])) {
            $isPettyCash = true;
            if (empty($data['petty_cash_id'])) {
                $this->fail('petty_cash_id', 'Petty cash fund is required for petty cash expenses.');
            }
            $pettyCash = EventPettyCash::where('event_id', $event->id)->find($data['petty_cash_id']);
            if (! $pettyCash) {
                $this->fail('petty_cash_id', 'Petty cash fund not found for this event.');
            }
            if ($pettyCash->status !== EventPettyCash::STATUS_ACTIVE) {
                $this->fail('petty_cash_id', 'Petty cash fund is closed.');
            }
            if ((float) $pettyCash->balance < (float) $data['amount']) {
                $this->fail('amount', 'Insufficient petty cash balance (available '.number_format((float) $pettyCash->balance, 2).').');
            }
        }

        $expenseDate = $data['expense_date'];
        $expense = EventExpense::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'budget_item_id' => $budgetItem?->id,
            'vendor_id' => $vendor?->id,
            'petty_cash_id' => $pettyCash?->id,
            'expense_number' => $this->nextNumber(EventExpense::class, $event->tenant_id, 'expense_number', 'EXP-'.now()->format('Y').'-'),
            'expense_date' => $expenseDate,
            'category' => $category,
            'sub_category' => $data['sub_category'] ?? null,
            'description' => $data['description'],
            'amount' => $this->round2((float) $data['amount']),
            'payment_method' => $data['payment_method'] ?? 'cash',
            'paid_to' => $data['paid_to'] ?? ($vendor?->name ?? ''),
            'payee_type' => $data['payee_type'] ?? ($vendor ? 'vendor' : 'person'),
            'invoice_receipt_path' => $data['invoice_receipt_path'],
            'invoice_number' => $data['invoice_number'] ?? null,
            'approval_status' => EventExpense::STATUS_PENDING,
            'paid_by' => $data['paid_by'] ?? null,
            'is_petty_cash' => $isPettyCash,
            'expense_phase' => $data['expense_phase'] ?? $this->derivePhase($event, $expenseDate),
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        return $expense->fresh();
    }

    public function updateExpense(Event $event, EventExpense $expense, array $data): EventExpense
    {
        if ($expense->approval_status === EventExpense::STATUS_APPROVED) {
            $this->fail('expense', 'Approved expenses cannot be edited. Reject or create an adjustment instead.');
        }
        $category = $data['category'] ?? $expense->category;
        if (! array_key_exists($category, EventBudgetService::DEFAULT_STRUCTURE)) {
            $this->fail('category', 'Invalid expense category.');
        }
        $update = [];
        $fields = ['expense_date', 'category', 'sub_category', 'description', 'amount', 'payment_method', 'paid_to', 'payee_type', 'invoice_receipt_path', 'invoice_number', 'paid_by', 'notes'];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        if (array_key_exists('amount', $update)) {
            $update['amount'] = $this->round2((float) $update['amount']);
        }
        $budgetItemId = array_key_exists('budget_item_id', $data) ? $data['budget_item_id'] : $expense->budget_item_id;
        $subCategory = $update['sub_category'] ?? $expense->sub_category;
        $description = $update['description'] ?? $expense->description;
        if (array_key_exists('category', $data) || array_key_exists('sub_category', $data) || array_key_exists('budget_item_id', $data)) {
            $budgetItem = $this->resolveBudgetItem($event, $category, $subCategory, $description, $budgetItemId);
            $update['budget_item_id'] = $budgetItem?->id;
        }
        if (array_key_exists('vendor_id', $data)) {
            if ($data['vendor_id']) {
                $vendor = EventVendor::where('event_id', $event->id)->find($data['vendor_id']);
                if (! $vendor) {
                    $this->fail('vendor_id', 'Vendor not found for this event.');
                }
                if ($vendor->is_blacklisted) {
                    $this->fail('vendor_id', 'This vendor is blacklisted.');
                }
                $update['vendor_id'] = $vendor->id;
                if (! array_key_exists('paid_to', $update)) {
                    $update['paid_to'] = $vendor->name;
                }
            } else {
                $update['vendor_id'] = null;
            }
        }
        $isPettyCash = array_key_exists('is_petty_cash', $data) ? (bool) $data['is_petty_cash'] : (bool) $expense->is_petty_cash;
        $pettyCashId = array_key_exists('petty_cash_id', $data) ? $data['petty_cash_id'] : $expense->petty_cash_id;
        if ($isPettyCash || $pettyCashId) {
            $isPettyCash = true;
            if (! $pettyCashId) {
                $this->fail('petty_cash_id', 'Petty cash fund is required for petty cash expenses.');
            }
            $pettyCash = EventPettyCash::where('event_id', $event->id)->find($pettyCashId);
            if (! $pettyCash) {
                $this->fail('petty_cash_id', 'Petty cash fund not found for this event.');
            }
            if ($pettyCash->status !== EventPettyCash::STATUS_ACTIVE) {
                $this->fail('petty_cash_id', 'Petty cash fund is closed.');
            }
            $newAmount = (float) ($update['amount'] ?? $expense->amount);
            if ((float) $pettyCash->balance < $newAmount) {
                $this->fail('amount', 'Insufficient petty cash balance.');
            }
            $update['petty_cash_id'] = $pettyCash->id;
        } else {
            $update['petty_cash_id'] = null;
        }
        $update['is_petty_cash'] = $isPettyCash;
        if (array_key_exists('expense_date', $update) && ! array_key_exists('expense_phase', $data)) {
            $update['expense_phase'] = $this->derivePhase($event, $update['expense_date']);
        } elseif (array_key_exists('expense_phase', $data)) {
            $update['expense_phase'] = $data['expense_phase'];
        }
        if ($expense->approval_status === EventExpense::STATUS_REJECTED) {
            $update['approval_status'] = EventExpense::STATUS_PENDING;
            $update['rejection_reason'] = null;
        }
        $expense->update($update);

        return $expense->fresh();
    }

    public function deleteExpense(EventExpense $expense): void
    {
        if ($expense->approval_status === EventExpense::STATUS_APPROVED) {
            $this->fail('expense', 'Approved expenses cannot be deleted.');
        }
        $expense->delete();
    }

    public function approveExpense(Event $event, EventExpense $expense, User $actor): array
    {
        if ($expense->approval_status !== EventExpense::STATUS_PENDING) {
            $this->fail('expense', 'Only pending expenses can be approved.');
        }

        DB::transaction(function () use ($event, $expense, $actor) {
            $locked = EventExpense::whereKey($expense->id)->lockForUpdate()->first();
            if (! $locked || $locked->approval_status !== EventExpense::STATUS_PENDING) {
                $this->fail('expense', 'Expense is no longer pending.');
            }
            if ($locked->is_petty_cash) {
                $pettyCash = EventPettyCash::whereKey($locked->petty_cash_id)->lockForUpdate()->first();
                if (! $pettyCash || $pettyCash->status !== EventPettyCash::STATUS_ACTIVE) {
                    $this->fail('petty_cash', 'Petty cash fund is not active.');
                }
                if ((float) $pettyCash->balance < (float) $locked->amount) {
                    $this->fail('petty_cash', 'Insufficient petty cash balance.');
                }
                $newSpent = $this->round2((float) $pettyCash->spent_amount + (float) $locked->amount);
                $newBalance = $this->round2((float) $pettyCash->fund_amount + (float) $pettyCash->replenished_amount - $newSpent - (float) $pettyCash->returned_amount);
                $pettyCash->update([
                    'spent_amount' => $newSpent,
                    'balance' => $newBalance,
                ]);
                EventPettyCashTransaction::create([
                    'tenant_id' => $locked->tenant_id,
                    'petty_cash_id' => $pettyCash->id,
                    'event_id' => $locked->event_id,
                    'expense_id' => $locked->id,
                    'transaction_type' => EventPettyCashTransaction::TYPE_EXPENSE,
                    'voucher_number' => $this->nextNumber(EventPettyCashTransaction::class, $locked->tenant_id, 'voucher_number', 'PCV-'.now()->format('Y').'-'),
                    'transaction_date' => $locked->expense_date,
                    'amount' => $this->round2((float) $locked->amount),
                    'description' => $locked->description,
                    'recorded_by' => $actor->id,
                ]);
            }
            $locked->update([
                'approval_status' => EventExpense::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);
        });

        $this->syncBudgetActuals($event);

        return [
            'message' => 'Expense approved and budget updated.',
            'expense' => $this->expensePayload($expense->fresh()),
            'budget_vs_actual' => $this->budgetVsActual($event->fresh()),
        ];
    }

    public function rejectExpense(EventExpense $expense, array $data, User $actor): EventExpense
    {
        if ($expense->approval_status !== EventExpense::STATUS_PENDING) {
            $this->fail('expense', 'Only pending expenses can be rejected.');
        }
        $expense->update([
            'approval_status' => EventExpense::STATUS_REJECTED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
            'rejection_reason' => $data['rejection_reason'] ?? $data['reason'] ?? 'Rejected by approver.',
        ]);

        return $expense->fresh();
    }

    public function syncBudgetActuals(Event $event): ?EventBudget
    {
        $budget = EventBudget::where('event_id', $event->id)->with('items')->first();
        if (! $budget) {
            return null;
        }
        $approved = EventExpense::where('event_id', $event->id)
            ->where('approval_status', EventExpense::STATUS_APPROVED)->get();
        $linkedByItem = [];
        $totalActual = 0.0;
        foreach ($approved as $expense) {
            $totalActual += (float) $expense->amount;
            if ($expense->budget_item_id) {
                $linkedByItem[$expense->budget_item_id] = ($linkedByItem[$expense->budget_item_id] ?? 0) + (float) $expense->amount;
            }
        }
        $estimated = 0.0;
        $approvedTotal = 0.0;
        foreach ($budget->items as $item) {
            $item->update(['actual_amount' => $this->round2($linkedByItem[$item->id] ?? 0.0)]);
            $estimated += (float) $item->estimated_amount;
            $approvedTotal += $item->effectiveApproved();
        }
        $totalActual = $this->round2($totalActual);
        $budget->update([
            'total_estimated' => $this->round2($estimated),
            'total_approved' => $this->round2($approvedTotal),
            'total_used' => $totalActual,
        ]);

        $this->checkBudgetAlert($event, $budget->fresh());

        return $budget->fresh();
    }

    private function checkBudgetAlert(Event $event, EventBudget $budget): void
    {
        $comparison = $this->budgetVsActual($event);
        $approved = (float) $comparison['totals']['budget_amount'];
        $used = (float) $comparison['totals']['actual_amount'];
        $usage = $approved > 0 ? $this->round2(($used / $approved) * 100) : 0.0;
        if ($approved > 0 && $used > 0 && $usage >= EventBudget::WARNING_THRESHOLD) {
            $over = $usage >= 100;
            $variables = [
                'event_name' => $event->name_en,
                'event_code' => $event->code,
                'budget_title' => $budget->title ?? ($event->name_en.' Budget'),
                'approved_amount' => number_format($approved, 2),
                'used_amount' => number_format($used, 2),
                'available_amount' => number_format($approved - $used, 2),
                'usage_percent' => number_format($usage, 2),
                'threshold' => $over ? '100' : (string) EventBudget::WARNING_THRESHOLD,
                'message' => sprintf(
                    '%s budget %s at %s%% (budget %s, actual %s).',
                    $event->name_en,
                    $over ? 'is OVER BUDGET' : 'usage reached warning level',
                    number_format($usage, 2),
                    number_format($approved, 2),
                    number_format($used, 2)
                ),
            ];
            try {
                $this->notifications->trigger((string) $event->tenant_id, 'event.budget.warning', $variables, []);
            } catch (\Throwable $e) {
                // Notification failure must not block expense approval.
            }
            $budget->update(['warning_notified_at' => now()]);
        } elseif ($usage < EventBudget::WARNING_THRESHOLD && $budget->warning_notified_at !== null) {
            $budget->update(['warning_notified_at' => null]);
        }
    }

    // ===== Petty Cash =====

    public function listPettyCashes(Event $event): array
    {
        return EventPettyCash::where('event_id', $event->id)
            ->with(['custodian:id,name_en,name_bn', 'allocator:id,name_en,name_bn'])
            ->orderByDesc('created_at')->get()
            ->map(fn (EventPettyCash $pc) => $this->pettyCashPayload($pc))->values()->all();
    }

    public function pettyCashPayload(EventPettyCash $pettyCash, bool $withTransactions = false): array
    {
        $pettyCash->loadMissing(['custodian:id,name_en,name_bn', 'allocator:id,name_en,name_bn']);
        $payload = [
            'id' => $pettyCash->id,
            'event_id' => $pettyCash->event_id,
            'title' => $pettyCash->title,
            'fund_amount' => (float) $pettyCash->fund_amount,
            'spent_amount' => (float) $pettyCash->spent_amount,
            'replenished_amount' => (float) $pettyCash->replenished_amount,
            'returned_amount' => (float) $pettyCash->returned_amount,
            'balance' => (float) $pettyCash->balance,
            'custodian_id' => $pettyCash->custodian_id,
            'custodian_name' => $pettyCash->custodian_name ?: ($pettyCash->custodian?->name_en ?? $pettyCash->custodian?->name_bn),
            'status' => $pettyCash->status,
            'allocated_by' => $pettyCash->allocated_by,
            'allocator_name' => $pettyCash->allocator?->name_en ?? $pettyCash->allocator?->name_bn,
            'allocated_at' => $pettyCash->allocated_at?->toIso8601String(),
            'closed_at' => $pettyCash->closed_at?->toIso8601String(),
            'notes' => $pettyCash->notes,
            'expected_balance' => $this->round2((float) $pettyCash->fund_amount + (float) $pettyCash->replenished_amount - (float) $pettyCash->spent_amount - (float) $pettyCash->returned_amount),
            'created_at' => $pettyCash->created_at?->toIso8601String(),
        ];
        if ($withTransactions) {
            $payload['transactions'] = $pettyCash->transactions->map(fn (EventPettyCashTransaction $t) => $this->pettyCashTransactionPayload($t))->values()->all();
            $payload['pending_expenses'] = EventExpense::where('petty_cash_id', $pettyCash->id)
                ->where('approval_status', EventExpense::STATUS_PENDING)->get()
                ->map(fn (EventExpense $e) => $this->expensePayload($e))->values()->all();
        }

        return $payload;
    }

    public function pettyCashTransactionPayload(EventPettyCashTransaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'petty_cash_id' => $transaction->petty_cash_id,
            'expense_id' => $transaction->expense_id,
            'transaction_type' => $transaction->transaction_type,
            'voucher_number' => $transaction->voucher_number,
            'transaction_date' => $transaction->transaction_date?->toDateString(),
            'amount' => (float) $transaction->amount,
            'description' => $transaction->description,
            'recorded_by' => $transaction->recorded_by,
            'created_at' => $transaction->created_at?->toIso8601String(),
        ];
    }

    public function createPettyCash(Event $event, array $data, User $actor): EventPettyCash
    {
        $fund = $this->round2((float) $data['fund_amount']);
        if ($fund <= 0) {
            $this->fail('fund_amount', 'Fund amount must be greater than zero.');
        }
        $custodianName = $data['custodian_name'] ?? null;
        if (! empty($data['custodian_id'])) {
            $custodian = User::where('tenant_id', $event->tenant_id)->find($data['custodian_id']);
            if (! $custodian) {
                $this->fail('custodian_id', 'Custodian user not found in this school.');
            }
            $custodianName = $custodianName ?: ($custodian->name_en ?? $custodian->name_bn);
        }
        $pettyCash = EventPettyCash::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'title' => $data['title'] ?? ('Petty Cash - '.$event->name_en),
            'fund_amount' => $fund,
            'spent_amount' => 0,
            'replenished_amount' => 0,
            'returned_amount' => 0,
            'balance' => $fund,
            'custodian_name' => $custodianName,
            'custodian_id' => $data['custodian_id'] ?? null,
            'status' => EventPettyCash::STATUS_ACTIVE,
            'allocated_by' => $actor->id,
            'allocated_at' => now(),
            'notes' => $data['notes'] ?? null,
        ]);
        EventPettyCashTransaction::create([
            'tenant_id' => $event->tenant_id,
            'petty_cash_id' => $pettyCash->id,
            'event_id' => $event->id,
            'transaction_type' => EventPettyCashTransaction::TYPE_ALLOCATION,
            'voucher_number' => $this->nextNumber(EventPettyCashTransaction::class, $event->tenant_id, 'voucher_number', 'PCV-'.now()->format('Y').'-'),
            'transaction_date' => now()->toDateString(),
            'amount' => $fund,
            'description' => 'Petty cash fund allocated.',
            'recorded_by' => $actor->id,
        ]);

        return $pettyCash->fresh();
    }

    public function replenishPettyCash(Event $event, EventPettyCash $pettyCash, array $data, User $actor): EventPettyCash
    {
        if ($pettyCash->status !== EventPettyCash::STATUS_ACTIVE) {
            $this->fail('petty_cash', 'Petty cash fund is closed.');
        }
        $amount = $this->round2((float) $data['amount']);
        if ($amount <= 0) {
            $this->fail('amount', 'Replenishment amount must be greater than zero.');
        }
        DB::transaction(function () use ($event, $pettyCash, $amount, $data, $actor) {
            $locked = EventPettyCash::whereKey($pettyCash->id)->lockForUpdate()->first();
            $newReplenished = $this->round2((float) $locked->replenished_amount + $amount);
            $newBalance = $this->round2((float) $locked->fund_amount + $newReplenished - (float) $locked->spent_amount - (float) $locked->returned_amount);
            $locked->update([
                'replenished_amount' => $newReplenished,
                'balance' => $newBalance,
            ]);
            EventPettyCashTransaction::create([
                'tenant_id' => $event->tenant_id,
                'petty_cash_id' => $locked->id,
                'event_id' => $event->id,
                'transaction_type' => EventPettyCashTransaction::TYPE_REPLENISHMENT,
                'voucher_number' => $this->nextNumber(EventPettyCashTransaction::class, $event->tenant_id, 'voucher_number', 'PCV-'.now()->format('Y').'-'),
                'transaction_date' => $data['transaction_date'] ?? now()->toDateString(),
                'amount' => $amount,
                'description' => $data['description'] ?? 'Petty cash fund replenished.',
                'recorded_by' => $actor->id,
            ]);
        });

        return $pettyCash->fresh();
    }

    public function closePettyCash(Event $event, EventPettyCash $pettyCash, array $data, User $actor): EventPettyCash
    {
        if ($pettyCash->status !== EventPettyCash::STATUS_ACTIVE) {
            $this->fail('petty_cash', 'Petty cash fund is already closed.');
        }
        $pending = EventExpense::where('petty_cash_id', $pettyCash->id)
            ->where('approval_status', EventExpense::STATUS_PENDING)->count();
        if ($pending > 0) {
            $this->fail('petty_cash', 'Approve or reject pending petty cash expenses before closing.');
        }
        DB::transaction(function () use ($event, $pettyCash, $data, $actor) {
            $locked = EventPettyCash::whereKey($pettyCash->id)->lockForUpdate()->first();
            $balance = (float) $locked->balance;
            $returnAmount = array_key_exists('return_amount', $data) ? $this->round2((float) $data['return_amount']) : $balance;
            if ($returnAmount < 0 || $returnAmount > $balance + 0.001) {
                $this->fail('return_amount', 'Return amount cannot exceed the available balance.');
            }
            if ($returnAmount > 0) {
                $newReturned = $this->round2((float) $locked->returned_amount + $returnAmount);
                $locked->update([
                    'returned_amount' => $newReturned,
                    'balance' => $this->round2((float) $locked->fund_amount + (float) $locked->replenished_amount - (float) $locked->spent_amount - $newReturned),
                ]);
                EventPettyCashTransaction::create([
                    'tenant_id' => $event->tenant_id,
                    'petty_cash_id' => $locked->id,
                    'event_id' => $event->id,
                    'transaction_type' => EventPettyCashTransaction::TYPE_RETURN,
                    'voucher_number' => $this->nextNumber(EventPettyCashTransaction::class, $event->tenant_id, 'voucher_number', 'PCV-'.now()->format('Y').'-'),
                    'transaction_date' => $data['transaction_date'] ?? now()->toDateString(),
                    'amount' => $returnAmount,
                    'description' => $data['description'] ?? 'Unused petty cash returned.',
                    'recorded_by' => $actor->id,
                ]);
            }
            $locked->update([
                'status' => EventPettyCash::STATUS_CLOSED,
                'closed_at' => now(),
                'notes' => $data['notes'] ?? $locked->notes,
            ]);
        });

        return $pettyCash->fresh();
    }

    public function reconcilePettyCash(EventPettyCash $pettyCash): array
    {
        $pettyCash->load('transactions');
        $expenses = EventExpense::where('petty_cash_id', $pettyCash->id)->get();
        $approvedTotal = $this->round2((float) $expenses->where('approval_status', EventExpense::STATUS_APPROVED)->sum('amount'));
        $pendingTotal = $this->round2((float) $expenses->where('approval_status', EventExpense::STATUS_PENDING)->sum('amount'));
        $byType = [];
        foreach (EventPettyCashTransaction::TYPES as $type) {
            $byType[$type] = $this->round2((float) $pettyCash->transactions->where('transaction_type', $type)->sum('amount'));
        }
        $expected = $this->round2((float) $pettyCash->fund_amount + (float) $pettyCash->replenished_amount - $approvedTotal - (float) $pettyCash->returned_amount);

        return [
            'petty_cash' => $this->pettyCashPayload($pettyCash, true),
            'fund_amount' => (float) $pettyCash->fund_amount,
            'replenished_amount' => (float) $pettyCash->replenished_amount,
            'returned_amount' => (float) $pettyCash->returned_amount,
            'approved_expense_total' => $approvedTotal,
            'pending_expense_total' => $pendingTotal,
            'recorded_spent_amount' => (float) $pettyCash->spent_amount,
            'recorded_balance' => (float) $pettyCash->balance,
            'expected_balance' => $expected,
            'variance' => $this->round2((float) $pettyCash->balance - $expected),
            'transaction_totals' => $byType,
            'is_reconciled' => abs((float) $pettyCash->balance - $expected) < 0.01,
            'voucher_count' => $pettyCash->transactions->count(),
        ];
    }

    // ===== Vendors =====

    public function listVendors(Event $event, array $filters = []): array
    {
        $query = EventVendor::where('event_id', $event->id)
            ->with(['payments', 'disputes'])->orderBy('name');
        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (isset($filters['is_blacklisted'])) {
            $query->where('is_blacklisted', (bool) $filters['is_blacklisted']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('contact_person', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%');
            });
        }

        return $query->get()->map(fn (EventVendor $v) => $this->vendorPayload($v))->values()->all();
    }

    public function vendorPayload(EventVendor $vendor, bool $detailed = false): array
    {
        $vendor->loadMissing(['payments', 'disputes']);
        $payload = [
            'id' => $vendor->id,
            'event_id' => $vendor->event_id,
            'name' => $vendor->name,
            'category' => $vendor->category,
            'category_label' => EventVendor::CATEGORIES[$vendor->category] ?? $vendor->category,
            'contact_person' => $vendor->contact_person,
            'phone' => $vendor->phone,
            'email' => $vendor->email,
            'address' => $vendor->address,
            'agreement_path' => $vendor->agreement_path,
            'payment_terms' => $vendor->payment_terms,
            'payment_terms_label' => EventVendor::PAYMENT_TERMS[$vendor->payment_terms] ?? $vendor->payment_terms,
            'advance_percent' => $vendor->advance_percent !== null ? (float) $vendor->advance_percent : null,
            'contract_amount' => $vendor->contract_amount !== null ? (float) $vendor->contract_amount : null,
            'paid_amount' => (float) $vendor->paid_amount,
            'outstanding_amount' => $vendor->contract_amount !== null ? $this->round2(max(0, (float) $vendor->contract_amount - (float) $vendor->paid_amount)) : 0.0,
            'rating' => $vendor->rating !== null ? (float) $vendor->rating : null,
            'is_blacklisted' => (bool) $vendor->is_blacklisted,
            'blacklist_reason' => $vendor->blacklist_reason,
            'notes' => $vendor->notes,
            'payments_count' => $vendor->payments->count(),
            'paid_payments_total' => $this->round2((float) $vendor->payments->where('approval_status', EventVendorPayment::STATUS_PAID)->sum('invoice_amount')),
            'pending_payments_total' => $this->round2((float) $vendor->payments->whereIn('approval_status', [EventVendorPayment::STATUS_PENDING, EventVendorPayment::STATUS_APPROVED])->sum('invoice_amount')),
            'disputes_count' => $vendor->disputes->count(),
            'open_disputes_count' => $vendor->disputes->where('status', '!=', EventVendorDispute::STATUS_RESOLVED)->count(),
            'created_at' => $vendor->created_at?->toIso8601String(),
        ];
        if ($detailed) {
            $payload['payments'] = $vendor->payments->map(fn (EventVendorPayment $p) => $this->paymentPayload($p))->values()->all();
            $payload['disputes'] = $vendor->disputes->map(fn (EventVendorDispute $d) => $this->disputePayload($d))->values()->all();
        }

        return $payload;
    }

    public function createVendor(Event $event, array $data, User $actor): EventVendor
    {
        $vendor = EventVendor::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'name' => $data['name'],
            'category' => $data['category'] ?? 'custom',
            'contact_person' => $data['contact_person'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'address' => $data['address'] ?? null,
            'agreement_path' => $data['agreement_path'] ?? null,
            'payment_terms' => $data['payment_terms'] ?? 'advance_balance',
            'advance_percent' => $data['advance_percent'] ?? null,
            'contract_amount' => $data['contract_amount'] ?? null,
            'paid_amount' => 0,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        return $vendor->fresh();
    }

    public function updateVendor(EventVendor $vendor, array $data): EventVendor
    {
        $fields = ['name', 'category', 'contact_person', 'phone', 'email', 'address', 'agreement_path', 'payment_terms', 'advance_percent', 'contract_amount', 'notes'];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        if (array_key_exists('is_blacklisted', $data)) {
            $update['is_blacklisted'] = (bool) $data['is_blacklisted'];
            $update['blacklist_reason'] = $data['blacklist_reason'] ?? null;
        }
        $vendor->update($update);

        return $vendor->fresh();
    }

    public function blacklistVendor(EventVendor $vendor, array $data): EventVendor
    {
        $blacklist = array_key_exists('is_blacklisted', $data) ? (bool) $data['is_blacklisted'] : true;
        $vendor->update([
            'is_blacklisted' => $blacklist,
            'blacklist_reason' => $blacklist ? ($data['reason'] ?? $data['blacklist_reason'] ?? 'Poor performance.') : null,
        ]);

        return $vendor->fresh();
    }

    public function deleteVendor(EventVendor $vendor): void
    {
        if ($vendor->payments()->exists() || $vendor->disputes()->exists() || $vendor->expenses()->exists()) {
            $this->fail('vendor', 'Vendor has linked payments, disputes or expenses and cannot be deleted.');
        }
        $vendor->delete();
    }

    // ===== Vendor Payments =====

    public function listVendorPayments(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventVendorPayment::where('event_id', $event->id)
            ->with(['vendor:id,name,category', 'requester:id,name_en,name_bn', 'approver:id,name_en,name_bn', 'payer:id,name_en,name_bn', 'expense:id,expense_number'])
            ->orderByDesc('created_at');
        if (! empty($filters['approval_status'])) {
            $query->where('approval_status', $filters['approval_status']);
        }
        if (! empty($filters['payment_type'])) {
            $query->where('payment_type', $filters['payment_type']);
        }
        if (! empty($filters['vendor_id'])) {
            $query->where('vendor_id', $filters['vendor_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('payment_number', 'like', '%'.$search.'%')
                    ->orWhere('invoice_number', 'like', '%'.$search.'%')
                    ->orWhere('service_description', 'like', '%'.$search.'%');
            });
        }
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventVendorPayment $p) => $this->paymentPayload($p));

        return $paginator;
    }

    public function paymentPayload(EventVendorPayment $payment): array
    {
        $payment->loadMissing(['vendor:id,name,category', 'requester:id,name_en,name_bn', 'approver:id,name_en,name_bn', 'payer:id,name_en,name_bn', 'expense:id,expense_number']);

        return [
            'id' => $payment->id,
            'event_id' => $payment->event_id,
            'payment_number' => $payment->payment_number,
            'vendor_id' => $payment->vendor_id,
            'vendor_name' => $payment->vendor?->name,
            'vendor_category' => $payment->vendor?->category,
            'service_description' => $payment->service_description,
            'invoice_number' => $payment->invoice_number,
            'invoice_amount' => (float) $payment->invoice_amount,
            'invoice_path' => $payment->invoice_path,
            'payment_type' => $payment->payment_type,
            'payment_method' => $payment->payment_method,
            'budget_category' => $payment->budget_category,
            'budget_category_label' => $payment->budget_category ? $this->categoryLabel($payment->budget_category) : null,
            'approval_status' => $payment->approval_status,
            'requested_by' => $payment->requested_by,
            'requester_name' => $payment->requester?->name_en ?? $payment->requester?->name_bn,
            'requested_at' => $payment->requested_at?->toIso8601String(),
            'approved_by' => $payment->approved_by,
            'approver_name' => $payment->approver?->name_en ?? $payment->approver?->name_bn,
            'approved_at' => $payment->approved_at?->toIso8601String(),
            'approval_notes' => $payment->approval_notes,
            'rejected_by' => $payment->rejected_by,
            'rejected_at' => $payment->rejected_at?->toIso8601String(),
            'rejection_reason' => $payment->rejection_reason,
            'paid_by' => $payment->paid_by,
            'payer_name' => $payment->payer?->name_en ?? $payment->payer?->name_bn,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'transaction_id' => $payment->transaction_id,
            'receipt_number' => $payment->receipt_number,
            'expense_id' => $payment->expense_id,
            'expense_number' => $payment->expense?->expense_number,
            'notes' => $payment->notes,
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }

    public function createVendorPayment(Event $event, array $data, User $actor): EventVendorPayment
    {
        $vendor = EventVendor::where('event_id', $event->id)->find($data['vendor_id'] ?? '');
        if (! $vendor) {
            $this->fail('vendor_id', 'Vendor not found for this event.');
        }
        if ($vendor->is_blacklisted) {
            $this->fail('vendor_id', 'This vendor is blacklisted.');
        }
        $budgetCategory = $data['budget_category'] ?? (self::VENDOR_CATEGORY_BUDGET_MAP[$vendor->category] ?? 'miscellaneous');
        if (! array_key_exists($budgetCategory, EventBudgetService::DEFAULT_STRUCTURE)) {
            $budgetCategory = 'miscellaneous';
        }
        $payment = EventVendorPayment::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'vendor_id' => $vendor->id,
            'payment_number' => $this->nextNumber(EventVendorPayment::class, $event->tenant_id, 'payment_number', 'VP-'.now()->format('Y').'-'),
            'service_description' => $data['service_description'],
            'invoice_number' => $data['invoice_number'] ?? null,
            'invoice_amount' => $this->round2((float) $data['invoice_amount']),
            'invoice_path' => $data['invoice_path'] ?? null,
            'payment_type' => $data['payment_type'] ?? 'advance',
            'payment_method' => $data['payment_method'] ?? null,
            'budget_category' => $budgetCategory,
            'approval_status' => EventVendorPayment::STATUS_PENDING,
            'requested_by' => $actor->id,
            'requested_at' => now(),
            'notes' => $data['notes'] ?? null,
        ]);

        try {
            $this->notifications->trigger((string) $event->tenant_id, 'event.vendor_payment.requested', [
                'event_name' => $event->name_en,
                'event_code' => $event->code,
                'vendor_name' => $vendor->name,
                'payment_number' => $payment->payment_number,
                'service_description' => $payment->service_description,
                'invoice_amount' => number_format((float) $payment->invoice_amount, 2),
                'payment_type' => $payment->payment_type,
                'requested_by' => $actor->name_en ?? $actor->name_bn,
                'message' => sprintf(
                    'Vendor payment %s requested for %s (%s) - amount %s.',
                    $payment->payment_number,
                    $vendor->name,
                    $payment->service_description,
                    number_format((float) $payment->invoice_amount, 2)
                ),
            ], []);
        } catch (\Throwable $e) {
            // Notification failure must not block vendor payment request creation.
        }

        return $payment->fresh();
    }

    public function approveVendorPayment(EventVendorPayment $payment, array $data, User $actor): EventVendorPayment
    {
        if ($payment->approval_status !== EventVendorPayment::STATUS_PENDING) {
            $this->fail('payment', 'Only pending payment requests can be approved.');
        }
        $payment->update([
            'approval_status' => EventVendorPayment::STATUS_APPROVED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
            'approval_notes' => $data['approval_notes'] ?? $data['notes'] ?? null,
        ]);
        $payment->loadMissing(['event', 'vendor']);
        try {
            $this->notifications->trigger((string) $payment->tenant_id, 'event.vendor_payment.approved', [
                'event_name' => $payment->event?->name_en ?? 'Event',
                'event_code' => $payment->event?->code ?? '',
                'vendor_name' => $payment->vendor?->name ?? 'Vendor',
                'payment_number' => $payment->payment_number,
                'invoice_amount' => number_format((float) $payment->invoice_amount, 2),
                'approved_by' => $actor->name_en ?? $actor->name_bn,
                'message' => sprintf('Vendor payment %s approved by %s. Awaiting accountant payment.', $payment->payment_number, $actor->name_en ?? $actor->name_bn),
            ], ['user_ids' => array_values(array_filter([$payment->requested_by]))]);
        } catch (\Throwable $e) {
            // Notification failure must not block payment approval.
        }

        return $payment->fresh();
    }

    public function rejectVendorPayment(EventVendorPayment $payment, array $data, User $actor): EventVendorPayment
    {
        if ($payment->approval_status !== EventVendorPayment::STATUS_PENDING) {
            $this->fail('payment', 'Only pending payment requests can be rejected.');
        }
        $payment->update([
            'approval_status' => EventVendorPayment::STATUS_REJECTED,
            'rejected_by' => $actor->id,
            'rejected_at' => now(),
            'rejection_reason' => $data['rejection_reason'] ?? $data['reason'] ?? 'Rejected.',
        ]);
        $payment->loadMissing(['event', 'vendor']);
        try {
            $this->notifications->trigger((string) $payment->tenant_id, 'event.vendor_payment.rejected', [
                'event_name' => $payment->event?->name_en ?? 'Event',
                'event_code' => $payment->event?->code ?? '',
                'vendor_name' => $payment->vendor?->name ?? 'Vendor',
                'payment_number' => $payment->payment_number,
                'invoice_amount' => number_format((float) $payment->invoice_amount, 2),
                'rejection_reason' => $payment->rejection_reason,
                'message' => sprintf('Vendor payment %s rejected: %s', $payment->payment_number, $payment->rejection_reason),
            ], ['user_ids' => array_values(array_filter([$payment->requested_by]))]);
        } catch (\Throwable $e) {
            // Notification failure must not block payment rejection.
        }

        return $payment->fresh();
    }

    public function recordVendorPayment(Event $event, EventVendorPayment $payment, array $data, User $actor): array
    {
        if ($payment->approval_status !== EventVendorPayment::STATUS_APPROVED) {
            $this->fail('payment', 'Payment must be approved before it can be paid.');
        }
        $payment = DB::transaction(function () use ($event, $payment, $data, $actor) {
            $locked = EventVendorPayment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || $locked->approval_status !== EventVendorPayment::STATUS_APPROVED) {
                $this->fail('payment', 'Payment is no longer awaiting payment.');
            }
            $locked->loadMissing('vendor');
            $vendor = $locked->vendor;
            $category = $locked->budget_category ?: (self::VENDOR_CATEGORY_BUDGET_MAP[$vendor?->category] ?? 'miscellaneous');
            if (! array_key_exists($category, EventBudgetService::DEFAULT_STRUCTURE)) {
                $category = 'miscellaneous';
            }
            $paymentDate = $data['payment_date'] ?? now()->toDateString();
            $method = $data['payment_method'] ?? $locked->payment_method ?? 'cash';
            $expense = EventExpense::create([
                'tenant_id' => $event->tenant_id,
                'event_id' => $event->id,
                'budget_item_id' => $this->resolveBudgetItem($event, $category, null, $locked->service_description, $data['budget_item_id'] ?? null)?->id,
                'vendor_id' => $locked->vendor_id,
                'expense_number' => $this->nextNumber(EventExpense::class, $event->tenant_id, 'expense_number', 'EXP-'.now()->format('Y').'-'),
                'expense_date' => $paymentDate,
                'category' => $category,
                'sub_category' => $data['sub_category'] ?? ('Vendor Payment - '.($locked->payment_type === 'advance' ? 'Advance' : 'Final')),
                'description' => $locked->service_description,
                'amount' => $this->round2((float) $locked->invoice_amount),
                'payment_method' => $method,
                'paid_to' => $vendor?->name ?? 'Vendor',
                'payee_type' => 'vendor',
                'invoice_receipt_path' => $locked->invoice_path ?: ('vendor-payment:'.$locked->payment_number),
                'invoice_number' => $locked->invoice_number,
                'approval_status' => EventExpense::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
                'paid_by' => $actor->name_en ?? $actor->name_bn,
                'is_petty_cash' => false,
                'expense_phase' => $this->derivePhase($event, $paymentDate),
                'notes' => 'Auto-created from vendor payment '.$locked->payment_number,
                'created_by' => $actor->id,
            ]);
            $receiptNumber = $this->nextNumber(EventVendorPayment::class, $event->tenant_id, 'receipt_number', 'RCPT-'.now()->format('Y').'-');
            $receiptHtml = $this->buildReceiptHtml($event, $vendor, $locked, $receiptNumber, $actor, $method, $paymentDate);
            $locked->update([
                'approval_status' => EventVendorPayment::STATUS_PAID,
                'payment_method' => $method,
                'paid_by' => $actor->id,
                'paid_at' => now(),
                'transaction_id' => $data['transaction_id'] ?? $locked->transaction_id,
                'receipt_number' => $receiptNumber,
                'receipt_html' => $receiptHtml,
                'expense_id' => $expense->id,
            ]);
            if ($vendor) {
                $paid = $this->round2((float) EventVendorPayment::where('vendor_id', $vendor->id)
                    ->where('approval_status', EventVendorPayment::STATUS_PAID)->sum('invoice_amount'));
                $vendor->update(['paid_amount' => $paid]);
            }

            return $locked->fresh();
        });

        $this->syncBudgetActuals($event);

        $vendorNotified = false;
        $fresh = $payment->fresh();
        $shouldNotifyVendor = array_key_exists('notify_vendor', $data) ? (bool) $data['notify_vendor'] : true;
        $fresh->loadMissing('vendor');
        if ($shouldNotifyVendor && $fresh->vendor && $fresh->vendor->email && filter_var($fresh->vendor->email, FILTER_VALIDATE_EMAIL)) {
            try {
                $queued = $this->dispatcher->queue(
                    (string) $event->tenant_id,
                    'event.vendor_payment.paid',
                    'email',
                    [
                        'event_name' => $event->name_en,
                        'event_code' => $event->code,
                        'vendor_name' => $fresh->vendor->name,
                        'payment_number' => $fresh->payment_number,
                        'receipt_number' => $fresh->receipt_number,
                        'invoice_number' => $fresh->invoice_number ?? '-',
                        'invoice_amount' => number_format((float) $fresh->invoice_amount, 2),
                        'payment_method' => $fresh->payment_method,
                        'paid_at' => $fresh->paid_at?->format('d M Y, h:i A') ?? now()->format('d M Y, h:i A'),
                        'message' => sprintf('Payment %s (%s) has been processed. Receipt %s.', $fresh->payment_number, number_format((float) $fresh->invoice_amount, 2), $fresh->receipt_number),
                    ],
                    null,
                    'vendor',
                    $fresh->vendor->phone,
                    $fresh->vendor->email
                );
                $vendorNotified = (bool) $queued;
            } catch (\Throwable $e) {
                $vendorNotified = false;
            }
        }

        return [
            'message' => 'Vendor payment recorded and expense created. Receipt '.$fresh->receipt_number.' generated.',
            'payment' => $this->paymentPayload($fresh),
            'receipt' => $this->receiptPayload($fresh),
            'vendor_notified' => $vendorNotified,
        ];
    }

    public function expenseTimeline(Event $event, array $filters = []): array
    {
        $query = EventExpense::where('event_id', $event->id)
            ->with(['vendor:id,name,category', 'budgetItem:id,sub_item_name,category', 'approver:id,name_en,name_bn', 'creator:id,name_en,name_bn', 'pettyCash:id,title'])
            ->orderBy('expense_date')->orderBy('created_at');
        if (! empty($filters['approval_status'])) {
            $query->where('approval_status', $filters['approval_status']);
        } else {
            $query->where('approval_status', EventExpense::STATUS_APPROVED);
        }
        $expenses = $query->get();

        $phases = [];
        foreach (EventExpense::PHASES as $phaseKey => $phaseLabel) {
            $phases[$phaseKey] = [
                'phase' => $phaseKey,
                'label' => $phaseLabel,
                'expenses' => [],
                'total' => 0.0,
                'count' => 0,
            ];
        }
        $byCategory = [];
        $categoryColors = [];
        foreach (EventBudgetService::DEFAULT_STRUCTURE as $category => $definition) {
            $categoryColors[$category] = EventBudgetService::CATEGORY_COLORS[$category] ?? '#64748b';
        }
        $timeline = [];
        foreach ($expenses as $expense) {
            $phase = $expense->expense_phase ?: $this->derivePhase($event, $expense->expense_date?->toDateString() ?? now()->toDateString());
            if (! isset($phases[$phase])) {
                $phases[$phase] = [
                    'phase' => $phase,
                    'label' => ucwords(str_replace('_', ' ', $phase)),
                    'expenses' => [],
                    'total' => 0.0,
                    'count' => 0,
                ];
            }
            $payload = $this->expensePayload($expense);
            $payload['color'] = $categoryColors[$expense->category] ?? '#64748b';
            $phases[$phase]['expenses'][] = $payload;
            $phases[$phase]['total'] = $this->round2($phases[$phase]['total'] + (float) $expense->amount);
            $phases[$phase]['count']++;
            $byCategory[$expense->category] = $this->round2(($byCategory[$expense->category] ?? 0.0) + (float) $expense->amount);
            $timeline[] = [
                'expense_id' => $expense->id,
                'expense_number' => $expense->expense_number,
                'expense_date' => $expense->expense_date?->toDateString(),
                'phase' => $phase,
                'phase_label' => EventExpense::PHASES[$phase] ?? $phase,
                'category' => $expense->category,
                'category_label' => $this->categoryLabel($expense->category),
                'color' => $categoryColors[$expense->category] ?? '#64748b',
                'description' => $expense->description,
                'paid_to' => $expense->paid_to,
                'amount' => (float) $expense->amount,
                'approval_status' => $expense->approval_status,
            ];
        }

        $categoryRows = [];
        foreach ($byCategory as $category => $amount) {
            $categoryRows[] = [
                'category' => $category,
                'label' => $this->categoryLabel($category),
                'color' => $categoryColors[$category] ?? '#64748b',
                'amount' => $this->round2($amount),
            ];
        }
        usort($categoryRows, fn ($a, $b) => $b['amount'] <=> $a['amount']);

        return [
            'event_id' => $event->id,
            'phases' => array_values($phases),
            'timeline' => $timeline,
            'by_category' => $categoryRows,
            'category_colors' => collect(EventBudgetService::DEFAULT_STRUCTURE)->map(fn ($definition, $category) => [
                'category' => $category,
                'label' => $definition['label'],
                'color' => $categoryColors[$category] ?? '#64748b',
            ])->values()->all(),
            'summary' => [
                'total_expense' => $this->round2((float) $expenses->sum('amount')),
                'count' => $expenses->count(),
                'pre_event_total' => $phases['pre_event']['total'] ?? 0.0,
                'event_day_total' => $phases['event_day']['total'] ?? 0.0,
                'post_event_total' => $phases['post_event']['total'] ?? 0.0,
            ],
        ];
    }

    public function buildReceiptHtml(Event $event, ?EventVendor $vendor, EventVendorPayment $payment, string $receiptNumber, User $actor, string $method, string $paymentDate): string
    {
        $rows = '';
        foreach ([
            'Receipt No' => $receiptNumber,
            'Payment No' => $payment->payment_number,
            'Date' => Carbon::parse($paymentDate)->format('d M Y'),
            'Vendor' => $vendor?->name ?? 'Vendor',
            'Service' => $payment->service_description,
            'Invoice' => (string) ($payment->invoice_number ?? '-'),
            'Payment Type' => ucfirst($payment->payment_type),
            'Payment Method' => ucfirst(str_replace('_', ' ', $method)),
            'Transaction ID' => (string) ($payment->transaction_id ?? '-'),
        ] as $label => $value) {
            $rows .= '<tr><th style="text-align:left;padding:6px;border:1px solid #cbd5e1;background:#f1f5f9">'.e($label).'</th><td style="padding:6px;border:1px solid #cbd5e1">'.e($value).'</td></tr>';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><title>Receipt '.e($receiptNumber).'</title>'
            .'<style>body{font-family:Arial,sans-serif;padding:24px;color:#0f172a}h1{color:#1d4ed8}</style></head><body>'
            .'<h1>'.e($event->name_en).' - Vendor Payment Receipt</h1>'
            .'<p>Event Code: '.e($event->code).' | Issued to: '.e($vendor?->name ?? 'Vendor').' | Recorded by: '.e($actor->name_en ?? $actor->name_bn).'</p>'
            .'<table style="border-collapse:collapse;width:100%;max-width:620px">'.$rows
            .'<tr><th style="text-align:left;padding:6px;border:1px solid #cbd5e1;background:#f1f5f9">Amount Paid</th><td style="padding:6px;border:1px solid #cbd5e1;font-weight:bold">'.e(number_format((float) $payment->invoice_amount, 2)).' BDT</td></tr>'
            .'</table><p style="margin-top:24px">Authorized Signature: ____________________</p></body></html>';
    }

    public function receiptPayload(EventVendorPayment $payment): array
    {
        $payment->loadMissing(['vendor', 'expense']);
        $payment->loadMissing(['vendor', 'expense', 'approver:id,name_en,name_bn', 'payer:id,name_en,name_bn']);

        return [
            'receipt_number' => $payment->receipt_number,
            'payment_number' => $payment->payment_number,
            'vendor_name' => $payment->vendor?->name,
            'amount' => (float) $payment->invoice_amount,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'print_html' => $payment->receipt_html,
        ];
    }

    // ===== Vendor Disputes =====

    public function listDisputes(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventVendorDispute::where('event_id', $event->id)
            ->with(['vendor:id,name', 'payment:id,payment_number,invoice_number', 'resolver:id,name_en,name_bn', 'creator:id,name_en,name_bn'])
            ->orderByDesc('created_at');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['vendor_id'])) {
            $query->where('vendor_id', $filters['vendor_id']);
        }
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventVendorDispute $d) => $this->disputePayload($d));

        return $paginator;
    }

    public function disputePayload(EventVendorDispute $dispute): array
    {
        $dispute->loadMissing(['vendor:id,name', 'payment:id,payment_number,invoice_number', 'resolver:id,name_en,name_bn', 'creator:id,name_en,name_bn']);

        return [
            'id' => $dispute->id,
            'event_id' => $dispute->event_id,
            'dispute_number' => $dispute->dispute_number,
            'vendor_id' => $dispute->vendor_id,
            'vendor_name' => $dispute->vendor?->name,
            'vendor_payment_id' => $dispute->vendor_payment_id,
            'payment_number' => $dispute->payment?->payment_number,
            'issue_description' => $dispute->issue_description,
            'issue_documents' => $dispute->issue_documents ?? [],
            'vendor_response' => $dispute->vendor_response,
            'responded_at' => $dispute->responded_at?->toIso8601String(),
            'final_decision' => $dispute->final_decision,
            'status' => $dispute->status,
            'blacklist_vendor' => (bool) $dispute->blacklist_vendor,
            'rating' => $dispute->rating,
            'resolved_by' => $dispute->resolved_by,
            'resolver_name' => $dispute->resolver?->name_en ?? $dispute->resolver?->name_bn,
            'resolved_at' => $dispute->resolved_at?->toIso8601String(),
            'notes' => $dispute->notes,
            'created_by' => $dispute->created_by,
            'creator_name' => $dispute->creator?->name_en ?? $dispute->creator?->name_bn,
            'created_at' => $dispute->created_at?->toIso8601String(),
        ];
    }

    public function createDispute(Event $event, array $data, User $actor): EventVendorDispute
    {
        $vendor = EventVendor::where('event_id', $event->id)->find($data['vendor_id'] ?? '');
        if (! $vendor) {
            $this->fail('vendor_id', 'Vendor not found for this event.');
        }
        if (! empty($data['vendor_payment_id'])) {
            $payment = EventVendorPayment::where('event_id', $event->id)->where('vendor_id', $vendor->id)->find($data['vendor_payment_id']);
            if (! $payment) {
                $this->fail('vendor_payment_id', 'Payment not found for this vendor and event.');
            }
        }
        $dispute = EventVendorDispute::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'vendor_id' => $vendor->id,
            'vendor_payment_id' => $data['vendor_payment_id'] ?? null,
            'dispute_number' => $this->nextNumber(EventVendorDispute::class, $event->tenant_id, 'dispute_number', 'VD-'.now()->format('Y').'-'),
            'issue_description' => $data['issue_description'],
            'issue_documents' => $data['issue_documents'] ?? null,
            'status' => EventVendorDispute::STATUS_OPEN,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);

        return $dispute->fresh();
    }

    public function respondDispute(EventVendorDispute $dispute, array $data): EventVendorDispute
    {
        if ($dispute->status === EventVendorDispute::STATUS_RESOLVED) {
            $this->fail('dispute', 'Resolved disputes cannot be updated.');
        }
        $dispute->update([
            'vendor_response' => $data['vendor_response'],
            'responded_at' => now(),
            'status' => EventVendorDispute::STATUS_RESPONDED,
        ]);

        return $dispute->fresh();
    }

    public function resolveDispute(EventVendorDispute $dispute, array $data, User $actor): EventVendorDispute
    {
        if ($dispute->status === EventVendorDispute::STATUS_RESOLVED) {
            $this->fail('dispute', 'Dispute is already resolved.');
        }
        $blacklist = (bool) ($data['blacklist_vendor'] ?? false);
        $rating = isset($data['rating']) ? (int) $data['rating'] : null;
        $dispute->update([
            'final_decision' => $data['final_decision'],
            'status' => EventVendorDispute::STATUS_RESOLVED,
            'blacklist_vendor' => $blacklist,
            'rating' => $rating,
            'resolved_by' => $actor->id,
            'resolved_at' => now(),
            'notes' => $data['notes'] ?? $dispute->notes,
        ]);
        $vendor = $dispute->vendor;
        if ($vendor) {
            $update = [];
            if ($blacklist) {
                $update['is_blacklisted'] = true;
                $update['blacklist_reason'] = $data['final_decision'];
            }
            if ($rating !== null) {
                $update['rating'] = $rating;
            }
            if ($update) {
                $vendor->update($update);
            }
        }

        return $dispute->fresh();
    }

    // ===== Other Income =====

    public function listIncomes(Event $event, array $filters = []): array
    {
        $query = EventOtherIncome::where('event_id', $event->id)->with('recorder:id,name_en,name_bn')->orderByDesc('received_date');
        if (! empty($filters['income_type'])) {
            $query->where('income_type', $filters['income_type']);
        }

        return $query->get()->map(fn (EventOtherIncome $i) => $this->incomePayload($i))->values()->all();
    }

    public function incomePayload(EventOtherIncome $income): array
    {
        $income->loadMissing('recorder:id,name_en,name_bn');

        return [
            'id' => $income->id,
            'event_id' => $income->event_id,
            'income_number' => $income->income_number,
            'income_type' => $income->income_type,
            'income_type_label' => EventOtherIncome::TYPES[$income->income_type] ?? $income->income_type,
            'source_name' => $income->source_name,
            'description' => $income->description,
            'amount' => (float) $income->amount,
            'received_date' => $income->received_date?->toDateString(),
            'payment_method' => $income->payment_method,
            'reference_number' => $income->reference_number,
            'receipt_path' => $income->receipt_path,
            'notes' => $income->notes,
            'recorded_by' => $income->recorded_by,
            'recorder_name' => $income->recorder?->name_en ?? $income->recorder?->name_bn,
            'created_at' => $income->created_at?->toIso8601String(),
        ];
    }

    public function createIncome(Event $event, array $data, User $actor): EventOtherIncome
    {
        $income = EventOtherIncome::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'income_number' => $this->nextNumber(EventOtherIncome::class, $event->tenant_id, 'income_number', 'INC-'.now()->format('Y').'-'),
            'income_type' => $data['income_type'],
            'source_name' => $data['source_name'] ?? null,
            'description' => $data['description'] ?? null,
            'amount' => $this->round2((float) $data['amount']),
            'received_date' => $data['received_date'],
            'payment_method' => $data['payment_method'] ?? 'cash',
            'reference_number' => $data['reference_number'] ?? null,
            'receipt_path' => $data['receipt_path'] ?? null,
            'notes' => $data['notes'] ?? null,
            'recorded_by' => $actor->id,
        ]);

        return $income->fresh();
    }

    public function updateIncome(EventOtherIncome $income, array $data): EventOtherIncome
    {
        $fields = ['income_type', 'source_name', 'description', 'amount', 'received_date', 'payment_method', 'reference_number', 'receipt_path', 'notes'];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        if (array_key_exists('amount', $update)) {
            $update['amount'] = $this->round2((float) $update['amount']);
        }
        $income->update($update);

        return $income->fresh();
    }

    public function deleteIncome(EventOtherIncome $income): void
    {
        $income->delete();
    }

    // ===== Event P&L & Financial Summary =====

    public function pnl(Event $event): array
    {
        $orders = EventTicketOrder::where('event_id', $event->id)
            ->whereIn('payment_status', [
                EventTicketOrder::STATUS_PAID,
                EventTicketOrder::STATUS_PARTIALLY_REFUNDED,
                EventTicketOrder::STATUS_REFUNDED,
            ])->get();
        $grossTicket = $this->round2((float) $orders->sum('total_amount'));
        $refunds = EventTicketRefund::where('event_id', $event->id)
            ->where('status', EventTicketRefund::STATUS_PROCESSED)->sum('amount');
        $refundsTotal = $this->round2((float) $refunds);
        $netTicket = $this->round2(max(0, $grossTicket - $refundsTotal));

        $orderIds = $orders->pluck('id');
        $items = EventTicketOrderItem::whereIn('order_id', $orderIds)->get();
        $byType = [];
        foreach ($items as $item) {
            $name = $item->ticket_type_name ?: 'Ticket';
            if (! isset($byType[$name])) {
                $byType[$name] = ['ticket_type' => $name, 'quantity' => 0, 'revenue' => 0.0];
            }
            $byType[$name]['quantity'] += (int) $item->quantity;
            $byType[$name]['revenue'] += (float) $item->total_amount;
        }
        $ticketRows = array_map(function ($row) {
            $row['revenue'] = $this->round2($row['revenue']);

            return $row;
        }, array_values($byType));

        $incomes = EventOtherIncome::where('event_id', $event->id)->get();
        $otherRows = [];
        foreach (EventOtherIncome::TYPES as $type => $label) {
            $amount = $this->round2((float) $incomes->where('income_type', $type)->sum('amount'));
            $otherRows[] = ['income_type' => $type, 'label' => $label, 'amount' => $amount];
        }
        $otherTotal = $this->round2((float) $incomes->sum('amount'));

        $expenses = EventExpense::where('event_id', $event->id)
            ->where('approval_status', EventExpense::STATUS_APPROVED)->get();
        $expenseRows = [];
        foreach (EventBudgetService::DEFAULT_STRUCTURE as $category => $definition) {
            $amount = $this->round2((float) $expenses->where('category', $category)->sum('amount'));
            $expenseRows[] = [
                'category' => $category,
                'label' => $definition['label'],
                'color' => $this->categoryColor($category),
                'amount' => $amount,
            ];
        }
        $expenseTotal = $this->round2((float) $expenses->sum('amount'));
        $totalIncome = $this->round2($netTicket + $otherTotal);
        $net = $this->round2($totalIncome - $expenseTotal);
        $margin = $totalIncome > 0 ? $this->round2(($net / $totalIncome) * 100) : 0.0;

        $participants = EventParticipant::where('event_id', $event->id)
            ->where('status', '!=', EventParticipant::STATUS_CANCELLED)->count();
        $attended = EventParticipant::where('event_id', $event->id)
            ->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)->count();
        $perParticipantCost = $participants > 0 ? $this->round2($expenseTotal / $participants) : 0.0;
        $perParticipantRevenue = $participants > 0 ? $this->round2($totalIncome / $participants) : 0.0;

        return [
            'event' => [
                'id' => $event->id,
                'name_en' => $event->name_en,
                'code' => $event->code,
                'start_at' => $event->start_at?->toIso8601String(),
                'currency' => 'BDT',
            ],
            'income' => [
                'ticket_sales' => [
                    'by_type' => $ticketRows,
                    'gross_revenue' => $grossTicket,
                    'refunds' => $refundsTotal,
                    'total_ticket_revenue' => $netTicket,
                ],
                'other_income' => [
                    'rows' => $otherRows,
                    'total_other_income' => $otherTotal,
                ],
                'total_income' => $totalIncome,
            ],
            'expenses' => [
                'rows' => $expenseRows,
                'total_expense' => $expenseTotal,
            ],
            'net_surplus_deficit' => $net,
            'pl_margin_percent' => $margin,
            'statement' => $this->pnlStatementLines($event, $ticketRows, $netTicket, $otherRows, $otherTotal, $expenseRows, $totalIncome, $expenseTotal, $net, $margin),
            'financial_summary' => $this->financialSummaryFrom($event, $totalIncome, $expenseTotal, $net, $margin, $participants, $attended, $perParticipantCost, $perParticipantRevenue, $netTicket, $otherTotal),
        ];
    }

    private function pnlStatementLines(
        Event $event, array $ticketRows, float $netTicket, array $otherRows, float $otherTotal,
        array $expenseRows, float $totalIncome, float $expenseTotal, float $net, float $margin
    ): array {
        $lines = [];
        $lines[] = ['section' => 'header', 'label' => 'Event P&L Statement', 'value' => $event->name_en.' | '.($event->start_at?->format('d M Y') ?? '')];
        $lines[] = ['section' => 'income', 'label' => 'INCOME', 'value' => null];
        $lines[] = ['section' => 'income', 'label' => 'Ticket Sales', 'value' => null];
        foreach ($ticketRows as $row) {
            $lines[] = ['section' => 'income', 'label' => '  '.$row['ticket_type'].' ('.$row['quantity'].' x)', 'value' => $row['revenue']];
        }
        $lines[] = ['section' => 'income', 'label' => 'Total Ticket Revenue', 'value' => $netTicket];
        $lines[] = ['section' => 'income', 'label' => 'Other Income', 'value' => null];
        foreach ($otherRows as $row) {
            $lines[] = ['section' => 'income', 'label' => '  '.$row['label'], 'value' => $row['amount']];
        }
        $lines[] = ['section' => 'income', 'label' => 'Total Other Income', 'value' => $otherTotal];
        $lines[] = ['section' => 'income', 'label' => 'TOTAL INCOME', 'value' => $totalIncome];
        $lines[] = ['section' => 'expense', 'label' => 'EXPENSES', 'value' => null];
        foreach ($expenseRows as $row) {
            $lines[] = ['section' => 'expense', 'label' => '  '.$row['label'], 'value' => $row['amount']];
        }
        $lines[] = ['section' => 'expense', 'label' => 'TOTAL EXPENSE', 'value' => $expenseTotal];
        $lines[] = ['section' => 'net', 'label' => 'NET SURPLUS/(DEFICIT)', 'value' => $net];
        $lines[] = ['section' => 'net', 'label' => 'P&L MARGIN', 'value' => $margin];

        return $lines;
    }

    private function financialSummaryFrom(
        Event $event, float $totalIncome, float $expenseTotal, float $net, float $margin,
        int $participants, int $attended, float $perParticipantCost, float $perParticipantRevenue,
        float $ticketRevenue, float $otherIncome
    ): array {
        $comparison = $this->budgetVsActual($event);
        $budgetTotal = (float) $comparison['totals']['budget_amount'];
        $roi = $expenseTotal > 0 ? $this->round2(($net / $expenseTotal) * 100) : 0.0;

        return [
            'total_investment_expense' => $expenseTotal,
            'total_revenue_income' => $totalIncome,
            'ticket_revenue' => $ticketRevenue,
            'other_income' => $otherIncome,
            'net_surplus_deficit' => $net,
            'roi_percent' => $roi,
            'pl_margin_percent' => $margin,
            'registered_participants' => $participants,
            'attended_participants' => $attended,
            'per_participant_cost' => $perParticipantCost,
            'per_participant_revenue' => $perParticipantRevenue,
            'net_per_participant' => $participants > 0 ? $this->round2($net / $participants) : 0.0,
            'budget_amount' => $budgetTotal,
            'budget_utilization_percent' => $budgetTotal > 0 ? $this->round2(($expenseTotal / $budgetTotal) * 100) : 0.0,
            'cost_efficiency' => [
                'cost_per_attendee' => $attended > 0 ? $this->round2($expenseTotal / $attended) : 0.0,
                'revenue_per_attendee' => $attended > 0 ? $this->round2($totalIncome / $attended) : 0.0,
                'expense_to_income_ratio' => $totalIncome > 0 ? $this->round2($expenseTotal / $totalIncome) : ($expenseTotal > 0 ? 1.0 : 0.0),
                'is_profitable' => $net >= 0,
            ],
        ];
    }
}
