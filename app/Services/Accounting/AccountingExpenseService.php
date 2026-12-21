<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingApprovalLevel;
use App\Models\AccountingExpense;
use App\Models\AccountingExpenseApproval;
use App\Models\AccountingRecurringExpense;
use App\Models\AccountingSalaryExpense;
use App\Models\AccountingVoucher;
use App\Models\AccountingWarrantyClaim;
use App\Models\HostelRepairCost;
use App\Models\HostelRoom;
use App\Models\User;
use App\Models\VehicleMaintenanceRecord;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AccountingExpenseService
{
    private const PAYMENT_METHODS = ['cash', 'cheque', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'card'];

    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    // ── Approval Levels ─────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    public function defaultApprovalLevels(): array
    {
        return [
            ['level_order' => 1, 'min_amount' => 0, 'max_amount' => 5000, 'approver_role' => 'accountant', 'sla_days' => 2],
            ['level_order' => 2, 'min_amount' => 5001, 'max_amount' => 25000, 'approver_role' => 'school_admin', 'sla_days' => 2],
            ['level_order' => 3, 'min_amount' => 25001, 'max_amount' => 100000, 'approver_role' => 'principal', 'sla_days' => 3],
            ['level_order' => 4, 'min_amount' => 100001, 'max_amount' => null, 'approver_role' => 'managing_committee', 'sla_days' => 5],
        ];
    }

    /**
     * @return Collection<int, AccountingApprovalLevel>
     */
    public function ensureApprovalLevels(string $tenantId): Collection
    {
        $existing = AccountingApprovalLevel::where('tenant_id', $tenantId)->get();
        if ($existing->isEmpty()) {
            foreach ($this->defaultApprovalLevels() as $level) {
                AccountingApprovalLevel::create($level + ['tenant_id' => $tenantId, 'is_active' => true]);
            }
            $existing = AccountingApprovalLevel::where('tenant_id', $tenantId)->get();
        }

        return $existing->sortBy('level_order')->values();
    }

    /**
     * @return Collection<int, AccountingApprovalLevel>
     */
    public function listApprovalLevels(string $tenantId): Collection
    {
        $this->ensureApprovalLevels($tenantId);

        return AccountingApprovalLevel::where('tenant_id', $tenantId)
            ->with('approver:id,name_bn,name_en,phone,email')
            ->orderBy('level_order')
            ->get();
    }

    /**
     * @param  array<int, array<string, mixed>>  $levels
     * @return Collection<int, AccountingApprovalLevel>
     */
    public function syncApprovalLevels(string $tenantId, array $levels): Collection
    {
        if ($levels === []) {
            $this->fail('levels', 'At least one approval level is required.');
        }

        $normalized = [];
        foreach (array_values($levels) as $index => $level) {
            $min = round((float) ($level['min_amount'] ?? 0), 2);
            $max = isset($level['max_amount']) && $level['max_amount'] !== null && $level['max_amount'] !== ''
                ? round((float) $level['max_amount'], 2)
                : null;
            if ($min < 0) {
                $this->fail("levels.{$index}.min_amount", 'Minimum amount cannot be negative.');
            }
            if ($max !== null && $max < $min) {
                $this->fail("levels.{$index}.max_amount", 'Maximum amount must be greater than or equal to minimum amount.');
            }

            $role = isset($level['approver_role']) ? trim((string) $level['approver_role']) : '';
            $userId = $level['approver_user_id'] ?? null;
            if ($userId) {
                $exists = User::where('tenant_id', $tenantId)->where('id', $userId)->exists();
                if (! $exists) {
                    $this->fail("levels.{$index}.approver_user_id", 'Approver user not found for this tenant.');
                }
            }
            if ($role === '' && ! $userId) {
                $this->fail("levels.{$index}.approver_role", 'Either an approver role or an approver user is required.');
            }

            $normalized[] = [
                'tenant_id' => $tenantId,
                'level_order' => (int) ($level['level_order'] ?? ($index + 1)),
                'min_amount' => $min,
                'max_amount' => $max,
                'approver_role' => $role !== '' ? $role : null,
                'approver_user_id' => $userId ?: null,
                'sla_days' => max((int) ($level['sla_days'] ?? 2), 1),
                'is_active' => array_key_exists('is_active', $level) ? (bool) $level['is_active'] : true,
            ];
        }

        // Level order must be unique
        $orders = array_column($normalized, 'level_order');
        if (count($orders) !== count(array_unique($orders))) {
            $this->fail('levels', 'Approval level order must be unique.');
        }

        // Amount slabs must not overlap
        usort($normalized, fn ($a, $b) => $a['min_amount'] <=> $b['min_amount']);
        for ($i = 1; $i < count($normalized); $i++) {
            $prevMax = $normalized[$i - 1]['max_amount'];
            if ($prevMax === null || $normalized[$i]['min_amount'] <= $prevMax) {
                $this->fail('levels', 'Approval amount ranges must not overlap.');
            }
        }

        DB::transaction(function () use ($tenantId, $normalized) {
            AccountingApprovalLevel::where('tenant_id', $tenantId)->delete();
            foreach ($normalized as $level) {
                AccountingApprovalLevel::create($level);
            }
        });

        return AccountingApprovalLevel::where('tenant_id', $tenantId)
            ->with('approver:id,name_bn,name_en,phone,email')
            ->orderBy('level_order')
            ->get();
    }

    public function resolveApprovalLevel(string $tenantId, float $amount): ?AccountingApprovalLevel
    {
        $levels = $this->ensureApprovalLevels($tenantId)
            ->where('is_active', true)
            ->sortBy('level_order')
            ->values();

        $amount = round($amount, 2);
        foreach ($levels as $level) {
            $min = (float) $level->min_amount;
            $max = $level->max_amount !== null ? (float) $level->max_amount : null;
            if ($amount >= $min && ($max === null || $amount <= $max)) {
                return $level;
            }
        }

        // Fallback: highest slab whose minimum is within the amount
        $candidates = $levels->filter(fn (AccountingApprovalLevel $l) => $amount >= (float) $l->min_amount)->values();
        if ($candidates->isNotEmpty()) {
            return $candidates->last();
        }

        return $levels->first();
    }

    public function canApproveExpense(User $user, AccountingExpense $expense): bool
    {
        $isAdmin = in_array($user->user_type, ['super_admin', 'tenant_admin', 'admin'], true)
            || $user->roles()->whereIn('slug', ['super_admin', 'tenant_admin', 'school_admin', 'principal', 'vice_principal', 'admin'])->exists();

        if ($expense->approver_user_id) {
            return $user->id === $expense->approver_user_id || $isAdmin;
        }

        $role = $expense->required_approver_role;
        if ($role) {
            if ($user->roles()->where('slug', $role)->exists()) {
                return true;
            }
            if (! DB::table('roles')->where('slug', $role)->exists()) {
                return $isAdmin;
            }
        }

        return $isAdmin;
    }

    // ── Expense account resolution ──────────────────────────────────

    public function resolveExpenseAccount(string $tenantId, string $type, ?string $category = null, ?string $maintenanceType = null): Account
    {
        $category = $category ? strtolower(trim($category)) : null;
        $maintenanceType = $maintenanceType ? strtolower(trim($maintenanceType)) : null;

        $key = match ($type) {
            AccountingExpense::TYPE_UTILITY => match ($category) {
                'electricity' => 'utility_electricity',
                'water' => 'utility_water',
                'gas' => 'utility_gas',
                'internet' => 'utility_internet',
                'phone' => 'utility_phone',
                default => 'utility_expense',
            },
            AccountingExpense::TYPE_MAINTENANCE => match ($maintenanceType ?: $category) {
                'building' => 'maintenance_building',
                'equipment' => 'maintenance_equipment',
                'vehicle' => 'maintenance_vehicle',
                'computer_it' => 'maintenance_it',
                'furniture' => 'maintenance_furniture',
                'plumbing_electrical' => 'maintenance_plumbing_electrical',
                default => 'maintenance_expense',
            },
            AccountingExpense::TYPE_ACADEMIC => 'academic_expense',
            AccountingExpense::TYPE_ADMINISTRATIVE => match ($category) {
                'office_rent' => 'rent_expense',
                'legal_fee' => 'legal_expense',
                'bank_charges' => 'bank_charge',
                default => 'administrative_expense',
            },
            AccountingExpense::TYPE_SALARY => match ($category) {
                'teaching' => 'salary_teaching',
                'non_teaching' => 'salary_non_teaching',
                'part_time' => 'salary_part_time',
                'contract' => 'salary_contract',
                default => 'salary_payment',
            },
            default => 'administrative_expense',
        };

        return $this->ledger->resolveAccount($tenantId, $key, 'expense');
    }

    private function normalizePaymentMethod(?string $method): ?string
    {
        $method = strtolower(trim(str_replace([' ', '-'], '_', (string) $method)));
        if ($method === '') {
            return null;
        }

        $map = [
            'bank' => 'bank_transfer',
            'banktransfer' => 'bank_transfer',
            'net_banking' => 'bank_transfer',
            'check' => 'cheque',
        ];
        $method = $map[$method] ?? $method;

        return in_array($method, self::PAYMENT_METHODS, true) ? $method : null;
    }

    // ── Expense CRUD / Workflow ─────────────────────────────────────

    public function nextExpenseNumber(string $tenantId): string
    {
        $prefix = 'EXP-'.now()->format('Y').'-';
        $numbers = AccountingExpense::where('tenant_id', $tenantId)
            ->where('expense_number', 'like', $prefix.'%')
            ->pluck('expense_number');

        $max = 0;
        foreach ($numbers as $number) {
            $pos = strrpos((string) $number, '-');
            $max = max($max, $pos !== false ? (int) substr((string) $number, $pos + 1) : 0);
        }

        return $prefix.str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createExpense(string $tenantId, array $data, ?string $userId = null, bool $autoApprove = false): AccountingExpense
    {
        $this->chart->ensureDefaults($tenantId);
        $actor = $userId ?: null;

        $expenseType = (string) ($data['expense_type'] ?? '');
        if (! in_array($expenseType, AccountingExpense::TYPES, true)) {
            $this->fail('expense_type', 'Expense type must be one of: '.implode(', ', AccountingExpense::TYPES).'.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Expense amount must be greater than zero.');
        }

        [$category, $maintenanceType, $providerName, $billMonth] = $this->normalizeClassification($tenantId, $expenseType, $data);

        $expenseDate = isset($data['expense_date']) && $data['expense_date']
            ? Carbon::parse($data['expense_date'])->toDateString()
            : now()->toDateString();

        $paymentMethod = $this->normalizePaymentMethod($data['payment_method'] ?? null);
        if (! empty($data['payment_method']) && $paymentMethod === null) {
            $this->fail('payment_method', 'Payment method must be one of: '.implode(', ', self::PAYMENT_METHODS).'.');
        }

        $vendorId = $data['vendor_id'] ?? null;
        $vendorName = isset($data['vendor_name']) ? trim((string) $data['vendor_name']) : null;
        if ($vendorId) {
            $vendor = \App\Models\Vendor::where('tenant_id', $tenantId)->where('id', $vendorId)->first();
            if (! $vendor) {
                $this->fail('vendor_id', 'Vendor not found.');
            }
            if (! $vendorName) {
                $vendorName = $vendor->name;
            }
        }

        $expenseAccount = null;
        if (! empty($data['account_id'])) {
            $expenseAccount = Account::where('tenant_id', $tenantId)
                ->where('id', $data['account_id'])
                ->where('status', Account::STATUS_ACTIVE)
                ->where('account_group', 'expense')
                ->first();
            if (! $expenseAccount) {
                $this->fail('account_id', 'Expense account not found or is not an active expense account.');
            }
        } else {
            $expenseAccount = $this->resolveExpenseAccount($tenantId, $expenseType, $category, $maintenanceType);
        }

        $level = $this->resolveApprovalLevel($tenantId, $amount);
        $submittedAt = now();
        $slaDays = $level?->sla_days ?: 2;

        $expense = DB::transaction(function () use (
            $tenantId, $data, $actor, $autoApprove, $expenseType, $category, $maintenanceType,
            $providerName, $billMonth, $expenseDate, $paymentMethod, $vendorId, $vendorName,
            $expenseAccount, $level, $submittedAt, $slaDays, $amount
        ) {
            $expense = AccountingExpense::create([
                'tenant_id' => $tenantId,
                'expense_number' => $this->nextExpenseNumber($tenantId),
                'expense_type' => $expenseType,
                'category' => $category,
                'maintenance_type' => $maintenanceType,
                'expense_date' => $expenseDate,
                'due_date' => $data['due_date'] ?? null,
                'amount' => $amount,
                'description' => $data['description'] ?? null,
                'payment_method' => $paymentMethod,
                'reference_number' => $data['reference_number'] ?? null,
                'invoice_path' => $data['invoice_path'] ?? null,
                'provider_name' => $providerName,
                'bill_month' => $billMonth,
                'units_consumed' => $data['units_consumed'] ?? null,
                'cost_center' => $data['cost_center'] ?? null,
                'vendor_id' => $vendorId ?: null,
                'vendor_name' => $vendorName ?: null,
                'vendor_invoice_id' => $data['vendor_invoice_id'] ?? null,
                'account_id' => $expenseAccount->id,
                'liability_account_id' => null,
                'recurring_expense_id' => $data['recurring_expense_id'] ?? null,
                'recurrence_date' => $data['recurrence_date'] ?? null,
                'petty_cash_fund_id' => $data['petty_cash_fund_id'] ?? null,
                'source_type' => $data['source_type'] ?? null,
                'source_id' => $data['source_id'] ?? null,
                'approval_level_id' => $level?->id,
                'required_approver_role' => $level?->approver_role,
                'approver_user_id' => $level?->approver_user_id,
                'status' => AccountingExpense::STATUS_PENDING_APPROVAL,
                'submitted_at' => $submittedAt,
                'sla_due_at' => $submittedAt->copy()->addDays($slaDays),
                'notes' => $data['notes'] ?? null,
                'is_demo' => false,
                'created_by' => $actor,
            ]);

            $this->recordApproval($expense, 'submitted', null, AccountingExpense::STATUS_PENDING_APPROVAL, $actor, null, $level?->level_order);

            if ($autoApprove) {
                $expense = $this->applyApproval($expense, $actor, 'Auto-approved', $level?->level_order);
            }

            return $expense;
        });

        if (! $autoApprove) {
            $this->notifyApprover($expense);
        } else {
            app(AccountingBudgetService::class)->notifyBudgetUsage($expense);
        }

        if ($expenseType === AccountingExpense::TYPE_UTILITY) {
            $this->checkUtilityAbnormal($expense);
        }

        return $expense->fresh($this->expenseRelations());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateExpense(AccountingExpense $expense, array $data, ?string $userId = null): AccountingExpense
    {
        if (! in_array($expense->status, [AccountingExpense::STATUS_PENDING_APPROVAL, AccountingExpense::STATUS_SENT_BACK], true)) {
            $this->fail('status', 'Only pending or sent-back expenses can be edited.');
        }

        $tenantId = $expense->tenant_id;
        $this->chart->ensureDefaults($tenantId);

        $merged = array_merge([
            'expense_type' => $expense->expense_type,
            'category' => $expense->category,
            'maintenance_type' => $expense->maintenance_type,
            'expense_date' => $expense->expense_date?->toDateString(),
            'due_date' => $expense->due_date?->toDateString(),
            'amount' => (float) $expense->amount,
            'description' => $expense->description,
            'payment_method' => $expense->payment_method,
            'reference_number' => $expense->reference_number,
            'invoice_path' => $expense->invoice_path,
            'provider_name' => $expense->provider_name,
            'bill_month' => $expense->bill_month,
            'units_consumed' => $expense->units_consumed,
            'cost_center' => $expense->cost_center,
            'vendor_id' => $expense->vendor_id,
            'vendor_name' => $expense->vendor_name,
            'account_id' => $expense->account_id,
            'notes' => $expense->notes,
        ], $data);

        $expenseType = (string) $merged['expense_type'];
        if (! in_array($expenseType, AccountingExpense::TYPES, true)) {
            $this->fail('expense_type', 'Expense type must be one of: '.implode(', ', AccountingExpense::TYPES).'.');
        }
        $amount = round((float) $merged['amount'], 2);
        if ($amount <= 0) {
            $this->fail('amount', 'Expense amount must be greater than zero.');
        }

        [$category, $maintenanceType, $providerName, $billMonth] = $this->normalizeClassification($tenantId, $expenseType, $merged);

        $paymentMethod = $this->normalizePaymentMethod($merged['payment_method'] ?? null);
        if (! empty($merged['payment_method']) && $paymentMethod === null) {
            $this->fail('payment_method', 'Payment method must be one of: '.implode(', ', self::PAYMENT_METHODS).'.');
        }

        $vendorId = $merged['vendor_id'] ?? null;
        $vendorName = isset($merged['vendor_name']) ? trim((string) $merged['vendor_name']) : null;
        if ($vendorId) {
            $vendor = \App\Models\Vendor::where('tenant_id', $tenantId)->where('id', $vendorId)->first();
            if (! $vendor) {
                $this->fail('vendor_id', 'Vendor not found.');
            }
            if (! $vendorName) {
                $vendorName = $vendor->name;
            }
        }

        if (! empty($data['account_id'])) {
            $expenseAccount = Account::where('tenant_id', $tenantId)
                ->where('id', $data['account_id'])
                ->where('status', Account::STATUS_ACTIVE)
                ->where('account_group', 'expense')
                ->first();
            if (! $expenseAccount) {
                $this->fail('account_id', 'Expense account not found or is not an active expense account.');
            }
        } elseif (! empty($data['expense_type']) || array_key_exists('category', $data) || array_key_exists('maintenance_type', $data) || $expense->account_id === null) {
            $expenseAccount = $this->resolveExpenseAccount($tenantId, $expenseType, $category, $maintenanceType);
        } else {
            $expenseAccount = Account::where('tenant_id', $tenantId)->where('id', $expense->account_id)->first();
            if (! $expenseAccount) {
                $expenseAccount = $this->resolveExpenseAccount($tenantId, $expenseType, $category, $maintenanceType);
            }
        }

        $level = $this->resolveApprovalLevel($tenantId, $amount);
        $slaDays = $level?->sla_days ?: 2;

        $expense->update([
            'expense_type' => $expenseType,
            'category' => $category,
            'maintenance_type' => $maintenanceType,
            'expense_date' => $merged['expense_date'] ? Carbon::parse($merged['expense_date'])->toDateString() : now()->toDateString(),
            'due_date' => $merged['due_date'] ?: null,
            'amount' => $amount,
            'description' => $merged['description'] ?? null,
            'payment_method' => $paymentMethod,
            'reference_number' => $merged['reference_number'] ?? null,
            'invoice_path' => $merged['invoice_path'] ?? null,
            'provider_name' => $providerName,
            'bill_month' => $billMonth,
            'units_consumed' => $merged['units_consumed'] ?? null,
            'cost_center' => $merged['cost_center'] ?? null,
            'vendor_id' => $vendorId ?: null,
            'vendor_name' => $vendorName ?: null,
            'account_id' => $expenseAccount->id,
            'approval_level_id' => $level?->id,
            'required_approver_role' => $level?->approver_role,
            'approver_user_id' => $level?->approver_user_id,
            'sla_due_at' => now()->addDays($slaDays),
            'notes' => $merged['notes'] ?? null,
        ]);

        $expense->refresh();

        if ($expenseType === AccountingExpense::TYPE_UTILITY) {
            $this->checkUtilityAbnormal($expense);
        }

        return $expense->fresh($this->expenseRelations());
    }

    public function submitExpense(AccountingExpense $expense, ?string $userId = null): AccountingExpense
    {
        if ($expense->status !== AccountingExpense::STATUS_SENT_BACK) {
            $this->fail('status', 'Only sent-back expenses can be resubmitted.');
        }

        $level = $this->resolveApprovalLevel($expense->tenant_id, (float) $expense->amount);
        $slaDays = $level?->sla_days ?: 2;

        $expense->update([
            'status' => AccountingExpense::STATUS_PENDING_APPROVAL,
            'submitted_at' => now(),
            'sla_due_at' => now()->addDays($slaDays),
            'rejection_reason' => null,
            'approval_level_id' => $level?->id,
            'required_approver_role' => $level?->approver_role,
            'approver_user_id' => $level?->approver_user_id,
        ]);

        $this->recordApproval(
            $expense,
            'resubmitted',
            AccountingExpense::STATUS_SENT_BACK,
            AccountingExpense::STATUS_PENDING_APPROVAL,
            $userId ?: null,
            null,
            $level?->level_order
        );

        $expense->refresh();
        $this->notifyApprover($expense);

        return $expense->fresh($this->expenseRelations());
    }

    public function approveExpense(AccountingExpense $expense, ?string $userId = null, ?string $remarks = null): AccountingExpense
    {
        if ($expense->status !== AccountingExpense::STATUS_PENDING_APPROVAL) {
            $this->fail('status', 'Only expenses pending approval can be approved.');
        }

        $level = $expense->approval_level_id
            ? AccountingApprovalLevel::where('tenant_id', $expense->tenant_id)->where('id', $expense->approval_level_id)->first()
            : $this->resolveApprovalLevel($expense->tenant_id, (float) $expense->amount);

        // Over-budget approval needs Principal/Admin authority or an approved budget exception.
        app(AccountingBudgetService::class)->assertOverBudgetApproval($expense, $userId);

        $updated = DB::transaction(function () use ($expense, $userId, $remarks, $level) {
            return $this->applyApproval($expense, $userId ?: null, $remarks, $level?->level_order);
        });

        $fresh = $updated->fresh($this->expenseRelations());
        app(AccountingBudgetService::class)->notifyBudgetUsage($fresh);

        return $fresh;
    }

    public function rejectExpense(AccountingExpense $expense, ?string $userId, string $reason): AccountingExpense
    {
        if ($expense->status !== AccountingExpense::STATUS_PENDING_APPROVAL) {
            $this->fail('status', 'Only expenses pending approval can be rejected.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Rejection reason is mandatory.');
        }

        $level = $expense->approval_level_id
            ? AccountingApprovalLevel::where('tenant_id', $expense->tenant_id)->where('id', $expense->approval_level_id)->first()
            : null;

        $expense->update([
            'status' => AccountingExpense::STATUS_REJECTED,
            'rejection_reason' => $reason,
        ]);

        $this->recordApproval(
            $expense,
            'rejected',
            AccountingExpense::STATUS_PENDING_APPROVAL,
            AccountingExpense::STATUS_REJECTED,
            $userId ?: null,
            $reason,
            $level?->level_order
        );

        return $expense->fresh($this->expenseRelations());
    }

    public function sendBackExpense(AccountingExpense $expense, ?string $userId, string $reason): AccountingExpense
    {
        if ($expense->status !== AccountingExpense::STATUS_PENDING_APPROVAL) {
            $this->fail('status', 'Only expenses pending approval can be sent back.');
        }
        $reason = trim($reason);
        if ($reason === '') {
            $this->fail('reason', 'Send back reason is mandatory.');
        }

        $level = $expense->approval_level_id
            ? AccountingApprovalLevel::where('tenant_id', $expense->tenant_id)->where('id', $expense->approval_level_id)->first()
            : null;

        $expense->update([
            'status' => AccountingExpense::STATUS_SENT_BACK,
            'rejection_reason' => $reason,
        ]);

        $this->recordApproval(
            $expense,
            'sent_back',
            AccountingExpense::STATUS_PENDING_APPROVAL,
            AccountingExpense::STATUS_SENT_BACK,
            $userId ?: null,
            $reason,
            $level?->level_order
        );

        return $expense->fresh($this->expenseRelations());
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function payExpense(AccountingExpense $expense, ?string $userId, array $data): AccountingExpense
    {
        if ($expense->status !== AccountingExpense::STATUS_APPROVED) {
            $this->fail('status', 'Only approved expenses can be paid.');
        }

        $paymentMethod = $this->normalizePaymentMethod($data['payment_method'] ?? null);
        if ($paymentMethod === null) {
            $this->fail('payment_method', 'Payment method must be one of: '.implode(', ', self::PAYMENT_METHODS).'.');
        }

        $amount = round((float) $expense->amount, 2);
        $paymentDate = ! empty($data['payment_date'])
            ? Carbon::parse($data['payment_date'])->toDateString()
            : now()->toDateString();
        $actor = $userId ?: null;

        return DB::transaction(function () use ($expense, $actor, $paymentMethod, $amount, $paymentDate, $data) {
            $tenantId = $expense->tenant_id;
            $expense->refresh();

            $liabilityAccount = $expense->liability_account_id
                ? Account::where('tenant_id', $tenantId)->where('id', $expense->liability_account_id)->first()
                : null;
            if (! $liabilityAccount) {
                $liabilityKey = $expense->vendor_id ? 'vendor_payable' : 'other_payable';
                $liabilityAccount = $this->ledger->resolveAccount($tenantId, $liabilityKey, 'liability');
            }

            $depositAccount = $this->ledger->depositAccountFor($tenantId, $paymentMethod);

            $paymentVoucher = $this->ledger->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => AccountingVoucher::TYPE_PAYMENT,
                'voucher_date' => $paymentDate,
                'narration' => 'Expense payment - '.$expense->expense_number.($expense->description ? ' - '.$expense->description : ''),
                'module' => 'accounting_expense',
                'reference_type' => 'accounting_expense',
                'reference_id' => $expense->id,
                'reference_action' => 'pay',
                'entries' => [
                    [
                        'account_id' => $liabilityAccount->id,
                        'debit' => $amount,
                        'credit' => 0,
                        'description' => 'Liability settled - '.$expense->expense_number,
                    ],
                    [
                        'account_id' => $depositAccount->id,
                        'debit' => 0,
                        'credit' => $amount,
                        'description' => 'Paid via '.$paymentMethod,
                    ],
                ],
                'created_by' => $actor,
                'prepared_by' => $actor,
                'approved_by' => $actor,
            ]);

            $expense->update([
                'status' => AccountingExpense::STATUS_PAID,
                'payment_method' => $paymentMethod,
                'paid_by' => $actor,
                'paid_at' => Carbon::parse($paymentDate),
                'payment_reference' => $data['payment_reference'] ?? $data['reference_number'] ?? null,
                'payment_voucher_id' => $paymentVoucher->id,
                'liability_account_id' => $liabilityAccount->id,
                'notes' => $data['notes'] ?? $expense->notes,
            ]);

            $this->recordApproval(
                $expense,
                'paid',
                AccountingExpense::STATUS_APPROVED,
                AccountingExpense::STATUS_PAID,
                $actor,
                null,
                null
            );

            return $expense->fresh($this->expenseRelations());
        });
    }

    private function applyApproval(AccountingExpense $expense, ?string $actor, ?string $remarks = null, ?int $levelOrder = null): AccountingExpense
    {
        $voucher = $this->postExpenseAccrual($expense, $actor);
        $liabilityAccountId = $this->ledger->resolveAccount(
            $expense->tenant_id,
            $expense->vendor_id ? 'vendor_payable' : 'other_payable',
            'liability'
        )->id;

        $expense->update([
            'status' => AccountingExpense::STATUS_APPROVED,
            'approved_by' => $actor,
            'approved_at' => now(),
            'rejection_reason' => null,
            'voucher_id' => $voucher->id,
            'liability_account_id' => $liabilityAccountId,
        ]);

        $this->recordApproval(
            $expense,
            'approved',
            AccountingExpense::STATUS_PENDING_APPROVAL,
            AccountingExpense::STATUS_APPROVED,
            $actor,
            $remarks,
            $levelOrder ?? $expense->approvalLevel?->level_order
        );

        return $expense->refresh();
    }

    private function postExpenseAccrual(AccountingExpense $expense, ?string $actor): AccountingVoucher
    {
        $tenantId = $expense->tenant_id;
        $amount = round((float) $expense->amount, 2);

        $expenseAccount = $expense->account_id
            ? Account::where('tenant_id', $tenantId)
                ->where('id', $expense->account_id)
                ->where('status', Account::STATUS_ACTIVE)
                ->first()
            : null;
        if (! $expenseAccount) {
            $expenseAccount = $this->resolveExpenseAccount($tenantId, $expense->expense_type, $expense->category, $expense->maintenance_type);
        }

        $liabilityKey = $expense->vendor_id ? 'vendor_payable' : 'other_payable';
        $liabilityAccount = $this->ledger->resolveAccount($tenantId, $liabilityKey, 'liability');

        return $this->ledger->postVoucher([
            'tenant_id' => $tenantId,
            'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
            'voucher_date' => $expense->expense_date?->toDateString() ?? now()->toDateString(),
            'narration' => 'Expense approved - '.$expense->expense_number.($expense->description ? ' - '.$expense->description : ''),
            'module' => 'accounting_expense',
            'reference_type' => 'accounting_expense',
            'reference_id' => $expense->id,
            'reference_action' => 'accrue',
            'entries' => [
                [
                    'account_id' => $expenseAccount->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => 'Expense - '.($expense->category ?? $expense->expense_type),
                ],
                [
                    'account_id' => $liabilityAccount->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => 'Liability - '.$expense->expense_number,
                ],
            ],
            'created_by' => $actor,
            'prepared_by' => $actor,
            'approved_by' => $actor,
        ]);
    }

    private function recordApproval(
        AccountingExpense $expense,
        string $action,
        ?string $fromStatus,
        ?string $toStatus,
        ?string $byUserId,
        ?string $remarks = null,
        ?int $levelOrder = null
    ): AccountingExpenseApproval {
        return AccountingExpenseApproval::create([
            'tenant_id' => $expense->tenant_id,
            'expense_id' => $expense->id,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'by_user_id' => $byUserId ?: null,
            'remarks' => $remarks,
            'level_order' => $levelOrder,
        ]);
    }

    /**
     * Validate classification fields and return [category, maintenance_type, provider_name, bill_month].
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string}
     */
    private function normalizeClassification(string $tenantId, string $expenseType, array $data): array
    {
        $category = isset($data['category']) ? strtolower(trim((string) $data['category'])) : null;
        $category = $category !== '' ? $category : null;
        $maintenanceType = isset($data['maintenance_type']) ? strtolower(trim((string) $data['maintenance_type'])) : null;
        $maintenanceType = $maintenanceType !== '' ? $maintenanceType : null;
        $providerName = isset($data['provider_name']) ? trim((string) $data['provider_name']) : null;
        $providerName = $providerName !== '' ? $providerName : null;
        $billMonth = isset($data['bill_month']) ? trim((string) $data['bill_month']) : null;
        $billMonth = $billMonth !== '' ? $billMonth : null;

        if ($expenseType === AccountingExpense::TYPE_UTILITY) {
            if (! $category || ! in_array($category, AccountingExpense::UTILITY_CATEGORIES, true)) {
                $this->fail('category', 'Utility category must be one of: '.implode(', ', AccountingExpense::UTILITY_CATEGORIES).'.');
            }
            if (! $providerName) {
                $this->fail('provider_name', 'Utility provider name is required.');
            }
            if (! $billMonth) {
                $expenseDate = $data['expense_date'] ?? null;
                $billMonth = $expenseDate
                    ? Carbon::parse($expenseDate)->format('Y-m')
                    : now()->format('Y-m');
            }
            if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $billMonth)) {
                $this->fail('bill_month', 'Bill month must be in YYYY-MM format.');
            }
        } elseif ($expenseType === AccountingExpense::TYPE_MAINTENANCE) {
            $maintenanceType = $maintenanceType ?: $category;
            if (! $maintenanceType || ! in_array($maintenanceType, AccountingExpense::MAINTENANCE_TYPES, true)) {
                $this->fail('maintenance_type', 'Maintenance type must be one of: '.implode(', ', AccountingExpense::MAINTENANCE_TYPES).'.');
            }
            $category = $maintenanceType;
        } elseif ($expenseType === AccountingExpense::TYPE_ACADEMIC) {
            if (! $category || ! in_array($category, AccountingExpense::ACADEMIC_CATEGORIES, true)) {
                $this->fail('category', 'Academic category must be one of: '.implode(', ', AccountingExpense::ACADEMIC_CATEGORIES).'.');
            }
        } elseif ($expenseType === AccountingExpense::TYPE_ADMINISTRATIVE) {
            if (! $category || ! in_array($category, AccountingExpense::ADMINISTRATIVE_CATEGORIES, true)) {
                $this->fail('category', 'Administrative category must be one of: '.implode(', ', AccountingExpense::ADMINISTRATIVE_CATEGORIES).'.');
            }
        } elseif ($expenseType === AccountingExpense::TYPE_SALARY) {
            if ($category && ! in_array($category, ['teaching', 'non_teaching', 'part_time', 'contract'], true)) {
                $this->fail('category', 'Salary category must be one of: teaching, non_teaching, part_time, contract.');
            }
        }

        return [$category, $maintenanceType, $providerName, $billMonth];
    }

    /**
     * @return array<int, string>
     */
    private function expenseRelations(): array
    {
        return [
            'vendor:id,code,name',
            'account:id,code,name_en,account_group',
            'liabilityAccount:id,code,name_en,account_group',
            'approvalLevel:id,level_order,min_amount,max_amount,approver_role,approver_user_id,sla_days',
            'approver:id,name_bn,name_en,phone,email',
            'voucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
            'paymentVoucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
            'creator:id,name_bn,name_en',
            'approvals.byUser:id,name_bn,name_en',
        ];
    }

    // ── Utility trend & abnormal alert ──────────────────────────────

    private function checkUtilityAbnormal(AccountingExpense $expense): void
    {
        if ($expense->expense_type !== AccountingExpense::TYPE_UTILITY || ! $expense->bill_month) {
            return;
        }

        $currentMonth = Carbon::createFromFormat('Y-m', $expense->bill_month)->startOfMonth();
        $previousMonth = $currentMonth->copy()->subMonth()->format('Y-m');
        $amount = round((float) $expense->amount, 2);

        $previousAmount = round((float) AccountingExpense::where('tenant_id', $expense->tenant_id)
            ->where('expense_type', AccountingExpense::TYPE_UTILITY)
            ->where('category', $expense->category)
            ->where('bill_month', $previousMonth)
            ->where('id', '!=', $expense->id)
            ->whereNotIn('status', [AccountingExpense::STATUS_REJECTED, AccountingExpense::STATUS_CANCELLED])
            ->sum('amount'), 2);

        if ($previousAmount <= 0) {
            return;
        }

        $thresholdAmount = round($previousAmount * 1.30, 2);
        if ($amount > $thresholdAmount) {
            $increasePercent = round((($amount - $previousAmount) / $previousAmount) * 100, 2);

            $existing = AccountingAlert::where('tenant_id', $expense->tenant_id)
                ->where('alert_type', 'utility_abnormal')
                ->where('is_read', false)
                ->get()
                ->contains(fn (AccountingAlert $a) => ($a->context['expense_id'] ?? null) === $expense->id);

            if (! $existing) {
                $this->chart->alert(
                    $expense->tenant_id,
                    'utility_abnormal',
                    'Abnormal utility bill: '.ucfirst((string) $expense->category).' bill of '.number_format($amount, 2)
                        .' for '.$expense->bill_month.' is '.$increasePercent.'% higher than previous month ('
                        .number_format($previousAmount, 2).').',
                    AccountingAlert::SEVERITY_WARNING,
                    [
                        'expense_id' => $expense->id,
                        'expense_number' => $expense->expense_number,
                        'category' => $expense->category,
                        'bill_month' => $expense->bill_month,
                        'previous_month' => $previousMonth,
                        'current_amount' => $amount,
                        'previous_amount' => $previousAmount,
                        'increase_percent' => $increasePercent,
                        'threshold_percent' => 30,
                    ]
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function utilityTrend(string $tenantId, ?string $category = null, int $months = 6): array
    {
        $months = max(1, min($months, 24));
        $monthList = [];
        $cursor = now()->startOfMonth()->subMonths($months - 1);
        for ($i = 0; $i < $months; $i++) {
            $monthList[] = $cursor->format('Y-m');
            $cursor->addMonth();
        }

        $categories = $category ? [$category] : AccountingExpense::UTILITY_CATEGORIES;

        $rows = AccountingExpense::where('tenant_id', $tenantId)
            ->where('expense_type', AccountingExpense::TYPE_UTILITY)
            ->whereNotIn('status', [AccountingExpense::STATUS_REJECTED, AccountingExpense::STATUS_CANCELLED])
            ->whereIn('bill_month', $monthList)
            ->when($category, fn ($q) => $q->where('category', $category))
            ->get(['id', 'expense_number', 'category', 'bill_month', 'amount', 'status']);

        $result = [];
        $abnormalBills = [];
        $totalByMonth = array_fill_keys($monthList, 0.0);

        foreach ($categories as $cat) {
            $series = [];
            foreach ($monthList as $month) {
                $amount = round((float) $rows->where('category', $cat)->where('bill_month', $month)->sum('amount'), 2);
                $series[] = ['month' => $month, 'amount' => $amount];
                $totalByMonth[$month] = round($totalByMonth[$month] + $amount, 2);
            }

            $comparisons = [];
            for ($i = 1; $i < count($series); $i++) {
                $previous = $series[$i - 1]['amount'];
                $current = $series[$i]['amount'];
                $change = round($current - $previous, 2);
                $changePercent = $previous > 0 ? round(($change / $previous) * 100, 2) : null;
                $isAbnormal = $previous > 0 && $current > round($previous * 1.30, 2);
                $comparison = [
                    'month' => $series[$i]['month'],
                    'previous_month' => $series[$i - 1]['month'],
                    'previous_amount' => $previous,
                    'current_amount' => $current,
                    'change_amount' => $change,
                    'change_percent' => $changePercent,
                    'is_abnormal' => $isAbnormal,
                ];
                $comparisons[] = $comparison;
                if ($isAbnormal) {
                    $abnormalBills[] = ['category' => $cat] + $comparison;
                }
            }

            $latest = $comparisons ? $comparisons[count($comparisons) - 1] : null;

            $result[] = [
                'category' => $cat,
                'series' => $series,
                'comparisons' => $comparisons,
                'latest_comparison' => $latest,
                'total' => round((float) array_sum(array_column($series, 'amount')), 2),
            ];
        }

        $totalSeries = [];
        foreach ($monthList as $month) {
            $totalSeries[] = ['month' => $month, 'amount' => $totalByMonth[$month]];
        }

        return [
            'category' => $category,
            'months' => $monthList,
            'threshold_percent' => 30,
            'categories' => $result,
            'total_series' => $totalSeries,
            'abnormal_bills' => $abnormalBills,
        ];
    }

    // ── Salary allocation & expense summary ─────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function salaryAllocationReport(string $tenantId, ?string $from = null, ?string $to = null): array
    {
        $fromDate = $from ?: now()->startOfYear()->toDateString();
        $toDate = $to ?: now()->toDateString();

        $rows = AccountingSalaryExpense::where('tenant_id', $tenantId)
            ->whereDate('expense_date', '>=', $fromDate)
            ->whereDate('expense_date', '<=', $toDate)
            ->get();

        $labels = [
            AccountingSalaryExpense::STAFF_TEACHING => 'Teaching Staff Salary',
            AccountingSalaryExpense::STAFF_NON_TEACHING => 'Non-Teaching Staff Salary',
            AccountingSalaryExpense::STAFF_PART_TIME => 'Part-time Salary',
            AccountingSalaryExpense::STAFF_CONTRACT => 'Contract Staff Payment',
        ];

        $byStaffType = [];
        foreach ($labels as $type => $label) {
            $subset = $rows->where('staff_type', $type);
            $byStaffType[] = [
                'staff_type' => $type,
                'label' => $label,
                'records' => $subset->count(),
                'gross_amount' => round((float) $subset->sum('gross_amount'), 2),
                'pf_amount' => round((float) $subset->sum('pf_amount'), 2),
                'tax_amount' => round((float) $subset->sum('tax_amount'), 2),
                'other_deductions' => round((float) $subset->sum('other_deductions'), 2),
                'net_amount' => round((float) $subset->sum('net_amount'), 2),
            ];
        }

        $byDepartment = $rows
            ->groupBy(fn (AccountingSalaryExpense $row) => $row->department ?: 'Unassigned')
            ->map(function ($group, $department) {
                return [
                    'department' => $department,
                    'records' => $group->count(),
                    'staff_count' => $group->pluck('staff_id')->filter()->unique()->count(),
                    'gross_amount' => round((float) $group->sum('gross_amount'), 2),
                    'pf_amount' => round((float) $group->sum('pf_amount'), 2),
                    'tax_amount' => round((float) $group->sum('tax_amount'), 2),
                    'other_deductions' => round((float) $group->sum('other_deductions'), 2),
                    'net_amount' => round((float) $group->sum('net_amount'), 2),
                    'by_staff_type' => $group->groupBy('staff_type')
                        ->map(fn ($g) => round((float) $g->sum('gross_amount'), 2))
                        ->all(),
                ];
            })
            ->sortByDesc('gross_amount')
            ->values()
            ->all();

        return [
            'filters' => ['date_from' => $fromDate, 'date_to' => $toDate],
            'summary' => [
                'records' => $rows->count(),
                'gross_amount' => round((float) $rows->sum('gross_amount'), 2),
                'pf_amount' => round((float) $rows->sum('pf_amount'), 2),
                'tax_amount' => round((float) $rows->sum('tax_amount'), 2),
                'other_deductions' => round((float) $rows->sum('other_deductions'), 2),
                'net_amount' => round((float) $rows->sum('net_amount'), 2),
            ],
            'by_staff_type' => $byStaffType,
            'by_department' => $byDepartment,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function expenseSummary(string $tenantId, array $filters = []): array
    {
        $base = AccountingExpense::where('tenant_id', $tenantId);
        if (! empty($filters['date_from'])) {
            $base->whereDate('expense_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $base->whereDate('expense_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['expense_type'])) {
            $base->where('expense_type', $filters['expense_type']);
        }
        if (! empty($filters['status'])) {
            $base->where('status', $filters['status']);
        }
        if (! empty($filters['category'])) {
            $base->where('category', $filters['category']);
        }
        if (! empty($filters['vendor_id'])) {
            $base->where('vendor_id', $filters['vendor_id']);
        }

        $totals = (clone $base)->selectRaw('COUNT(*) as count, COALESCE(SUM(amount), 0) as total_amount')->first();

        $byStatus = (clone $base)
            ->selectRaw('status, COUNT(*) as count, COALESCE(SUM(amount), 0) as total_amount')
            ->groupBy('status')
            ->get()
            ->mapWithKeys(fn ($row) => [
                (string) $row->status => [
                    'count' => (int) $row->count,
                    'amount' => round((float) $row->total_amount, 2),
                ],
            ])->all();

        $byType = (clone $base)
            ->selectRaw('expense_type, COUNT(*) as count, COALESCE(SUM(amount), 0) as total_amount')
            ->groupBy('expense_type')
            ->get()
            ->map(fn ($row) => [
                'expense_type' => $row->expense_type,
                'count' => (int) $row->count,
                'amount' => round((float) $row->total_amount, 2),
            ])->sortByDesc('amount')->values()->all();

        $byCategory = (clone $base)
            ->selectRaw("COALESCE(category, maintenance_type, expense_type) as category_key, COUNT(*) as count, COALESCE(SUM(amount), 0) as total_amount")
            ->groupByRaw("COALESCE(category, maintenance_type, expense_type)")
            ->get()
            ->map(fn ($row) => [
                'category' => $row->category_key,
                'count' => (int) $row->count,
                'amount' => round((float) $row->total_amount, 2),
            ])->sortByDesc('amount')->values()->all();

        $slaOverdueCount = (clone $base)
            ->where('status', AccountingExpense::STATUS_PENDING_APPROVAL)
            ->whereNotNull('sla_due_at')
            ->where('sla_due_at', '<', now())
            ->count();

        $statusAmount = fn (string $status) => round((float) ($byStatus[$status]['amount'] ?? 0), 2);

        return [
            'filters' => $filters,
            'summary' => [
                'total_expenses' => (int) ($totals->count ?? 0),
                'total_amount' => round((float) ($totals->total_amount ?? 0), 2),
                'paid_amount' => $statusAmount(AccountingExpense::STATUS_PAID),
                'approved_unpaid_amount' => $statusAmount(AccountingExpense::STATUS_APPROVED),
                'pending_approval_amount' => $statusAmount(AccountingExpense::STATUS_PENDING_APPROVAL),
                'rejected_amount' => $statusAmount(AccountingExpense::STATUS_REJECTED),
                'sent_back_amount' => $statusAmount(AccountingExpense::STATUS_SENT_BACK),
                'pending_approval_count' => (int) ($byStatus[AccountingExpense::STATUS_PENDING_APPROVAL]['count'] ?? 0),
                'sla_overdue_count' => $slaOverdueCount,
            ],
            'by_type' => $byType,
            'by_status' => $byStatus,
            'by_category' => $byCategory,
        ];
    }

    /**
     * @return array{overdue: int, alerts_created: int}
     */
    public function notifyExpenseApprovalOverdue(?string $tenantId = null): array
    {
        $query = AccountingExpense::where('status', AccountingExpense::STATUS_PENDING_APPROVAL)
            ->whereNotNull('sla_due_at')
            ->where('sla_due_at', '<', now());
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $overdue = $query->get();
        $alertCache = [];
        $created = 0;

        foreach ($overdue as $expense) {
            if (! array_key_exists($expense->tenant_id, $alertCache)) {
                $alertCache[$expense->tenant_id] = AccountingAlert::where('tenant_id', $expense->tenant_id)
                    ->where('alert_type', 'expense_approval_overdue')
                    ->where('is_read', false)
                    ->get();
            }
            $exists = $alertCache[$expense->tenant_id]
                ->contains(fn (AccountingAlert $a) => ($a->context['expense_id'] ?? null) === $expense->id);
            if ($exists) {
                continue;
            }

            $alert = $this->chart->alert(
                $expense->tenant_id,
                'expense_approval_overdue',
                'Expense '.$expense->expense_number.' is awaiting approval past SLA (due '
                    .($expense->sla_due_at?->toDateTimeString() ?? '-').').',
                AccountingAlert::SEVERITY_WARNING,
                [
                    'expense_id' => $expense->id,
                    'expense_number' => $expense->expense_number,
                    'amount' => (float) $expense->amount,
                    'required_approver_role' => $expense->required_approver_role,
                    'sla_due_at' => $expense->sla_due_at?->toDateTimeString(),
                ]
            );
            $alertCache[$expense->tenant_id]->push($alert);
            $created++;
        }

        return ['overdue' => $overdue->count(), 'alerts_created' => $created];
    }

    // ── Warranty Claims ─────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createWarrantyClaim(string $tenantId, array $data, ?string $userId = null): AccountingWarrantyClaim
    {
        $this->validateWarrantyReferences($tenantId, $data);

        $status = $data['status'] ?? AccountingWarrantyClaim::STATUS_OPEN;
        if (! in_array($status, AccountingWarrantyClaim::STATUSES, true)) {
            $this->fail('status', 'Warranty claim status is invalid.');
        }

        $claim = AccountingWarrantyClaim::create([
            'tenant_id' => $tenantId,
            'expense_id' => $data['expense_id'] ?? null,
            'vendor_id' => $data['vendor_id'] ?? null,
            'item_name' => $data['item_name'],
            'issue_description' => $data['issue_description'],
            'claim_date' => $data['claim_date'],
            'warranty_expiry_date' => $data['warranty_expiry_date'] ?? null,
            'status' => $status,
            'resolution_notes' => $data['resolution_notes'] ?? null,
            'resolved_at' => in_array($status, [AccountingWarrantyClaim::STATUS_RESOLVED, AccountingWarrantyClaim::STATUS_REJECTED], true) ? now() : null,
            'is_demo' => false,
            'created_by' => $userId ?: null,
        ]);

        return $claim->fresh(['expense:id,expense_number,expense_type,amount', 'vendor:id,code,name']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateWarrantyClaim(AccountingWarrantyClaim $claim, array $data): AccountingWarrantyClaim
    {
        $this->validateWarrantyReferences($claim->tenant_id, array_merge([
            'expense_id' => $claim->expense_id,
            'vendor_id' => $claim->vendor_id,
        ], $data));

        $status = $data['status'] ?? $claim->status;
        if (! in_array($status, AccountingWarrantyClaim::STATUSES, true)) {
            $this->fail('status', 'Warranty claim status is invalid.');
        }

        $updates = [
            'expense_id' => array_key_exists('expense_id', $data) ? ($data['expense_id'] ?: null) : $claim->expense_id,
            'vendor_id' => array_key_exists('vendor_id', $data) ? ($data['vendor_id'] ?: null) : $claim->vendor_id,
            'item_name' => $data['item_name'] ?? $claim->item_name,
            'issue_description' => $data['issue_description'] ?? $claim->issue_description,
            'claim_date' => $data['claim_date'] ?? $claim->claim_date?->toDateString(),
            'warranty_expiry_date' => array_key_exists('warranty_expiry_date', $data) ? $data['warranty_expiry_date'] : $claim->warranty_expiry_date?->toDateString(),
            'status' => $status,
            'resolution_notes' => array_key_exists('resolution_notes', $data) ? $data['resolution_notes'] : $claim->resolution_notes,
        ];

        if (in_array($status, [AccountingWarrantyClaim::STATUS_RESOLVED, AccountingWarrantyClaim::STATUS_REJECTED], true)) {
            $updates['resolved_at'] = $claim->resolved_at ?? now();
        } else {
            $updates['resolved_at'] = null;
        }

        $claim->update($updates);

        return $claim->fresh(['expense:id,expense_number,expense_type,amount', 'vendor:id,code,name']);
    }

    public function deleteWarrantyClaim(AccountingWarrantyClaim $claim): void
    {
        $claim->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function validateWarrantyReferences(string $tenantId, array $data): void
    {
        if (! empty($data['expense_id'])) {
            $exists = AccountingExpense::where('tenant_id', $tenantId)->where('id', $data['expense_id'])->exists();
            if (! $exists) {
                $this->fail('expense_id', 'Expense not found.');
            }
        }
        if (! empty($data['vendor_id'])) {
            $exists = \App\Models\Vendor::where('tenant_id', $tenantId)->where('id', $data['vendor_id'])->exists();
            if (! $exists) {
                $this->fail('vendor_id', 'Vendor not found.');
            }
        }
    }

    // ── Recurring Expenses ──────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     */
    public function createRecurringExpense(string $tenantId, array $data, ?string $userId = null): AccountingRecurringExpense
    {
        $this->chart->ensureDefaults($tenantId);
        $normalized = $this->validateRecurringPayload($tenantId, $data);

        $recurring = AccountingRecurringExpense::create($normalized + [
            'tenant_id' => $tenantId,
            'next_run_date' => $normalized['start_date'],
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'is_demo' => false,
            'created_by' => $userId ?: null,
        ]);

        return $recurring->fresh(['vendor:id,code,name', 'account:id,code,name_en']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateRecurringExpense(AccountingRecurringExpense $recurring, array $data): AccountingRecurringExpense
    {
        $tenantId = $recurring->tenant_id;
        $merged = array_merge([
            'name' => $recurring->name,
            'expense_type' => $recurring->expense_type,
            'category' => $recurring->category,
            'vendor_id' => $recurring->vendor_id,
            'account_id' => $recurring->account_id,
            'amount_type' => $recurring->amount_type,
            'amount' => $recurring->amount !== null ? (float) $recurring->amount : null,
            'frequency' => $recurring->frequency,
            'start_date' => $recurring->start_date?->toDateString(),
            'end_date' => $recurring->end_date?->toDateString(),
            'auto_post' => (bool) $recurring->auto_post,
            'approval_required' => (bool) $recurring->approval_required,
            'payment_method' => $recurring->payment_method,
            'description' => $recurring->description,
        ], $data);

        $normalized = $this->validateRecurringPayload($tenantId, $merged);

        $updates = $normalized;
        $updates['is_active'] = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $recurring->is_active;
        if (array_key_exists('start_date', $data) && $normalized['start_date'] !== $recurring->start_date?->toDateString()) {
            if ($recurring->next_run_date === null || $recurring->next_run_date->toDateString() === $recurring->start_date?->toDateString()) {
                $updates['next_run_date'] = $normalized['start_date'];
            }
        }

        $recurring->update($updates);

        return $recurring->fresh(['vendor:id,code,name', 'account:id,code,name_en']);
    }

    public function deleteRecurringExpense(AccountingRecurringExpense $recurring): void
    {
        $recurring->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validateRecurringPayload(string $tenantId, array $data): array
    {
        $name = isset($data['name']) ? trim((string) $data['name']) : null;
        $name = $name !== '' ? $name : null;
        $expenseType = (string) ($data['expense_type'] ?? '');
        if (! in_array($expenseType, AccountingExpense::TYPES, true)) {
            $this->fail('expense_type', 'Expense type must be one of: '.implode(', ', AccountingExpense::TYPES).'.');
        }

        $category = isset($data['category']) ? strtolower(trim((string) $data['category'])) : null;
        $category = $category !== '' ? $category : null;

        if ($expenseType === AccountingExpense::TYPE_UTILITY) {
            if (! $category || ! in_array($category, AccountingExpense::UTILITY_CATEGORIES, true)) {
                $this->fail('category', 'Utility category must be one of: '.implode(', ', AccountingExpense::UTILITY_CATEGORIES).'.');
            }
        } elseif ($expenseType === AccountingExpense::TYPE_MAINTENANCE) {
            if (! $category || ! in_array($category, AccountingExpense::MAINTENANCE_TYPES, true)) {
                $this->fail('category', 'Maintenance category must be one of: '.implode(', ', AccountingExpense::MAINTENANCE_TYPES).'.');
            }
        } elseif ($expenseType === AccountingExpense::TYPE_ACADEMIC) {
            if (! $category || ! in_array($category, AccountingExpense::ACADEMIC_CATEGORIES, true)) {
                $this->fail('category', 'Academic category must be one of: '.implode(', ', AccountingExpense::ACADEMIC_CATEGORIES).'.');
            }
        } elseif ($expenseType === AccountingExpense::TYPE_ADMINISTRATIVE) {
            if (! $category || ! in_array($category, AccountingExpense::ADMINISTRATIVE_CATEGORIES, true)) {
                $this->fail('category', 'Administrative category must be one of: '.implode(', ', AccountingExpense::ADMINISTRATIVE_CATEGORIES).'.');
            }
        }

        $amountType = (string) ($data['amount_type'] ?? AccountingRecurringExpense::AMOUNT_FIXED);
        if (! in_array($amountType, AccountingRecurringExpense::AMOUNT_TYPES, true)) {
            $this->fail('amount_type', 'Amount type must be fixed or variable.');
        }
        $amount = isset($data['amount']) && $data['amount'] !== null && $data['amount'] !== '' ? round((float) $data['amount'], 2) : null;
        if ($amountType === AccountingRecurringExpense::AMOUNT_FIXED && ($amount === null || $amount <= 0)) {
            $this->fail('amount', 'Amount is required for fixed recurring expenses.');
        }
        if ($amount !== null && $amount < 0) {
            $this->fail('amount', 'Amount cannot be negative.');
        }

        $frequency = (string) ($data['frequency'] ?? AccountingRecurringExpense::FREQUENCY_MONTHLY);
        if (! in_array($frequency, AccountingRecurringExpense::FREQUENCIES, true)) {
            $this->fail('frequency', 'Frequency must be monthly, quarterly or yearly.');
        }

        $startDate = ! empty($data['start_date']) ? Carbon::parse($data['start_date'])->toDateString() : null;
        if (! $startDate) {
            $this->fail('start_date', 'Start date is required.');
        }
        $endDate = ! empty($data['end_date']) ? Carbon::parse($data['end_date'])->toDateString() : null;
        if ($endDate && $endDate < $startDate) {
            $this->fail('end_date', 'End date must be after or equal to start date.');
        }

        $vendorId = $data['vendor_id'] ?? null;
        if ($vendorId) {
            $exists = \App\Models\Vendor::where('tenant_id', $tenantId)->where('id', $vendorId)->exists();
            if (! $exists) {
                $this->fail('vendor_id', 'Vendor not found.');
            }
        }
        $accountId = $data['account_id'] ?? null;
        if ($accountId) {
            $exists = Account::where('tenant_id', $tenantId)
                ->where('id', $accountId)
                ->where('status', Account::STATUS_ACTIVE)
                ->where('account_group', 'expense')
                ->exists();
            if (! $exists) {
                $this->fail('account_id', 'Expense account not found or is not an active expense account.');
            }
        }

        $paymentMethod = $this->normalizePaymentMethod($data['payment_method'] ?? null);
        if (! empty($data['payment_method']) && $paymentMethod === null) {
            $this->fail('payment_method', 'Payment method must be one of: '.implode(', ', self::PAYMENT_METHODS).'.');
        }

        return [
            'vendor_id' => $vendorId ?: null,
            'account_id' => $accountId ?: null,
            'name' => $name,
            'expense_type' => $expenseType,
            'category' => $category,
            'amount_type' => $amountType,
            'amount' => $amount,
            'frequency' => $frequency,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'auto_post' => array_key_exists('auto_post', $data) ? (bool) $data['auto_post'] : true,
            'approval_required' => array_key_exists('approval_required', $data) ? (bool) $data['approval_required'] : true,
            'payment_method' => $paymentMethod,
            'description' => isset($data['description']) ? trim((string) $data['description']) : null,
        ];
    }

    /**
     * @return array{tenants: int, posted: int, reminded: int, skipped: int}
     */
    public function processRecurring(?string $tenantId = null, ?Carbon $asOf = null): array
    {
        $today = ($asOf ?? now())->copy()->startOfDay();
        $query = AccountingRecurringExpense::where('is_active', true)
            ->whereNotNull('next_run_date')
            ->whereDate('next_run_date', '<=', $today->toDateString())
            ->orderBy('next_run_date');

        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $due = $query->with(['vendor:id,code,name'])->get();
        $result = ['tenants' => [], 'posted' => 0, 'reminded' => 0, 'skipped' => 0];

        foreach ($due as $recurring) {
            $result['tenants'][$recurring->tenant_id] = true;
            try {
                $runDate = $recurring->next_run_date?->toDateString();
                if (! $runDate) {
                    continue;
                }
                if ($recurring->end_date && $recurring->end_date->toDateString() < $runDate) {
                    $recurring->update(['is_active' => false]);
                    $result['skipped']++;
                    continue;
                }

                $updates = [];
                $canAutoPost = (bool) $recurring->auto_post
                    && $recurring->amount_type === AccountingRecurringExpense::AMOUNT_FIXED
                    && (float) $recurring->amount > 0;

                if ($canAutoPost) {
                    $exists = AccountingExpense::where('tenant_id', $recurring->tenant_id)
                        ->where('recurring_expense_id', $recurring->id)
                        ->whereDate('recurrence_date', $runDate)
                        ->exists();

                    if (! $exists) {
                        $this->createExpense($recurring->tenant_id, [
                            'expense_type' => $recurring->expense_type,
                            'category' => $recurring->category,
                            'maintenance_type' => $recurring->expense_type === AccountingExpense::TYPE_MAINTENANCE ? $recurring->category : null,
                            'expense_date' => $runDate,
                            'amount' => (float) $recurring->amount,
                            'description' => $recurring->name ?: ('Recurring expense - '.$recurring->expense_type),
                            'payment_method' => $recurring->payment_method,
                            'provider_name' => $recurring->expense_type === AccountingExpense::TYPE_UTILITY
                                ? ($recurring->name ?: ($recurring->vendor?->name ?: 'Recurring Utility'))
                                : null,
                            'bill_month' => $recurring->expense_type === AccountingExpense::TYPE_UTILITY
                                ? Carbon::parse($runDate)->format('Y-m')
                                : null,
                            'vendor_id' => $recurring->vendor_id,
                            'vendor_name' => $recurring->vendor?->name,
                            'account_id' => $recurring->account_id,
                            'recurring_expense_id' => $recurring->id,
                            'recurrence_date' => $runDate,
                            'source_type' => 'recurring_expense',
                            'source_id' => $recurring->id,
                            'notes' => 'Auto-posted recurring expense'.($recurring->description ? ': '.$recurring->description : ''),
                        ], $recurring->created_by, ! $recurring->approval_required);
                    }
                    $updates['last_processed_at'] = now();
                    $result['posted']++;
                } else {
                    $alreadyReminded = AccountingAlert::where('tenant_id', $recurring->tenant_id)
                        ->where('alert_type', 'recurring_expense_due')
                        ->where('is_read', false)
                        ->get()
                        ->contains(fn (AccountingAlert $a) => ($a->context['recurring_expense_id'] ?? null) === $recurring->id
                            && ($a->context['due_date'] ?? null) === $runDate);

                    if (! $alreadyReminded) {
                        $amountLabel = $recurring->amount !== null ? number_format((float) $recurring->amount, 2) : 'variable amount';
                        $this->chart->alert(
                            $recurring->tenant_id,
                            'recurring_expense_due',
                            'Recurring expense due: '.($recurring->name ?: $recurring->expense_type).' ('.$amountLabel.') on '.$runDate
                                .($recurring->description ? ' ('.$recurring->description.')' : ''),
                            AccountingAlert::SEVERITY_INFO,
                            [
                                'recurring_expense_id' => $recurring->id,
                                'due_date' => $runDate,
                                'amount' => $recurring->amount !== null ? (float) $recurring->amount : null,
                                'auto_post' => false,
                            ]
                        );
                    }
                    $updates['last_reminded_at'] = now();
                    $result['reminded']++;
                }

                $next = $this->advanceRecurringDate(Carbon::parse($runDate), $recurring->frequency);
                $updates['next_run_date'] = $next->toDateString();
                if ($recurring->end_date && $next->gt($recurring->end_date)) {
                    $updates['is_active'] = false;
                }
                $recurring->update($updates);
            } catch (\Throwable $e) {
                Log::error('Accounting recurring expense processing failed', [
                    'tenant_id' => $recurring->tenant_id,
                    'recurring_expense_id' => $recurring->id,
                    'error' => $e->getMessage(),
                ]);
                $this->chart->alert(
                    $recurring->tenant_id,
                    'recurring_expense_failed',
                    'Recurring expense processing failed: '.$e->getMessage(),
                    AccountingAlert::SEVERITY_CRITICAL,
                    ['recurring_expense_id' => $recurring->id]
                );
                $result['skipped']++;
            }
        }

        $result['tenants'] = count($result['tenants']);

        return $result;
    }

    private function advanceRecurringDate(Carbon $date, string $frequency): Carbon
    {
        $months = match ($frequency) {
            AccountingRecurringExpense::FREQUENCY_QUARTERLY => 3,
            AccountingRecurringExpense::FREQUENCY_YEARLY => 12,
            default => 1,
        };

        $day = $date->day;
        $target = $date->copy()->startOfMonth()->addMonths($months);
        $target->day = min($day, $target->daysInMonth);

        return $target;
    }

    /**
     * @return array<string, mixed>
     */
    public function recurringCalendar(string $tenantId, int $year, int $month): array
    {
        $monthStart = Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();

        $recurrings = AccountingRecurringExpense::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with('vendor:id,code,name')
            ->orderBy('next_run_date')
            ->get();

        $postedExpenses = AccountingExpense::where('tenant_id', $tenantId)
            ->whereNotNull('recurring_expense_id')
            ->whereNotNull('recurrence_date')
            ->whereDate('recurrence_date', '>=', $monthStart->toDateString())
            ->whereDate('recurrence_date', '<=', $monthEnd->toDateString())
            ->get(['id', 'expense_number', 'recurring_expense_id', 'recurrence_date', 'status', 'amount'])
            ->keyBy(fn (AccountingExpense $e) => $e->recurring_expense_id.'|'.($e->recurrence_date?->toDateString() ?? ''));

        $occurrences = [];
        $days = [];
        $today = now()->toDateString();

        foreach ($recurrings as $recurring) {
            $cursor = ($recurring->start_date ?? $recurring->next_run_date)?->copy()->startOfDay();
            if (! $cursor) {
                continue;
            }
            if ($cursor->gt($monthEnd)) {
                continue;
            }

            $iterations = 0;
            while ($cursor->lte($monthEnd) && $iterations < 600) {
                if ($cursor->gte($monthStart) && (! $recurring->end_date || $cursor->lte($recurring->end_date))) {
                    $dateKey = $cursor->toDateString();
                    $expense = $postedExpenses->get($recurring->id.'|'.$dateKey);
                    $occurrence = [
                        'recurring_expense_id' => $recurring->id,
                        'name' => $recurring->name,
                        'expense_type' => $recurring->expense_type,
                        'category' => $recurring->category,
                        'amount' => $recurring->amount !== null ? (float) $recurring->amount : null,
                        'amount_type' => $recurring->amount_type,
                        'frequency' => $recurring->frequency,
                        'due_date' => $dateKey,
                        'auto_post' => (bool) $recurring->auto_post,
                        'approval_required' => (bool) $recurring->approval_required,
                        'vendor_name' => $recurring->vendor?->name,
                        'posted' => $expense !== null,
                        'expense_id' => $expense?->id,
                        'expense_number' => $expense?->expense_number,
                        'expense_status' => $expense?->status,
                        'is_past_due' => $dateKey < $today && $expense === null && (bool) $recurring->auto_post
                            ? false
                            : ($dateKey < $today && $expense === null),
                    ];
                    $occurrences[] = $occurrence;
                    $days[$dateKey][] = $occurrence;
                }
                $cursor = $this->advanceRecurringDate($cursor, $recurring->frequency);
                $iterations++;
            }
        }

        usort($occurrences, fn ($a, $b) => $a['due_date'] <=> $b['due_date']);
        ksort($days);

        $postedCount = count(array_filter($occurrences, fn ($o) => $o['posted']));

        return [
            'year' => $year,
            'month' => $month,
            'month_label' => sprintf('%04d-%02d', $year, $month),
            'occurrences' => $occurrences,
            'days' => $days,
            'summary' => [
                'total_occurrences' => count($occurrences),
                'posted_count' => $postedCount,
                'pending_count' => count($occurrences) - $postedCount,
                'total_scheduled_amount' => round((float) array_sum(array_map(fn ($o) => (float) ($o['amount'] ?? 0), $occurrences)), 2),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function upcomingRecurringExpenses(string $tenantId, int $days = 30): array
    {
        $days = max(1, min($days, 365));
        $today = now()->copy()->startOfDay();
        $windowEnd = $today->copy()->addDays($days);

        $recurrings = AccountingRecurringExpense::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with('vendor:id,code,name')
            ->orderBy('next_run_date')
            ->get();

        $occurrences = [];
        foreach ($recurrings as $recurring) {
            $cursor = ($recurring->next_run_date ?? $recurring->start_date)?->copy()->startOfDay();
            if (! $cursor) {
                continue;
            }
            $iterations = 0;
            while ($cursor->lt($today) && $iterations < 240) {
                $cursor = $this->advanceRecurringDate($cursor, $recurring->frequency);
                $iterations++;
            }
            while ($cursor->lte($windowEnd) && $iterations < 600) {
                if (! $recurring->end_date || $cursor->lte($recurring->end_date)) {
                    $occurrences[] = [
                        'recurring_expense_id' => $recurring->id,
                        'name' => $recurring->name,
                        'expense_type' => $recurring->expense_type,
                        'category' => $recurring->category,
                        'amount' => $recurring->amount !== null ? (float) $recurring->amount : null,
                        'amount_type' => $recurring->amount_type,
                        'frequency' => $recurring->frequency,
                        'auto_post' => (bool) $recurring->auto_post,
                        'approval_required' => (bool) $recurring->approval_required,
                        'vendor_name' => $recurring->vendor?->name,
                        'due_date' => $cursor->toDateString(),
                    ];
                }
                $cursor = $this->advanceRecurringDate($cursor, $recurring->frequency);
                $iterations++;
            }
        }

        usort($occurrences, fn ($a, $b) => $a['due_date'] <=> $b['due_date']);

        return [
            'days_window' => $days,
            'from' => $today->toDateString(),
            'to' => $windowEnd->toDateString(),
            'upcoming' => $occurrences,
            'total_upcoming_amount' => round((float) array_sum(array_map(fn ($o) => (float) ($o['amount'] ?? 0), $occurrences)), 2),
        ];
    }

    // ── Maintenance module auto-link ────────────────────────────────

    public function safeLinkHostelRepairCost(HostelRepairCost $cost): ?AccountingExpense
    {
        return $this->safeForExpenseLink($cost->tenant_id, function () use ($cost) {
            $existing = AccountingExpense::where('tenant_id', $cost->tenant_id)
                ->where('source_type', 'hostel_repair_cost')
                ->where('source_id', $cost->id)
                ->first();
            if ($existing) {
                return $existing;
            }

            $amount = round((float) $cost->total_cost, 2);
            if ($amount <= 0) {
                return null;
            }

            $room = HostelRoom::with('building:id,building_name')
                ->where('tenant_id', $cost->tenant_id)
                ->where('id', $cost->room_id)
                ->first();
            $costCenter = trim(
                ($room?->room_number ? 'Room '.$room->room_number : '')
                .($room?->building?->building_name ? ' - '.$room->building->building_name : '')
            );
            $paymentMethod = $this->normalizePaymentMethod($cost->payment_method);
            $date = Carbon::parse($cost->created_at ?? now())->toDateString();

            $expense = $this->createExpense($cost->tenant_id, [
                'expense_type' => AccountingExpense::TYPE_MAINTENANCE,
                'category' => 'building',
                'maintenance_type' => 'building',
                'expense_date' => $date,
                'amount' => $amount,
                'description' => 'Hostel repair cost'.($room?->room_number ? ' - Room '.$room->room_number : ''),
                'payment_method' => $paymentMethod,
                'invoice_path' => $cost->invoice_path,
                'vendor_name' => $cost->vendor,
                'cost_center' => $costCenter !== '' ? $costCenter : null,
                'source_type' => 'hostel_repair_cost',
                'source_id' => $cost->id,
                'notes' => 'Auto-linked from hostel maintenance repair cost.',
            ], $cost->created_by, true);

            if ($paymentMethod) {
                $expense = $this->payExpense($expense, $cost->created_by, [
                    'payment_method' => $paymentMethod,
                    'payment_date' => $date,
                    'payment_reference' => 'Hostel repair cost '.$cost->id,
                ]);
            }

            return $expense;
        });
    }

    public function safeLinkVehicleMaintenance(VehicleMaintenanceRecord $record): ?AccountingExpense
    {
        return $this->safeForExpenseLink($record->tenant_id, function () use ($record) {
            $existing = AccountingExpense::where('tenant_id', $record->tenant_id)
                ->where('source_type', 'vehicle_maintenance_record')
                ->where('source_id', $record->id)
                ->first();
            if ($existing) {
                return $existing;
            }

            $amount = round((float) $record->total_cost, 2);
            if ($amount <= 0) {
                return null;
            }

            $record->loadMissing('vehicle');
            $vehicle = $record->vehicle;
            $costCenter = trim(
                ($vehicle?->registration_number ? $vehicle->registration_number : '')
                .($vehicle?->vehicle_name ? ' - '.$vehicle->vehicle_name : '')
            );

            return $this->createExpense($record->tenant_id, [
                'expense_type' => AccountingExpense::TYPE_MAINTENANCE,
                'category' => 'vehicle',
                'maintenance_type' => 'vehicle',
                'expense_date' => $record->maintenance_date?->toDateString() ?? now()->toDateString(),
                'amount' => $amount,
                'description' => 'Vehicle maintenance - '.str_replace('_', ' ', (string) ($record->custom_type ?: $record->maintenance_type))
                    .($vehicle?->registration_number ? ' - '.$vehicle->registration_number : ''),
                'invoice_path' => $record->invoice_path,
                'vendor_name' => $record->service_center,
                'cost_center' => $costCenter !== '' ? $costCenter : null,
                'source_type' => 'vehicle_maintenance_record',
                'source_id' => $record->id,
                'notes' => 'Auto-linked from transport maintenance record.',
            ], $record->created_by, true);
        });
    }

    private function safeForExpenseLink(string $tenantId, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            Log::error('Accounting maintenance expense auto-link failed', [
                'tenant_id' => $tenantId,
                'error' => $e->getMessage(),
            ]);

            try {
                $this->chart->alert(
                    $tenantId,
                    'auto_posting_failed',
                    'Maintenance expense auto-link failed: '.$e->getMessage(),
                    AccountingAlert::SEVERITY_CRITICAL,
                    ['error' => $e->getMessage()]
                );
            } catch (\Throwable) {
                // never break the calling module flow
            }

            return null;
        }
    }

    // ── Notifications ───────────────────────────────────────────────

    private function notifyApprover(AccountingExpense $expense): void
    {
        try {
            $context = [];
            if ($expense->approver_user_id) {
                $context['user_ids'] = [$expense->approver_user_id];
            }

            app(NotificationEngine::class)->trigger($expense->tenant_id, 'accounting.expense.approval_requested', [
                'expense_number' => $expense->expense_number,
                'expense_type' => str_replace('_', ' ', (string) $expense->expense_type),
                'category' => str_replace('_', ' ', (string) ($expense->category ?? $expense->expense_type)),
                'amount' => number_format((float) $expense->amount, 2),
                'expense_date' => $expense->expense_date?->toDateString() ?? '',
                'approver_role' => $expense->required_approver_role ?? 'accountant',
                'sla_due_at' => $expense->sla_due_at?->toDateTimeString() ?? '',
                'description' => $expense->description ?: $expense->expense_number,
            ], $context);
        } catch (\Throwable $e) {
            Log::warning('Accounting expense approval notification failed', [
                'tenant_id' => $expense->tenant_id,
                'expense_id' => $expense->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
