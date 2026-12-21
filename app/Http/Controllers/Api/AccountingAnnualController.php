<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingYearClosing;
use App\Services\Accounting\AccountingPeriodService;
use App\Services\Accounting\AccountingStatementService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Annual final accounts: annual income statement, balance sheet, cash flow statement, year end checklist, closing entries with retained surplus, year end lock, archive and audit package (ZIP).', weight: 107)]
class AccountingAnnualController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingStatementService $statements,
        protected AccountingPeriodService $period
    ) {
    }

    private function parseConfirmedItems(Request $request): array
    {
        $raw = $request->input('confirmed_items', []);

        if (is_string($raw)) {
            $raw = array_map('trim', explode(',', $raw));
            $raw = array_values(array_filter($raw, fn ($v) => $v !== ''));
        }
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_map('strval', $raw)));
    }

    public function incomeStatement(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the annual income statement.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);

        try {
            $report = $this->statements->annualIncomeStatement($request->user()->tenant_id, $year);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function balanceSheet(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the balance sheet.', 403);
        }

        $validated = $request->validate([
            'as_of' => ['nullable', 'date'],
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);
        $asOf = $validated['as_of']
            ?? (isset($validated['year']) ? $validated['year'].'-12-31' : now()->toDateString());

        try {
            $report = $this->statements->balanceSheet($request->user()->tenant_id, $asOf);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function cashFlow(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the cash flow statement.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
            'from' => ['nullable', 'date', 'required_with:to'],
            'to' => ['nullable', 'date', 'required_with:from', 'after_or_equal:from'],
        ]);

        try {
            if (! empty($validated['from']) && ! empty($validated['to'])) {
                $report = $this->statements->cashFlowStatement(
                    $request->user()->tenant_id,
                    $validated['from'],
                    $validated['to']
                );
            } else {
                $year = (int) ($validated['year'] ?? now()->year);
                $report = $this->statements->annualCashFlow($request->user()->tenant_id, $year);
            }
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $report]);
    }

    public function checklist(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view the year end checklist.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);
        $year = (int) ($validated['year'] ?? now()->year);

        try {
            $checklist = $this->period->yearChecklist(
                $request->user()->tenant_id,
                $year,
                $this->parseConfirmedItems($request)
            );
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json(['status' => 'success', 'data' => $checklist]);
    }

    public function close(Request $request): JsonResponse
    {
        if (! $this->isAccountingAdmin($request->user())) {
            return $this->accountingError('Only an administrator can close a fiscal year.', 403);
        }

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
        ]);

        try {
            $closing = $this->period->closeYear(
                $request->user()->tenant_id,
                (int) $validated['year'],
                $this->parseConfirmedItems($request),
                $request->user()->id
            );
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Fiscal year closed successfully.',
            'data' => $closing,
        ], 201);
    }

    public function closings(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view year closings.', 403);
        }

        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $closings = AccountingYearClosing::where('tenant_id', $request->user()->tenant_id)
            ->with([
                'closingVoucher:id,voucher_number,voucher_type,voucher_date,status,total_debit,total_credit',
                'closedBy:id,name_en,name_bn',
                'creator:id,name_en,name_bn',
            ])
            ->orderByDesc('fiscal_year')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json(['status' => 'success', 'data' => $closings]);
    }

    public function showClosing(Request $request, AccountingYearClosing $closing): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to view year closings.', 403);
        }
        $this->ensureAccountingTenant($request, $closing->tenant_id);

        $closing->load([
            'closingVoucher.entries.account:id,code,name_en',
            'incomeSummaryAccount:id,code,name_en',
            'retainedSurplusAccount:id,code,name_en',
            'closedBy:id,name_en,name_bn',
            'creator:id,name_en,name_bn',
        ]);

        return response()->json(['status' => 'success', 'data' => $closing]);
    }

    public function auditPackage(Request $request, AccountingYearClosing $closing)
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to download the audit package.', 403);
        }
        $this->ensureAccountingTenant($request, $closing->tenant_id);

        if ($closing->status !== AccountingYearClosing::STATUS_CLOSED) {
            return $this->accountingError('Audit package is available only after the fiscal year is closed.', 422);
        }

        try {
            $path = $this->period->ensureAuditPackage($closing);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        if (! $path || ! Storage::disk('local')->exists($path)) {
            return $this->accountingError('Audit package could not be generated.', 500);
        }

        if ($request->boolean('download')) {
            return Storage::disk('local')->download($path, "audit-package-{$closing->fiscal_year}.zip");
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'year_closing_id' => $closing->id,
                'fiscal_year' => (int) $closing->fiscal_year,
                'audit_package_path' => $path,
                'file_size_bytes' => Storage::disk('local')->size($path),
                'generated_at' => now()->toDateTimeString(),
                'download_hint' => 'Append ?download=1 to download the ZIP file.',
            ],
        ]);
    }
}
