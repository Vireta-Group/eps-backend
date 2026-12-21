<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\AccountingAlert;
use App\Models\AccountingDailyCashbook;
use App\Models\AccountingMonthClosing;
use App\Models\AccountingSalaryExpense;
use App\Models\AccountingVoucher;
use App\Models\AccountingVoucherEntry;
use App\Models\AccountingYearClosing;
use App\Models\AccountMapping;
use App\Models\CanteenPosSale;
use App\Models\CanteenPosSalePayment;
use App\Models\CanteenVendorRentInvoice;
use App\Models\CanteenVendorRevenueShare;
use App\Models\DriverPayslip;
use App\Models\Employee;
use App\Models\FeePayment;
use App\Models\FeeRefund;
use App\Models\HostelDepositRefund;
use App\Models\HostelSecurityDeposit;
use App\Models\PayrollProcess;
use App\Models\Teacher;
use App\Models\TeacherPayslip;
use App\Models\TransportCharterTrip;
use App\Models\TransportRentInvoice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AccountingLedgerService
{
    public function __construct(protected AccountingChartService $chart)
    {
    }

    // ── Mapping / Account resolution ────────────────────────────────

    public function resolveAccount(string $tenantId, string $mappingKey, ?string $expectedGroup = null): Account
    {
        $this->chart->ensureDefaults($tenantId);

        $definitions = $this->chart->defaultMappings();
        $definition = $definitions[$mappingKey] ?? null;
        $expectedGroup = $expectedGroup ?? ($definition['group'] ?? null);

        $mapping = AccountMapping::where('tenant_id', $tenantId)
            ->where('mapping_key', $mappingKey)
            ->with('account')
            ->first();

        if ($mapping && $mapping->account) {
            $account = $mapping->account;
            if ($account->tenant_id !== $tenantId) {
                $this->alertMappingIssue($tenantId, 'mapping_invalid', "Mapping '{$mappingKey}' points to an account outside the tenant.", [
                    'mapping_key' => $mappingKey,
                    'account_id' => $account->id,
                ]);
            } elseif ($account->status !== Account::STATUS_ACTIVE) {
                $this->alertMappingIssue($tenantId, 'mapping_invalid', "Mapping '{$mappingKey}' points to inactive account {$account->code} - {$account->name_en}.", [
                    'mapping_key' => $mappingKey,
                    'account_id' => $account->id,
                ]);
            } elseif ($expectedGroup && $account->account_group !== $expectedGroup) {
                $this->alertMappingIssue($tenantId, 'mapping_invalid', "Mapping '{$mappingKey}' should use a {$expectedGroup} account but points to {$account->account_group} account {$account->name_en}.", [
                    'mapping_key' => $mappingKey,
                    'account_id' => $account->id,
                    'expected_group' => $expectedGroup,
                    'actual_group' => $account->account_group,
                ]);
            } else {
                return $account;
            }
        } else {
            $this->alertMappingIssue($tenantId, 'mapping_missing', "Default account mapping '{$mappingKey}' is missing. Using fallback account.", [
                'mapping_key' => $mappingKey,
            ]);
        }

        // Fallback to the default chart account for this mapping key
        $fallbackCode = $definition['account_code'] ?? null;
        if ($fallbackCode) {
            $fallback = Account::where('tenant_id', $tenantId)->where('code', $fallbackCode)->first();
            if ($fallback
                && $fallback->status === Account::STATUS_ACTIVE
                && (! $expectedGroup || $fallback->account_group === $expectedGroup)) {
                return $fallback;
            }
        }

        throw ValidationException::withMessages([
            'account' => "No active account available for mapping '{$mappingKey}'. Please fix Account Mapping.",
        ]);
    }

    private function alertMappingIssue(string $tenantId, string $type, string $message, array $context = []): void
    {
        $exists = AccountingAlert::where('tenant_id', $tenantId)
            ->where('alert_type', $type)
            ->where('message', $message)
            ->where('is_read', false)
            ->where('created_at', '>=', now()->subHour())
            ->exists();
        if (! $exists) {
            $this->chart->alert($tenantId, $type, $message, AccountingAlert::SEVERITY_WARNING, $context);
        }
    }

    public function depositAccountFor(string $tenantId, ?string $paymentMethod, ?string $channel = null): Account
    {
        $method = strtolower(trim((string) $paymentMethod));
        $key = match ($method) {
            'cash' => 'asset_cash',
            'bkash' => 'asset_mobile_bkash',
            'nagad' => 'asset_mobile_nagad',
            'rocket' => 'asset_mobile_rocket',
            'bank_transfer', 'bank', 'cheque', 'card' => 'asset_bank',
            default => 'asset_cash',
        };

        return $this->resolveAccount($tenantId, $key, 'asset');
    }

    // ── Double-entry voucher engine ─────────────────────────────────

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function postVoucher(array $data): AccountingVoucher
    {
        $tenantId = (string) ($data['tenant_id'] ?? '');
        if ($tenantId === '') {
            throw ValidationException::withMessages(['tenant_id' => 'Tenant is required.']);
        }

        $type = (string) ($data['voucher_type'] ?? AccountingVoucher::TYPE_JOURNAL);
        if (! in_array($type, AccountingVoucher::TYPES, true)) {
            throw ValidationException::withMessages(['voucher_type' => 'Voucher type must be receipt, payment, journal or contra.']);
        }

        $narration = trim((string) ($data['narration'] ?? ''));
        if ($narration === '') {
            throw ValidationException::withMessages(['narration' => 'Voucher narration is mandatory.']);
        }

        $voucherDate = isset($data['voucher_date']) && $data['voucher_date']
            ? Carbon::parse($data['voucher_date'])->toDateString()
            : now()->toDateString();

        $referenceType = $data['reference_type'] ?? null;
        $referenceId = $data['reference_id'] ?? null;
        $referenceAction = $referenceType && $referenceId ? ($data['reference_action'] ?? 'record') : ($data['reference_action'] ?? null);

        // Idempotency: one voucher per (tenant, reference_type, reference_id, reference_action)
        if ($referenceType && $referenceId) {
            $existing = AccountingVoucher::where('tenant_id', $tenantId)
                ->where('reference_type', $referenceType)
                ->where('reference_id', $referenceId)
                ->where('reference_action', $referenceAction)
                ->first();
            if ($existing) {
                return $existing->load(['entries.account']);
            }
        }

        if (! (bool) ($data['bypass_period_lock'] ?? false)) {
            $periodMonth = Carbon::parse($voucherDate)->format('Y-m');
            $monthClosed = AccountingMonthClosing::where('tenant_id', $tenantId)
                ->where('period_month', $periodMonth)
                ->where('status', AccountingMonthClosing::STATUS_CLOSED)
                ->exists();
            if ($monthClosed) {
                throw ValidationException::withMessages([
                    'voucher_date' => "Accounting period {$periodMonth} is closed; no new voucher can be posted for this date.",
                ]);
            }

            $yearClosed = AccountingYearClosing::where('tenant_id', $tenantId)
                ->where('status', AccountingYearClosing::STATUS_CLOSED)
                ->whereDate('period_start', '<=', $voucherDate)
                ->whereDate('period_end', '>=', $voucherDate)
                ->exists();
            if ($yearClosed) {
                throw ValidationException::withMessages([
                    'voucher_date' => "Fiscal year of {$voucherDate} is closed; no new voucher can be posted for this date.",
                ]);
            }
        }

        if (AccountingDailyCashbook::where('tenant_id', $tenantId)
            ->whereDate('cashbook_date', $voucherDate)
            ->where('status', AccountingDailyCashbook::STATUS_CLOSED)
            ->exists()) {
            throw ValidationException::withMessages([
                'voucher_date' => "Cashbook day {$voucherDate} is closed/locked; no new voucher can be posted for this date.",
            ]);
        }

        $rawEntries = $data['entries'] ?? [];
        if (! is_array($rawEntries) || count($rawEntries) < 2) {
            throw ValidationException::withMessages(['entries' => 'At least two voucher entries (debit and credit) are required.']);
        }

        $normalized = [];
        $totalDebit = 0.0;
        $totalCredit = 0.0;
        $accountCache = [];

        foreach (array_values($rawEntries) as $index => $entry) {
            $accountId = $entry['account_id'] ?? null;
            if (! $accountId) {
                throw ValidationException::withMessages(['entries' => 'Entry #'.($index + 1).' is missing account_id.']);
            }
            if (! isset($accountCache[$accountId])) {
                $accountCache[$accountId] = Account::where('tenant_id', $tenantId)->where('id', $accountId)->first();
            }
            $account = $accountCache[$accountId];
            if (! $account) {
                throw ValidationException::withMessages(['entries' => 'Entry #'.($index + 1).' account not found.']);
            }
            if ($account->status !== Account::STATUS_ACTIVE) {
                throw ValidationException::withMessages([
                    'entries' => "Account {$account->code} - {$account->name_en} is inactive; new transactions are not allowed.",
                ]);
            }

            $debit = round((float) ($entry['debit'] ?? 0), 2);
            $credit = round((float) ($entry['credit'] ?? 0), 2);

            if ($debit < 0 || $credit < 0) {
                throw ValidationException::withMessages(['entries' => 'Debit and credit amounts cannot be negative.']);
            }
            if ($debit == 0.0 && $credit == 0.0) {
                throw ValidationException::withMessages(['entries' => 'Zero amount entry is not allowed.']);
            }
            if ($debit > 0 && $credit > 0) {
                throw ValidationException::withMessages(['entries' => 'Each entry can have either debit or credit, not both.']);
            }

            $description = isset($entry['description']) ? trim((string) $entry['description']) : '';
            $normalized[] = [
                'account_id' => $account->id,
                'debit' => $debit,
                'credit' => $credit,
                'description' => $description !== '' ? mb_substr($description, 0, 255) : null,
            ];
            $totalDebit += $debit;
            $totalCredit += $credit;
        }

        $totalDebit = round($totalDebit, 2);
        $totalCredit = round($totalCredit, 2);

        if ($totalDebit <= 0) {
            throw ValidationException::withMessages(['entries' => 'Voucher total must be greater than zero.']);
        }
        if (abs($totalDebit - $totalCredit) > 0.001) {
            throw ValidationException::withMessages([
                'entries' => "Unbalanced voucher: debit total ({$totalDebit}) must equal credit total ({$totalCredit}).",
            ]);
        }

        $voucher = DB::transaction(function () use ($tenantId, $type, $voucherDate, $narration, $data, $referenceType, $referenceId, $referenceAction, $normalized, $totalDebit) {
            $voucher = AccountingVoucher::create([
                'tenant_id' => $tenantId,
                'voucher_number' => $this->nextVoucherNumber($tenantId, $type, $voucherDate),
                'voucher_type' => $type,
                'voucher_date' => $voucherDate,
                'narration' => $narration,
                'module' => $data['module'] ?? null,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'reference_action' => $referenceAction,
                'status' => AccountingVoucher::STATUS_POSTED,
                'total_debit' => $totalDebit,
                'total_credit' => $totalDebit,
                'supporting_document_path' => $data['supporting_document_path'] ?? null,
                'prepared_by' => $data['prepared_by'] ?? $data['created_by'] ?? null,
                'approved_by' => $data['approved_by'] ?? null,
                'approved_at' => ! empty($data['approved_by']) ? now() : null,
                'is_demo' => false,
                'created_by' => $data['created_by'] ?? null,
            ]);

            foreach ($normalized as $line) {
                AccountingVoucherEntry::create([
                    'tenant_id' => $tenantId,
                    'voucher_id' => $voucher->id,
                    'account_id' => $line['account_id'],
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'description' => $line['description'] ?: null,
                ]);
            }

            return $voucher->load(['entries.account']);
        });

        app(AccountingCashbookService::class)->safeCheckMinimumBalance($tenantId, $voucherDate);

        return $voucher;
    }

    public function nextVoucherNumber(string $tenantId, string $type, string $date): string
    {
        $prefix = (AccountingVoucher::TYPE_PREFIXES[$type] ?? 'JV').'-'.Carbon::parse($date)->format('Y').'-';
        $numbers = AccountingVoucher::where('tenant_id', $tenantId)
            ->where('voucher_number', 'like', $prefix.'%')
            ->pluck('voucher_number');

        $max = 0;
        foreach ($numbers as $number) {
            $number = (string) $number;
            $pos = strrpos($number, '-');
            $seq = $pos !== false ? (int) substr($number, $pos + 1) : 0;
            $max = max($max, $seq);
        }

        return $prefix.str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * Reverse a posted voucher with swapped debit/credit entries.
     */
    public function reverseVoucher(AccountingVoucher $voucher, ?string $reason = null, ?string $userId = null, ?string $date = null): AccountingVoucher
    {
        if ($voucher->status === AccountingVoucher::STATUS_REVERSED) {
            throw ValidationException::withMessages(['voucher' => 'Voucher has already been reversed.']);
        }
        if (AccountingVoucher::where('reversal_of_id', $voucher->id)->exists()) {
            throw ValidationException::withMessages(['voucher' => 'Reversal voucher already exists for this voucher.']);
        }

        $voucher->loadMissing('entries');
        if ($voucher->entries->isEmpty()) {
            throw ValidationException::withMessages(['voucher' => 'Voucher has no entries to reverse.']);
        }

        $reversalType = match ($voucher->voucher_type) {
            AccountingVoucher::TYPE_RECEIPT => AccountingVoucher::TYPE_PAYMENT,
            AccountingVoucher::TYPE_PAYMENT => AccountingVoucher::TYPE_RECEIPT,
            default => $voucher->voucher_type,
        };

        $entries = [];
        foreach ($voucher->entries as $entry) {
            $entries[] = [
                'account_id' => $entry->account_id,
                'debit' => (float) $entry->credit,
                'credit' => (float) $entry->debit,
                'description' => 'Reversal: '.($entry->description ?: $voucher->narration),
            ];
        }

        $reversal = $this->postVoucher([
            'tenant_id' => $voucher->tenant_id,
            'voucher_type' => $reversalType,
            'voucher_date' => $date ?: now()->toDateString(),
            'narration' => 'Reversal of '.$voucher->voucher_number.($reason ? ': '.$reason : ''),
            'module' => $voucher->module,
            'reference_type' => 'accounting_voucher',
            'reference_id' => $voucher->id,
            'reference_action' => 'reverse',
            'entries' => $entries,
            'created_by' => $userId,
            'prepared_by' => $userId,
        ]);

        DB::transaction(function () use ($voucher, $reversal) {
            $reversal->update(['reversal_of_id' => $voucher->id]);
            $voucher->update(['status' => AccountingVoucher::STATUS_REVERSED]);
        });

        return $reversal->fresh(['entries.account']);
    }

    public function reverseByReference(
        string $tenantId,
        string $referenceType,
        string $referenceId,
        ?string $referenceAction = null,
        ?string $reason = null,
        ?string $userId = null,
        ?string $date = null
    ): ?AccountingVoucher {
        $query = AccountingVoucher::where('tenant_id', $tenantId)
            ->where('reference_type', $referenceType)
            ->where('reference_id', $referenceId)
            ->where('status', AccountingVoucher::STATUS_POSTED);

        if ($referenceAction !== null) {
            $query->where('reference_action', $referenceAction);
        }

        $voucher = $query->first();
        if (! $voucher) {
            return null;
        }

        return $this->reverseVoucher($voucher, $reason, $userId, $date);
    }

    // ── Safe auto-posting wrappers ──────────────────────────────────

    protected function safeForTenant(string $tenantId, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            Log::error('Accounting auto posting failed', [
                'tenant_id' => $tenantId,
                'error' => $e->getMessage(),
            ]);

            try {
                $this->chart->alert(
                    $tenantId,
                    'auto_posting_failed',
                    'Auto accounting posting failed: '.$e->getMessage(),
                    AccountingAlert::SEVERITY_CRITICAL,
                    ['error' => $e->getMessage()]
                );
            } catch (\Throwable) {
                // never break the calling module flow
            }

            return null;
        }
    }

    // ── Fee hooks ───────────────────────────────────────────────────

    public function safeRecordFeePayment(FeePayment $payment): ?AccountingVoucher
    {
        return $this->safeForTenant($payment->tenant_id, function () use ($payment) {
            $payment->loadMissing(['allocations.billItem.feeHead']);
            if ($payment->status !== FeePayment::STATUS_CONFIRMED) {
                return null;
            }
            $amount = round((float) $payment->amount, 2);
            if ($amount <= 0) {
                return null;
            }

            $debitAccount = $this->depositAccountFor($payment->tenant_id, $payment->payment_method, $payment->payment_channel);

            $credits = [];
            $allocatedTotal = 0.0;

            foreach ($payment->allocations as $allocation) {
                $allocAmount = round((float) $allocation->amount, 2);
                if ($allocAmount <= 0) {
                    continue;
                }
                $head = $allocation->billItem?->feeHead;
                $mappingKey = $this->feeMappingKeyFor($head?->head_type);
                $account = $this->resolveAccount($payment->tenant_id, $mappingKey, 'income');
                if (! isset($credits[$account->id])) {
                    $credits[$account->id] = [
                        'account' => $account,
                        'amount' => 0.0,
                        'description' => $head?->head_name ?? 'Fee income',
                    ];
                }
                $credits[$account->id]['amount'] += $allocAmount;
                $allocatedTotal += $allocAmount;
            }

            $allocatedTotal = round($allocatedTotal, 2);

            // If allocations don't cover exactly the payment amount, book entire amount to default fee income
            if ($credits === [] || abs($allocatedTotal - $amount) > 0.009) {
                $account = $this->resolveAccount($payment->tenant_id, 'fee_payment', 'income');
                $credits = [
                    $account->id => [
                        'account' => $account,
                        'amount' => $amount,
                        'description' => 'Student fee income',
                    ],
                ];
            }

            $entries = [[
                'account_id' => $debitAccount->id,
                'debit' => $amount,
                'credit' => 0,
                'description' => 'Fee payment received ('.$payment->receipt_number.')',
            ]];
            foreach ($credits as $credit) {
                $entries[] = [
                    'account_id' => $credit['account']->id,
                    'debit' => 0,
                    'credit' => round($credit['amount'], 2),
                    'description' => $credit['description'].' ('.$payment->receipt_number.')',
                ];
            }

            return $this->postVoucher([
                'tenant_id' => $payment->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_RECEIPT,
                'voucher_date' => Carbon::parse($payment->paid_at ?? now())->toDateString(),
                'narration' => 'Fee payment received - '.$payment->receipt_number,
                'module' => 'fee',
                'reference_type' => 'fee_payment',
                'reference_id' => $payment->id,
                'reference_action' => 'record',
                'entries' => $entries,
                'created_by' => $payment->received_by ?? $payment->created_by,
                'prepared_by' => $payment->received_by ?? $payment->created_by,
            ]);
        });
    }

    public function feeMappingKeyFor(?string $headType): string
    {
        return match ($headType) {
            'tuition' => 'fee_tuition',
            'exam' => 'fee_exam',
            'admission' => 'fee_admission',
            'transport' => 'fee_transport',
            'library_fine' => 'fee_library_fine',
            'residential' => 'fee_residential',
            'meal' => 'fee_meal',
            'lab' => 'fee_lab',
            'custom' => 'fee_custom',
            default => 'fee_payment',
        };
    }

    public function safeReverseFeePayment(FeePayment $payment, string $reason = 'Payment cancelled', ?string $userId = null): ?AccountingVoucher
    {
        return $this->safeForTenant($payment->tenant_id, function () use ($payment, $reason, $userId) {
            return $this->reverseByReference(
                $payment->tenant_id,
                'fee_payment',
                $payment->id,
                'record',
                $reason,
                $userId ?? $payment->cancelled_by
            );
        });
    }

    public function safeRecordFeeRefund(FeeRefund $refund): ?AccountingVoucher
    {
        return $this->safeForTenant($refund->tenant_id, function () use ($refund) {
            if ($refund->status !== FeeRefund::STATUS_PAID) {
                return null;
            }
            $net = round((float) $refund->net_amount, 2);
            if ($net <= 0) {
                return null;
            }

            $debitAccount = $this->resolveAccount($refund->tenant_id, 'fee_payment', 'income');
            $creditAccount = $this->depositAccountFor($refund->tenant_id, $refund->payment_method);

            $entries = [
                [
                    'account_id' => $debitAccount->id,
                    'debit' => $net,
                    'credit' => 0,
                    'description' => 'Fee refund '.$refund->refund_number,
                ],
                [
                    'account_id' => $creditAccount->id,
                    'debit' => 0,
                    'credit' => $net,
                    'description' => 'Refund paid via '.($refund->payment_method ?? 'cash'),
                ],
            ];

            return $this->postVoucher([
                'tenant_id' => $refund->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_PAYMENT,
                'voucher_date' => Carbon::parse($refund->paid_at ?? now())->toDateString(),
                'narration' => 'Fee refund paid - '.$refund->refund_number,
                'module' => 'fee',
                'reference_type' => 'fee_refund',
                'reference_id' => $refund->id,
                'reference_action' => 'pay',
                'entries' => $entries,
                'created_by' => $refund->paid_by ?? $refund->created_by,
                'prepared_by' => $refund->paid_by ?? $refund->created_by,
            ]);
        });
    }

    // ── Transport hooks ─────────────────────────────────────────────

    public function safeRecordTransportCharterTrip(TransportCharterTrip $charter): ?AccountingVoucher
    {
        return $this->safeForTenant($charter->tenant_id, function () use ($charter) {
            if ($charter->status !== TransportCharterTrip::STATUS_COMPLETED) {
                return null;
            }
            $agreed = round((float) $charter->agreed_amount, 2);
            $balance = round((float) $charter->balance_amount, 2);
            $received = round($agreed - $balance, 2);
            if ($received <= 0) {
                return null;
            }

            $debitAccount = $this->resolveAccount($charter->tenant_id, 'asset_cash', 'asset');
            $creditAccount = $this->resolveAccount($charter->tenant_id, 'transport_charter', 'income');

            $entries = [
                [
                    'account_id' => $debitAccount->id,
                    'debit' => $received,
                    'credit' => 0,
                    'description' => 'Charter trip payment received',
                ],
                [
                    'account_id' => $creditAccount->id,
                    'debit' => 0,
                    'credit' => $received,
                    'description' => 'Charter trip income - '.$charter->charter_code,
                ],
            ];

            return $this->postVoucher([
                'tenant_id' => $charter->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_RECEIPT,
                'voucher_date' => now()->toDateString(),
                'narration' => 'Charter trip income - '.$charter->charter_code,
                'module' => 'transport',
                'reference_type' => 'transport_charter_trip',
                'reference_id' => $charter->id,
                'reference_action' => 'complete',
                'entries' => $entries,
                'created_by' => $charter->created_by,
                'prepared_by' => $charter->created_by,
            ]);
        });
    }

    public function safeRecordTransportRentInvoice(TransportRentInvoice $invoice): ?AccountingVoucher
    {
        return $this->safeForTenant($invoice->tenant_id, function () use ($invoice) {
            $amount = round((float) ($invoice->paid_amount ?: $invoice->amount), 2);
            if ($amount <= 0) {
                return null;
            }

            $debitAccount = $this->depositAccountFor($invoice->tenant_id, $invoice->payment_method);
            $creditAccount = $this->resolveAccount($invoice->tenant_id, 'transport_rent', 'income');

            $entries = [
                [
                    'account_id' => $debitAccount->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => 'Rent invoice payment received',
                ],
                [
                    'account_id' => $creditAccount->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => 'Vehicle rent income - '.$invoice->invoice_number,
                ],
            ];

            return $this->postVoucher([
                'tenant_id' => $invoice->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_RECEIPT,
                'voucher_date' => Carbon::parse($invoice->paid_at ?? now())->toDateString(),
                'narration' => 'Vehicle rent income - '.$invoice->invoice_number,
                'module' => 'transport',
                'reference_type' => 'transport_rent_invoice',
                'reference_id' => $invoice->id,
                'reference_action' => 'pay',
                'entries' => $entries,
                'created_by' => $invoice->created_by,
                'prepared_by' => $invoice->created_by,
            ]);
        });
    }

    // ── Canteen hooks ───────────────────────────────────────────────

    public function safeRecordCanteenSale(CanteenPosSale $sale): ?AccountingVoucher
    {
        return $this->safeForTenant($sale->tenant_id, function () use ($sale) {
            if ($sale->status !== CanteenPosSale::STATUS_COMPLETED) {
                return null;
            }
            $sale->loadMissing('payments');
            /** @var \Illuminate\Support\Collection<int, CanteenPosSalePayment> $payments */
            $payments = $sale->payments;
            $cash = round((float) $payments->where('payment_method', 'cash')->sum('amount'), 2);
            $wallet = round((float) $payments->where('payment_method', 'wallet')->sum('amount'), 2);

            if (($cash + $wallet) <= 0) {
                $wallet = round((float) $sale->wallet_paid, 2);
                $cash = round(max((float) $sale->total_amount - $wallet, 0), 2);
            }

            $total = round($cash + $wallet, 2);
            if ($total <= 0) {
                return null;
            }

            $creditAccount = $this->resolveAccount($sale->tenant_id, 'canteen_sale', 'income');
            $entries = [];
            if ($cash > 0) {
                $cashAccount = $this->resolveAccount($sale->tenant_id, 'asset_cash', 'asset');
                $entries[] = [
                    'account_id' => $cashAccount->id,
                    'debit' => $cash,
                    'credit' => 0,
                    'description' => 'Canteen cash sale ('.$sale->receipt_number.')',
                ];
            }
            if ($wallet > 0) {
                $walletLiability = $this->resolveAccount($sale->tenant_id, 'canteen_wallet_liability', 'liability');
                $entries[] = [
                    'account_id' => $walletLiability->id,
                    'debit' => $wallet,
                    'credit' => 0,
                    'description' => 'Canteen wallet sale ('.$sale->receipt_number.')',
                ];
            }
            $entries[] = [
                'account_id' => $creditAccount->id,
                'debit' => 0,
                'credit' => $total,
                'description' => 'Canteen counter sales ('.$sale->receipt_number.')',
            ];

            return $this->postVoucher([
                'tenant_id' => $sale->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_RECEIPT,
                'voucher_date' => Carbon::parse($sale->created_at ?? now())->toDateString(),
                'narration' => 'Canteen sale - '.$sale->receipt_number,
                'module' => 'canteen',
                'reference_type' => 'canteen_pos_sale',
                'reference_id' => $sale->id,
                'reference_action' => 'record',
                'entries' => $entries,
                'created_by' => $sale->cashier_id ?? $sale->created_by,
                'prepared_by' => $sale->cashier_id ?? $sale->created_by,
            ]);
        });
    }

    public function safeReverseCanteenSale(CanteenPosSale $sale, string $action = 'cancel', ?string $reason = null, ?string $userId = null): ?AccountingVoucher
    {
        return $this->safeForTenant($sale->tenant_id, function () use ($sale, $action, $reason, $userId) {
            return $this->reverseByReference(
                $sale->tenant_id,
                'canteen_pos_sale',
                $sale->id,
                'record',
                $reason ?: 'Canteen sale '.$action.' - '.$sale->receipt_number,
                $userId
            );
        });
    }

    public function safeRecordCanteenVendorRent(CanteenVendorRentInvoice $invoice): ?AccountingVoucher
    {
        return $this->safeForTenant($invoice->tenant_id, function () use ($invoice) {
            $amount = round((float) $invoice->total_amount, 2);
            if ($amount <= 0) {
                return null;
            }

            $debitAccount = $this->depositAccountFor($invoice->tenant_id, $invoice->payment_method);
            $creditAccount = $this->resolveAccount($invoice->tenant_id, 'canteen_vendor_rent', 'income');

            $entries = [
                [
                    'account_id' => $debitAccount->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => 'Canteen vendor rent received',
                ],
                [
                    'account_id' => $creditAccount->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => 'Vendor rent income - '.$invoice->invoice_number,
                ],
            ];

            return $this->postVoucher([
                'tenant_id' => $invoice->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_RECEIPT,
                'voucher_date' => Carbon::parse($invoice->paid_date ?? now())->toDateString(),
                'narration' => 'Canteen vendor rent - '.$invoice->invoice_number,
                'module' => 'canteen',
                'reference_type' => 'canteen_vendor_rent_invoice',
                'reference_id' => $invoice->id,
                'reference_action' => 'pay',
                'entries' => $entries,
                'created_by' => $invoice->created_by,
                'prepared_by' => $invoice->created_by,
            ]);
        });
    }

    public function safeRecordCanteenRevenueShare(CanteenVendorRevenueShare $share): ?AccountingVoucher
    {
        return $this->safeForTenant($share->tenant_id, function () use ($share) {
            $amount = round((float) $share->final_agreed_amount, 2);
            if ($amount <= 0) {
                return null;
            }

            $debitAccount = $this->resolveAccount($share->tenant_id, 'asset_cash', 'asset');
            $creditAccount = $this->resolveAccount($share->tenant_id, 'canteen_revenue_share', 'income');

            $entries = [
                [
                    'account_id' => $debitAccount->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => 'Canteen revenue share receivable recorded as received',
                ],
                [
                    'account_id' => $creditAccount->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => 'Revenue sharing income - '.($share->share_month ?? ''),
                ],
            ];

            return $this->postVoucher([
                'tenant_id' => $share->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_RECEIPT,
                'voucher_date' => Carbon::parse($share->reconciled_at ?? now())->toDateString(),
                'narration' => 'Canteen revenue share reconciled - '.($share->share_month ?? ''),
                'module' => 'canteen',
                'reference_type' => 'canteen_vendor_revenue_share',
                'reference_id' => $share->id,
                'reference_action' => 'reconcile',
                'entries' => $entries,
                'created_by' => $share->created_by,
                'prepared_by' => $share->created_by,
            ]);
        });
    }

    // ── Hostel hooks ────────────────────────────────────────────────

    public function safeRecordHostelDeposit(HostelSecurityDeposit $deposit): ?AccountingVoucher
    {
        return $this->safeForTenant($deposit->tenant_id, function () use ($deposit) {
            if ($deposit->status !== HostelSecurityDeposit::STATUS_PAID) {
                return null;
            }
            $amount = round((float) $deposit->amount, 2);
            if ($amount <= 0) {
                return null;
            }

            $debitAccount = $this->depositAccountFor($deposit->tenant_id, $deposit->payment_method);
            $creditAccount = $this->resolveAccount($deposit->tenant_id, 'hostel_security_deposit', 'liability');

            $entries = [
                [
                    'account_id' => $debitAccount->id,
                    'debit' => $amount,
                    'credit' => 0,
                    'description' => 'Security deposit received',
                ],
                [
                    'account_id' => $creditAccount->id,
                    'debit' => 0,
                    'credit' => $amount,
                    'description' => 'Security deposit liability ('.$deposit->receipt_number.')',
                ],
            ];

            return $this->postVoucher([
                'tenant_id' => $deposit->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_RECEIPT,
                'voucher_date' => Carbon::parse($deposit->paid_at ?? now())->toDateString(),
                'narration' => 'Hostel security deposit received - '.($deposit->receipt_number ?? ''),
                'module' => 'hostel',
                'reference_type' => 'hostel_security_deposit',
                'reference_id' => $deposit->id,
                'reference_action' => 'pay',
                'entries' => $entries,
                'created_by' => $deposit->created_by,
                'prepared_by' => $deposit->created_by,
            ]);
        });
    }

    public function safeRecordHostelDepositRefund(HostelDepositRefund $refund): ?AccountingVoucher
    {
        return $this->safeForTenant($refund->tenant_id, function () use ($refund) {
            if ($refund->status !== HostelDepositRefund::STATUS_PAID) {
                return null;
            }
            $net = round((float) $refund->net_amount, 2);
            $deduction = round((float) $refund->total_deduction, 2);
            $gross = round($net + $deduction, 2);
            if ($gross <= 0) {
                return null;
            }

            $debitAccount = $this->resolveAccount($refund->tenant_id, 'hostel_security_deposit', 'liability');
            $entries = [[
                'account_id' => $debitAccount->id,
                'debit' => $gross,
                'credit' => 0,
                'description' => 'Security deposit settled',
            ]];

            if ($net > 0) {
                $creditAccount = $this->depositAccountFor($refund->tenant_id, $refund->payment_method);
                $entries[] = [
                    'account_id' => $creditAccount->id,
                    'debit' => 0,
                    'credit' => $net,
                    'description' => 'Security deposit refund paid',
                ];
            }
            if ($deduction > 0) {
                $recoveryAccount = $this->resolveAccount($refund->tenant_id, 'hostel_damage_recovery', 'income');
                $entries[] = [
                    'account_id' => $recoveryAccount->id,
                    'debit' => 0,
                    'credit' => $deduction,
                    'description' => 'Damage recovery from security deposit',
                ];
            }

            return $this->postVoucher([
                'tenant_id' => $refund->tenant_id,
                'voucher_type' => AccountingVoucher::TYPE_PAYMENT,
                'voucher_date' => Carbon::parse($refund->paid_at ?? now())->toDateString(),
                'narration' => 'Hostel deposit refund - '.($refund->receipt_number ?? ''),
                'module' => 'hostel',
                'reference_type' => 'hostel_deposit_refund',
                'reference_id' => $refund->id,
                'reference_action' => 'pay',
                'entries' => $entries,
                'created_by' => $refund->paid_by ?? $refund->created_by,
                'prepared_by' => $refund->paid_by ?? $refund->created_by,
            ]);
        });
    }

    // ── Salary hooks (Expense Management — auto salary recording) ───

    public function safeRecordPayrollProcessAccrual(PayrollProcess $process): ?AccountingVoucher
    {
        return $this->safeForTenant($process->tenant_id, function () use ($process) {
            $process->loadMissing('entries');
            $entries = $process->entries;
            if ($entries->isEmpty()) {
                return null;
            }

            $tenantId = $process->tenant_id;
            $expenseDate = Carbon::parse($process->locked_at ?? $process->processed_at ?? now())->toDateString();

            $byStaffType = [];
            $salaryRows = [];
            $totalGross = 0.0;
            $totalPf = 0.0;
            $totalTax = 0.0;
            $totalOther = 0.0;
            $totalNet = 0.0;

            foreach ($entries as $entry) {
                $gross = round((float) $entry->gross_salary, 2);
                if ($gross <= 0) {
                    continue;
                }

                $deductions = is_array($entry->deductions) ? $entry->deductions : [];
                $pf = round((float) ($deductions['PF'] ?? $deductions['PF_CONTRIBUTION'] ?? $deductions['provident_fund'] ?? $deductions['Provident Fund'] ?? 0), 2);
                $pf = round(min(max($pf, 0), $gross), 2);
                $tax = round(max((float) $entry->tax_amount, 0), 2);
                $totalDeductions = round((float) $entry->total_deductions, 2);
                $other = round(max($totalDeductions - $pf - $tax, 0), 2);
                $net = round((float) $entry->net_salary, 2);

                $staffType = $this->resolveSalaryStaffType($tenantId, (string) $entry->staff_type, $entry->staff_id);
                $department = $this->resolveSalaryDepartment($tenantId, (string) $entry->staff_type, $entry->staff_id);

                $byStaffType[$staffType] = round(($byStaffType[$staffType] ?? 0) + max($gross - $pf, 0), 2);
                $totalGross += $gross;
                $totalPf += $pf;
                $totalTax += $tax;
                $totalOther += $other;
                $totalNet += $net;

                $salaryRows[] = [
                    'staff_type' => $staffType,
                    'staff_id' => $entry->staff_id,
                    'department' => $department,
                    'gross_amount' => $gross,
                    'pf_amount' => $pf,
                    'tax_amount' => $tax,
                    'other_deductions' => $other,
                    'net_amount' => $net,
                ];
            }

            $totalGross = round($totalGross, 2);
            $totalPf = round($totalPf, 2);
            $totalTax = round($totalTax, 2);
            $totalOther = round($totalOther, 2);
            $totalNet = round($totalNet, 2);
            if ($totalGross <= 0) {
                return null;
            }

            $this->rebalanceSalaryCredits($totalGross, $totalNet, $totalPf, $totalTax, $totalOther);

            $voucherEntries = [];
            foreach ($byStaffType as $staffType => $amount) {
                if ($amount <= 0) {
                    continue;
                }
                $mappingKey = match ($staffType) {
                    AccountingSalaryExpense::STAFF_PART_TIME => 'salary_part_time',
                    AccountingSalaryExpense::STAFF_CONTRACT => 'salary_contract',
                    AccountingSalaryExpense::STAFF_NON_TEACHING => 'salary_non_teaching',
                    default => 'salary_teaching',
                };
                $account = $this->resolveAccount($tenantId, $mappingKey, 'expense');
                $voucherEntries[] = [
                    'account_id' => $account->id,
                    'debit' => round($amount, 2),
                    'credit' => 0,
                    'description' => 'Salary accrual - '.str_replace('_', ' ', $staffType).' staff',
                ];
            }

            if ($totalPf > 0) {
                $pfExpense = $this->resolveAccount($tenantId, 'pf_contribution_expense', 'expense');
                $voucherEntries[] = [
                    'account_id' => $pfExpense->id,
                    'debit' => $totalPf,
                    'credit' => 0,
                    'description' => 'Employer PF contribution - payroll '.$process->month.'/'.$process->year,
                ];
            }

            $this->appendSalaryCreditEntries(
                $voucherEntries,
                $tenantId,
                $totalNet,
                $totalPf,
                $totalTax,
                $totalOther,
                'payroll '.$process->month.'/'.$process->year
            );

            if (count($voucherEntries) < 2) {
                return null;
            }

            $voucher = $this->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                'voucher_date' => $expenseDate,
                'narration' => 'Salary accrual - payroll '.$process->month.'/'.$process->year,
                'module' => 'payroll',
                'reference_type' => 'payroll_process',
                'reference_id' => $process->id,
                'reference_action' => 'accrue',
                'entries' => $voucherEntries,
                'created_by' => $process->processed_by,
                'prepared_by' => $process->processed_by,
            ]);

            foreach ($salaryRows as $row) {
                AccountingSalaryExpense::updateOrCreate(
                    [
                        'tenant_id' => $tenantId,
                        'source_type' => 'payroll_process',
                        'source_id' => $process->id,
                        'staff_id' => $row['staff_id'],
                    ],
                    $row + [
                        'expense_date' => $expenseDate,
                        'voucher_id' => $voucher->id,
                    ]
                );
            }

            return $voucher;
        });
    }

    public function safeRecordTeacherPayslipPayment(TeacherPayslip $payslip): ?AccountingVoucher
    {
        return $this->safeForTenant($payslip->tenant_id, function () use ($payslip) {
            $tenantId = $payslip->tenant_id;
            $gross = round((float) $payslip->gross_pay, 2);
            if ($gross <= 0) {
                return null;
            }

            $teacher = Teacher::where('tenant_id', $tenantId)->where('id', $payslip->teacher_id)->first();
            $deductions = is_array($payslip->deductions) ? $payslip->deductions : [];
            $pf = round(min(max((float) ($deductions['provident_fund'] ?? 0), 0), $gross), 2);
            $tax = round(max((float) ($deductions['tax'] ?? 0), 0), 2);
            $totalDeductions = round((float) $payslip->total_deductions, 2);
            $other = round(max($totalDeductions - $pf - $tax, 0), 2);
            $net = round((float) $payslip->net_pay, 2);

            $this->rebalanceSalaryCredits($gross, $net, $pf, $tax, $other);

            $staffType = $this->resolveSalaryStaffType($tenantId, 'teacher', $payslip->teacher_id, $teacher?->employment_type);
            $categoryKey = match ($staffType) {
                AccountingSalaryExpense::STAFF_PART_TIME => 'salary_part_time',
                AccountingSalaryExpense::STAFF_CONTRACT => 'salary_contract',
                default => 'salary_teaching',
            };

            $expenseDate = Carbon::parse($payslip->payment_date ?? now())->toDateString();
            $periodLabel = $payslip->month.'/'.$payslip->year;
            $voucherEntries = [];

            $expenseAmount = round($gross - $pf, 2);
            if ($expenseAmount > 0) {
                $expenseAccount = $this->resolveAccount($tenantId, $categoryKey, 'expense');
                $voucherEntries[] = [
                    'account_id' => $expenseAccount->id,
                    'debit' => $expenseAmount,
                    'credit' => 0,
                    'description' => 'Teacher salary - '.$periodLabel,
                ];
            }
            if ($pf > 0) {
                $pfExpense = $this->resolveAccount($tenantId, 'pf_contribution_expense', 'expense');
                $voucherEntries[] = [
                    'account_id' => $pfExpense->id,
                    'debit' => $pf,
                    'credit' => 0,
                    'description' => 'Provident fund contribution - '.$periodLabel,
                ];
            }

            $this->appendSalaryCreditEntries($voucherEntries, $tenantId, $net, $pf, $tax, $other, $periodLabel);

            if (count($voucherEntries) < 2) {
                return null;
            }

            $accrual = $this->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                'voucher_date' => $expenseDate,
                'narration' => 'Teacher salary accrual - '.$periodLabel,
                'module' => 'salary',
                'reference_type' => 'teacher_payslip',
                'reference_id' => $payslip->id,
                'reference_action' => 'accrue',
                'entries' => $voucherEntries,
                'created_by' => $payslip->created_by,
                'prepared_by' => $payslip->created_by,
            ]);

            $paymentVoucher = null;
            if ($net > 0) {
                $salaryPayable = $this->resolveAccount($tenantId, 'salary_payable', 'liability');
                $deposit = $this->depositAccountFor($tenantId, $payslip->payment_method);
                $paymentVoucher = $this->postVoucher([
                    'tenant_id' => $tenantId,
                    'voucher_type' => AccountingVoucher::TYPE_PAYMENT,
                    'voucher_date' => $expenseDate,
                    'narration' => 'Teacher salary payment - '.$periodLabel,
                    'module' => 'salary',
                    'reference_type' => 'teacher_payslip',
                    'reference_id' => $payslip->id,
                    'reference_action' => 'pay',
                    'entries' => [
                        [
                            'account_id' => $salaryPayable->id,
                            'debit' => $net,
                            'credit' => 0,
                            'description' => 'Salary payable settled - '.$periodLabel,
                        ],
                        [
                            'account_id' => $deposit->id,
                            'debit' => 0,
                            'credit' => $net,
                            'description' => 'Salary paid via '.($payslip->payment_method ?: 'cash'),
                        ],
                    ],
                    'created_by' => $payslip->created_by,
                    'prepared_by' => $payslip->created_by,
                ]);
            }

            AccountingSalaryExpense::updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'source_type' => 'teacher_payslip',
                    'source_id' => $payslip->id,
                    'staff_id' => $payslip->teacher_id,
                ],
                [
                    'staff_type' => $staffType,
                    'department' => $teacher?->department,
                    'gross_amount' => $gross,
                    'pf_amount' => $pf,
                    'tax_amount' => $tax,
                    'other_deductions' => $other,
                    'net_amount' => $net,
                    'expense_date' => $expenseDate,
                    'paid_date' => $expenseDate,
                    'voucher_id' => $accrual->id,
                    'payment_voucher_id' => $paymentVoucher?->id,
                ]
            );

            return $paymentVoucher ?? $accrual;
        });
    }

    public function safeRecordDriverPayslipPayment(DriverPayslip $payslip): ?AccountingVoucher
    {
        return $this->safeForTenant($payslip->tenant_id, function () use ($payslip) {
            $tenantId = $payslip->tenant_id;
            $gross = round((float) $payslip->gross_salary, 2);
            if ($gross <= 0) {
                return null;
            }

            $totalDeductions = round((float) $payslip->total_deductions, 2);
            $pf = 0.0;
            $tax = 0.0;
            $other = round(max($totalDeductions, 0), 2);
            $net = round((float) $payslip->net_salary, 2);
            $this->rebalanceSalaryCredits($gross, $net, $pf, $tax, $other);

            $expenseDate = Carbon::parse($payslip->paid_at ?? now())->toDateString();
            $periodLabel = $payslip->payslip_month.'/'.$payslip->payslip_year;
            $voucherEntries = [];

            $expenseAccount = $this->resolveAccount($tenantId, 'salary_non_teaching', 'expense');
            $voucherEntries[] = [
                'account_id' => $expenseAccount->id,
                'debit' => $gross,
                'credit' => 0,
                'description' => 'Driver salary - '.($payslip->payslip_number ?: $periodLabel),
            ];

            $this->appendSalaryCreditEntries($voucherEntries, $tenantId, $net, $pf, $tax, $other, $periodLabel);

            if (count($voucherEntries) < 2) {
                return null;
            }

            $accrual = $this->postVoucher([
                'tenant_id' => $tenantId,
                'voucher_type' => AccountingVoucher::TYPE_JOURNAL,
                'voucher_date' => $expenseDate,
                'narration' => 'Driver salary accrual - '.($payslip->payslip_number ?: $periodLabel),
                'module' => 'transport',
                'reference_type' => 'driver_payslip',
                'reference_id' => $payslip->id,
                'reference_action' => 'accrue',
                'entries' => $voucherEntries,
                'created_by' => $payslip->paid_by ?? $payslip->created_by,
                'prepared_by' => $payslip->paid_by ?? $payslip->created_by,
            ]);

            $paymentVoucher = null;
            if ($net > 0) {
                $salaryPayable = $this->resolveAccount($tenantId, 'salary_payable', 'liability');
                $deposit = $this->depositAccountFor($tenantId, $payslip->payment_method);
                $paymentVoucher = $this->postVoucher([
                    'tenant_id' => $tenantId,
                    'voucher_type' => AccountingVoucher::TYPE_PAYMENT,
                    'voucher_date' => $expenseDate,
                    'narration' => 'Driver salary payment - '.($payslip->payslip_number ?: $periodLabel),
                    'module' => 'transport',
                    'reference_type' => 'driver_payslip',
                    'reference_id' => $payslip->id,
                    'reference_action' => 'pay',
                    'entries' => [
                        [
                            'account_id' => $salaryPayable->id,
                            'debit' => $net,
                            'credit' => 0,
                            'description' => 'Salary payable settled - '.$periodLabel,
                        ],
                        [
                            'account_id' => $deposit->id,
                            'debit' => 0,
                            'credit' => $net,
                            'description' => 'Salary paid via '.($payslip->payment_method ?: 'cash'),
                        ],
                    ],
                    'created_by' => $payslip->paid_by ?? $payslip->created_by,
                    'prepared_by' => $payslip->paid_by ?? $payslip->created_by,
                ]);
            }

            AccountingSalaryExpense::updateOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'source_type' => 'driver_payslip',
                    'source_id' => $payslip->id,
                    'staff_id' => $payslip->driver_id,
                ],
                [
                    'staff_type' => AccountingSalaryExpense::STAFF_NON_TEACHING,
                    'department' => 'Transport',
                    'gross_amount' => $gross,
                    'pf_amount' => $pf,
                    'tax_amount' => $tax,
                    'other_deductions' => $other,
                    'net_amount' => $net,
                    'expense_date' => $expenseDate,
                    'paid_date' => $expenseDate,
                    'voucher_id' => $accrual->id,
                    'payment_voucher_id' => $paymentVoucher?->id,
                ]
            );

            return $paymentVoucher ?? $accrual;
        });
    }

    /**
     * Clip/rebalance salary credit components so their total always equals gross.
     */
    private function rebalanceSalaryCredits(float $gross, float &$net, float &$pf, float &$tax, float &$other): void
    {
        $gross = round(max($gross, 0), 2);
        $pf = round(min(max($pf, 0), $gross), 2);
        $remaining = round($gross - $pf, 2);
        $tax = round(min(max($tax, 0), $remaining), 2);
        $remaining = round($remaining - $tax, 2);
        $other = round(min(max($other, 0), $remaining), 2);
        $remaining = round($remaining - $other, 2);
        $net = round(min(max($net, 0), $remaining), 2);
        $remaining = round($remaining - $net, 2);

        if ($remaining > 0) {
            $other = round($other + $remaining, 2);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $voucherEntries
     */
    private function appendSalaryCreditEntries(
        array &$voucherEntries,
        string $tenantId,
        float $net,
        float $pf,
        float $tax,
        float $other,
        string $periodLabel
    ): void {
        $creditLines = [
            ['key' => 'salary_payable', 'amount' => $net, 'label' => 'Net salary payable'],
            ['key' => 'pf_payable', 'amount' => $pf, 'label' => 'PF payable'],
            ['key' => 'tax_payable', 'amount' => $tax, 'label' => 'Salary tax (TDS) payable'],
            ['key' => 'other_payable', 'amount' => $other, 'label' => 'Other salary deductions payable'],
        ];

        foreach ($creditLines as $line) {
            if ($line['amount'] <= 0) {
                continue;
            }
            $account = $this->resolveAccount($tenantId, $line['key'], 'liability');
            $voucherEntries[] = [
                'account_id' => $account->id,
                'debit' => 0,
                'credit' => round($line['amount'], 2),
                'description' => $line['label'].' - '.$periodLabel,
            ];
        }
    }

    private function resolveSalaryStaffType(string $tenantId, string $staffType, ?string $staffId, ?string $employmentType = null): string
    {
        $employment = strtolower(trim((string) $employmentType));
        if ($employment === '' && $staffId) {
            if ($staffType === 'teacher') {
                $employment = strtolower(trim((string) Teacher::where('tenant_id', $tenantId)->where('id', $staffId)->value('employment_type')));
            } elseif ($staffType === 'employee') {
                $employment = strtolower(trim((string) Employee::where('tenant_id', $tenantId)->where('id', $staffId)->value('employment_type')));
            }
        }

        if (str_contains($employment, 'part')) {
            return AccountingSalaryExpense::STAFF_PART_TIME;
        }
        if (str_contains($employment, 'contract')) {
            return AccountingSalaryExpense::STAFF_CONTRACT;
        }

        return $staffType === 'teacher'
            ? AccountingSalaryExpense::STAFF_TEACHING
            : AccountingSalaryExpense::STAFF_NON_TEACHING;
    }

    private function resolveSalaryDepartment(string $tenantId, string $staffType, ?string $staffId): ?string
    {
        if (! $staffId) {
            return null;
        }

        if ($staffType === 'teacher') {
            $department = Teacher::where('tenant_id', $tenantId)->where('id', $staffId)->value('department');

            return $department !== null && $department !== '' ? (string) $department : null;
        }

        $employee = Employee::with('department:id,name_en')->where('tenant_id', $tenantId)->where('id', $staffId)->first();

        return $employee?->department?->name_en;
    }
}
