<?php

namespace App\Services\Fee;

use App\Models\BillItem;
use App\Models\FeeNotification;
use App\Models\FineWaiver;
use App\Models\LateFineSetting;
use App\Models\StudentFeeBill;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class LateFineService
{
    /**
     * Real-time current fine for a bill (without saving) — Parent Dashboard এ Current Fine দেখাবে.
     */
    public function currentFine(StudentFeeBill $bill, ?LateFineSetting $settings = null): float
    {
        $settings ??= $this->getSettings($bill->tenant_id);

        return round($this->calculate($bill, $settings), 2);
    }

    /**
     * Recalculate and persist fine for a single bill (Fine প্রতিদিন Bill এ Update হবে).
     */
    public function applyToBill(StudentFeeBill $bill, ?LateFineSetting $settings = null): float
    {
        $settings ??= $this->getSettings($bill->tenant_id);

        $previousFine = (float) $bill->fine_amount;
        $fine = round($this->calculate($bill, $settings), 2);

        if (abs($fine - $previousFine) < 0.001) {
            return $previousFine;
        }

        DB::transaction(function () use ($bill, $fine) {
            $bill->fine_amount = $fine;
            $bill->total_amount = round((float) $bill->subtotal - (float) $bill->discount_amount + (float) $bill->carry_forward_amount + $fine, 2);
            $bill->due_amount = round(max((float) $bill->total_amount - (float) $bill->paid_amount, 0), 2);
            $bill->save();

            // Keep a single fine item on the bill, updated daily
            $fineItem = $bill->items()->where('item_type', BillItem::TYPE_FINE)->first();

            if ($fineItem) {
                $fineItem->amount = $fine;
                $fineItem->save();
            } else {
                BillItem::create([
                    'tenant_id' => $bill->tenant_id,
                    'bill_id' => $bill->id,
                    'description' => 'Late fine',
                    'item_type' => BillItem::TYPE_FINE,
                    'amount' => $fine,
                ]);
            }
        });

        return $fine;
    }

    /**
     * Recalculate fines for all overdue bills of a month (or all months).
     *
     * @return array{updated: int, total_fine: float}
     */
    public function recalculateForTenant(string $tenantId, ?int $year = null, ?int $month = null): array
    {
        $settings = $this->getSettings($tenantId);

        $query = StudentFeeBill::where('tenant_id', $tenantId)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID]);

        if ($year !== null) {
            $query->where('bill_year', $year);
        }

        if ($month !== null) {
            $query->where('bill_month', $month);
        }

        $updated = 0;
        $totalFine = 0.0;

        foreach ($query->get() as $bill) {
            $fine = $this->applyToBill($bill, $settings);
            $totalFine += $fine;

            if ($fine > 0) {
                $updated++;
            }
        }

        return ['updated' => $updated, 'total_fine' => round($totalFine, 2)];
    }

    /**
     * Fine calculation core: due-date based, grace period, weekend/holiday rules, caps.
     */
    protected function calculate(StudentFeeBill $bill, LateFineSetting $settings): float
    {
        if (in_array($bill->status, [StudentFeeBill::STATUS_PAID, StudentFeeBill::STATUS_CANCELLED])) {
            return 0.0;
        }

        $today = Carbon::today();
        $dueDate = Carbon::parse($bill->due_date);

        if ($today->lte($dueDate)) {
            return 0.0;
        }

        // Fine base: unpaid amount (excluding existing fine so fine doesn't compound on fine)
        $unpaid = (float) $bill->subtotal - (float) $bill->discount_amount + (float) $bill->carry_forward_amount - (float) $bill->paid_amount;

        if ($settings->applies_to === LateFineSetting::APPLIES_TUITION_ONLY) {
            $tuitionNet = $bill->items()
                ->whereHas('feeHead', fn ($q) => $q->where('head_type', 'tuition'))
                ->where('item_type', BillItem::TYPE_FEE)
                ->selectRaw('COALESCE(SUM(amount - discount_amount - paid_amount), 0) as net')
                ->value('net') ?? 0;
            $unpaid = min((float) $tuitionNet, $unpaid);
        }

        if ($unpaid <= 0) {
            return 0.0;
        }

        // Days past due (excluding grace period)
        $pastDays = $dueDate->diffInDays($today);
        $fineDays = $pastDays - (int) $settings->grace_period_days;

        if ($fineDays <= 0) {
            return 0.0;
        }

        // Weekend/Holiday exclusion
        if (! $settings->count_weekends) {
            $fineDays = $this->countNonWeekendDays($dueDate, $today, (int) $settings->grace_period_days);
        }

        // Fine by calculation type
        $fine = match ($settings->calc_type) {
            LateFineSetting::CALC_FIXED_DAILY => $fineDays * (float) $settings->daily_rate,
            LateFineSetting::CALC_PERCENTAGE_DAILY => $fineDays * ($unpaid * ((float) $settings->daily_percentage / 100)),
            LateFineSetting::CALC_SLAB_BASED => $this->slabFine((array) ($settings->slabs ?? []), $fineDays),
            default => 0.0,
        };

        // Waived fine amount (Fine Waive কারণসহ)
        $waived = (float) FineWaiver::where('bill_id', $bill->id)->sum('amount');
        $fine = max($fine - $waived, 0);

        // Maximum fine cap
        if ($settings->cap_type === LateFineSetting::CAP_FIXED) {
            $fine = min($fine, (float) $settings->cap_value);
        } elseif ($settings->cap_type === LateFineSetting::CAP_PERCENTAGE) {
            $fine = min($fine, $unpaid * ((float) $settings->cap_value / 100));
        }

        if ($settings->cap_type !== LateFineSetting::CAP_NONE && $fine >= $this->capLimit($settings, $unpaid) && $settings->notify_on_cap) {
            $this->recordCapNotification($bill);
        }

        return round($fine, 2);
    }

    protected function slabFine(array $slabs, int $fineDays): float
    {
        // Slabs: [{from_day, to_day, amount}] — যেমন ১-৭ দিন: ৳50, ৮-১৫: ৳100, ১৫+: ৳200
        $fine = 0.0;

        foreach ($slabs as $slab) {
            $from = (int) ($slab['from_day'] ?? 1);
            $to = isset($slab['to_day']) && $slab['to_day'] !== null ? (int) $slab['to_day'] : PHP_INT_MAX;
            $rate = (float) ($slab['amount'] ?? 0);

            $applicableDays = max(min($fineDays, $to) - $from + 1, 0);

            if ($applicableDays > 0 && $fineDays >= $from) {
                $fine += $applicableDays * $rate;
            }
        }

        return $fine;
    }

    protected function countNonWeekendDays(Carbon $dueDate, Carbon $today, int $graceDays): int
    {
        $days = 0;
        $cursor = $dueDate->copy();

        while ($cursor->lt($today)) {
            $cursor->addDay();
            $graceDays--;

            if ($graceDays >= 0) {
                continue; // still inside grace period
            }

            if (! $cursor->isWeekend()) {
                $days++;
            }
        }

        return $days;
    }

    /**
     * Waive fine on a bill: full / partial / date-range. Reason is mandatory.
     */
    public function waive(StudentFeeBill $bill, string $waiveType, ?float $amount, ?string $fromDate, ?string $toDate, string $reason, string $userId, bool $isBulk = false): FineWaiver
    {
        $current = (float) $bill->fine_amount;

        $waiveAmount = match ($waiveType) {
            FineWaiver::TYPE_FULL => $current,
            FineWaiver::TYPE_PARTIAL => min((float) $amount, $current),
            FineWaiver::TYPE_DATE_RANGE => $this->dateRangeFine($bill, $fromDate, $toDate),
            default => 0.0,
        };

        return DB::transaction(function () use ($bill, $waiveType, $waiveAmount, $fromDate, $toDate, $reason, $userId, $isBulk, $current) {
            $waiver = FineWaiver::create([
                'tenant_id' => $bill->tenant_id,
                'student_id' => $bill->student_id,
                'bill_id' => $bill->id,
                'waive_type' => $waiveType,
                'amount' => round($waiveAmount, 2),
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'reason' => $reason,
                'approved_by' => $userId,
                'is_bulk' => $isBulk,
                'created_by' => $userId,
            ]);

            $newFine = max($current - $waiveAmount, 0);

            $bill->fine_amount = $newFine;
            $bill->total_amount = round((float) $bill->subtotal - (float) $bill->discount_amount + (float) $bill->carry_forward_amount + $newFine, 2);
            $bill->due_amount = round(max((float) $bill->total_amount - (float) $bill->paid_amount, 0), 2);
            $bill->save();

            $fineItem = $bill->items()->where('item_type', BillItem::TYPE_FINE)->first();

            if ($fineItem) {
                $fineItem->amount = $newFine;
                $fineItem->save();
            }

            return $waiver;
        });
    }

    /**
     * Fine attributable to a date range (for date-range waiver).
     */
    protected function dateRangeFine(StudentFeeBill $bill, ?string $fromDate, ?string $toDate): float
    {
        $settings = $this->getSettings($bill->tenant_id);
        $from = $fromDate ? Carbon::parse($fromDate) : Carbon::parse($bill->due_date)->addDay();
        $to = $toDate ? Carbon::parse($toDate) : Carbon::today();

        if ($to->lt($from)) {
            return 0.0;
        }

        $days = $from->diffInDays($to) + 1;

        $unpaid = (float) $bill->subtotal - (float) $bill->discount_amount - (float) $bill->paid_amount;

        return match ($settings->calc_type) {
            LateFineSetting::CALC_FIXED_DAILY => round($days * (float) $settings->daily_rate, 2),
            LateFineSetting::CALC_PERCENTAGE_DAILY => round($days * ($unpaid * ((float) $settings->daily_percentage / 100)), 2),
            LateFineSetting::CALC_SLAB_BASED => round($this->slabFine((array) ($settings->slabs ?? []), $days), 2),
            default => 0.0,
        };
    }

    /**
     * Bulk waive fines for multiple bills (Natural Disaster এর মতো পরিস্থিতিতে).
     */
    public function bulkWaive(string $tenantId, array $billIds, string $reason, string $userId): array
    {
        $waived = [];

        $bills = StudentFeeBill::where('tenant_id', $tenantId)
            ->whereIn('id', $billIds)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->get();

        foreach ($bills as $bill) {
            if ((float) $bill->fine_amount > 0) {
                $this->waive($bill, FineWaiver::TYPE_FULL, null, null, null, $reason, $userId, isBulk: true);
                $waived[] = $bill->bill_number;
            }
        }

        return $waived;
    }

    protected function capLimit(LateFineSetting $settings, float $unpaid): float
    {
        if ($settings->cap_type === LateFineSetting::CAP_FIXED) {
            return (float) $settings->cap_value;
        }

        if ($settings->cap_type === LateFineSetting::CAP_PERCENTAGE) {
            return $unpaid * ((float) $settings->cap_value / 100);
        }

        return PHP_FLOAT_MAX;
    }

    protected function recordCapNotification(StudentFeeBill $bill): void
    {
        $exists = FeeNotification::where('bill_id', $bill->id)
            ->where('notification_type', FeeNotification::TYPE_FINE_CAP)
            ->whereDate('created_at', Carbon::today())
            ->exists();

        if (! $exists) {
            FeeNotification::create([
                'tenant_id' => $bill->tenant_id,
                'student_id' => $bill->student_id,
                'bill_id' => $bill->id,
                'notification_type' => FeeNotification::TYPE_FINE_CAP,
                'channel' => FeeNotification::CHANNEL_SMS,
                'content' => 'Maximum late fine limit reached for bill '.$bill->bill_number.'.',
                'status' => FeeNotification::STATUS_QUEUED,
            ]);
        }
    }

    public function getSettings(string $tenantId): LateFineSetting
    {
        return LateFineSetting::firstOrCreate(['tenant_id' => $tenantId]);
    }
}
