<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingDailyCashbook;
use App\Services\Accounting\AccountingCashbookService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Daily cashbook: day start with opening balance and physical cash count, transaction feed with running balance, filters, balance trend, day end with denomination count and discrepancy, day report and minimum balance alert settings.', weight: 104)]
class AccountingCashbookController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingCashbookService $cashbook
    ) {
    }

    public function getSettings(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view cashbook settings.', 403);
        }

        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->cashbook->settings($tenant->id),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('You are not allowed to update cashbook settings.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'minimum_balance' => ['sometimes', 'numeric', 'min:0'],
            'alert_enabled' => ['sometimes', 'boolean'],
        ]);

        try {
            $settings = $this->cashbook->updateSettings($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cashbook settings updated.',
            'data' => $settings,
        ]);
    }

    public function openingBalance(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view cashbook opening balance.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'date' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->cashbook->openingBalance($tenant->id, $validated['date'] ?? null),
        ]);
    }

    public function indexDays(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view daily cashbook.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(AccountingDailyCashbook::STATUSES)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->cashbook->listDays($tenant->id, $validated),
        ]);
    }

    public function startDay(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to start a cashbook day.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'cashbook_date' => ['nullable', 'date'],
            'opening_source' => ['nullable', Rule::in(['manual', 'ledger_balances'])],
            'opening_cash_in_hand' => ['nullable', 'numeric', 'min:0'],
            'opening_bank_balance' => ['nullable', 'numeric', 'min:0'],
            'cash_count_opening' => ['nullable', 'numeric', 'min:0'],
            'opening_discrepancy_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $day = $this->cashbook->startDay($tenant->id, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cashbook day started.',
            'data' => $day,
        ], 201);
    }

    public function showDay(Request $request, AccountingDailyCashbook $day): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view daily cashbook.', 403);
        }

        $this->ensureAccountingTenant($request, $day->tenant_id);

        if ($day->status === AccountingDailyCashbook::STATUS_OPEN) {
            $day = $this->cashbook->syncDayTotals($day);
        }

        $day->load([
            'openingAdjustmentVoucher:id,voucher_number,voucher_date,status,total_debit',
            'starter:id,name_en,name_bn',
            'closer:id,name_en,name_bn',
        ]);

        $feed = $this->cashbook->buildDayFeed($day);

        return response()->json([
            'status' => 'success',
            'data' => [
                'day' => $day,
                'opening' => $feed['opening'],
                'transactions' => $feed['rows'],
                'totals' => $feed['totals'],
            ],
        ]);
    }

    public function dayTransactions(Request $request, AccountingDailyCashbook $day): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view daily cashbook transactions.', 403);
        }

        $this->ensureAccountingTenant($request, $day->tenant_id);

        $validated = $request->validate([
            'type' => ['nullable', 'string', 'max:30'],
            'voucher_type' => ['nullable', 'string', 'max:30'],
            'module' => ['nullable', 'string', 'max:60'],
            'account_id' => ['nullable', 'uuid'],
            'amount_min' => ['nullable', 'numeric', 'min:0'],
            'amount_max' => ['nullable', 'numeric', 'min:0'],
            'search' => ['nullable', 'string', 'max:150'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->cashbook->dayTransactions($day, $validated),
        ]);
    }

    public function balanceTrend(Request $request, AccountingDailyCashbook $day): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view cashbook balance trend.', 403);
        }

        $this->ensureAccountingTenant($request, $day->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $this->cashbook->balanceTrend($day),
        ]);
    }

    public function endDay(Request $request, AccountingDailyCashbook $day): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to end a cashbook day.', 403);
        }

        $this->ensureAccountingTenant($request, $day->tenant_id);

        $validated = $request->validate([
            'physical_cash_count' => ['nullable', 'numeric', 'min:0'],
            'denominations' => ['nullable', 'array'],
            'denominations.*.value' => ['required_with:denominations', 'numeric', 'min:0'],
            'denominations.*.count' => ['required_with:denominations', 'integer', 'min:0'],
            'closing_discrepancy_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $day = $this->cashbook->endDay($day, $validated, $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Cashbook day closed and locked.',
            'data' => $day,
        ]);
    }

    public function dayReport(Request $request, AccountingDailyCashbook $day): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view cashbook day reports.', 403);
        }

        $this->ensureAccountingTenant($request, $day->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $this->cashbook->dayReport($day),
        ]);
    }
}
