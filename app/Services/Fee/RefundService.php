<?php

namespace App\Services\Fee;

use App\Models\BillItem;
use App\Models\FeeHead;
use App\Models\FeeNotification;
use App\Models\FeePayment;
use App\Models\FeeRefund;
use App\Models\Student;
use App\Models\StudentFeeBill;
use App\Services\Accounting\AccountingLedgerService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RefundService
{
    public function __construct(protected AccountingLedgerService $ledger)
    {
    }

    /**
     * TC refund calculation (TC Issue হলে Refund Calculation):
     * advance fee for remaining days + refundable heads − outstanding − fines − damage − penalty.
     *
     * @param  array<int, array{reason: string, amount: float}>  $extraDeductions  Damage charges, penalties etc.
     */
    public function calculateTcRefund(Student $student, array $extraDeductions = [], bool $noticePeriodGiven = true): array
    {
        $today = Carbon::today();

        // 1) Advance fee refund for current month (remaining days not charged)
        $currentBill = StudentFeeBill::where('student_id', $student->id)
            ->where('bill_year', $today->year)
            ->where('bill_month', $today->month)
            ->where('status', '!=', StudentFeeBill::STATUS_CANCELLED)
            ->first();

        $advance = 0.0;

        if ($currentBill) {
            $daysInMonth = $today->daysInMonth;
            $remainingDays = $daysInMonth - $today->day;
            $monthlyItems = $currentBill->items()->where('item_type', BillItem::TYPE_FEE)->get();
            $monthlyNet = (float) $monthlyItems->sum(fn ($i) => $i->amount - $i->discount_amount - $i->paid_amount + $i->paid_amount); // total charged
            $advance = round($monthlyNet / max($daysInMonth, 1) * $remainingDays, 2);
        }

        // 2) Security deposit + other refundable heads paid but not yet refunded
        $refundablePaid = (float) FeePayment::where('student_id', $student->id)
            ->where('status', FeePayment::STATUS_CONFIRMED)
            ->whereHas('allocations.bill.items.feeHead', fn ($q) => $q->where('is_refundable', true))
            ->sum('amount');

        $alreadyRefunded = (float) FeeRefund::where('student_id', $student->id)
            ->whereIn('status', [FeeRefund::STATUS_REQUESTED, FeeRefund::STATUS_APPROVED, FeeRefund::STATUS_PAID])
            ->sum('net_amount');

        // 3) Outstanding fees (Outstanding Fee deduction)
        $outstanding = (float) StudentFeeBill::where('student_id', $student->id)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->sum('due_amount');

        $deductions = [];

        if ($outstanding > 0) {
            $deductions[] = ['reason' => 'Outstanding fees', 'amount' => $outstanding];
        }

        foreach ($extraDeductions as $d) {
            if ((float) ($d['amount'] ?? 0) > 0) {
                $deductions[] = ['reason' => $d['reason'] ?? 'Deduction', 'amount' => (float) $d['amount']];
            }
        }

        // Notice period penalty
        $penalty = $noticePeriodGiven ? 0.0 : round($advance * 0.5, 2);
        if ($penalty > 0) {
            $deductions[] = ['reason' => 'Notice period not given — penalty', 'amount' => $penalty];
        }

        $gross = round($advance + max($refundablePaid - $alreadyRefunded, 0), 2);
        $deductionTotal = round(collect($deductions)->sum('amount'), 2);
        $net = round(max($gross - $deductionTotal, 0), 2);

        return [
            'gross_amount' => $gross,
            'advance_fee_refund' => $advance,
            'refundable_fees_paid' => round(max($refundablePaid - $alreadyRefunded, 0), 2),
            'deductions' => $deductions,
            'net_amount' => $net,
        ];
    }

    /**
     * Overpayment credit: total confirmed payments − total billed.
     */
    public function calculateOverpayment(Student $student): float
    {
        $billed = (float) StudentFeeBill::where('student_id', $student->id)
            ->where('status', '!=', StudentFeeBill::STATUS_CANCELLED)
            ->sum('total_amount');

        $paid = (float) FeePayment::where('student_id', $student->id)
            ->where('status', FeePayment::STATUS_CONFIRMED)
            ->sum('amount');

        return round(max($paid - $billed, 0), 2);
    }

    /**
     * Security deposit ledger for a student (paid, refunded, balance).
     */
    public function securityDepositLedger(Student $student): array
    {
        $paid = (float) FeePayment::where('student_id', $student->id)
            ->where('status', FeePayment::STATUS_CONFIRMED)
            ->whereHas('allocations.bill.items.feeHead', fn ($q) => $q->where('head_type', FeeHead::TYPE_ADMISSION)->where('is_refundable', true))
            ->sum('amount');

        $refunded = (float) FeeRefund::where('student_id', $student->id)
            ->where('refund_type', FeeRefund::TYPE_SECURITY_DEPOSIT)
            ->whereIn('status', [FeeRefund::STATUS_REQUESTED, FeeRefund::STATUS_APPROVED, FeeRefund::STATUS_PAID])
            ->sum('net_amount');

        return [
            'deposit_paid' => $paid,
            'deposit_refunded' => $refunded,
            'balance' => round(max($paid - $refunded, 0), 2),
        ];
    }

    /**
     * Create a refund request (TC / overpayment / security deposit).
     */
    public function createRefund(
        Student $student,
        string $refundType,
        array $calculation,
        string $requestedBy,
        ?string $reason = null
    ): FeeRefund {
        return DB::transaction(function () use ($student, $refundType, $calculation, $requestedBy, $reason) {
            return FeeRefund::create([
                'tenant_id' => $student->tenant_id,
                'refund_number' => $this->nextRefundNumber($student->tenant_id),
                'student_id' => $student->id,
                'refund_type' => $refundType,
                'gross_amount' => $calculation['gross_amount'],
                'deductions' => $calculation['deductions'] ?? [],
                'net_amount' => $calculation['net_amount'],
                'reason' => $reason,
                'status' => FeeRefund::STATUS_REQUESTED,
                'requested_by' => $requestedBy,
                'calculated_by' => $requestedBy,
                'created_by' => $requestedBy,
            ]);
        });
    }

    /**
     * Approve a refund (Admin Approve; Principal for large amounts handled by role permissions).
     */
    public function approve(FeeRefund $refund, string $userId): FeeRefund
    {
        if ($refund->status !== FeeRefund::STATUS_REQUESTED) {
            throw ValidationException::withMessages(['refund' => 'Only requested refunds can be approved.']);
        }

        $refund->update([
            'status' => FeeRefund::STATUS_APPROVED,
            'approved_by' => $userId,
            'approved_at' => now(),
        ]);

        return $refund->fresh();
    }

    /**
     * Reject a refund with mandatory reason.
     */
    public function reject(FeeRefund $refund, string $reason, string $userId): FeeRefund
    {
        if ($refund->status !== FeeRefund::STATUS_REQUESTED) {
            throw ValidationException::withMessages(['refund' => 'Only requested refunds can be rejected.']);
        }

        $refund->update([
            'status' => FeeRefund::STATUS_REJECTED,
            'rejected_reason' => $reason,
            'approved_by' => $userId,
        ]);

        return $refund->fresh();
    }

    /**
     * Pay an approved refund (Cash / Bank / bKash / Nagad) and generate receipt number.
     */
    public function pay(FeeRefund $refund, string $paymentMethod, ?string $paymentReference, string $userId): FeeRefund
    {
        if ($refund->status !== FeeRefund::STATUS_APPROVED) {
            throw ValidationException::withMessages(['refund' => 'Only approved refunds can be paid.']);
        }

        DB::transaction(function () use ($refund, $paymentMethod, $paymentReference, $userId) {
            $refund->update([
                'status' => FeeRefund::STATUS_PAID,
                'payment_method' => $paymentMethod,
                'payment_reference' => $paymentReference,
                'paid_at' => now(),
                'paid_by' => $userId,
                'receipt_number' => $this->nextReceiptNumber($refund->tenant_id),
            ]);

            // Parent refund notification
            FeeNotification::create([
                'tenant_id' => $refund->tenant_id,
                'student_id' => $refund->student_id,
                'notification_type' => 'refund_paid',
                'channel' => FeeNotification::CHANNEL_SMS,
                'content' => 'Refund of ৳'.number_format((float) $refund->net_amount, 2).' ('.$refund->refund_number.') has been paid via '.$paymentMethod.'.',
                'status' => FeeNotification::STATUS_QUEUED,
            ]);
        });

        $refund = $refund->fresh();
        $this->ledger->safeRecordFeeRefund($refund);

        return $refund;
    }

    protected function nextRefundNumber(string $tenantId): string
    {
        $prefix = 'REF-'.now()->format('Ym').'-';
        $last = FeeRefund::where('tenant_id', $tenantId)
            ->where('refund_number', 'like', $prefix.'%')
            ->orderByDesc('refund_number')
            ->value('refund_number');

        $seq = $last ? ((int) substr($last, -4)) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    protected function nextReceiptNumber(string $tenantId): string
    {
        $prefix = 'RREF-'.now()->format('Ym').'-';
        $last = FeeRefund::where('tenant_id', $tenantId)
            ->where('receipt_number', 'like', $prefix.'%')
            ->orderByDesc('receipt_number')
            ->value('receipt_number');

        $seq = $last ? ((int) substr($last, -4)) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
