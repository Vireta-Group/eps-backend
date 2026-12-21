<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingBankAccount;
use App\Models\AccountingCashbookSetting;
use App\Models\AccountingDailyCashbook;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherEntry;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AccountingCashbookService
{
    public function __construct(
        protected AccountingChartService $chart,
        protected AccountingLedgerService $ledger
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);

        return $value === '' ? null : $value;
    }

    // ── Settings ───────────────────────────────────────────────────

    public function settings(string $tenantId): AccountingCashbookSetting
    {
        return AccountingCashbookSetting::firstOrCreate(
            ['tenant_id' => $tenantId],
            ['minimum_balance' => 0, 'alert_enabled' => false]
        )->fresh(['updater:id,name_en,name_bn']);
    }

    public function updateSettings(string $tenantId, array $data, ?string $userId = null): AccountingCashbookSetting
    {
        $settings = AccountingCashbookSetting::firstOrCreate(
            ['tenant_id' => $tenantId],
            ['minimum_balance' => 0, 'alert_enabled' => false]
        );

        $minimum = array_key_exists('minimum_balance', $data)
            ? round((float) $data['minimum_balance'], 2)
            : (float) $settings->minimum_balance;
        if ($minimum < 0) {
            $this->fail('minimum_balance', 'Minimum balance cannot be negative.');
        }

        $enabled = array_key_exists('alert_enabled', $data)
            ? (bool) $data['alert_enabled']
            : (bool) $settings->alert_enabled;

        $settings->update([
            'minimum_balance' => $minimum,
            'alert_enabled' => $enabled,
            'updated_by' => $userId,
        ]);

        return $settings->fresh(['updater:id,name_en,name_bn']);
    }

    // ── Cash / bank GL buckets & balances ──────────────────────────

    private function cashAccountId(string $tenantId): string
    {
        return $this->ledger->resolveAccount($tenantId, 'asset_cash', 'asset')->id;
    }

    /**
     * @return array<int, string>
     */
    private function bankAccountIds(string $tenantId): array
    {
        $this->chart->ensureDefaults($tenantId);

        $linked = AccountingBankAccount::where('tenant_id', $tenantId)->pluck('account_id')->all();
        $bucket = Account::where('tenant_id', $tenantId)
            ->where('account_group', 'asset')
            ->whereIn('sub_category', ['Bank', 'Mobile Banking'])
            ->pluck('id')
            ->all();

        return array_values(array_unique(array_merge($linked, $bucket)));
    }

    private function assetBalanceAsOf(string $tenantId, string $accountId, ?string $asOf = null): float
    {
        $query = AccountingVoucherEntry::query()
            ->join('accounting_vouchers', 'accounting_vouchers.id', '=', 'accounting_voucher_entries.voucher_id')
            ->where('accounting_voucher_entries.tenant_id', $tenantId)
            ->where('accounting_voucher_entries.account_id', $accountId);

        if ($asOf) {
            $query->whereDate('accounting_vouchers.voucher_date', '<=', $asOf);
        }

        $net = $query->selectRaw('COALESCE(SUM(accounting_voucher_entries.debit), 0) - COALESCE(SUM(accounting_voucher_entries.credit), 0) as net')->value('net');
        $opening = (float) Account::where('tenant_id', $tenantId)->where('id', $accountId)->value('opening_balance');

        return round($opening + (float) $net, 2);
    }

    public function cashBalanceAsOf(string $tenantId, ?string $asOf = null): float
    {
        return $this->assetBalanceAsOf($tenantId, $this->cashAccountId($tenantId), $asOf);
    }

    public function bankBalanceAsOf(string $tenantId, ?string $asOf = null): float
    {
        $total = 0.0;
        foreach ($this->bankAccountIds($tenantId) as $accountId) {
            $total += $this->assetBalanceAsOf($tenantId, $accountId, $asOf);
        }

        return round($total, 2);
    }

    public function totalLiquidBalanceAsOf(string $tenantId, ?string $asOf = null): float
    {
        return round($this->cashBalanceAsOf($tenantId, $asOf) + $this->bankBalanceAsOf($tenantId, $asOf), 2);
    }

    // ── Opening balance & day start ────────────────────────────────

    public function openingBalance(string $tenantId, ?string $date = null): array
    {
        $this->chart->ensureDefaults($tenantId);
        $dayDate = $date ? Carbon::parse($date)->toDateString() : now()->toDateString();

        $previous = AccountingDailyCashbook::where('tenant_id', $tenantId)
            ->whereDate('cashbook_date', '<', $dayDate)
            ->where('status', AccountingDailyCashbook::STATUS_CLOSED)
            ->orderByDesc('cashbook_date')
            ->first();

        if ($previous) {
            $cash = round((float) $previous->closing_cash_in_hand, 2);
            $bank = round((float) $previous->closing_bank_balance, 2);

            return [
                'date' => $dayDate,
                'source' => 'previous_closing',
                'previous_date' => $previous->cashbook_date?->toDateString(),
                'opening_cash_in_hand' => $cash,
                'opening_bank_balance' => $bank,
                'requires_manual' => false,
                'suggested_cash_in_hand' => $cash,
                'suggested_bank_balance' => $bank,
                'existing_day' => AccountingDailyCashbook::where('tenant_id', $tenantId)->whereDate('cashbook_date', $dayDate)->first(['id', 'status', 'cashbook_date']),
            ];
        }

        $asOf = Carbon::parse($dayDate)->subDay()->toDateString();
        $cash = $this->cashBalanceAsOf($tenantId, $asOf);
        $bank = $this->bankBalanceAsOf($tenantId, $asOf);

        return [
            'date' => $dayDate,
            'source' => 'ledger_balances',
            'previous_date' => null,
            'opening_cash_in_hand' => $cash,
            'opening_bank_balance' => $bank,
            'requires_manual' => true,
            'suggested_cash_in_hand' => $cash,
            'suggested_bank_balance' => $bank,
            'existing_day' => AccountingDailyCashbook::where('tenant_id', $tenantId)->whereDate('cashbook_date', $dayDate)->first(['id', 'status', 'cashbook_date']),
        ];
    }

    public function startDay(string $tenantId, array $data, ?string $userId = null): AccountingDailyCashbook
    {
        $this->chart->ensureDefaults($tenantId);

        $date = Carbon::parse($data['cashbook_date'] ?? now())->toDateString();

        if (AccountingDailyCashbook::where('tenant_id', $tenantId)->whereDate('cashbook_date', $date)->exists()) {
            $this->fail('cashbook_date', 'A cashbook day already exists for this date.');
        }

        $previous = AccountingDailyCashbook::where('tenant_id', $tenantId)
            ->whereDate('cashbook_date', '<', $date)
            ->orderByDesc('cashbook_date')
            ->first();

        if ($previous && $previous->status !== AccountingDailyCashbook::STATUS_CLOSED) {
            $this->fail('cashbook_date', 'Previous cashbook day ('.$previous->cashbook_date?->toDateString().') must be closed before starting this day.');
        }

        if ($previous) {
            $source = 'previous_closing';
            $openingCash = round((float) $previous->closing_cash_in_hand, 2);
            $openingBank = round((float) $previous->closing_bank_balance, 2);

            if (array_key_exists('opening_cash_in_hand', $data) && $data['opening_cash_in_hand'] !== null && $data['opening_cash_in_hand'] !== ''
                && abs(round((float) $data['opening_cash_in_hand'], 2) - $openingCash) > 0.01) {
                $this->fail('opening_cash_in_hand', 'Opening cash must equal the previous day closing cash ('.number_format($openingCash, 2, '.', '').').');
            }
            if (array_key_exists('opening_bank_balance', $data) && $data['opening_bank_balance'] !== null && $data['opening_bank_balance'] !== ''
                && abs(round((float) $data['opening_bank_balance'], 2) - $openingBank) > 0.01) {
                $this->fail('opening_bank_balance', 'Opening bank balance must equal the previous day closing bank balance ('.number_format($openingBank, 2, '.', '').').');
            }
        } else {
            $source = (string) ($data['opening_source'] ?? 'manual');
            if (! in_array($source, ['manual', 'ledger_balances'], true)) {
                $source = 'manual';
            }
            if (! array_key_exists('opening_cash_in_hand', $data) || $data['opening_cash_in_hand'] === null || $data['opening_cash_in_hand'] === '') {
                $this->fail('opening_cash_in_hand', 'Opening cash in hand is required for the first cashbook day.');
            }
            if (! array_key_exists('opening_bank_balance', $data) || $data['opening_bank_balance'] === null || $data['opening_bank_balance'] === '') {
                $this->fail('opening_bank_balance', 'Opening bank balance is required for the first cashbook day.');
            }
            $openingCash = round((float) $data['opening_cash_in_hand'], 2);
            $openingBank = round((float) $data['opening_bank_balance'], 2);
            if ($openingCash < 0) {
                $this->fail('opening_cash_in_hand', 'Opening cash in hand cannot be negative.');
            }
            if ($openingBank < 0) {
                $this->fail('opening_bank_balance', 'Opening bank balance cannot be negative.');
            }
        }

        $cashCountOpening = null;
        $discrepancy = 0.0;
        $reason = null;
        if (array_key_exists('cash_count_opening', $data) && $data['cash_count_opening'] !== null && $data['cash_count_opening'] !== '') {
            $cashCountOpening = round((float) $data['cash_count_opening'], 2);
            if ($cashCountOpening < 0) {
                $this->fail('cash_count_opening', 'Physical cash count cannot be negative.');
            }
            $discrepancy = round($cashCountOpening - $openingCash, 2);
            if (abs($discrepancy) > 0.01) {
                $reason = trim((string) ($data['opening_discrepancy_reason'] ?? $data['discrepancy_reason'] ?? ''));
                if ($reason === '') {
                    $this->fail('opening_discrepancy_reason', 'Opening discrepancy reason is required when physical cash count differs from system opening balance.');
                }
            }
        }

        $day = DB::transaction(function () use ($tenantId, $date, $source, $openingCash, $openingBank, $cashCountOpening, $discrepancy, $reason, $userId) {
            $day = AccountingDailyCashbook::create([
                'tenant_id' => $tenantId,
                'cashbook_date' => $date,
                'status' => AccountingDailyCashbook::STATUS_OPEN,
                'opening_cash_in_hand' => $openingCash,
                'opening_bank_balance' => $openingBank,
                'opening_source' => $source,
                'cash_count_opening' => $cashCountOpening,
                'opening_discrepancy' => $discrepancy,
                'opening_discrepancy_reason' => $reason,
                'day_started_at' => now(),
                'day_started_by' => $userId,
                'total_receipts' => 0,
                'total_payments' => 0,
                'closing_cash_in_hand' => $openingCash,
                'closing_bank_balance' => $openingBank,
                'closing_total' => round($openingCash + $openingBank, 2),
                'physical_cash_count' => null,
                'closing_discrepancy' => 0,
                'is_demo' => false,
            ]);

            if (abs($discrepancy) > 0.01) {
                $amount = abs($discrepancy);
                $cashAcc = $this->ledger->resolveAccount($tenantId, 'asset_cash', 'asset');
                if ($discrepancy > 0) {
                    $income = $this->ledger->resolveAccount($tenantId, 'other_income', 'income');
                    $entries = [
                        ['account_id' => $cashAcc->id, 'debit' => $amount, 'credit' => 0, 'description' => 'Opening cash excess'],
                        ['account_id' => $income->id, 'debit' => 0, 'credit' => $amount, 'description' => 'Opening cash excess adjustment'],
                    ];
                } else {
                    $expense = $this->ledger->resolveAccount($tenantId, 'miscellaneous_expense', 'expense');
                    $entries = [
                        ['account_id' => $expense->id, 'debit' => $amount, 'credit' => 0, 'description' => 'Opening cash shortage'],
                        ['account_id' => $cashAcc->id, 'debit' => 0, 'credit' => $amount, 'description' => 'Opening cash shortage adjustment'],
                    ];
                }

                $voucher = $this->ledger->postVoucher([
                    'tenant_id' => $tenantId,
                    'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                    'voucher_date' => $date,
                    'narration' => 'Opening cash discrepancy adjustment ('.($discrepancy > 0 ? 'excess' : 'shortage').'): '.$reason,
                    'module' => 'cashbook',
                    'reference_type' => 'cashbook_day',
                    'reference_id' => $day->id,
                    'reference_action' => 'opening_adjustment',
                    'entries' => $entries,
                    'created_by' => $userId,
                    'prepared_by' => $userId,
                    'approved_by' => $userId,
                ]);

                $day->update([
                    'opening_adjustment_voucher_id' => $voucher->id,
                    'opening_discrepancy_reason' => $reason,
                ]);
            }

            return $day;
        });

        $day = $this->syncDayTotals($day);

        return $day->fresh([
            'openingAdjustmentVoucher:id,voucher_number,voucher_date,status,total_debit',
            'starter:id,name_en,name_bn',
        ]);
    }

    // ── Transaction feed / running balance ─────────────────────────

    public function buildDayFeed(AccountingDailyCashbook $day): array
    {
        $tenantId = $day->tenant_id;
        $date = $day->cashbook_date?->toDateString() ?? (string) $day->cashbook_date;

        $cashId = $this->cashAccountId($tenantId);
        $bankIds = $this->bankAccountIds($tenantId);
        $liquidIds = array_values(array_unique(array_merge([$cashId], $bankIds)));

        $vouchers = AccountingVoucher::where('tenant_id', $tenantId)
            ->whereDate('voucher_date', $date)
            ->whereHas('entries', fn ($q) => $q->whereIn('account_id', $liquidIds))
            ->with(['entries.account:id,code,name_en,account_group,sub_category'])
            ->orderBy('created_at')
            ->orderBy('voucher_number')
            ->orderBy('id')
            ->get();

        $openingCash = round((float) $day->opening_cash_in_hand, 2);
        $openingBank = round((float) $day->opening_bank_balance, 2);
        $runningCash = $openingCash;
        $runningBank = $openingBank;

        $rows = [];
        $totalReceipts = 0.0;
        $totalPayments = 0.0;
        $cashReceipts = 0.0;
        $cashPayments = 0.0;
        $bankReceipts = 0.0;
        $bankPayments = 0.0;

        foreach ($vouchers as $voucher) {
            $cashDebit = 0.0;
            $cashCredit = 0.0;
            $bankDebit = 0.0;
            $bankCredit = 0.0;
            $lines = [];

            foreach ($voucher->entries as $entry) {
                $accountId = $entry->account_id;
                $debit = round((float) $entry->debit, 2);
                $credit = round((float) $entry->credit, 2);

                if ($accountId === $cashId) {
                    $cashDebit += $debit;
                    $cashCredit += $credit;
                }
                if (in_array($accountId, $bankIds, true)) {
                    $bankDebit += $debit;
                    $bankCredit += $credit;
                }

                $lines[] = [
                    'account_id' => $accountId,
                    'account_code' => $entry->account?->code,
                    'account_name' => $entry->account?->name_en,
                    'account_group' => $entry->account?->account_group,
                    'sub_category' => $entry->account?->sub_category,
                    'debit' => $debit,
                    'credit' => $credit,
                    'description' => $entry->description,
                ];
            }

            $debit = round($cashDebit + $bankDebit, 2);
            $credit = round($cashCredit + $bankCredit, 2);
            $net = round($debit - $credit, 2);

            $runningCash = round($runningCash + $cashDebit - $cashCredit, 2);
            $runningBank = round($runningBank + $bankDebit - $bankCredit, 2);
            $runningTotal = round($runningCash + $runningBank, 2);

            $isContra = $voucher->voucher_type === AccountingVoucher::TYPE_CONTRA;
            if (! $isContra) {
                $totalReceipts += $debit;
                $totalPayments += $credit;
                $cashReceipts += $cashDebit;
                $cashPayments += $cashCredit;
                $bankReceipts += $bankDebit;
                $bankPayments += $bankCredit;
            }

            $rows[] = [
                'voucher_id' => $voucher->id,
                'voucher_number' => $voucher->voucher_number,
                'voucher_type' => $voucher->voucher_type,
                'voucher_type_code' => AccountingVoucher::TYPE_PREFIXES[$voucher->voucher_type] ?? 'JV',
                'voucher_date' => $voucher->voucher_date?->toDateString(),
                'time' => $voucher->created_at?->format('H:i:s'),
                'created_at' => $voucher->created_at?->toDateTimeString(),
                'particulars' => $voucher->narration,
                'narration' => $voucher->narration,
                'module' => $voucher->module,
                'reference_type' => $voucher->reference_type,
                'reference_id' => $voucher->reference_id,
                'supporting_document_path' => $voucher->supporting_document_path,
                'debit' => $debit,
                'credit' => $credit,
                'net' => $net,
                'cash_debit' => round($cashDebit, 2),
                'cash_credit' => round($cashCredit, 2),
                'bank_debit' => round($bankDebit, 2),
                'bank_credit' => round($bankCredit, 2),
                'running_cash' => $runningCash,
                'running_bank' => $runningBank,
                'running_balance' => $runningTotal,
                'is_negative' => $runningTotal < 0,
                'is_cash_negative' => $runningCash < 0,
                'is_bank_negative' => $runningBank < 0,
                'line_items' => $lines,
            ];
        }

        return [
            'opening' => [
                'date' => $date,
                'cash_in_hand' => $openingCash,
                'bank_balance' => $openingBank,
                'total' => round($openingCash + $openingBank, 2),
            ],
            'rows' => $rows,
            'totals' => [
                'total_receipts' => round($totalReceipts, 2),
                'total_payments' => round($totalPayments, 2),
                'cash_receipts' => round($cashReceipts, 2),
                'cash_payments' => round($cashPayments, 2),
                'bank_receipts' => round($bankReceipts, 2),
                'bank_payments' => round($bankPayments, 2),
                'closing_cash_in_hand' => $runningCash,
                'closing_bank_balance' => $runningBank,
                'closing_total' => round($runningCash + $runningBank, 2),
            ],
        ];
    }

    public function syncDayTotals(AccountingDailyCashbook $day): AccountingDailyCashbook
    {
        if ($day->status !== AccountingDailyCashbook::STATUS_OPEN) {
            return $day;
        }

        $feed = $this->buildDayFeed($day);
        $totals = $feed['totals'];
        $day->update([
            'total_receipts' => $totals['total_receipts'],
            'total_payments' => $totals['total_payments'],
            'closing_cash_in_hand' => $totals['closing_cash_in_hand'],
            'closing_bank_balance' => $totals['closing_bank_balance'],
            'closing_total' => $totals['closing_total'],
        ]);

        return $day->fresh();
    }

    public function listDays(string $tenantId, array $filters = [])
    {
        $query = AccountingDailyCashbook::where('tenant_id', $tenantId)
            ->with(['starter:id,name_en,name_bn', 'closer:id,name_en,name_bn']);

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('cashbook_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('cashbook_date', '<=', $filters['date_to']);
        }

        $days = $query->orderByDesc('cashbook_date')->paginate($filters['per_page'] ?? 25);
        foreach ($days->items() as $day) {
            if ($day->status === AccountingDailyCashbook::STATUS_OPEN) {
                $this->syncDayTotals($day);
            }
        }

        return $days;
    }

    public function dayTransactions(AccountingDailyCashbook $day, array $filters = []): array
    {
        if ($day->status === AccountingDailyCashbook::STATUS_OPEN) {
            $day = $this->syncDayTotals($day);
        }
        $feed = $this->buildDayFeed($day);

        $rows = $feed['rows'];
        $type = $filters['type'] ?? $filters['voucher_type'] ?? null;
        $module = $filters['module'] ?? null;
        $accountId = $filters['account_id'] ?? null;
        $amountMin = isset($filters['amount_min']) && $filters['amount_min'] !== null && $filters['amount_min'] !== '' ? (float) $filters['amount_min'] : null;
        $amountMax = isset($filters['amount_max']) && $filters['amount_max'] !== null && $filters['amount_max'] !== '' ? (float) $filters['amount_max'] : null;
        $search = isset($filters['search']) ? strtolower(trim((string) $filters['search'])) : '';

        $filtered = array_values(array_filter($rows, function (array $row) use ($type, $module, $accountId, $amountMin, $amountMax, $search) {
            if ($type) {
                $typeNorm = strtolower((string) $type);
                $matchedType = strtolower((string) $row['voucher_type']) === $typeNorm
                    || strtolower((string) $row['voucher_type_code']) === $typeNorm;
                if (! $matchedType) {
                    return false;
                }
            }
            if ($module && $row['module'] !== $module) {
                return false;
            }
            if ($accountId) {
                $hasAccount = false;
                foreach ($row['line_items'] as $line) {
                    if (($line['account_id'] ?? null) === $accountId) {
                        $hasAccount = true;
                        break;
                    }
                }
                if (! $hasAccount) {
                    return false;
                }
            }
            $rowAmount = max((float) $row['debit'], (float) $row['credit']);
            if ($amountMin !== null && $rowAmount < $amountMin) {
                return false;
            }
            if ($amountMax !== null && $rowAmount > $amountMax) {
                return false;
            }
            if ($search !== '') {
                $haystack = strtolower(implode(' ', [
                    (string) $row['voucher_number'],
                    (string) $row['particulars'],
                    (string) $row['reference_type'],
                    (string) $row['reference_id'],
                    (string) $row['module'],
                ]));
                if (! str_contains($haystack, $search)) {
                    return false;
                }
            }

            return true;
        }));

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($filters['per_page'] ?? 50)));
        $total = count($filtered);
        $offset = ($page - 1) * $perPage;
        $slice = array_slice($filtered, $offset, $perPage);

        return [
            'day' => [
                'id' => $day->id,
                'cashbook_date' => $day->cashbook_date?->toDateString(),
                'status' => $day->status,
            ],
            'opening' => $feed['opening'],
            'transactions' => $slice,
            'totals' => $feed['totals'],
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => (int) max(1, ceil($total / $perPage)),
            ],
        ];
    }

    public function balanceTrend(AccountingDailyCashbook $day): array
    {
        $feed = $this->buildDayFeed($day);

        $intraday = [[
            'label' => 'Opening',
            'time' => $day->day_started_at?->format('H:i:s'),
            'voucher_number' => null,
            'voucher_type' => null,
            'balance' => $feed['opening']['total'],
            'cash' => $feed['opening']['cash_in_hand'],
            'bank' => $feed['opening']['bank_balance'],
            'is_negative' => $feed['opening']['total'] < 0,
        ]];
        foreach ($feed['rows'] as $row) {
            $intraday[] = [
                'label' => $row['voucher_number'],
                'time' => $row['time'],
                'voucher_number' => $row['voucher_number'],
                'voucher_type' => $row['voucher_type'],
                'balance' => $row['running_balance'],
                'cash' => $row['running_cash'],
                'bank' => $row['running_bank'],
                'is_negative' => $row['is_negative'],
            ];
        }

        $closedDays = AccountingDailyCashbook::where('tenant_id', $day->tenant_id)
            ->where('status', AccountingDailyCashbook::STATUS_CLOSED)
            ->orderByDesc('cashbook_date')
            ->limit(30)
            ->get()
            ->sortBy('cashbook_date')
            ->values();

        $dailyTrend = $closedDays->map(fn (AccountingDailyCashbook $d) => [
            'cashbook_date' => $d->cashbook_date?->toDateString(),
            'closing_cash_in_hand' => round((float) $d->closing_cash_in_hand, 2),
            'closing_bank_balance' => round((float) $d->closing_bank_balance, 2),
            'closing_total' => round((float) $d->closing_total, 2),
            'closing_discrepancy_type' => $d->closing_discrepancy_type,
        ])->all();

        return [
            'day' => [
                'id' => $day->id,
                'cashbook_date' => $day->cashbook_date?->toDateString(),
                'status' => $day->status,
            ],
            'opening' => $feed['opening'],
            'intraday' => $intraday,
            'daily_trend' => $dailyTrend,
        ];
    }

    // ── Day end ────────────────────────────────────────────────────

    public function endDay(AccountingDailyCashbook $day, array $data, ?string $userId = null): AccountingDailyCashbook
    {
        if ($day->status !== AccountingDailyCashbook::STATUS_OPEN) {
            $this->fail('status', 'Cashbook day is already closed/locked.');
        }

        $feed = $this->buildDayFeed($day);
        $totals = $feed['totals'];
        $closingCash = $totals['closing_cash_in_hand'];

        $normalizedDenoms = null;
        $denomTotal = null;
        if (array_key_exists('denominations', $data) && $data['denominations'] !== null) {
            if (! is_array($data['denominations'])) {
                $this->fail('denominations', 'Denominations must be an array of value and count pairs.');
            }
            $normalizedDenoms = [];
            $denomTotal = 0.0;
            foreach (array_values($data['denominations']) as $index => $entry) {
                if (! is_array($entry)) {
                    $this->fail("denominations.$index", 'Denomination entry #'.($index + 1).' is invalid.');
                }
                $value = round((float) ($entry['value'] ?? 0), 2);
                $count = (int) ($entry['count'] ?? 0);
                if ($value < 0 || $count < 0) {
                    $this->fail("denominations.$index", 'Denomination value and count cannot be negative.');
                }
                $amount = round($value * $count, 2);
                $denomTotal += $amount;
                $normalizedDenoms[] = ['value' => $value, 'count' => $count, 'amount' => $amount];
            }
            $denomTotal = round($denomTotal, 2);
        }

        $physical = null;
        if (array_key_exists('physical_cash_count', $data) && $data['physical_cash_count'] !== null && $data['physical_cash_count'] !== '') {
            $physical = round((float) $data['physical_cash_count'], 2);
            if ($physical < 0) {
                $this->fail('physical_cash_count', 'Physical cash count cannot be negative.');
            }
        }

        if ($normalizedDenoms !== null) {
            if ($physical !== null && abs($physical - $denomTotal) > 0.01) {
                $this->fail('physical_cash_count', 'Physical cash count must match the total of denominations ('.number_format($denomTotal, 2, '.', '').').');
            }
            $physical = $physical ?? $denomTotal;
        }

        if ($physical === null) {
            $this->fail('physical_cash_count', 'Physical cash count or denomination breakdown is required to end the day.');
        }

        $discrepancy = round($physical - $closingCash, 2);
        if (abs($discrepancy) <= 0.01) {
            $type = AccountingDailyCashbook::DISCREPANCY_MATCHED;
            $discrepancy = 0.0;
        } elseif ($discrepancy < 0) {
            $type = AccountingDailyCashbook::DISCREPANCY_SHORTAGE;
        } else {
            $type = AccountingDailyCashbook::DISCREPANCY_EXCESS;
        }

        $reason = trim((string) ($data['closing_discrepancy_reason'] ?? $data['discrepancy_reason'] ?? ''));
        if ($type !== AccountingDailyCashbook::DISCREPANCY_MATCHED && $reason === '') {
            $this->fail('closing_discrepancy_reason', 'Reason is required for cash '.$type.'.');
        }

        $day->update([
            'total_receipts' => $totals['total_receipts'],
            'total_payments' => $totals['total_payments'],
            'closing_cash_in_hand' => $closingCash,
            'closing_bank_balance' => $totals['closing_bank_balance'],
            'closing_total' => $totals['closing_total'],
            'physical_cash_count' => $physical,
            'closing_discrepancy' => $discrepancy,
            'closing_discrepancy_type' => $type,
            'closing_discrepancy_reason' => $reason !== '' ? $reason : null,
            'denominations' => $normalizedDenoms,
            'status' => AccountingDailyCashbook::STATUS_CLOSED,
            'closed_at' => now(),
            'closed_by' => $userId,
        ]);

        return $day->fresh([
            'openingAdjustmentVoucher:id,voucher_number,voucher_date,status,total_debit',
            'starter:id,name_en,name_bn',
            'closer:id,name_en,name_bn',
        ]);
    }

    // ── Day report (print-ready payload) ───────────────────────────

    public function dayReport(AccountingDailyCashbook $day): array
    {
        $day->loadMissing([
            'tenant',
            'openingAdjustmentVoucher:id,voucher_number,voucher_date,status,total_debit',
            'starter:id,name_en,name_bn',
            'closer:id,name_en,name_bn',
        ]);

        $feed = $this->buildDayFeed($day);

        return [
            'title' => 'Daily Cashbook Report',
            'generated_at' => now()->toDateTimeString(),
            'tenant' => [
                'id' => $day->tenant_id,
                'name' => $day->tenant?->name_en ?? $day->tenant?->name_bn,
            ],
            'day' => [
                'id' => $day->id,
                'cashbook_date' => $day->cashbook_date?->toDateString(),
                'status' => $day->status,
                'opening_source' => $day->opening_source,
                'opening_cash_in_hand' => round((float) $day->opening_cash_in_hand, 2),
                'opening_bank_balance' => round((float) $day->opening_bank_balance, 2),
                'cash_count_opening' => $day->cash_count_opening !== null ? round((float) $day->cash_count_opening, 2) : null,
                'opening_discrepancy' => round((float) $day->opening_discrepancy, 2),
                'opening_discrepancy_reason' => $day->opening_discrepancy_reason,
                'total_receipts' => $feed['totals']['total_receipts'],
                'total_payments' => $feed['totals']['total_payments'],
                'closing_cash_in_hand' => $feed['totals']['closing_cash_in_hand'],
                'closing_bank_balance' => $feed['totals']['closing_bank_balance'],
                'closing_total' => $feed['totals']['closing_total'],
                'physical_cash_count' => $day->physical_cash_count !== null ? round((float) $day->physical_cash_count, 2) : null,
                'closing_discrepancy' => round((float) $day->closing_discrepancy, 2),
                'closing_discrepancy_type' => $day->closing_discrepancy_type,
                'closing_discrepancy_reason' => $day->closing_discrepancy_reason,
                'denominations' => $day->denominations,
                'day_started_at' => $day->day_started_at?->toDateTimeString(),
                'closed_at' => $day->closed_at?->toDateTimeString(),
                'started_by' => $day->starter?->name_en ?? $day->starter?->name_bn,
                'closed_by' => $day->closer?->name_en ?? $day->closer?->name_bn,
            ],
            'opening' => $feed['opening'],
            'transactions' => $feed['rows'],
            'totals' => $feed['totals'],
            'opening_adjustment_voucher' => $day->openingAdjustmentVoucher ? [
                'id' => $day->openingAdjustmentVoucher->id,
                'voucher_number' => $day->openingAdjustmentVoucher->voucher_number,
                'voucher_date' => $day->openingAdjustmentVoucher->voucher_date?->toDateString(),
                'status' => $day->openingAdjustmentVoucher->status,
                'total_debit' => round((float) $day->openingAdjustmentVoucher->total_debit, 2),
            ] : null,
            'signatures' => [
                'prepared_by' => $day->starter?->name_en ?? $day->starter?->name_bn,
                'approved_by' => $day->closer?->name_en ?? $day->closer?->name_bn,
            ],
        ];
    }

    // ── Minimum balance alerts ─────────────────────────────────────

    public function checkMinimumBalance(string $tenantId, ?string $asOf = null): array
    {
        $settings = AccountingCashbookSetting::where('tenant_id', $tenantId)->first();
        if (! $settings) {
            return [
                'enabled' => false,
                'alert_created' => false,
                'below' => false,
                'balance' => null,
                'minimum_balance' => 0.0,
                'date' => $asOf,
            ];
        }

        $minimum = round((float) $settings->minimum_balance, 2);
        $date = $asOf ?: now()->toDateString();

        if (! $settings->alert_enabled) {
            return [
                'enabled' => false,
                'alert_created' => false,
                'below' => false,
                'balance' => null,
                'minimum_balance' => $minimum,
                'date' => $date,
            ];
        }

        $balance = $this->totalLiquidBalanceAsOf($tenantId, $date);
        $below = $balance < ($minimum - 0.00001);
        $created = false;

        if ($below) {
            $existing = AccountingAlert::where('tenant_id', $tenantId)
                ->where('alert_type', 'minimum_balance')
                ->where('is_read', false)
                ->get();
            $already = $existing->contains(fn (AccountingAlert $a) => ($a->context['date'] ?? null) === $date);
            if (! $already) {
                $this->chart->alert(
                    $tenantId,
                    'minimum_balance',
                    'Total cash and bank balance ('.number_format($balance, 2, '.', '').') is below the minimum balance ('.number_format($minimum, 2, '.', '').') on '.$date.'.',
                    AccountingAlert::SEVERITY_WARNING,
                    [
                        'date' => $date,
                        'balance' => $balance,
                        'minimum_balance' => $minimum,
                    ]
                );
                $created = true;
            }
        }

        return [
            'enabled' => true,
            'alert_created' => $created,
            'below' => $below,
            'balance' => $balance,
            'minimum_balance' => $minimum,
            'date' => $date,
        ];
    }

    public function safeCheckMinimumBalance(string $tenantId, ?string $asOf = null): void
    {
        try {
            $this->checkMinimumBalance($tenantId, $asOf);
        } catch (\Throwable $e) {
            Log::warning('Cashbook minimum balance check failed', [
                'tenant_id' => $tenantId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function checkMinimumBalanceAlerts(?string $tenantId = null): array
    {
        $query = AccountingCashbookSetting::where('alert_enabled', true);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }
        $settings = $query->get();

        $alerts = 0;
        $below = 0;
        foreach ($settings as $setting) {
            $result = $this->checkMinimumBalance($setting->tenant_id, now()->toDateString());
            if ($result['below']) {
                $below++;
            }
            if ($result['alert_created']) {
                $alerts++;
            }
        }

        return [
            'tenants_checked' => $settings->count(),
            'alerts_created' => $alerts,
            'below_minimum' => $below,
        ];
    }
}
