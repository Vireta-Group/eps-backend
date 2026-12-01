<?php

namespace App\Services\Fee;

use App\Models\BillItem;
use App\Models\FeeBlock;
use App\Models\FeeNotification;
use App\Models\FeeSetting;
use App\Models\Student;
use App\Models\StudentFeeBill;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class BlockService
{
    /**
     * Evaluate all block rules for a student and sync block records.
     * Rules: Result Block (months overdue + min due), Admit Card Block (exam fee heads),
     * Report Card Block (months overdue).
     */
    public function evaluateForStudent(Student $student): Collection
    {
        $settings = FeeSetting::firstOrCreate(['tenant_id' => $student->tenant_id]);

        $openBills = StudentFeeBill::where('student_id', $student->id)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->with('items.feeHead')
            ->get();

        $totalDue = (float) $openBills->sum('due_amount');

        $oldestOverdue = $openBills
            ->filter(fn ($b) => Carbon::parse($b->due_date)->lt(Carbon::today()))
            ->sortBy(fn ($b) => $b->bill_year * 100 + $b->bill_month)
            ->first();

        $overdueMonths = 0;

        if ($oldestOverdue) {
            $overdueMonths = max(Carbon::create($oldestOverdue->bill_year, $oldestOverdue->bill_month, 1)->diffInMonths(Carbon::today()), 0);
        }

        // ── Result Block ──
        $resultBlocked = $oldestOverdue !== null
            && $overdueMonths >= (int) $settings->result_block_months
            && $totalDue >= (float) $settings->result_block_min_due;

        // ── Admit Card Block: exam fee heads unpaid (Exam Fee বকেয়া + নির্ধারিত মাসের Tuition বকেয়া) ──
        $blockHeads = (array) ($settings->admit_card_block_heads ?? []);
        $admitCardBlocked = false;

        if (! empty($blockHeads)) {
            $admitCardBlocked = $openBills->contains(function ($bill) use ($blockHeads) {
                return $bill->items->contains(function (BillItem $item) use ($blockHeads) {
                    return $item->item_type === BillItem::TYPE_FEE
                        && $item->fee_head_id !== null
                        && in_array($item->fee_head_id, $blockHeads)
                        && ((float) $item->amount - (float) $item->discount_amount - (float) $item->paid_amount) > 0;
                });
            });
        }

        // ── Report Card Block ──
        $reportCardBlocked = $oldestOverdue !== null
            && $overdueMonths >= (int) $settings->report_card_block_months;

        $rules = [
            [FeeBlock::TYPE_RESULT, $resultBlocked],
            [FeeBlock::TYPE_ADMIT_CARD, $admitCardBlocked],
            [FeeBlock::TYPE_REPORT_CARD, $reportCardBlocked],
        ];

        $blocks = collect();

        foreach ($rules as [$type, $shouldBlock]) {
            $block = FeeBlock::where('student_id', $student->id)
                ->where('block_type', $type)
                ->first();

            if ($shouldBlock) {
                if (! $block) {
                    $block = FeeBlock::create([
                        'tenant_id' => $student->tenant_id,
                        'student_id' => $student->id,
                        'block_type' => $type,
                        'due_amount' => $totalDue,
                        'overdue_months' => $overdueMonths,
                        'status' => FeeBlock::STATUS_ACTIVE,
                        'reason' => 'Outstanding fees: ৳'.number_format($totalDue, 2).' ('.$overdueMonths.' month(s) overdue).',
                    ]);

                    $this->recordBlockNotification($block, $student);
                } else {
                    $block->update([
                        'due_amount' => $totalDue,
                        'overdue_months' => $overdueMonths,
                        'status' => $block->status === FeeBlock::STATUS_REMOVED ? FeeBlock::STATUS_ACTIVE : $block->status,
                    ]);
                }
            } elseif ($block && $block->status === FeeBlock::STATUS_ACTIVE) {
                // Condition no longer met → remove block (Payment হলে Automatically Unblock)
                $block->update(['status' => FeeBlock::STATUS_REMOVED]);
            }

            if ($block) {
                $blocks->push($block->fresh());
            }
        }

        return $blocks;
    }

    /**
     * Unblock a student when their dues are cleared.
     */
    public function unblockIfCleared(Student $student): void
    {
        $totalDue = StudentFeeBill::where('student_id', $student->id)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->sum('due_amount');

        if ((float) $totalDue <= 0) {
            FeeBlock::where('student_id', $student->id)
                ->where('status', FeeBlock::STATUS_ACTIVE)
                ->update(['status' => FeeBlock::STATUS_REMOVED]);

            return;
        }

        // Partial clearing may still lift admit-card blocks (specific heads paid)
        $this->evaluateForStudent($student);
    }

    /**
     * Admin override a block with mandatory reason, validity days and scope.
     */
    public function override(FeeBlock $block, string $reason, int $validDays, string $scope, string $userId): FeeBlock
    {
        $block->update([
            'status' => FeeBlock::STATUS_OVERRIDDEN,
            'override_reason' => $reason,
            'override_by' => $userId,
            'override_expires_at' => now()->addDays($validDays),
            'override_scope' => $scope,
        ]);

        return $block->fresh();
    }

    /**
     * Check whether a specific block applies to a student right now (used by Result / Admit Card modules).
     */
    public function isBlocked(string $studentId, string $blockType): bool
    {
        $block = FeeBlock::where('student_id', $studentId)
            ->where('block_type', $blockType)
            ->whereIn('status', [FeeBlock::STATUS_ACTIVE, FeeBlock::STATUS_OVERRIDDEN])
            ->first();

        return $block ? $block->isEffectivelyBlocked() : false;
    }

    protected function recordBlockNotification(FeeBlock $block, Student $student): void
    {
        FeeNotification::create([
            'tenant_id' => $block->tenant_id,
            'student_id' => $block->student_id,
            'notification_type' => FeeNotification::TYPE_BLOCK,
            'channel' => FeeNotification::CHANNEL_SMS,
            'content' => 'Due to outstanding fees ('.number_format((float) $block->due_amount, 2).' BDT), '.$block->block_type.' is blocked for '.($student->name_en ?? 'student').'. Please pay to unblock.',
            'status' => FeeNotification::STATUS_QUEUED,
        ]);
    }
}
