<?php

namespace App\Services\Fee;

use App\Models\BillItem;
use App\Models\FeeNotification;
use App\Models\FeePayment;
use App\Models\FeeSetting;
use App\Models\PaymentAllocation;
use App\Models\Student;
use App\Models\StudentFeeBill;
use App\Models\Tenant;
use App\Services\Accounting\AccountingLedgerService;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        protected BlockService $blocks,
        protected NotificationEngine $notifications,
        protected AccountingLedgerService $ledger
    ) {
    }

    /**
     * Counter cash / manual payment (Accountant Counter থেকে Payment).
     *
     * @param  array<int, string>|null  $billIds
     * @param  array<int, array{bill_id: string, amount: float}>|null  $manualAllocations
     */
    public function collectCounterPayment(
        string $tenantId,
        string $studentId,
        float $amount,
        string $method,
        string $userId,
        ?array $billIds = null,
        ?array $manualAllocations = null,
        ?float $cashTendered = null,
        ?string $notes = null
    ): FeePayment {
        $settings = $this->settings($tenantId);

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Payment amount must be greater than zero.']);
        }

        if (! $settings->allow_partial_payment && $amount < $this->totalDue($tenantId, $studentId, $billIds)) {
            throw ValidationException::withMessages(['amount' => 'Partial payment is not allowed. Full due payment required.']);
        }

        if ($amount < (float) $settings->min_payment_amount) {
            throw ValidationException::withMessages(['amount' => 'Minimum payment amount is '.$settings->min_payment_amount.'.']);
        }

        $payment = DB::transaction(function () use ($tenantId, $studentId, $amount, $method, $userId, $billIds, $manualAllocations, $cashTendered, $notes, $settings) {
            $allocations = $this->resolveAllocations($tenantId, $studentId, $amount, $settings, $billIds, $manualAllocations);

            $payment = FeePayment::create([
                'tenant_id' => $tenantId,
                'receipt_number' => $this->nextReceiptNumber($tenantId),
                'student_id' => $studentId,
                'amount' => $amount,
                'payment_method' => $method,
                'payment_channel' => FeePayment::CHANNEL_COUNTER,
                'status' => FeePayment::STATUS_CONFIRMED,
                'received_by' => $userId,
                'paid_at' => now(),
                'change_given' => $method === FeePayment::METHOD_CASH && $cashTendered ? max($cashTendered - $amount, 0) : 0,
                'notes' => $notes,
                'created_by' => $userId,
            ]);

            $this->applyAllocation($payment, $allocations);

            // SMS receipt notification (Payment সম্পন্ন হলে সাথে সাথে SMS)
            $this->recordReceiptNotification($payment);

            return $payment;
        });

        $payment = $payment->fresh(['allocations.bill', 'student']);
        $this->notifyPaymentReceived($payment);
        $this->ledger->safeRecordFeePayment($payment);

        return $payment;
    }

    /**
     * Record an online payment (bKash / Nagad / Card) — starts as pending until gateway confirms.
     */
    public function recordOnlinePayment(
        string $tenantId,
        string $studentId,
        float $amount,
        string $method,
        string $userId,
        ?string $transactionId = null,
        ?array $billIds = null,
        ?string $gatewayReference = null
    ): FeePayment {
        if (! in_array($method, [FeePayment::METHOD_BKASH, FeePayment::METHOD_NAGAD, FeePayment::METHOD_CARD])) {
            throw ValidationException::withMessages(['payment_method' => 'Invalid online payment method.']);
        }

        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Payment amount must be greater than zero.']);
        }

        $settings = $this->settings($tenantId);

        return DB::transaction(function () use ($tenantId, $studentId, $amount, $method, $userId, $transactionId, $billIds, $gatewayReference, $settings) {
            $allocations = $this->resolveAllocations($tenantId, $studentId, $amount, $settings, $billIds, null);

            $payment = FeePayment::create([
                'tenant_id' => $tenantId,
                'receipt_number' => $this->nextReceiptNumber($tenantId),
                'student_id' => $studentId,
                'amount' => $amount,
                'payment_method' => $method,
                'payment_channel' => FeePayment::CHANNEL_ONLINE,
                'transaction_id' => $transactionId,
                'gateway_reference' => $gatewayReference,
                'status' => FeePayment::STATUS_PENDING,
                'received_by' => $userId,
                'created_by' => $userId,
            ]);

            // Allocations kept in pending state — applied only on confirmation
            foreach ($allocations as $allocation) {
                PaymentAllocation::create([
                    'tenant_id' => $tenantId,
                    'payment_id' => $payment->id,
                    'bill_id' => $allocation['bill_id'],
                    'bill_item_id' => $allocation['bill_item_id'] ?? null,
                    'amount' => $allocation['amount'],
                    'created_by' => $userId,
                ]);
            }

            return $payment->fresh(['allocations.bill', 'student']);
        });
    }

    /**
     * Confirm a pending online payment (gateway success / OTP verified) — applies to bills.
     */
    public function confirmOnlinePayment(FeePayment $payment, string $userId): FeePayment
    {
        if ($payment->status !== FeePayment::STATUS_PENDING) {
            throw ValidationException::withMessages(['payment' => 'Only pending payments can be confirmed.']);
        }

        DB::transaction(function () use ($payment, $userId) {
            $payment->update([
                'status' => FeePayment::STATUS_CONFIRMED,
                'paid_at' => now(),
                'verified_at' => now(),
            ]);

            $this->applyToBills($payment);
            $this->recordReceiptNotification($payment);
        });

        $payment = $payment->fresh(['allocations.bill', 'student']);
        $this->notifyPaymentReceived($payment);
        $this->ledger->safeRecordFeePayment($payment);

        return $payment;
    }

    /**
     * Mark an online payment as failed (Failed Payment Retry করা যাবে — retry creates a new payment).
     */
    public function failOnlinePayment(FeePayment $payment): FeePayment
    {
        if ($payment->status !== FeePayment::STATUS_PENDING) {
            throw ValidationException::withMessages(['payment' => 'Only pending payments can be marked failed.']);
        }

        DB::transaction(function () use ($payment) {
            $payment->update(['status' => FeePayment::STATUS_FAILED]);
            $payment->allocations()->delete();
        });

        return $payment->fresh();
    }

    /**
     * Bank transfer: admin manual verification (Admin Verify করবে → Payment Confirmed).
     */
    public function verifyBankTransfer(FeePayment $payment, string $userId): FeePayment
    {
        if ($payment->status !== FeePayment::STATUS_PENDING) {
            throw ValidationException::withMessages(['payment' => 'Only pending payments can be verified.']);
        }

        DB::transaction(function () use ($payment, $userId) {
            $payment->update([
                'status' => FeePayment::STATUS_CONFIRMED,
                'bank_verified_by' => $userId,
                'verified_at' => now(),
                'paid_at' => now(),
            ]);

            $this->applyToBills($payment);
            $this->recordReceiptNotification($payment);
        });

        $payment = $payment->fresh(['allocations.bill', 'student']);
        $this->notifyPaymentReceived($payment);
        $this->ledger->safeRecordFeePayment($payment);

        return $payment;
    }

    /**
     * Cancel a payment with mandatory reason — reverses all bill updates.
     */
    public function cancelPayment(FeePayment $payment, string $reason, string $userId): FeePayment
    {
        if ($payment->status === FeePayment::STATUS_CANCELLED) {
            throw ValidationException::withMessages(['payment' => 'Payment is already cancelled.']);
        }

        DB::transaction(function () use ($payment, $reason, $userId) {
            // Reverse allocations on confirmed payments
            if ($payment->status === FeePayment::STATUS_CONFIRMED) {
                foreach ($payment->allocations as $allocation) {
                    $bill = $allocation->bill;

                    if (! $bill || $bill->status === StudentFeeBill::STATUS_CANCELLED) {
                        continue;
                    }

                    $bill->paid_amount = round(max((float) $bill->paid_amount - (float) $allocation->amount, 0), 2);
                    $bill->due_amount = round((float) $bill->total_amount - $bill->paid_amount, 2);
                    $bill->status = $bill->paid_amount >= $bill->total_amount && $bill->total_amount > 0
                        ? StudentFeeBill::STATUS_PAID
                        : ($bill->paid_amount > 0 ? StudentFeeBill::STATUS_PARTIALLY_PAID : StudentFeeBill::STATUS_ISSUED);
                    $bill->save();

                    // Reverse item-level paid amounts (FIFO within the bill)
                    $remaining = (float) $allocation->amount;

                    foreach ($bill->items()->orderBy('created_at')->get() as $item) {
                        if ($remaining <= 0) {
                            break;
                        }

                        $paidOnItem = (float) $item->paid_amount;

                        if ($paidOnItem > 0) {
                            $take = min($paidOnItem, $remaining);
                            $item->paid_amount = round($paidOnItem - $take, 2);
                            $item->save();
                            $remaining -= $take;
                        }
                    }
                }

                // Re-evaluate blocks after reversal
                $this->blocks->evaluateForStudent($payment->student);
            }

            $payment->update([
                'status' => FeePayment::STATUS_CANCELLED,
                'cancel_reason' => $reason,
                'cancelled_by' => $userId,
                'cancelled_at' => now(),
            ]);
        });

        $payment = $payment->fresh(['allocations.bill', 'student']);
        $this->ledger->safeReverseFeePayment($payment, $reason, $userId);

        return $payment;
    }

    /**
     * Issue a duplicate receipt (কারণসহ).
     */
    public function issueDuplicateReceipt(FeePayment $payment, string $reason, string $userId): FeePayment
    {
        if ($payment->status !== FeePayment::STATUS_CONFIRMED) {
            throw ValidationException::withMessages(['payment' => 'Duplicate receipt can only be issued for confirmed payments.']);
        }

        $payment->update([
            'duplicate_reason' => $reason,
            'duplicate_issued_at' => now(),
        ]);

        return $payment->fresh(['allocations.bill', 'student']);
    }

    /**
     * Structured receipt data per requirements (school info, breakdown, QR, signature, formats).
     */
    public function buildReceipt(FeePayment $payment): array
    {
        $tenant = Tenant::find($payment->tenant_id);
        $student = $payment->student;
        $academic = $student?->currentAcademic;

        $bills = $payment->allocations->map(function ($allocation) {
            $bill = $allocation->bill;

            return [
                'bill_number' => $bill->bill_number,
                'bill_month' => $bill->bill_month,
                'bill_year' => $bill->bill_year,
                'allocated_amount' => (float) $allocation->amount,
                'bill_due_before' => round((float) $bill->due_amount + (float) $allocation->amount, 2),
                'items' => $bill->items->map(fn ($item) => [
                    'description' => $item->description,
                    'amount' => (float) $item->amount,
                    'discount' => (float) $item->discount_amount,
                    'fine' => (float) $item->fine_amount,
                    'paid' => (float) $item->paid_amount,
                ]),
            ];
        });

        $totalDueAfter = StudentFeeBill::where('student_id', $payment->student_id)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->sum('due_amount');

        return [
            'receipt_number' => $payment->receipt_number,
            'payment_date' => optional($payment->paid_at ?? $payment->created_at)->format('d-m-Y H:i'),
            'school' => [
                'name' => $tenant?->name_en,
                'name_bn' => $tenant?->name_bn,
                'logo_url' => $tenant?->logo_url,
            ],
            'student' => [
                'name' => $student?->name_en,
                'name_bn' => $student?->name_bn,
                'student_id' => $student?->student_id,
                'class' => $academic?->schoolClass?->class_name,
                'section' => $academic?->schoolSection?->section_name,
            ],
            'payment' => [
                'amount' => (float) $payment->amount,
                'method' => $payment->payment_method,
                'channel' => $payment->payment_channel,
                'transaction_id' => $payment->transaction_id,
                'received_by' => $payment->received_by,
                'change_given' => (float) $payment->change_given,
            ],
            'bills' => $bills,
            'totals' => [
                'paid' => (float) $payment->amount,
                'remaining_balance' => round((float) $totalDueAfter, 2),
            ],
            'qr_verify_token' => $payment->receipt_number, // QR code content for verification
            'digital_signature' => hash('sha256', $payment->id.$payment->receipt_number.$payment->amount),
            'available_formats' => ['a4_full', 'half_page', 'thermal_58mm', 'thermal_80mm', 'email_html', 'sms_short'],
            'sms_text' => $this->smsReceiptText($payment, $tenant),
        ];
    }

    /**
     * SMS receipt (সংক্ষিপ্ত) per requirements template.
     */
    public function smsReceiptText(FeePayment $payment, ?Tenant $tenant = null): string
    {
        $tenant ??= Tenant::find($payment->tenant_id);
        $student = $payment->student;

        $monthNames = [1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'May', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug', 9 => 'Sep', 10 => 'Oct', 11 => 'Nov', 12 => 'Dec'];
        $lastBill = $payment->allocations->first()?->bill;

        return ($tenant?->name_bn ?? $tenant?->name_en ?? 'School')."\n"
            ."প্রাপ্তি স্বীকার\n"
            .'শিক্ষার্থী: '.($student?->name_bn ?? $student?->name_en ?? '')."\n"
            .'মাস: '.($lastBill ? ($monthNames[$lastBill->bill_month].'/'.$lastBill->bill_year) : '')."\n"
            .'পরিশোধিত: ৳'.number_format((float) $payment->amount, 2)."\n"
            .'Receipt: '.$payment->receipt_number."\n"
            .'তারিখ: '.optional($payment->paid_at ?? $payment->created_at)->format('d-m-Y')."\n"
            .'ধন্যবাদ।';
    }

    /**
     * Resolve payment allocation across bills (FIFO / LIFO / Manual).
     *
     * @param  array<int, string>|null  $billIds
     * @param  array<int, array{bill_id: string, amount: float}>|null  $manualAllocations
     * @return array<int, array{bill_id: string, amount: float, bill_item_id?: ?string}>
     */
    protected function resolveAllocations(string $tenantId, string $studentId, float $amount, FeeSetting $settings, ?array $billIds, ?array $manualAllocations): array
    {
        $bills = StudentFeeBill::where('tenant_id', $tenantId)
            ->where('student_id', $studentId)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->when($billIds, fn ($q) => $q->whereIn('id', $billIds))
            ->orderBy('bill_year')
            ->orderBy('bill_month')
            ->get();

        $ordered = $settings->allocation_method === FeeSetting::ALLOCATION_LIFO
            ? $bills->sortByDesc(fn ($b) => $b->bill_year * 100 + $b->bill_month)->values()
            : $bills->values(); // FIFO default: oldest bill first

        $allocations = [];

        if ($settings->allocation_method === FeeSetting::ALLOCATION_MANUAL) {
            if (empty($manualAllocations)) {
                throw ValidationException::withMessages(['allocations' => 'Manual allocation requires explicit bill-wise allocation.']);
            }

            $remaining = $amount;

            foreach ($manualAllocations as $manual) {
                $bill = $bills->firstWhere('id', $manual['bill_id']);

                if (! $bill) {
                    throw ValidationException::withMessages(['allocations' => 'Invalid bill in manual allocation.']);
                }

                $alloc = min((float) $manual['amount'], (float) $bill->due_amount, $remaining);

                if ($alloc <= 0) {
                    continue;
                }

                $allocations[] = ['bill_id' => $bill->id, 'amount' => $alloc];
                $remaining -= $alloc;
            }

            if (round($remaining, 2) > 0 && count($allocations) > 0) {
                // distribute remainder using FIFO
                foreach ($ordered as $bill) {
                    if ($remaining <= 0) {
                        break;
                    }

                    $alloc = min((float) $bill->due_amount, $remaining);

                    // Skip bills already fully allocated above
                    $already = collect($allocations)->where('bill_id', $bill->id)->sum('amount');

                    if ($already >= (float) $bill->due_amount) {
                        continue;
                    }

                    $alloc = min($alloc, (float) $bill->due_amount - $already);

                    if ($alloc <= 0) {
                        continue;
                    }

                    $allocations[] = ['bill_id' => $bill->id, 'amount' => $alloc];
                    $remaining -= $alloc;
                }
            }
        } else {
            $remaining = $amount;

            foreach ($ordered as $bill) {
                if ($remaining <= 0) {
                    break;
                }

                $alloc = min((float) $bill->due_amount, $remaining);

                if ($alloc <= 0) {
                    continue;
                }

                $allocations[] = ['bill_id' => $bill->id, 'amount' => $alloc];
                $remaining -= $alloc;
            }
        }

        $allocatedTotal = round(collect($allocations)->sum('amount'), 2);

        if ($allocatedTotal < round($amount, 2)) {
            // No unpaid bills left — this is overpayment (tracked as credit, Module 7 refund handles it)
            if ($bills->isEmpty()) {
                throw ValidationException::withMessages(['student' => 'No unpaid bills found for this student. Use refund/credit flow for overpayment.']);
            }
        }

        return $allocations;
    }

    /**
     * Persist allocations and update bill statuses (confirmed payments).
     *
     * @param  array<int, array{bill_id: string, amount: float, bill_item_id?: ?string}>  $allocations
     */
    protected function applyAllocation(FeePayment $payment, array $allocations): void
    {
        foreach ($allocations as $allocation) {
            PaymentAllocation::create([
                'tenant_id' => $payment->tenant_id,
                'payment_id' => $payment->id,
                'bill_id' => $allocation['bill_id'],
                'bill_item_id' => $allocation['bill_item_id'] ?? null,
                'amount' => $allocation['amount'],
                'created_by' => $payment->received_by,
            ]);
        }

        $this->applyToBills($payment);
    }

    /**
     * Apply existing allocations to bills (used for confirm/verify flows).
     */
    protected function applyToBills(FeePayment $payment): void
    {
        $settings = $this->settings($payment->tenant_id);

        foreach ($payment->allocations as $allocation) {
            $bill = $allocation->bill;

            if (! $bill) {
                continue;
            }

            $bill->paid_amount = round((float) $bill->paid_amount + (float) $allocation->amount, 2);
            $bill->due_amount = round(max((float) $bill->total_amount - $bill->paid_amount, 0), 2);
            $bill->status = $bill->due_amount <= 0
                ? StudentFeeBill::STATUS_PAID
                : StudentFeeBill::STATUS_PARTIALLY_PAID;
            $bill->save();

            // Item-level FIFO application
            $remaining = (float) $allocation->amount;

            foreach ($bill->items()->orderBy('created_at')->get() as $item) {
                if ($remaining <= 0) {
                    break;
                }

                $itemNet = (float) $item->amount - (float) $item->discount_amount - (float) $item->paid_amount;

                if ($itemNet > 0) {
                    $take = min($itemNet, $remaining);
                    $item->paid_amount = round((float) $item->paid_amount + $take, 2);
                    $item->save();
                    $remaining -= $take;
                }
            }

            // Payment হলে Automatically Unblock (unless partial-unblock disabled)
            if ($bill->status === StudentFeeBill::STATUS_PAID
                || ($settings->partial_payment_unblocks && $bill->status === StudentFeeBill::STATUS_PARTIALLY_PAID)) {
                $this->blocks->unblockIfCleared($bill->student);
            }
        }
    }

    /**
     * Central Notification Hub — 'fee.payment.received' event (Payment Confirmed → Parent)।
     * Transaction commit হওয়ার পরে call হয় (rollback হলে queued SMS যাবে না)।
     */
    protected function notifyPaymentReceived(FeePayment $payment): void
    {
        $tenant = Tenant::find($payment->tenant_id);

        $this->notifications->trigger($payment->tenant_id, 'fee.payment.received', [
            'student_name' => $payment->student?->name_bn ?? $payment->student?->name_en,
            'amount' => number_format((float) $payment->amount, 2),
            'receipt_no' => $payment->receipt_number,
            'school_name' => $tenant?->name_bn ?? $tenant?->name_en,
        ], [
            'student_ids' => [$payment->student_id],
        ]);
    }

    protected function recordReceiptNotification(FeePayment $payment): void
    {
        FeeNotification::create([
            'tenant_id' => $payment->tenant_id,
            'student_id' => $payment->student_id,
            'payment_id' => $payment->id,
            'notification_type' => FeeNotification::TYPE_PAYMENT_RECEIPT,
            'channel' => FeeNotification::CHANNEL_SMS,
            'content' => $this->smsReceiptText($payment),
            'status' => FeeNotification::STATUS_QUEUED,
        ]);
    }

    protected function nextReceiptNumber(string $tenantId): string
    {
        $prefix = 'RCPT-'.now()->format('Ym').'-';
        $last = FeePayment::where('tenant_id', $tenantId)
            ->where('receipt_number', 'like', $prefix.'%')
            ->orderByDesc('receipt_number')
            ->value('receipt_number');

        $seq = $last ? ((int) substr($last, -4)) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    protected function totalDue(string $tenantId, string $studentId, ?array $billIds = null): float
    {
        return (float) StudentFeeBill::where('tenant_id', $tenantId)
            ->where('student_id', $studentId)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->when($billIds, fn ($q) => $q->whereIn('id', $billIds))
            ->sum('due_amount');
    }

    protected function settings(string $tenantId): FeeSetting
    {
        return FeeSetting::firstOrCreate(['tenant_id' => $tenantId]);
    }
}
