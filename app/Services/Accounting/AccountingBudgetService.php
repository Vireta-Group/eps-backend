<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingBudget;
use App\Models\AccountingBudgetAllocation;
use App\Models\AccountingBudgetException;
use App\Models\AccountingBudgetItem;
use App\Models\AccountingBudgetRevision;
use App\Models\AccountingExpense;
use App\Models\AccountingVoucher;
use App\Models\Department;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AccountingBudgetService
{
    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger,
        protected AccountingStatementService $statements
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    // ── Allocation calculators ─────────────────────────────────────────

    /**
     * @return array<int, float> 12 amounts indexed 0..11 (Jan..Dec)
     */
    public function calculateEqualAllocations(float $annual): array
    {
        $totalCents = (int) round(round($annual, 2) * 100);
        $base = intdiv($totalCents, 12);
        $remainder = $totalCents % 12;
        $out = [];
        for ($i = 0; $i < 12; $i++) {
            $out[] = ($base + ($i < $remainder ? 1 : 0)) / 100;
        }

        return $out;
    }

    /**
     * @param  array<int, mixed>  $weights
     * @return array<int, float>
     */
    public function calculateSeasonalAllocations(float $annual, array $weights): array
    {
        $weights = array_values($weights);
        if (count($weights) !== 12) {
            $this->fail('seasonal_weights', 'Seasonal pattern requires exactly 12 monthly weights.');
        }
        $numeric = [];
        $sum = 0.0;
        foreach ($weights as $w) {
            if (! is_numeric($w) || (float) $w < 0) {
                $this->fail('seasonal_weights', 'Seasonal weights must be non-negative numbers.');
            }
            $numeric[] = (float) $w;
            $sum += (float) $w;
        }
        if ($sum <= 0) {
            $this->fail('seasonal_weights', 'Seasonal weights total must be greater than zero.');
        }

        $totalCents = (int) round(round($annual, 2) * 100);
        $out = [];
        $allocated = 0;
        for ($i = 0; $i < 12; $i++) {
            if ($i === 11) {
                $out[] = ($totalCents - $allocated) / 100;
            } else {
                $cents = (int) round(($numeric[$i] / $sum) * $totalCents);
                $out[] = $cents / 100;
                $allocated += $cents;
            }
        }

        return $out;
    }

    /**
     * @param  array<int|string, mixed>  $manual
     * @return array<int, float>
     */
    public function normalizeManualAllocations(float $annual, array $manual): array
    {
        if (count($manual) !== 12) {
            $this->fail('manual_allocations', 'Manual allocation requires exactly 12 monthly amounts.');
        }
        $keys = array_keys($manual);
        $isSequential = $keys === range(0, 11);
        if (! $isSequential && $keys === range(1, 12)) {
            ksort($manual);
            $manual = array_values($manual);
        } elseif (! $isSequential) {
            ksort($manual);
            $manual = array_values($manual);
        } else {
            $manual = array_values($manual);
        }

        $out = [];
        $sum = 0.0;
        foreach ($manual as $value) {
            if (! is_numeric($value) || (float) $value < 0) {
                $this->fail('manual_allocations', 'Manual allocation amounts must be non-negative numbers.');
            }
            $out[] = round((float) $value, 2);
            $sum += (float) $value;
        }
        if (abs(round($sum, 2) - round($annual, 2)) > 0.05) {
            $this->fail('manual_allocations', 'Manual allocation monthly amounts must total the annual amount ('.number_format($annual, 2).').');
        }

        return $out;
    }

    /**
     * @return array<int, float> indexed 0..11
     */
    private function resolveAllocations(
        float $annual,
        string $method,
        ?array $seasonalWeights = null,
        ?array $manualAllocations = null
    ): array {
        return match ($method) {
            AccountingBudgetItem::ALLOCATION_SEASONAL => $this->calculateSeasonalAllocations($annual, $seasonalWeights ?? []),
            AccountingBudgetItem::ALLOCATION_MANUAL => $this->normalizeManualAllocations($annual, $manualAllocations ?? []),
            default => $this->calculateEqualAllocations($annual),
        };
    }

    private function previousYearActual(string $tenantId, Account $account, string $lineType, int $previousYear): float
    {
        $from = ($previousYear - 0).'-01-01';
        $to = $previousYear.'-12-31';
        $query = DB::table('accounting_voucher_entries as e')
            ->join('accounting_vouchers as v', 'v.id', '=', 'e.voucher_id')
            ->where('v.tenant_id', $tenantId)
            ->where('e.account_id', $account->id)
            ->where('v.status', AccountingVoucher::STATUS_POSTED)
            ->whereDate('v.voucher_date', '>=', $from)
            ->whereDate('v.voucher_date', '<=', $to)
            ->where(function ($q) {
                $q->whereNull('v.reference_type')->orWhere('v.reference_type', '!=', 'accounting_year_end');
            });
        $sums = $query->selectRaw('COALESCE(SUM(e.debit),0) as debit, COALESCE(SUM(e.credit),0) as credit')->first();
        $debit = (float) ($sums->debit ?? 0);
        $credit = (float) ($sums->credit ?? 0);

        return $lineType === AccountingBudgetItem::LINE_INCOME
            ? round(max(0.0, $credit - $debit), 2)
            : round(max(0.0, $debit - $credit), 2);
    }

    /**
     * Validate and normalize incoming budget line items.
     *
     * @return array{items: array<int, array<string, mixed>>, allocations: array<string, array<int, float>>, totals: array{income:float,expense:float}}
     */
    private function prepareItems(string $tenantId, int $fiscalYear, string $budgetMethod, array $items, ?AccountingBudget $existingBudget = null): array
    {
        if (count($items) === 0) {
            $this->fail('items', 'At least one budget item is required.');
        }
        $previousYear = $fiscalYear - 1;
        $seen = [];
        $prepared = [];
        $allocations = [];
        $totalIncome = 0.0;
        $totalExpense = 0.0;

        foreach (array_values($items) as $index => $item) {
            $lineType = (string) ($item['line_type'] ?? AccountingBudgetItem::LINE_EXPENSE);
            if (! in_array($lineType, AccountingBudgetItem::LINES, true)) {
                $this->fail("items.{$index}.line_type", 'Budget line type must be income or expense.');
            }
            $account = Account::where('tenant_id', $tenantId)->where('id', $item['account_id'] ?? null)->first();
            if (! $account) {
                $this->fail("items.{$index}.account_id", 'Budget account not found.');
            }
            if ($lineType === AccountingBudgetItem::LINE_INCOME && $account->account_group !== 'income') {
                $this->fail("items.{$index}.account_id", 'Income budget items must use an income account.');
            }
            if ($lineType === AccountingBudgetItem::LINE_EXPENSE && $account->account_group !== 'expense') {
                $this->fail("items.{$index}.account_id", 'Expense budget items must use an expense account.');
            }
            $dupKey = $lineType.':'.$account->id;
            if (isset($seen[$dupKey])) {
                $this->fail("items.{$index}.account_id", 'Duplicate budget line for the same account and line type.');
            }
            $seen[$dupKey] = true;

            $prevActual = isset($item['previous_year_actual']) && $item['previous_year_actual'] !== null
                ? round((float) $item['previous_year_actual'], 2)
                : $this->previousYearActual($tenantId, $account, $lineType, $previousYear);

            $growth = isset($item['growth_rate']) && $item['growth_rate'] !== null ? round((float) $item['growth_rate'], 2) : null;
            $annual = isset($item['annual_amount']) && $item['annual_amount'] !== null ? round((float) $item['annual_amount'], 2) : 0.0;
            if ($annual <= 0 && $growth !== null) {
                $annual = round($prevActual * (1 + ($growth / 100)), 2);
            }
            if ($annual < 0) {
                $this->fail("items.{$index}.annual_amount", 'Annual budget amount cannot be negative.');
            }

            $itemZeroBased = (bool) ($item['zero_based'] ?? false) || $budgetMethod === AccountingBudget::METHOD_ZERO_BASED;
            $justification = isset($item['justification']) ? trim((string) $item['justification']) : null;
            if ($itemZeroBased && ($justification === null || $justification === '')) {
                $this->fail("items.{$index}.justification", 'Zero based budget items require item justification.');
            }

            $method = (string) ($item['allocation_method'] ?? AccountingBudgetItem::ALLOCATION_EQUAL);
            if (! in_array($method, AccountingBudgetItem::ALLOCATION_METHODS, true)) {
                $this->fail("items.{$index}.allocation_method", 'Allocation method must be equal, seasonal or manual.');
            }
            $weights = isset($item['seasonal_weights']) && is_array($item['seasonal_weights']) ? $item['seasonal_weights'] : null;
            $manual = isset($item['manual_allocations']) && is_array($item['manual_allocations']) ? $item['manual_allocations'] : null;
            $monthly = $this->resolveAllocations($annual, $method, $weights, $manual);

            $prepared[] = [
                'tenant_id' => $tenantId,
                'line_type' => $lineType,
                'account_id' => $account->id,
                'annual_amount' => $annual,
                'previous_year_actual' => $prevActual,
                'growth_rate' => $growth,
                'zero_based' => $itemZeroBased,
                'justification' => $justification !== '' ? $justification : null,
                'allocation_method' => $method,
                'seasonal_weights' => $method === AccountingBudgetItem::ALLOCATION_SEASONAL ? array_values($weights ?? []) : null,
                'notes' => isset($item['notes']) ? trim((string) $item['notes']) ?: null : null,
            ];
            $allocations[(string) $index] = $monthly;

            if ($lineType === AccountingBudgetItem::LINE_INCOME) {
                $totalIncome += $annual;
            } else {
                $totalExpense += $annual;
            }
        }

        return [
            'items' => $prepared,
            'allocations' => $allocations,
            'totals' => ['income' => round($totalIncome, 2), 'expense' => round($totalExpense, 2)],
        ];
    }

    private function persistItems(AccountingBudget $budget, array $prepared): void
    {
        foreach ($prepared['items'] as $index => $itemData) {
            $item = AccountingBudgetItem::create(array_merge($itemData, ['budget_id' => $budget->id]));
            $monthly = $prepared['allocations'][(string) $index] ?? [];
            foreach ($monthly as $m => $amount) {
                AccountingBudgetAllocation::create([
                    'tenant_id' => $budget->tenant_id,
                    'budget_id' => $budget->id,
                    'budget_item_id' => $item->id,
                    'month' => $m + 1,
                    'amount' => round((float) $amount, 2),
                ]);
            }
        }
    }

    // ── Budget CRUD & workflow ─────────────────────────────────────────

    public function createBudget(string $tenantId, array $data, ?string $userId = null): AccountingBudget
    {
        $this->chart->ensureDefaults($tenantId);
        $fiscalYear = (int) ($data['fiscal_year'] ?? now()->year);
        $method = (string) ($data['budget_method'] ?? AccountingBudget::METHOD_INCREMENTAL);
        if (! in_array($method, AccountingBudget::METHODS, true)) {
            $this->fail('budget_method', 'Budget method must be incremental or zero_based.');
        }

        $departmentId = $data['department_id'] ?? null;
        $departmentName = isset($data['department_name']) ? trim((string) $data['department_name']) : null;
        if ($departmentId) {
            $department = Department::where('tenant_id', $tenantId)->where('id', $departmentId)->first();
            if (! $department) {
                $this->fail('department_id', 'Department not found.');
            }
            $departmentName = $departmentName ?: $department->name_en;
        }

        $prepared = $this->prepareItems($tenantId, $fiscalYear, $method, $data['items'] ?? []);

        $carryRule = $data['carry_forward_rule'] ?? 'none';
        if (! in_array($carryRule, AccountingBudget::CARRY_FORWARD_RULES, true)) {
            $this->fail('carry_forward_rule', 'Carry forward rule must be none, next_month, next_year or custom.');
        }

        return DB::transaction(function () use (
            $tenantId, $fiscalYear, $method, $data, $userId, $departmentId, $departmentName, $prepared, $carryRule
        ) {
            $budget = AccountingBudget::create([
                'tenant_id' => $tenantId,
                'fiscal_year' => $fiscalYear,
                'title' => isset($data['title']) ? trim((string) $data['title']) ?: null : null,
                'department_id' => $departmentId,
                'department_name' => $departmentName ?: null,
                'cost_center' => isset($data['cost_center']) ? trim((string) $data['cost_center']) ?: null : null,
                'budget_method' => $method,
                'status' => AccountingBudget::STATUS_PROPOSED,
                'total_expected_income' => $prepared['totals']['income'],
                'total_planned_expense' => $prepared['totals']['expense'],
                'carry_forward_rule' => $carryRule,
                'carry_forward_note' => isset($data['carry_forward_note']) ? trim((string) $data['carry_forward_note']) ?: null : null,
                'notes' => isset($data['notes']) ? trim((string) $data['notes']) ?: null : null,
                'proposed_by' => $userId,
                'proposed_at' => now(),
                'created_by' => $userId,
            ]);

            $this->persistItems($budget, $prepared);

            return $this->loadBudget($budget);
        });
    }

    public function updateBudget(AccountingBudget $budget, array $data, ?string $userId = null): AccountingBudget
    {
        if (in_array($budget->status, [AccountingBudget::STATUS_APPROVED, AccountingBudget::STATUS_LOCKED], true)) {
            $this->fail('status', 'Approved/locked budgets cannot be edited directly; use a budget revision.');
        }

        return DB::transaction(function () use ($budget, $data) {
            $fiscalYear = isset($data['fiscal_year']) ? (int) $data['fiscal_year'] : (int) $budget->fiscal_year;
            $method = (string) ($data['budget_method'] ?? $budget->budget_method);

            $updates = [];
            foreach (['title', 'cost_center', 'carry_forward_rule', 'carry_forward_note', 'notes', 'department_name', 'department_id'] as $field) {
                if (array_key_exists($field, $data)) {
                    $updates[$field] = $field === 'title' || $field === 'cost_center' || $field === 'department_name'
                        ? (trim((string) $data[$field]) ?: null)
                        : $data[$field];
                }
            }
            if (isset($data['department_id'])) {
                $department = Department::where('tenant_id', $budget->tenant_id)->where('id', $data['department_id'])->first();
                if (! $department) {
                    $this->fail('department_id', 'Department not found.');
                }
                $updates['department_name'] = $updates['department_name'] ?? $department->name_en;
            }
            $updates['fiscal_year'] = $fiscalYear;
            $updates['budget_method'] = $method;

            if (array_key_exists('items', $data)) {
                $prepared = $this->prepareItems($budget->tenant_id, $fiscalYear, $method, $data['items'] ?? [], $budget);
                $updates['total_expected_income'] = $prepared['totals']['income'];
                $updates['total_planned_expense'] = $prepared['totals']['expense'];
                $budget->update($updates);
                $budget->allocations()->delete();
                $budget->items()->delete();
                $this->persistItems($budget, $prepared);
            } else {
                $budget->update($updates);
            }

            return $this->loadBudget($budget->fresh());
        });
    }

    public function deleteBudget(AccountingBudget $budget): void
    {
        if (in_array($budget->status, [AccountingBudget::STATUS_APPROVED, AccountingBudget::STATUS_LOCKED], true)) {
            $this->fail('status', 'Approved/locked budgets cannot be deleted.');
        }
        DB::transaction(function () use ($budget) {
            $budget->allocations()->delete();
            $budget->items()->delete();
            $budget->revisions()->delete();
            $budget->delete();
        });
    }

    public function consolidateBudget(AccountingBudget $budget, ?string $userId = null, ?string $comments = null): AccountingBudget
    {
        if ($budget->status !== AccountingBudget::STATUS_PROPOSED) {
            $this->fail('status', 'Only proposed budgets can be consolidated.');
        }

        $budget->update([
            'status' => AccountingBudget::STATUS_CONSOLIDATED,
            'consolidated_by' => $userId,
            'consolidated_at' => now(),
            'consolidation_comments' => $comments !== null ? trim($comments) ?: null : null,
        ]);

        return $this->loadBudget($budget->fresh());
    }

    public function approveBudget(AccountingBudget $budget, ?string $userId = null, ?string $comments = null): AccountingBudget
    {
        if (! in_array($budget->status, [AccountingBudget::STATUS_CONSOLIDATED, AccountingBudget::STATUS_PROPOSED], true)) {
            $this->fail('status', 'Only consolidated budgets can be approved.');
        }

        $now = now();
        $budget->update([
            'status' => AccountingBudget::STATUS_LOCKED,
            'approved_by' => $userId,
            'approved_at' => $now,
            'approval_comments' => $comments !== null ? trim($comments) ?: null : null,
            'locked_at' => $now,
            'locked_by' => $userId,
        ]);

        return $this->loadBudget($budget->fresh());
    }

    public function rejectBudget(AccountingBudget $budget, ?string $userId = null, ?string $comments = null): AccountingBudget
    {
        if (in_array($budget->status, [AccountingBudget::STATUS_APPROVED, AccountingBudget::STATUS_LOCKED], true)) {
            $this->fail('status', 'Approved/locked budgets cannot be rejected.');
        }
        if ($budget->status === AccountingBudget::STATUS_REJECTED) {
            $this->fail('status', 'Budget is already rejected.');
        }

        $budget->update([
            'status' => AccountingBudget::STATUS_REJECTED,
            'approval_comments' => $comments !== null ? trim($comments) ?: null : 'Rejected',
        ]);

        return $this->loadBudget($budget->fresh());
    }

    public function loadBudget(AccountingBudget $budget): AccountingBudget
    {
        return $budget->fresh([
            'items.account:id,code,name_en,account_group',
            'items.allocations',
            'revisions',
            'exceptions',
            'department:id,name_en',
        ]);
    }

    // ── Calendar & snapshots ───────────────────────────────────────────

    public function budgetCalendar(AccountingBudget $budget): array
    {
        $budget->loadMissing(['items.account:id,code,name_en', 'items.allocations']);

        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[$m] = [
                'month' => $m,
                'month_name' => Carbon::create(2000, $m, 1)->format('F'),
                'income_budget' => 0.0,
                'expense_budget' => 0.0,
                'net_budget' => 0.0,
                'items' => [],
            ];
        }

        foreach ($budget->items as $item) {
            $allocByMonth = $item->allocations->keyBy('month');
            for ($m = 1; $m <= 12; $m++) {
                $amount = round((float) ($allocByMonth[$m]->amount ?? 0), 2);
                if ($item->line_type === AccountingBudgetItem::LINE_INCOME) {
                    $months[$m]['income_budget'] = round($months[$m]['income_budget'] + $amount, 2);
                } else {
                    $months[$m]['expense_budget'] = round($months[$m]['expense_budget'] + $amount, 2);
                }
                $months[$m]['items'][] = [
                    'budget_item_id' => $item->id,
                    'line_type' => $item->line_type,
                    'account_id' => $item->account_id,
                    'account_code' => $item->account?->code,
                    'account_name' => $item->account?->name_en,
                    'amount' => $amount,
                ];
            }
        }
        foreach ($months as $m => $row) {
            $months[$m]['net_budget'] = round($row['income_budget'] - $row['expense_budget'], 2);
        }

        return [
            'budget_id' => $budget->id,
            'fiscal_year' => (int) $budget->fiscal_year,
            'title' => $budget->title,
            'months' => array_values($months),
            'total_income_budget' => round(array_sum(array_column($months, 'income_budget')), 2),
            'total_expense_budget' => round(array_sum(array_column($months, 'expense_budget')), 2),
        ];
    }

    public function monthlyCalendar(string $tenantId, int $fiscalYear, ?string $departmentId = null): array
    {
        $budgets = AccountingBudget::where('tenant_id', $tenantId)
            ->where('fiscal_year', $fiscalYear)
            ->whereNotIn('status', [AccountingBudget::STATUS_REJECTED])
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->with(['items.account:id,code,name_en', 'items.allocations'])
            ->get();

        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[$m] = [
                'month' => $m,
                'month_name' => Carbon::create(2000, $m, 1)->format('F'),
                'income_budget' => 0.0,
                'expense_budget' => 0.0,
                'net_budget' => 0.0,
                'item_count' => 0,
            ];
        }

        foreach ($budgets as $budget) {
            foreach ($budget->items as $item) {
                foreach ($item->allocations as $allocation) {
                    $m = (int) $allocation->month;
                    if (! isset($months[$m])) {
                        continue;
                    }
                    $amount = round((float) $allocation->amount, 2);
                    if ($item->line_type === AccountingBudgetItem::LINE_INCOME) {
                        $months[$m]['income_budget'] = round($months[$m]['income_budget'] + $amount, 2);
                    } else {
                        $months[$m]['expense_budget'] = round($months[$m]['expense_budget'] + $amount, 2);
                    }
                    $months[$m]['item_count']++;
                }
            }
        }
        foreach ($months as $m => $row) {
            $months[$m]['net_budget'] = round($row['income_budget'] - $row['expense_budget'], 2);
        }

        return [
            'tenant_id' => $tenantId,
            'fiscal_year' => $fiscalYear,
            'budget_count' => $budgets->count(),
            'months' => array_values($months),
            'total_income_budget' => round(array_sum(array_column($months, 'income_budget')), 2),
            'total_expense_budget' => round(array_sum(array_column($months, 'expense_budget')), 2),
        ];
    }

    public function snapshotBudget(AccountingBudget $budget): array
    {
        $budget->loadMissing(['items.account:id,code,name_en', 'items.allocations']);

        return [
            'budget_id' => $budget->id,
            'fiscal_year' => (int) $budget->fiscal_year,
            'status' => $budget->status,
            'total_expected_income' => round((float) $budget->total_expected_income, 2),
            'total_planned_expense' => round((float) $budget->total_planned_expense, 2),
            'items' => $budget->items->map(function (AccountingBudgetItem $item) {
                return [
                    'id' => $item->id,
                    'line_type' => $item->line_type,
                    'account_id' => $item->account_id,
                    'account_code' => $item->account?->code,
                    'account_name' => $item->account?->name_en,
                    'annual_amount' => round((float) $item->annual_amount, 2),
                    'previous_year_actual' => round((float) $item->previous_year_actual, 2),
                    'growth_rate' => $item->growth_rate !== null ? (float) $item->growth_rate : null,
                    'allocation_method' => $item->allocation_method,
                    'seasonal_weights' => $item->seasonal_weights,
                    'zero_based' => (bool) $item->zero_based,
                    'justification' => $item->justification,
                    'notes' => $item->notes,
                    'allocations' => $item->allocations->mapWithKeys(fn ($a) => [(int) $a->month => round((float) $a->amount, 2)])->all(),
                ];
            })->values()->all(),
        ];
    }

    // ── Budget revisions ───────────────────────────────────────────────

    public function requestRevision(AccountingBudget $budget, array $data, ?string $userId = null): AccountingBudgetRevision
    {
        if (! in_array($budget->status, [AccountingBudget::STATUS_APPROVED, AccountingBudget::STATUS_LOCKED], true)) {
            $this->fail('status', 'Only approved/locked budgets can be revised.');
        }
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('reason', 'Revision reason is mandatory.');
        }
        $changes = $data['changes'] ?? [];
        if (! is_array($changes) || count($changes) === 0) {
            $this->fail('changes', 'At least one budget item change is required.');
        }

        return DB::transaction(function () use ($budget, $reason, $changes, $userId) {
            $budget->load(['items.allocations']);
            $before = $this->snapshotBudget($budget);
            $previewItems = [];
            foreach ($budget->items as $item) {
                $previewItems[$item->id] = [
                    'annual_amount' => round((float) $item->annual_amount, 2),
                    'allocation_method' => $item->allocation_method,
                    'seasonal_weights' => $item->seasonal_weights,
                    'manual_allocations' => $item->allocations->sortBy('month')->map(fn ($a) => round((float) $a->amount, 2))->values()->all(),
                    'notes' => $item->notes,
                ];
            }

            $normalizedChanges = [];
            foreach (array_values($changes) as $index => $change) {
                $itemId = $change['budget_item_id'] ?? null;
                if (! $itemId || ! isset($previewItems[$itemId])) {
                    $this->fail("changes.{$index}.budget_item_id", 'Budget item not found in this budget.');
                }
                $line = $previewItems[$itemId];
                $annual = array_key_exists('annual_amount', $change) && $change['annual_amount'] !== null
                    ? round((float) $change['annual_amount'], 2)
                    : $line['annual_amount'];
                if ($annual < 0) {
                    $this->fail("changes.{$index}.annual_amount", 'Annual amount cannot be negative.');
                }
                $method = (string) ($change['allocation_method'] ?? $line['allocation_method']);
                if (! in_array($method, AccountingBudgetItem::ALLOCATION_METHODS, true)) {
                    $this->fail("changes.{$index}.allocation_method", 'Allocation method must be equal, seasonal or manual.');
                }
                $weights = $change['seasonal_weights'] ?? $line['seasonal_weights'];
                $manual = $change['manual_allocations'] ?? ($method === AccountingBudgetItem::ALLOCATION_MANUAL ? $line['manual_allocations'] : null);
                if ($method === AccountingBudgetItem::ALLOCATION_MANUAL && $manual === null) {
                    $this->fail("changes.{$index}.manual_allocations", 'Manual allocation amounts are required for manual method.');
                }
                $monthly = $this->resolveAllocations($annual, $method, $weights, $manual);

                $normalized = [
                    'budget_item_id' => $itemId,
                    'annual_amount' => $annual,
                    'allocation_method' => $method,
                    'seasonal_weights' => $method === AccountingBudgetItem::ALLOCATION_SEASONAL ? array_values($weights ?? []) : null,
                    'manual_allocations' => $method === AccountingBudgetItem::ALLOCATION_MANUAL ? $monthly : null,
                    'notes' => array_key_exists('notes', $change) ? $change['notes'] : $line['notes'],
                ];
                $normalizedChanges[] = $normalized;
                $previewItems[$itemId] = [
                    'annual_amount' => $annual,
                    'allocation_method' => $method,
                    'seasonal_weights' => $normalized['seasonal_weights'],
                    'manual_allocations' => $monthly,
                    'notes' => $normalized['notes'],
                ];
            }

            $after = $before;
            $incomeTotal = 0.0;
            $expenseTotal = 0.0;
            foreach ($after['items'] as $i => $row) {
                $itemId = $row['id'];
                $new = $previewItems[$itemId];
                $after['items'][$i]['annual_amount'] = $new['annual_amount'];
                $after['items'][$i]['allocation_method'] = $new['allocation_method'];
                $after['items'][$i]['seasonal_weights'] = $new['seasonal_weights'];
                $after['items'][$i]['notes'] = $new['notes'];
                $allocationMap = [];
                foreach ($new['manual_allocations'] as $m => $amt) {
                    $allocationMap[$m + 1] = round((float) $amt, 2);
                }
                $after['items'][$i]['allocations'] = $allocationMap;
                if ($row['line_type'] === AccountingBudgetItem::LINE_INCOME) {
                    $incomeTotal += $new['annual_amount'];
                } else {
                    $expenseTotal += $new['annual_amount'];
                }
            }
            $after['total_expected_income'] = round($incomeTotal, 2);
            $after['total_planned_expense'] = round($expenseTotal, 2);

            $nextNumber = ((int) AccountingBudgetRevision::where('budget_id', $budget->id)->max('revision_number')) + 1;

            return AccountingBudgetRevision::create([
                'tenant_id' => $budget->tenant_id,
                'budget_id' => $budget->id,
                'revision_number' => $nextNumber,
                'reason' => $reason,
                'requested_changes' => $normalizedChanges,
                'before_snapshot' => $before,
                'after_snapshot' => $after,
                'status' => AccountingBudgetRevision::STATUS_PENDING,
                'requested_by' => $userId,
                'requested_at' => now(),
            ])->fresh();
        });
    }

    public function approveRevision(AccountingBudgetRevision $revision, ?string $userId = null, ?string $comments = null): AccountingBudgetRevision
    {
        if ($revision->status !== AccountingBudgetRevision::STATUS_PENDING) {
            $this->fail('status', 'Only pending budget revisions can be approved.');
        }
        $budget = AccountingBudget::where('tenant_id', $revision->tenant_id)->where('id', $revision->budget_id)->first();
        if (! $budget) {
            $this->fail('budget_id', 'Budget not found.');
        }

        DB::transaction(function () use ($revision, $budget, $userId, $comments) {
            $budget->load(['items.allocations']);
            $changes = is_array($revision->requested_changes) ? $revision->requested_changes : [];
            $itemsById = $budget->items->keyBy('id');

            foreach ($changes as $change) {
                $item = $itemsById[$change['budget_item_id'] ?? ''] ?? null;
                if (! $item) {
                    $this->fail('requested_changes', 'Budget item referenced in the revision no longer exists.');
                }
                $annual = round((float) ($change['annual_amount'] ?? $item->annual_amount), 2);
                $method = (string) ($change['allocation_method'] ?? $item->allocation_method);
                $weights = $change['seasonal_weights'] ?? $item->seasonal_weights;
                $manual = $change['manual_allocations'] ?? null;
                if ($method === AccountingBudgetItem::ALLOCATION_MANUAL && $manual === null) {
                    $manual = $item->allocations->sortBy('month')->map(fn ($a) => round((float) $a->amount, 2))->values()->all();
                }
                $monthly = $this->resolveAllocations($annual, $method, $weights, $manual);

                $item->update([
                    'annual_amount' => $annual,
                    'allocation_method' => $method,
                    'seasonal_weights' => $method === AccountingBudgetItem::ALLOCATION_SEASONAL ? array_values($weights ?? []) : null,
                    'notes' => array_key_exists('notes', $change) ? $change['notes'] : $item->notes,
                ]);

                $item->allocations()->delete();
                foreach ($monthly as $m => $amount) {
                    AccountingBudgetAllocation::create([
                        'tenant_id' => $budget->tenant_id,
                        'budget_id' => $budget->id,
                        'budget_item_id' => $item->id,
                        'month' => $m + 1,
                        'amount' => round((float) $amount, 2),
                    ]);
                }
            }

            $freshBudget = $this->loadBudget($budget->fresh());
            $incomeTotal = 0.0;
            $expenseTotal = 0.0;
            foreach ($freshBudget->items as $item) {
                if ($item->line_type === AccountingBudgetItem::LINE_INCOME) {
                    $incomeTotal += (float) $item->annual_amount;
                } else {
                    $expenseTotal += (float) $item->annual_amount;
                }
            }

            $budget->update([
                'total_expected_income' => round($incomeTotal, 2),
                'total_planned_expense' => round($expenseTotal, 2),
                'revision_number' => (int) $budget->revision_number + 1,
            ]);

            $revision->update([
                'status' => AccountingBudgetRevision::STATUS_APPROVED,
                'reviewed_by' => $userId,
                'reviewed_at' => now(),
                'comments' => $comments !== null ? trim($comments) ?: null : null,
                'after_snapshot' => $this->snapshotBudget($this->loadBudget($budget->fresh())),
            ]);
        });

        return $revision->fresh(['budget']);
    }

    public function rejectRevision(AccountingBudgetRevision $revision, ?string $userId = null, ?string $comments = null): AccountingBudgetRevision
    {
        if ($revision->status !== AccountingBudgetRevision::STATUS_PENDING) {
            $this->fail('status', 'Only pending budget revisions can be rejected.');
        }
        $revision->update([
            'status' => AccountingBudgetRevision::STATUS_REJECTED,
            'reviewed_by' => $userId,
            'reviewed_at' => now(),
            'comments' => $comments !== null ? trim($comments) ?: null : null,
        ]);

        return $revision->fresh(['budget']);
    }

    public function listRevisions(string $tenantId, ?string $budgetId = null, ?string $status = null): Collection
    {
        return AccountingBudgetRevision::where('tenant_id', $tenantId)
            ->when($budgetId, fn ($q) => $q->where('budget_id', $budgetId))
            ->when($status, fn ($q) => $q->where('status', $status))
            ->with(['budget:id,title,fiscal_year,status,department_name'])
            ->orderByDesc('created_at')
            ->get();
    }

    // ── Budget exceptions ──────────────────────────────────────────────

    public function requestException(string $tenantId, array $data, ?string $userId = null): AccountingBudgetException
    {
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            $this->fail('reason', 'Exception reason is mandatory.');
        }
        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount < 0) {
            $this->fail('amount', 'Exception amount cannot be negative.');
        }
        $budget = null;
        if (! empty($data['budget_id'])) {
            $budget = AccountingBudget::where('tenant_id', $tenantId)->where('id', $data['budget_id'])->first();
            if (! $budget) {
                $this->fail('budget_id', 'Budget not found.');
            }
        }
        if (! empty($data['account_id'])) {
            $accountExists = Account::where('tenant_id', $tenantId)->where('id', $data['account_id'])->exists();
            if (! $accountExists) {
                $this->fail('account_id', 'Account not found.');
            }
        }
        if (! empty($data['expense_id'])) {
            $expenseExists = AccountingExpense::where('tenant_id', $tenantId)->where('id', $data['expense_id'])->exists();
            if (! $expenseExists) {
                $this->fail('expense_id', 'Expense not found.');
            }
        }

        $fiscalYear = isset($data['fiscal_year']) && $data['fiscal_year'] !== null
            ? (int) $data['fiscal_year']
            : (int) ($budget?->fiscal_year ?? now()->year);

        return AccountingBudgetException::create([
            'tenant_id' => $tenantId,
            'budget_id' => $data['budget_id'] ?? null,
            'account_id' => $data['account_id'] ?? null,
            'expense_id' => $data['expense_id'] ?? null,
            'fiscal_year' => $fiscalYear,
            'amount' => $amount,
            'reason' => $reason,
            'document_path' => isset($data['document_path']) ? trim((string) $data['document_path']) ?: null : null,
            'status' => AccountingBudgetException::STATUS_PENDING,
            'requested_by' => $userId,
        ])->fresh(['budget', 'account', 'expense']);
    }

    public function approveException(AccountingBudgetException $exception, ?string $userId = null, ?string $comments = null): AccountingBudgetException
    {
        if ($exception->status !== AccountingBudgetException::STATUS_PENDING) {
            $this->fail('status', 'Only pending budget exceptions can be approved.');
        }
        $exception->update([
            'status' => AccountingBudgetException::STATUS_APPROVED,
            'reviewed_by' => $userId,
            'reviewed_at' => now(),
            'approval_comments' => $comments !== null ? trim($comments) ?: null : null,
        ]);

        return $exception->fresh(['budget', 'account', 'expense']);
    }

    public function rejectException(AccountingBudgetException $exception, ?string $userId = null, ?string $comments = null): AccountingBudgetException
    {
        if ($exception->status !== AccountingBudgetException::STATUS_PENDING) {
            $this->fail('status', 'Only pending budget exceptions can be rejected.');
        }
        $exception->update([
            'status' => AccountingBudgetException::STATUS_REJECTED,
            'reviewed_by' => $userId,
            'reviewed_at' => now(),
            'approval_comments' => $comments !== null ? trim($comments) : null,
        ]);

        return $exception->fresh(['budget', 'account', 'expense']);
    }

    // ── Budget vs Actual ───────────────────────────────────────────────

    public function budgetVsActual(string $tenantId, array $filters = []): array
    {
        $fiscalYear = (int) ($filters['fiscal_year'] ?? now()->year);
        $month = isset($filters['month']) && $filters['month'] !== null && $filters['month'] !== '' ? (int) $filters['month'] : null;
        $budgetId = $filters['budget_id'] ?? null;
        $departmentId = $filters['department_id'] ?? null;
        $accountId = $filters['account_id'] ?? null;

        $budgets = AccountingBudget::where('tenant_id', $tenantId)
            ->where('fiscal_year', $fiscalYear)
            ->whereIn('status', [AccountingBudget::STATUS_APPROVED, AccountingBudget::STATUS_LOCKED])
            ->when($budgetId, fn ($q) => $q->where('id', $budgetId))
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->with(['items.account:id,code,name_en', 'items.allocations'])
            ->get();

        $actuals = $this->actualByAccount($tenantId, $fiscalYear, $month);

        $rows = [];
        $totals = [
            'budget_amount' => 0.0,
            'actual_amount' => 0.0,
            'variance' => 0.0,
            'expense_budget' => 0.0,
            'expense_actual' => 0.0,
            'income_budget' => 0.0,
            'income_actual' => 0.0,
        ];
        $colorCounts = ['green' => 0, 'yellow' => 0, 'orange' => 0, 'red' => 0];

        foreach ($budgets as $budget) {
            foreach ($budget->items as $item) {
                if ($accountId && $item->account_id !== $accountId) {
                    continue;
                }
                $alloc = $item->allocations->keyBy('month');
                $budgetAmount = $month
                    ? round((float) ($alloc[$month]->amount ?? 0), 2)
                    : round((float) $item->annual_amount, 2);
                $actualAmount = round((float) ($actuals[$item->account_id] ?? 0), 2);

                if ($item->line_type === AccountingBudgetItem::LINE_EXPENSE) {
                    $variance = round($budgetAmount - $actualAmount, 2);
                    $usagePercent = $budgetAmount > 0 ? round(($actualAmount / $budgetAmount) * 100, 2) : ($actualAmount > 0 ? 100.0 : 0.0);
                    $color = match (true) {
                        $usagePercent <= 70 => 'green',
                        $usagePercent <= 90 => 'yellow',
                        $usagePercent <= 100 => 'orange',
                        default => 'red',
                    };
                    $statusLabel = match ($color) {
                        'green' => 'under_budget',
                        'yellow' => 'moderate',
                        'orange' => 'near_limit',
                        default => 'over_budget',
                    };
                    $totals['expense_budget'] += $budgetAmount;
                    $totals['expense_actual'] += $actualAmount;
                } else {
                    $variance = round($actualAmount - $budgetAmount, 2);
                    $usagePercent = $budgetAmount > 0 ? round(($actualAmount / $budgetAmount) * 100, 2) : ($actualAmount > 0 ? 100.0 : 0.0);
                    $color = match (true) {
                        $usagePercent >= 100 => 'green',
                        $usagePercent >= 90 => 'yellow',
                        $usagePercent >= 70 => 'orange',
                        default => 'red',
                    };
                    $statusLabel = match ($color) {
                        'green' => 'achieved',
                        'yellow' => 'on_track',
                        'orange' => 'behind',
                        default => 'critical_gap',
                    };
                    $totals['income_budget'] += $budgetAmount;
                    $totals['income_actual'] += $actualAmount;
                }

                $variancePercent = $budgetAmount > 0 ? round(($variance / abs($budgetAmount)) * 100, 2) : null;
                $colorCounts[$color]++;
                $totals['budget_amount'] += $budgetAmount;
                $totals['actual_amount'] += $actualAmount;
                $totals['variance'] += $variance;

                $rows[] = [
                    'budget_id' => $budget->id,
                    'budget_title' => $budget->title,
                    'fiscal_year' => (int) $budget->fiscal_year,
                    'department_id' => $budget->department_id,
                    'department_name' => $budget->department_name,
                    'cost_center' => $budget->cost_center,
                    'budget_item_id' => $item->id,
                    'line_type' => $item->line_type,
                    'account_id' => $item->account_id,
                    'account_code' => $item->account?->code,
                    'account_name' => $item->account?->name_en,
                    'month' => $month,
                    'budget_amount' => round($budgetAmount, 2),
                    'actual_amount' => round($actualAmount, 2),
                    'variance' => $variance,
                    'variance_amount' => $variance,
                    'variance_percent' => $variancePercent,
                    'usage_percent' => $usagePercent,
                    'color' => $color,
                    'status_label' => $statusLabel,
                ];
            }
        }

        foreach (['budget_amount', 'actual_amount', 'variance', 'expense_budget', 'expense_actual', 'income_budget', 'income_actual'] as $key) {
            $totals[$key] = round($totals[$key], 2);
        }
        $utilization = $totals['expense_budget'] > 0
            ? round(($totals['expense_actual'] / $totals['expense_budget']) * 100, 2)
            : 0.0;

        return [
            'title' => 'Budget vs Actual',
            'fiscal_year' => $fiscalYear,
            'month' => $month,
            'rows' => $rows,
            'totals' => $totals,
            'summary' => [
                'total_budget' => $totals['budget_amount'],
                'total_actual' => $totals['actual_amount'],
                'total_variance' => $totals['variance'],
                'expense_budget' => $totals['expense_budget'],
                'expense_actual' => $totals['expense_actual'],
                'income_budget' => $totals['income_budget'],
                'income_actual' => $totals['income_actual'],
                'budget_utilization_percent' => $utilization,
                'color_counts' => $colorCounts,
                'row_count' => count($rows),
            ],
        ];
    }

    /**
     * Actual ledger amounts by account for a fiscal year (or a month within it).
     * Income = credit - debit; expense = debit - credit.
     *
     * @return array<string, float>
     */
    private function actualByAccount(string $tenantId, int $fiscalYear, ?int $month = null): array
    {
        if ($month) {
            $date = Carbon::create($fiscalYear, $month, 1);
            $from = $date->copy()->startOfMonth()->toDateString();
            $to = $date->copy()->endOfMonth()->toDateString();
        } else {
            $from = "{$fiscalYear}-01-01";
            $to = "{$fiscalYear}-12-31";
        }

        $rows = DB::table('accounting_voucher_entries as e')
            ->join('accounting_vouchers as v', 'v.id', '=', 'e.voucher_id')
            ->join('accounts as a', 'a.id', '=', 'e.account_id')
            ->where('v.tenant_id', $tenantId)
            ->where('v.status', AccountingVoucher::STATUS_POSTED)
            ->whereDate('v.voucher_date', '>=', $from)
            ->whereDate('v.voucher_date', '<=', $to)
            ->where(function ($q) {
                $q->whereNull('v.reference_type')->orWhere('v.reference_type', '!=', 'accounting_year_end');
            })
            ->whereIn('a.account_group', ['income', 'expense'])
            ->groupBy('a.id', 'a.account_group')
            ->selectRaw('a.id as account_id, a.account_group as account_group, COALESCE(SUM(e.debit),0) as debit, COALESCE(SUM(e.credit),0) as credit')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->account_id] = $row->account_group === 'income'
                ? round((float) $row->credit - (float) $row->debit, 2)
                : round((float) $row->debit - (float) $row->credit, 2);
        }

        return $out;
    }

    // ── Over budget guard & alerts ─────────────────────────────────────

    public function isBudgetApprover(?User $user): bool
    {
        if (! $user) {
            return false;
        }
        if (in_array($user->user_type, ['super_admin', 'tenant_admin', 'school_admin', 'principal', 'admin'], true)) {
            return true;
        }

        return $user->roles()->whereIn('slug', ['super_admin', 'tenant_admin', 'school_admin', 'principal', 'admin'])->exists();
    }

    /**
     * Called before approving an expense. If projected expense exceeds an approved/locked budget,
     * the approver must be a Principal/Admin or an approved budget exception must exist.
     */
    public function assertOverBudgetApproval(AccountingExpense $expense, ?string $actorUserId): void
    {
        $tenantId = (string) $expense->tenant_id;
        $expenseDate = $expense->expense_date ? Carbon::parse($expense->expense_date) : now();
        $year = (int) $expenseDate->year;
        $month = (int) $expenseDate->month;

        $accountId = $expense->account_id;
        if (! $accountId) {
            try {
                $account = app(AccountingExpenseService::class)->resolveExpenseAccount(
                    $tenantId,
                    (string) $expense->expense_type,
                    $expense->category,
                    $expense->maintenance_type
                );
                $accountId = $account?->id;
            } catch (\Throwable $e) {
                return;
            }
        }
        if (! $accountId) {
            return;
        }

        $budgets = AccountingBudget::where('tenant_id', $tenantId)
            ->where('fiscal_year', $year)
            ->whereIn('status', [AccountingBudget::STATUS_APPROVED, AccountingBudget::STATUS_LOCKED])
            ->with(['items' => fn ($q) => $q->where('line_type', AccountingBudgetItem::LINE_EXPENSE)->where('account_id', $accountId), 'items.allocations'])
            ->get();

        if ($budgets->isEmpty()) {
            return;
        }

        $actuals = $this->actualByAccount($tenantId, $year, $month);
        $actual = round((float) ($actuals[$accountId] ?? 0), 2);
        $expenseAmount = round((float) $expense->amount, 2);
        $projected = round($actual + $expenseAmount, 2);

        foreach ($budgets as $budget) {
            $item = $budget->items->first();
            if (! $item) {
                continue;
            }
            $allocation = $item->allocations->firstWhere('month', $month);
            $budgetAmount = $allocation
                ? round((float) $allocation->amount, 2)
                : round(((float) $item->annual_amount) / 12, 2);
            if ($budgetAmount <= 0 || $projected <= $budgetAmount + 0.01) {
                continue;
            }

            $exceptionExists = AccountingBudgetException::where('tenant_id', $tenantId)
                ->where('status', AccountingBudgetException::STATUS_APPROVED)
                ->where(function ($q) use ($budget) {
                    $q->where('budget_id', $budget->id)->orWhereNull('budget_id');
                })
                ->where(function ($q) use ($accountId) {
                    $q->where('account_id', $accountId)->orWhereNull('account_id');
                })
                ->where(function ($q) use ($year) {
                    $q->where('fiscal_year', $year)->orWhereNull('fiscal_year');
                })
                ->where(function ($q) use ($expense) {
                    $q->whereNull('expense_id')->orWhere('expense_id', $expense->id);
                })
                ->exists();
            if ($exceptionExists) {
                continue;
            }

            $actor = $actorUserId ? User::find($actorUserId) : null;
            if (! $this->isBudgetApprover($actor)) {
                $overBy = round($projected - $budgetAmount, 2);
                $this->fail(
                    'budget',
                    "Expense exceeds the monthly budget by {$overBy} (Budget: {$budgetAmount}, Projected: {$projected}). Principal/Admin approval or an approved budget exception is required."
                );
            }
        }
    }

    public function notifyBudgetUsage(AccountingExpense $expense): void
    {
        try {
            $date = $expense->expense_date ? Carbon::parse($expense->expense_date) : now();
            $this->checkBudgetAlerts((string) $expense->tenant_id, (int) $date->year, (int) $date->month);
        } catch (\Throwable $e) {
            // Budget alerts must never block expense approval.
        }
    }

    public function checkBudgetAlerts(string $tenantId, int $year, int $month): array
    {
        $vs = $this->budgetVsActual($tenantId, ['fiscal_year' => $year, 'month' => $month]);

        $existingAlerts = AccountingAlert::where('tenant_id', $tenantId)
            ->where('is_read', false)
            ->whereIn('alert_type', ['budget_warning', 'budget_alert', 'budget_critical'])
            ->get();

        $created = [];
        $engine = app(NotificationEngine::class);

        foreach ($vs['rows'] as $row) {
            if ($row['line_type'] !== AccountingBudgetItem::LINE_EXPENSE) {
                continue;
            }
            if ((float) $row['budget_amount'] <= 0) {
                continue;
            }
            $usage = (float) $row['usage_percent'];
            if ($usage < 80) {
                continue;
            }

            if ($usage >= 100) {
                $alertType = 'budget_critical';
                $severity = AccountingAlert::SEVERITY_CRITICAL;
                $level = 'critical';
                $threshold = 100;
                $title = 'Budget Critical Alert';
            } elseif ($usage >= 90) {
                $alertType = 'budget_alert';
                $severity = AccountingAlert::SEVERITY_WARNING;
                $level = 'alert';
                $threshold = 90;
                $title = 'Budget Alert';
            } else {
                $alertType = 'budget_warning';
                $severity = AccountingAlert::SEVERITY_WARNING;
                $level = 'warning';
                $threshold = 80;
                $title = 'Budget Warning';
            }

            $context = [
                'budget_id' => $row['budget_id'],
                'budget_item_id' => $row['budget_item_id'],
                'account_id' => $row['account_id'],
                'fiscal_year' => $year,
                'month' => sprintf('%04d-%02d', $year, $month),
                'level' => $level,
                'threshold' => $threshold,
            ];

            $already = $existingAlerts->contains(function ($alert) use ($context, $alertType) {
                if ($alert->alert_type !== $alertType) {
                    return false;
                }
                $ctx = is_array($alert->context) ? $alert->context : [];
                if (($ctx['level'] ?? null) !== $context['level']) {
                    return false;
                }
                if (($ctx['budget_item_id'] ?? null) !== $context['budget_item_id']) {
                    return false;
                }
                if (($ctx['month'] ?? null) !== $context['month']) {
                    return false;
                }

                return true;
            });
            if ($already) {
                continue;
            }

            $message = sprintf(
                '%s: %s (%s) budget utilization for %s is %.2f%% (Budget %.2f, Actual %.2f).',
                $title,
                $row['budget_title'] ?: ($row['department_name'] ?: 'Budget'),
                $row['account_name'] ?? ($row['account_code'] ?? ''),
                $context['month'],
                $usage,
                $row['budget_amount'],
                $row['actual_amount']
            );

            $alert = $this->chart->alert($tenantId, $alertType, $message, $severity, $context);
            $existingAlerts->push($alert);

            $variables = [
                'budget_title' => (string) ($row['budget_title'] ?: ($row['department_name'] ?? 'Budget')),
                'department' => (string) ($row['department_name'] ?? 'All Departments'),
                'account_name' => (string) ($row['account_name'] ?? ($row['account_code'] ?? 'Expense')),
                'account_code' => (string) ($row['account_code'] ?? ''),
                'fiscal_year' => (string) $year,
                'month' => $context['month'],
                'budget_amount' => number_format((float) $row['budget_amount'], 2),
                'actual_amount' => number_format((float) $row['actual_amount'], 2),
                'usage_percent' => number_format($usage, 2),
                'threshold' => (string) $threshold,
                'variance' => number_format((float) $row['variance'], 2),
                'message' => $message,
            ];

            try {
                if ($alertType === 'budget_warning') {
                    $engine->trigger($tenantId, 'accounting.budget.warning', $variables, []);
                } elseif ($alertType === 'budget_alert') {
                    $engine->trigger($tenantId, 'accounting.budget.alert', $variables, []);
                } else {
                    $engine->trigger($tenantId, 'accounting.budget.critical', $variables, []);
                }
            } catch (\Throwable $e) {
                // Notification failure must not break alert creation.
            }

            $created[] = [
                'id' => $alert->id,
                'alert_type' => $alertType,
                'severity' => $severity,
                'message' => $message,
                'context' => $context,
                'usage_percent' => $usage,
            ];
        }

        return [
            'tenant_id' => $tenantId,
            'fiscal_year' => $year,
            'month' => $month,
            'checked_rows' => count($vs['rows']),
            'created_count' => count($created),
            'created' => $created,
        ];
    }

    public function summary(string $tenantId, ?int $fiscalYear = null): array
    {
        $fiscalYear = $fiscalYear ?: (int) now()->year;
        $budgets = AccountingBudget::where('tenant_id', $tenantId)
            ->where('fiscal_year', $fiscalYear)
            ->withCount(['items', 'revisions', 'exceptions'])
            ->orderByDesc('created_at')
            ->get();

        $statusCounts = array_fill_keys(AccountingBudget::STATUSES, 0);
        foreach ($budgets as $b) {
            $statusCounts[$b->status] = ($statusCounts[$b->status] ?? 0) + 1;
        }
        $vs = $this->budgetVsActual($tenantId, ['fiscal_year' => $fiscalYear]);

        return [
            'fiscal_year' => $fiscalYear,
            'budget_count' => $budgets->count(),
            'status_counts' => $statusCounts,
            'total_expected_income' => round((float) $budgets->sum('total_expected_income'), 2),
            'total_planned_expense' => round((float) $budgets->sum('total_planned_expense'), 2),
            'budget_vs_actual_summary' => $vs['summary'],
            'pending_revisions' => AccountingBudgetRevision::where('tenant_id', $tenantId)->where('status', AccountingBudgetRevision::STATUS_PENDING)->count(),
            'pending_exceptions' => AccountingBudgetException::where('tenant_id', $tenantId)->where('status', AccountingBudgetException::STATUS_PENDING)->count(),
            'budgets' => $budgets,
        ];
    }
}
