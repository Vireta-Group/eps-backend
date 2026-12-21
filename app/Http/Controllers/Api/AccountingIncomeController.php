<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingIncomeCategory;
use App\Models\AccountingIncomeEntry;
use App\Models\AccountingRecurringIncome;
use App\Models\AccountingRestrictedFund;
use App\Services\Accounting\AccountingIncomeService;
use Carbon\Carbon;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Income management: donation, grant, bank interest, event income, custom categories, restricted funds, recurring incomes and income reports.', weight: 97)]
class AccountingIncomeController extends Controller
{
    use InteractsWithAccounting;

    private const PAYMENT_METHODS = ['cash', 'bank_transfer', 'bkash', 'nagad', 'rocket', 'cheque', 'card'];

    public function __construct(
        protected AccountingIncomeService $income
    ) {
    }

    // ── Income Entries ──────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'income_kind' => ['nullable', Rule::in(AccountingIncomeEntry::KINDS)],
            'income_category_id' => ['nullable', 'uuid'],
            'fund_id' => ['nullable', 'uuid'],
            'payment_method' => ['nullable', 'string', 'max:30'],
            'event_name' => ['nullable', 'string', 'max:200'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingIncomeEntry::where('tenant_id', $tenant->id)
            ->with([
                'incomeAccount:id,code,name_en',
                'receivedInAccount:id,code,name_en',
                'tdsAccount:id,code,name_en',
                'incomeCategory:id,name',
                'fund:id,name,fund_type',
                'voucher:id,voucher_number,voucher_type',
            ]);

        if ($validated['income_kind'] ?? null) {
            $query->where('income_kind', $validated['income_kind']);
        }
        if ($validated['income_category_id'] ?? null) {
            $query->where('income_category_id', $validated['income_category_id']);
        }
        if ($validated['fund_id'] ?? null) {
            $query->where('fund_id', $validated['fund_id']);
        }
        if ($validated['payment_method'] ?? null) {
            $query->where('payment_method', $validated['payment_method']);
        }
        if (! empty($validated['event_name'])) {
            $query->where('event_name', 'like', '%'.$validated['event_name'].'%');
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('entry_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('entry_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('receipt_number', 'like', '%'.$search.'%')
                    ->orWhere('reference_number', 'like', '%'.$search.'%')
                    ->orWhere('donor_name', 'like', '%'.$search.'%')
                    ->orWhere('grant_authority', 'like', '%'.$search.'%')
                    ->orWhere('event_name', 'like', '%'.$search.'%')
                    ->orWhere('notes', 'like', '%'.$search.'%');
            });
        }

        $entries = $query
            ->orderByDesc('entry_date')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $entries,
        ]);
    }

    public function show(Request $request, AccountingIncomeEntry $entry): JsonResponse
    {
        $this->ensureAccountingTenant($request, $entry->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $entry->load([
                'incomeAccount:id,code,name_en,account_group',
                'receivedInAccount:id,code,name_en,account_group',
                'tdsAccount:id,code,name_en,account_group',
                'incomeCategory:id,name,description',
                'fund:id,name,fund_type,account_id,purpose,total_received,total_used,balance',
                'recurringIncome:id,amount,frequency,next_run_date,description',
                'voucher:id,voucher_number,voucher_type,voucher_date,narration,status,total_debit,total_credit',
                'voucher.entries.account:id,code,name_en',
                'creator:id,name_en,name_bn',
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to record accounting income.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'income_kind' => ['required', Rule::in(AccountingIncomeEntry::KINDS)],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'entry_date' => ['required', 'date'],
            'payment_method' => ['nullable', Rule::in(self::PAYMENT_METHODS)],
            'received_in_account_id' => ['nullable', 'uuid'],
            'income_category_id' => ['nullable', 'uuid'],
            'income_account_id' => ['nullable', 'uuid'],
            'fund_id' => ['nullable', 'uuid'],
            'tds_account_id' => ['nullable', 'uuid'],
            'bank_account_id' => ['nullable', 'uuid'],
            'recurring_income_id' => ['nullable', 'uuid'],
            'receipt_number' => ['nullable', 'string', 'max:60'],
            'reference_number' => ['nullable', 'string', 'max:100'],
            'donor_name' => ['nullable', 'string', 'max:200'],
            'donor_info' => ['nullable', 'string', 'max:1000'],
            'fund_name' => ['nullable', 'string', 'max:200'],
            'donation_type' => ['nullable', Rule::in(AccountingIncomeEntry::DONATION_TYPES)],
            'grant_authority' => ['nullable', 'string', 'max:200'],
            'grant_purpose' => ['nullable', 'string', 'max:1000'],
            'documentation_path' => ['nullable', 'string', 'max:500'],
            'event_name' => ['nullable', 'string', 'max:200'],
            'event_income_type' => ['nullable', Rule::in(AccountingIncomeEntry::EVENT_INCOME_TYPES)],
            'tds_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $entry = $this->income->createIncome($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Income recorded.',
            'data' => $entry,
        ], 201);
    }

    public function updateGrantUtilization(Request $request, AccountingIncomeEntry $entry): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to update grant utilization.', 403);
        }

        $this->ensureAccountingTenant($request, $entry->tenant_id);

        $validated = $request->validate([
            'utilization_amount' => ['required', 'numeric', 'min:0'],
            'utilization_report' => ['nullable', 'string', 'max:5000'],
        ]);

        try {
            $updated = $this->income->updateGrantUtilization($entry, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Grant utilization updated.',
            'data' => $updated,
        ]);
    }

    public function acknowledgement(Request $request, AccountingIncomeEntry $entry): JsonResponse
    {
        $this->ensureAccountingTenant($request, $entry->tenant_id);

        try {
            $letter = $this->income->acknowledgementLetter($entry);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $letter,
        ]);
    }

    // ── Income Reports ──────────────────────────────────────────────

    public function feeSummary(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'class_id' => ['nullable', 'uuid'],
            'section_id' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->income->feeIncomeSummary(
                $tenant->id,
                (int) $validated['month'],
                (int) $validated['year'],
                $validated['class_id'] ?? null,
                $validated['section_id'] ?? null
            ),
        ]);
    }

    public function transportReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        try {
            $report = $this->income->transportIncomeReport($tenant->id, $validated['date_from'] ?? null, $validated['date_to'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    public function canteenReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        try {
            $report = $this->income->canteenIncomeReport($tenant->id, $validated['date_from'] ?? null, $validated['date_to'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    public function hostelReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        try {
            $report = $this->income->hostelIncomeReport($tenant->id, $validated['date_from'] ?? null, $validated['date_to'] ?? null);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    public function bankInterestReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'bank_account_id' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->income->bankInterestSummary(
                $tenant->id,
                (int) ($validated['year'] ?? now()->year),
                $validated['bank_account_id'] ?? null
            ),
        ]);
    }

    public function eventReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'event_name' => ['nullable', 'string', 'max:200'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->income->eventIncomeReport(
                $tenant->id,
                $validated['event_name'] ?? null,
                $validated['date_from'] ?? null,
                $validated['date_to'] ?? null
            ),
        ]);
    }

    public function customCategoryReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'category_id' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->income->customCategoryReport(
                $tenant->id,
                $validated['date_from'] ?? null,
                $validated['date_to'] ?? null,
                $validated['category_id'] ?? null
            ),
        ]);
    }

    public function grantUtilizationReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->income->grantUtilizationReport(
                $tenant->id,
                isset($validated['year']) ? (int) $validated['year'] : null
            ),
        ]);
    }

    // ── Custom Income Categories ────────────────────────────────────

    public function indexCategories(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $categories = AccountingIncomeCategory::where('tenant_id', $tenant->id)
            ->with('account:id,code,name_en,account_group')
            ->withCount('incomeEntries')
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'categories' => $categories,
            ],
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only administrators can manage income categories.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'account_id' => ['nullable', 'uuid'],
        ]);

        $tenant = $request->user()->tenant;

        try {
            $category = $this->income->createCategory($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Income category created.',
            'data' => $category,
        ], 201);
    }

    public function updateCategory(Request $request, AccountingIncomeCategory $category): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only administrators can manage income categories.', 403);
        }

        $this->ensureAccountingTenant($request, $category->tenant_id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:1000'],
            'account_id' => ['nullable', 'uuid'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $updated = $this->income->updateCategory($category, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Income category updated.',
            'data' => $updated,
        ]);
    }

    // ── Restricted Funds ────────────────────────────────────────────

    public function indexFunds(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $funds = AccountingRestrictedFund::where('tenant_id', $tenant->id)
            ->with('account:id,code,name_en')
            ->withCount(['usages', 'incomeEntries'])
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'funds' => $funds,
            ],
        ]);
    }

    public function storeFund(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to manage restricted funds.', 403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'fund_type' => ['sometimes', Rule::in(AccountingRestrictedFund::TYPES)],
            'account_id' => ['nullable', 'uuid'],
            'purpose' => ['nullable', 'string', 'max:1000'],
        ]);

        $tenant = $request->user()->tenant;

        try {
            $fund = $this->income->createFund($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Restricted fund created.',
            'data' => $fund,
        ], 201);
    }

    public function showFund(Request $request, AccountingRestrictedFund $fund): JsonResponse
    {
        $this->ensureAccountingTenant($request, $fund->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $fund->load([
                'account:id,code,name_en,account_group',
                'usages.voucher:id,voucher_number,voucher_type,voucher_date,status',
                'incomeEntries.incomeAccount:id,code,name_en',
                'creator:id,name_en,name_bn',
            ]),
        ]);
    }

    public function updateFund(Request $request, AccountingRestrictedFund $fund): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to manage restricted funds.', 403);
        }

        $this->ensureAccountingTenant($request, $fund->tenant_id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:200'],
            'fund_type' => ['sometimes', Rule::in(AccountingRestrictedFund::TYPES)],
            'account_id' => ['nullable', 'uuid'],
            'purpose' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $updated = $this->income->updateFund($fund, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Restricted fund updated.',
            'data' => $updated,
        ]);
    }

    public function recordFundUsage(Request $request, AccountingRestrictedFund $fund): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to record restricted fund usage.', 403);
        }

        $this->ensureAccountingTenant($request, $fund->tenant_id);

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'usage_date' => ['required', 'date'],
            'purpose' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'payment_account_id' => ['nullable', 'uuid'],
            'payment_method' => ['nullable', Rule::in(self::PAYMENT_METHODS)],
        ]);

        try {
            $usage = $this->income->recordFundUsage($fund, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Restricted fund usage recorded.',
            'data' => $usage,
        ], 201);
    }

    public function fundReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'fund_id' => ['nullable', 'uuid'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->income->fundReport($tenant->id, $validated),
        ]);
    }

    // ── Recurring Incomes ───────────────────────────────────────────

    public function indexRecurring(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            'frequency' => ['nullable', Rule::in(AccountingRecurringIncome::FREQUENCIES)],
        ]);

        $query = AccountingRecurringIncome::where('tenant_id', $tenant->id)
            ->with(['incomeAccount:id,code,name_en', 'incomeCategory:id,name'])
            ->withCount('entries');

        if (array_key_exists('is_active', $validated) && $validated['is_active'] !== null) {
            $query->where('is_active', filter_var($validated['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($validated['frequency'])) {
            $query->where('frequency', $validated['frequency']);
        }

        $recurring = $query->orderBy('next_run_date')->orderBy('created_at')->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'recurring_incomes' => $recurring,
            ],
        ]);
    }

    public function storeRecurring(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to manage recurring incomes.', 403);
        }

        $validated = $request->validate([
            'income_account_id' => ['nullable', 'uuid'],
            'income_category_id' => ['nullable', 'uuid'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'frequency' => ['required', Rule::in(AccountingRecurringIncome::FREQUENCIES)],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'auto_record' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'next_run_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $tenant = $request->user()->tenant;

        try {
            $recurring = $this->income->createRecurring($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Recurring income created.',
            'data' => $recurring,
        ], 201);
    }

    public function updateRecurring(Request $request, AccountingRecurringIncome $recurring): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to manage recurring incomes.', 403);
        }

        $this->ensureAccountingTenant($request, $recurring->tenant_id);

        $validated = $request->validate([
            'income_account_id' => ['nullable', 'uuid'],
            'income_category_id' => ['nullable', 'uuid'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'frequency' => ['sometimes', Rule::in(AccountingRecurringIncome::FREQUENCIES)],
            'start_date' => ['sometimes', 'date'],
            'end_date' => ['nullable', 'date'],
            'auto_record' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'next_run_date' => ['nullable', 'date'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $updated = $this->income->updateRecurring($recurring, $validated);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Recurring income updated.',
            'data' => $updated,
        ]);
    }

    public function recurringDashboard(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->income->recurringDashboard($tenant->id),
        ]);
    }

    public function upcomingRecurring(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'window_months' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->income->upcomingRecurring($tenant->id, (int) ($validated['window_months'] ?? 3)),
        ]);
    }

    public function processRecurring(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to process recurring incomes.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'as_of_date' => ['nullable', 'date'],
        ]);

        $asOf = ! empty($validated['as_of_date']) ? Carbon::parse($validated['as_of_date']) : null;

        $result = $this->income->processRecurring($tenant->id, $asOf);

        return response()->json([
            'status' => 'success',
            'message' => 'Recurring income processing completed.',
            'data' => $result,
        ]);
    }
}
