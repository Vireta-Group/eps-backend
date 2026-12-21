<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Services\Accounting\AccountingStatementService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Trial balance: monthly auto-generated trial balance with opening/debit/credit/closing balances, normal balance check, comparative trial balance with significant change alerts and error detection.', weight: 106)]
class AccountingTrialBalanceController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingStatementService $statements
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the trial balance.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        try {
            $report = $this->statements->trialBalance($request->user()->tenant_id, $year, $month);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function comparative(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the comparative trial balance.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'threshold' => ['nullable', 'numeric', 'min:0', 'max:10000'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);
        $threshold = isset($validated['threshold']) ? (float) $validated['threshold'] : 50.0;

        try {
            $report = $this->statements->trialBalanceComparative($request->user()->tenant_id, $year, $month, $threshold);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function errors(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view trial balance errors.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);
        $month = (int) ($validated['month'] ?? now()->month);

        try {
            $report = $this->statements->trialBalanceErrors($request->user()->tenant_id, $year, $month);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $report]);
    }
}
