<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAccounting;
use App\Http\Controllers\Controller;
use App\Models\AccountingVoucher;
use App\Services\Accounting\AccountingChartService;
use App\Services\Accounting\AccountingLedgerService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Accounting & Finance', description: 'Double-entry vouchers, ledger entries and voucher reversal.', weight: 96)]
class AccountingVoucherController extends Controller
{
    use InteractsWithAccounting;

    public function __construct(
        protected AccountingLedgerService $ledger,
        protected AccountingChartService $chart
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'voucher_type' => ['nullable', Rule::in(AccountingVoucher::TYPES)],
            'module' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', Rule::in([AccountingVoucher::STATUS_POSTED, AccountingVoucher::STATUS_REVERSED])],
            'reference_type' => ['nullable', 'string', 'max:60'],
            'reference_id' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AccountingVoucher::where('tenant_id', $tenant->id)
            ->with([
                'entries.account:id,code,name_en,account_group',
                'reversal:id,reversal_of_id,voucher_number,voucher_type,voucher_date',
            ]);

        if ($validated['voucher_type'] ?? null) {
            $query->where('voucher_type', $validated['voucher_type']);
        }
        if ($validated['module'] ?? null) {
            $query->where('module', $validated['module']);
        }
        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }
        if ($validated['reference_type'] ?? null) {
            $query->where('reference_type', $validated['reference_type']);
        }
        if ($validated['reference_id'] ?? null) {
            $query->where('reference_id', $validated['reference_id']);
        }
        if ($validated['date_from'] ?? null) {
            $query->whereDate('voucher_date', '>=', $validated['date_from']);
        }
        if ($validated['date_to'] ?? null) {
            $query->whereDate('voucher_date', '<=', $validated['date_to']);
        }
        if (! empty($validated['search'])) {
            $search = $validated['search'];
            $query->where(function ($q) use ($search) {
                $q->where('voucher_number', 'like', '%'.$search.'%')
                    ->orWhere('narration', 'like', '%'.$search.'%');
            });
        }

        $vouchers = $query
            ->orderByDesc('voucher_date')
            ->orderByDesc('created_at')
            ->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $vouchers,
        ]);
    }

    public function show(Request $request, AccountingVoucher $voucher): JsonResponse
    {
        $this->ensureAccountingTenant($request, $voucher->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $voucher->load([
                'entries.account:id,code,name_en,account_group,account_type,status',
                'reversalOf:id,voucher_number,voucher_type,voucher_date,narration',
                'reversal:id,reversal_of_id,voucher_number,voucher_type,voucher_date,narration',
                'preparedBy:id,name_en,name_bn',
                'approvedBy:id,name_en,name_bn',
                'creator:id,name_en,name_bn',
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to create accounting vouchers.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'voucher_type' => ['required', Rule::in(AccountingVoucher::TYPES)],
            'voucher_date' => ['nullable', 'date'],
            'narration' => ['required', 'string', 'max:2000'],
            'module' => ['nullable', 'string', 'max:40'],
            'reference_type' => ['nullable', 'string', 'max:60'],
            'reference_id' => ['nullable', 'string', 'max:100'],
            'reference_action' => ['nullable', 'string', 'max:40'],
            'supporting_document_path' => ['nullable', 'string', 'max:500'],
            'entries' => ['required', 'array', 'min:2'],
            'entries.*.account_id' => ['required', 'uuid'],
            'entries.*.debit' => ['nullable', 'numeric', 'min:0'],
            'entries.*.credit' => ['nullable', 'numeric', 'min:0'],
            'entries.*.description' => ['nullable', 'string', 'max:255'],
            'approved_by' => ['nullable', 'uuid'],
        ]);

        $this->chart->ensureDefaults($tenant->id);

        try {
            $voucher = $this->ledger->postVoucher(array_merge($validated, [
                'tenant_id' => $tenant->id,
                'created_by' => $request->user()->id,
                'prepared_by' => $request->user()->id,
            ]));
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Voucher posted.',
            'data' => $voucher->load('entries.account:id,code,name_en,account_group'),
        ], 201);
    }

    public function reverse(Request $request, AccountingVoucher $voucher): JsonResponse
    {
        if (! $this->canManageAccounting($request->user())) {
            return $this->accountingError('You are not allowed to reverse accounting vouchers.', 403);
        }

        $this->ensureAccountingTenant($request, $voucher->tenant_id);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $reversal = $this->ledger->reverseVoucher($voucher, $validated['reason'], $request->user()->id);
        } catch (ValidationException $e) {
            return $this->accountingError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Voucher reversed.',
            'data' => [
                'original' => $voucher->fresh(),
                'reversal' => $reversal,
            ],
        ]);
    }
}
