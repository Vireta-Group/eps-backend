<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingMonthClosing;
use App\Models\AccountingMonthClosingLog;
use App\Services\Accounting\AccountingPeriodService;
use App\Services\Accounting\AccountingStatementService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Monthly accounts: monthly income statement, comparative statement, expense summary, month end checklist, month closing with snapshot/archive and reopening with audit log.', weight: 105)]
class AccountingMonthlyController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingStatementService $statements,
        protected AccountingPeriodService $period
    ) {
    }

    public function incomeStatement(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view monthly accounts.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        try {
            $report = $this->statements->monthlyIncomeStatement($request->user()->tenant_id, $year, $month);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function comparative(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view monthly accounts.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        try {
            $report = $this->statements->monthlyComparative($request->user()->tenant_id, $year, $month);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function expenseSummary(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view expense summary.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
        ]);

        try {
            $report = $this->statements->expenseSummary(
                $request->user()->tenant_id,
                isset($validated['year']) ? (int) $validated['year'] : null,
                isset($validated['month']) ? (int) $validated['month'] : null,
                $validated['from'] ?? null,
                $validated['to'] ?? null
            );
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function checklist(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the month end checklist.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        try {
            $checklist = $this->period->monthChecklist($request->user()->tenant_id, $year, $month);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $checklist]);
    }

    public function close(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to close an accounting month.', 403);
        }

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'override' => ['nullable', 'boolean'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $closing = $this->period->closeMonth(
                $request->user()->tenant_id,
                (int) $validated['year'],
                (int) $validated['month'],
                $request->user()->id,
                (bool) ($validated['override'] ?? false),
                $validated['override_reason'] ?? null
            );
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Accounting month closed successfully.',
            'data' => $closing,
        ], 201);
    }

    public function closings(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view month closings.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'status' => ['nullable', Rule::in(AccountingMonthClosing::STATUSES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingMonthClosing::where('tenant_id', $request->user()->tenant_id)
            ->with([
                'closedBy:id,name_en,name_bn',
                'reopenedBy:id,name_en,name_bn',
                'overrideBy:id,name_en,name_bn',
            ]);

        if (isset($validated['year'])) {
            $query->where('period_month', 'like', $validated['year'].'-%');
        }
        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        $closings = $query->orderByDesc('period_month')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $closings]);
    }

    public function showClosing(Request $request, AccountingMonthClosing $closing): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view month closings.', 403);
        }
        $this->ensureAccountingTenant($request, $closing->tenant_id);

        $closing->load([
            'logs.user:id,name_en,name_bn',
            'closedBy:id,name_en,name_bn',
            'reopenedBy:id,name_en,name_bn',
            'overrideBy:id,name_en,name_bn',
            'creator:id,name_en,name_bn',
        ]);

        return response()->json(['status' => 'success', 'data' => $closing]);
    }

    public function closingLogs(Request $request, AccountingMonthClosing $closing): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view month closing logs.', 403);
        }
        $this->ensureAccountingTenant($request, $closing->tenant_id);

        $logs = AccountingMonthClosingLog::where('tenant_id', $closing->tenant_id)
            ->where('closing_id', $closing->id)
            ->with(['user:id,name_en,name_bn'])
            ->orderBy('created_at')
            ->get();

        return response()->json(['status' => 'success', 'data' => $logs]);
    }

    public function reopen(Request $request, AccountingMonthClosing $closing): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to reopen an accounting month.', 403);
        }
        $this->ensureAccountingTenant($request, $closing->tenant_id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        try {
            $reopened = $this->period->reopenMonth($closing, $request->user(), $validated['reason']);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Accounting month reopened successfully.',
            'data' => $reopened,
        ]);
    }
}
