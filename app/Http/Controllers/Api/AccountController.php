<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingVoucherEntry;
use App\Services\Accounting\AccountingChartService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Chart of Accounts, account mappings, alerts and accounting settings.', weight: 95)]
class AccountController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(protected AccountingChartService $chart)
    {
    }

    // ── Accounting Settings (code ranges) ───────────────────────────

    public function settings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => [
                'code_ranges' => $this->chart->codeRanges($tenant->id),
                'groups' => Account::GROUPS,
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only administrators can update accounting settings.', 403);
        }

        $rules = ['code_ranges' => ['required', 'array']];
        foreach (Account::GROUPS as $group) {
            $rules["code_ranges.{$group}.start"] = ['required', 'integer', 'min:1000', 'max:9999'];
            $rules["code_ranges.{$group}.end"] = ['required', 'integer', 'min:1000', 'max:9999'];
        }
        $validated = $request->validate($rules);

        $tenant = $request->user()->tenant;

        try {
            $setting = $this->chart->updateCodeRanges($tenant->id, $validated['code_ranges'], $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Accounting code ranges updated.',
            'data' => [
                'code_ranges' => $this->chart->codeRanges($tenant->id),
                'updated_at' => $setting->updated_at,
            ],
        ]);
    }

    // ── Chart of Accounts ───────────────────────────────────────────

    public function indexAccounts(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'account_group' => ['nullable', Rule::in(Account::GROUPS)],
            'status' => ['nullable', Rule::in(Account::STATUSES)],
            'parent_id' => ['nullable', 'uuid'],
            'level' => ['nullable', 'integer', 'min:1', 'max:5'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $this->chart->ensureDefaults($tenant->id);

        $query = Account::where('tenant_id', $tenant->id)
            ->with(['parent:id,code,name_en']);

        if ($validated['account_group'] ?? null) {
            $query->where('account_group', $validated['account_group']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if (! empty($validated['parent_id'])) {
            $query->where('parent_id', $validated['parent_id']);
        }
        if (isset($validated['level'])) {
            $query->where('level', (int) $validated['level']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', '%'.$search.'%')
                    ->orWhere('name_en', 'like', '%'.$search.'%')
                    ->orWhere('name_bn', 'like', '%'.$search.'%');
            });
        }

        $accounts = $query->orderBy('code')->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'accounts' => $accounts,
                'total' => $accounts->count(),
            ],
        ]);
    }

    public function nextCode(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'account_group' => ['required', Rule::in(Account::GROUPS)],
            'parent_id' => ['nullable', 'uuid'],
        ]);

        $this->chart->ensureDefaults($tenant->id);

        $parent = null;
        if (! empty($validated['parent_id'])) {
            $parent = Account::where('tenant_id', $tenant->id)->where('id', $validated['parent_id'])->first();
            if (! $parent) {
                return $this->accountingError('Parent account not found.', 422);
            }
        }

        try {
            $code = $this->chart->nextCode($tenant->id, $validated['account_group'], $parent);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'code' => $code,
                'account_group' => $validated['account_group'],
                'parent_id' => $parent?->id,
            ],
        ]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only administrators can manage the chart of accounts.', 403);
        }

        $validated = $request->validate([
            'name_en' => ['required', 'string', 'max:200'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'code' => ['nullable', 'string', 'max:10'],
            'parent_id' => ['nullable', 'uuid'],
            'account_group' => ['required', Rule::in(Account::GROUPS)],
            'account_category' => ['nullable', 'string', 'max:50'],
            'sub_category' => ['nullable', 'string', 'max:100'],
            'account_type' => ['nullable', Rule::in(Account::TYPES)],
            'description' => ['nullable', 'string', 'max:2000'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
            'status' => ['nullable', Rule::in(Account::STATUSES)],
            'opening_balance' => ['nullable', 'numeric'],
        ]);

        $tenant = $request->user()->tenant;

        try {
            $account = $this->chart->createAccount($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Account created.',
            'data' => $account->load('parent:id,code,name_en'),
        ], 201);
    }

    public function showAccount(Request $request, Account $account): JsonResponse
    {
        $this->ensureAccountingTenant($request, $account->tenant_id);

        $account->load([
            'parent:id,code,name_en',
            'children' => fn ($q) => $q->orderBy('code'),
            'mappings',
            'mergedInto:id,code,name_en',
        ]);

        $totals = AccountingVoucherEntry::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->selectRaw('COALESCE(SUM(debit), 0) as total_debit, COALESCE(SUM(credit), 0) as total_credit')
            ->first();

        $debit = round((float) ($totals->total_debit ?? 0), 2);
        $credit = round((float) ($totals->total_credit ?? 0), 2);
        $opening = round((float) $account->opening_balance, 2);
        $balance = $account->account_type === Account::TYPE_DEBIT_NORMAL
            ? round($opening + $debit - $credit, 2)
            : round($opening + $credit - $debit, 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'account' => $account,
                'ledger' => [
                    'opening_balance' => $opening,
                    'total_debit' => $debit,
                    'total_credit' => $credit,
                    'balance' => $balance,
                    'normal_balance' => $account->account_type === Account::TYPE_DEBIT_NORMAL ? 'debit' : 'credit',
                ],
            ],
        ]);
    }

    public function updateAccount(Request $request, Account $account): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only administrators can manage the chart of accounts.', 403);
        }

        $this->ensureAccountingTenant($request, $account->tenant_id);

        $validated = $request->validate([
            'name_en' => ['sometimes', 'required', 'string', 'max:200'],
            'name_bn' => ['nullable', 'string', 'max:200'],
            'code' => ['nullable', 'string', 'max:10'],
            'parent_id' => ['nullable', 'uuid'],
            'account_group' => ['sometimes', Rule::in(Account::GROUPS)],
            'account_category' => ['nullable', 'string', 'max:50'],
            'sub_category' => ['nullable', 'string', 'max:100'],
            'account_type' => ['nullable', Rule::in(Account::TYPES)],
            'description' => ['nullable', 'string', 'max:2000'],
            'tags' => ['nullable', 'array'],
            'tags.*' => ['string', 'max:50'],
            'status' => ['nullable', Rule::in(Account::STATUSES)],
            'opening_balance' => ['nullable', 'numeric'],
        ]);

        try {
            $updated = $this->chart->updateAccount($account, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Account updated.',
            'data' => $updated,
        ]);
    }

    public function deleteAccount(Request $request, Account $account): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only administrators can manage the chart of accounts.', 403);
        }

        $this->ensureAccountingTenant($request, $account->tenant_id);

        try {
            $this->chart->deleteAccount($account);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Account deleted.',
        ]);
    }

    public function mergeAccount(Request $request, Account $account): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only administrators can merge accounts.', 403);
        }

        $this->ensureAccountingTenant($request, $account->tenant_id);

        $validated = $request->validate([
            'target_account_id' => ['required', 'uuid'],
        ]);

        $target = Account::where('tenant_id', $account->tenant_id)
            ->where('id', $validated['target_account_id'])
            ->first();

        if (! $target) {
            return $this->accountingError('Target account not found.', 422);
        }

        try {
            $merged = $this->chart->mergeAccount($account, $target);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Account merged into target account.',
            'data' => $merged,
        ]);
    }

    // ── Account Mappings ────────────────────────────────────────────

    public function indexMappings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => [
                'mappings' => $this->chart->listMappings($tenant->id),
            ],
        ]);
    }

    public function updateMapping(Request $request, string $mappingKey): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only administrators can update account mappings.', 403);
        }

        $validated = $request->validate([
            'account_id' => ['required', 'uuid'],
        ]);

        $tenant = $request->user()->tenant;

        try {
            $mapping = $this->chart->updateMapping($tenant->id, $mappingKey, $validated['account_id']);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Account mapping updated.',
            'data' => $mapping,
        ]);
    }

    // ── Accounting Alerts ───────────────────────────────────────────

    public function indexAlerts(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'is_read' => ['nullable', 'boolean'],
            'alert_type' => ['nullable', 'string', 'max:100'],
            'severity' => ['nullable', Rule::in(AccountingAlert::SEVERITIES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingAlert::where('tenant_id', $tenant->id);

        if (array_key_exists('is_read', $validated) && $validated['is_read'] !== null) {
            $query->where('is_read', filter_var($validated['is_read'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($validated['alert_type'])) {
            $query->where('alert_type', $validated['alert_type']);
        }
        if (! empty($validated['severity'])) {
            $query->where('severity', $validated['severity']);
        }

        $alerts = $query->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $alerts,
        ]);
    }

    public function markAlertRead(Request $request, AccountingAlert $alert): JsonResponse
    {
        $this->ensureAccountingTenant($request, $alert->tenant_id);

        if (! $alert->is_read) {
            $alert->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Alert marked as read.',
            'data' => $alert->fresh(),
        ]);
    }

    public function markAllAlertsRead(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $updated = AccountingAlert::where('tenant_id', $tenant->id)
            ->where('is_read', false)
            ->update([
                'is_read' => true,
                'read_at' => now(),
                'updated_at' => now(),
            ]);

        return response()->json([
            'status' => 'success',
            'message' => 'All alerts marked as read.',
            'data' => ['updated' => $updated],
        ]);
    }
}
