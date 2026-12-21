<?php

namespace App\Services\Library;

use App\Models\CanteenWallet;
use App\Models\CanteenWalletTransaction;
use App\Models\Holiday;
use App\Models\LibraryDamageAssessment;
use App\Models\LibraryDamageDispute;
use App\Models\LibraryFine;
use App\Models\LibraryFinePayment;
use App\Models\LibraryFineWaiver;
use App\Models\LibraryIssue;
use App\Models\LibraryLostBook;
use App\Models\LibraryMember;
use App\Models\LibrarySetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LibraryFineService
{
    /** @var array<string, array<int, array{start: Carbon, end: Carbon, recurring: bool}>> */
    private array $holidayCache = [];

    // ── Settings / Dates / Working Days ─────────────────────────

    public function settings(string $tenantId): LibrarySetting
    {
        return LibrarySetting::forTenant($tenantId);
    }

    /**
     * @return array<int, array{start: Carbon, end: Carbon, recurring: bool}>
     */
    private function holidaysForTenant(string $tenantId): array
    {
        if (! isset($this->holidayCache[$tenantId])) {
            $this->holidayCache[$tenantId] = Holiday::where('tenant_id', $tenantId)
                ->get(['start_date', 'end_date', 'is_recurring'])
                ->map(fn ($h) => [
                    'start' => Carbon::parse($h->start_date?->toDateString() ?? $h->start_date)->startOfDay(),
                    'end' => Carbon::parse($h->end_date?->toDateString() ?? $h->start_date)->startOfDay(),
                    'recurring' => (bool) $h->is_recurring,
                ])
                ->all();
        }

        return $this->holidayCache[$tenantId];
    }

    public function isHoliday(string $tenantId, Carbon $date): bool
    {
        $day = $date->copy()->startOfDay();

        foreach ($this->holidaysForTenant($tenantId) as $holiday) {
            if (! $holiday['recurring']) {
                if ($day->betweenIncluded($holiday['start'], $holiday['end'])) {
                    return true;
                }
                continue;
            }

            $year = $day->year;
            $start = Carbon::create($year, $holiday['start']->month, $holiday['start']->day)->startOfDay();
            $end = Carbon::create($year, $holiday['end']->month, $holiday['end']->day)->startOfDay();
            if ($end->lt($start)) {
                $end = $end->copy()->addYear();
            }
            if ($day->betweenIncluded($start, $end)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bangladesh school working week: Sunday–Thursday; Friday/Saturday weekend.
     */
    public function isWorkingDay(string $tenantId, Carbon $date): bool
    {
        $day = $date->copy()->startOfDay();
        if (in_array($day->dayOfWeek, [Carbon::FRIDAY, Carbon::SATURDAY], true)) {
            return false;
        }

        return ! $this->isHoliday($tenantId, $day);
    }

    public function addWorkingDays(string $tenantId, Carbon $start, int $days): Carbon
    {
        $date = $start->copy()->startOfDay();
        $added = 0;
        while ($added < $days) {
            $date->addDay();
            if ($this->isWorkingDay($tenantId, $date)) {
                $added++;
            }
        }

        return $date;
    }

    public function rollForwardToWorkingDay(string $tenantId, Carbon $date): Carbon
    {
        $result = $date->copy()->startOfDay();
        while (! $this->isWorkingDay($tenantId, $result)) {
            $result->addDay();
        }

        return $result;
    }

    public function calculateDueDate(
        string $tenantId,
        Carbon $issueDate,
        int $periodDays,
        ?LibrarySetting $settings = null
    ): Carbon {
        $settings ??= $this->settings($tenantId);
        $periodDays = max(1, $periodDays);
        $base = Carbon::parse($issueDate->toDateString())->startOfDay();

        if (($settings->due_date_calculation ?? 'calendar') === 'working_days') {
            $due = $this->addWorkingDays($tenantId, $base, $periodDays);
        } else {
            $due = $base->copy()->addDays($periodDays);
        }

        if ($settings->extend_due_date_for_holidays) {
            $due = $this->rollForwardToWorkingDay($tenantId, $due);
        }

        return $due->startOfDay();
    }

    public function overdueDays(LibraryIssue $issue, ?Carbon $asOf = null, ?LibrarySetting $settings = null): int
    {
        $settings ??= $this->settings($issue->tenant_id);
        $asOf = ($asOf ? $asOf->copy() : now())->startOfDay();
        $due = Carbon::parse($issue->due_date->toDateString())->startOfDay();

        if ($asOf->lte($due)) {
            return 0;
        }

        if (($settings->fine_calculation_method ?? 'calendar') === 'working_days') {
            $count = 0;
            $cursor = $due->copy()->addDay();
            while ($cursor->lte($asOf)) {
                if ($this->isWorkingDay($issue->tenant_id, $cursor)) {
                    $count++;
                }
                $cursor->addDay();
            }

            return $count;
        }

        return (int) round($due->diffInDays($asOf));
    }

    // ── Overdue Fine Calculation ────────────────────────────────

    private function fineCapAmount(LibraryIssue $issue, ?LibrarySetting $settings = null): ?float
    {
        $settings ??= $this->settings($issue->tenant_id);
        $capType = $settings->fine_cap_type ?? 'fixed';

        if ($capType === 'book_price_percent') {
            $issue->loadMissing('copy');
            $price = (float) ($issue->copy?->purchase_price ?? 0);
            if ($price > 0) {
                $percent = (float) ($settings->fine_book_price_cap_percent ?? 0);

                return $percent > 0 ? round($price * $percent / 100, 2) : null;
            }
        }

        $fixed = (float) ($settings->fine_max_fixed ?? 0);

        return $fixed > 0 ? round($fixed, 2) : null;
    }

    public function calculateOverdueAmount(LibraryIssue $issue, int $days, ?LibrarySetting $settings = null): float
    {
        if ($days <= 0) {
            return 0.0;
        }

        $dailyRate = (float) ($issue->fine_per_day ?? 0);
        $amount = round($days * $dailyRate, 2);
        $cap = $this->fineCapAmount($issue, $settings);
        if ($cap !== null) {
            $amount = min($amount, $cap);
        }

        return round(max(0, $amount), 2);
    }

    /**
     * Create or refresh the running overdue fine for an issue. When
     * $finalize is true the amount is locked (return / lost / special renewal).
     */
    public function syncOverdueFine(
        LibraryIssue $issue,
        ?LibrarySetting $settings = null,
        ?Carbon $asOf = null,
        bool $finalize = false
    ): ?LibraryFine {
        if ($issue->status !== LibraryIssue::STATUS_ISSUED && ! $finalize) {
            return null;
        }

        $settings ??= $this->settings($issue->tenant_id);
        $asOf = ($asOf ? $asOf->copy() : now())->startOfDay();
        $days = $this->overdueDays($issue, $asOf, $settings);
        $amount = $this->calculateOverdueAmount($issue, $days, $settings);

        if ($finalize) {
            $alreadyFinalized = LibraryFine::where('tenant_id', $issue->tenant_id)
                ->where('issue_id', $issue->id)
                ->where('type', LibraryFine::TYPE_OVERDUE)
                ->where('is_finalized', true)
                ->whereDate('last_calculated_on', $asOf->toDateString())
                ->first();
            if ($alreadyFinalized && ! LibraryFine::where('tenant_id', $issue->tenant_id)
                ->where('issue_id', $issue->id)
                ->where('type', LibraryFine::TYPE_OVERDUE)
                ->where('is_finalized', false)
                ->exists()) {
                return $this->recalculateFine($alreadyFinalized);
            }
        }

        $existing = LibraryFine::where('tenant_id', $issue->tenant_id)
            ->where('issue_id', $issue->id)
            ->where('type', LibraryFine::TYPE_OVERDUE)
            ->where('is_finalized', false)
            ->orderByDesc('created_at')
            ->first();

        if (! $existing) {
            if ($amount <= 0) {
                return null;
            }

            $fine = LibraryFine::create([
                'tenant_id' => $issue->tenant_id,
                'fine_number' => $this->generateFineNumber($issue->tenant_id),
                'member_id' => $issue->member_id,
                'issue_id' => $issue->id,
                'book_id' => $issue->book_id,
                'copy_id' => $issue->copy_id,
                'type' => LibraryFine::TYPE_OVERDUE,
                'source_id' => $issue->id,
                'fine_per_day' => $issue->fine_per_day,
                'overdue_days' => $days,
                'fine_date' => $issue->due_date?->toDateString() ?? $asOf->toDateString(),
                'total_amount' => $amount,
                'balance_amount' => $amount,
                'status' => LibraryFine::STATUS_PENDING,
                'is_finalized' => $finalize,
                'last_calculated_on' => $asOf->toDateString(),
            ]);

            return $this->recalculateFine($fine);
        }

        if ($existing->is_finalized) {
            return $existing;
        }

        $hasActivity = LibraryFinePayment::where('fine_id', $existing->id)->exists()
            || LibraryFineWaiver::where('fine_id', $existing->id)->where('status', LibraryFineWaiver::STATUS_APPROVED)->exists();

        if ($amount <= 0 && ! $hasActivity && ! $finalize) {
            $existing->delete();

            return null;
        }

        $existing->update([
            'fine_per_day' => $issue->fine_per_day,
            'overdue_days' => $days,
            'total_amount' => $amount,
            'is_finalized' => $finalize,
            'last_calculated_on' => $asOf->toDateString(),
        ]);

        return $this->recalculateFine($existing->fresh());
    }

    public function outstandingFineTotal(LibraryMember|string $member, ?string $tenantId = null): float
    {
        $memberId = $member instanceof LibraryMember ? $member->id : $member;
        $tenantId ??= $member instanceof LibraryMember ? $member->tenant_id : null;

        $query = LibraryFine::where('member_id', $memberId)
            ->whereIn('status', [LibraryFine::STATUS_PENDING, LibraryFine::STATUS_PARTIAL]);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        return round((float) $query->sum('balance_amount'), 2);
    }

    public function recalculateFine(LibraryFine $fine): LibraryFine
    {
        $total = round((float) $fine->total_amount, 2);
        $paid = round((float) LibraryFinePayment::where('fine_id', $fine->id)->sum('amount'), 2);
        $waivedRaw = round((float) LibraryFineWaiver::where('fine_id', $fine->id)
            ->where('status', LibraryFineWaiver::STATUS_APPROVED)
            ->sum('amount'), 2);

        $waived = min($waivedRaw, max(0, round($total - $paid, 2)));
        $balance = max(0, round($total - $paid - $waived, 2));

        if ($balance > 0.009) {
            $status = ($paid > 0 || $waived > 0) ? LibraryFine::STATUS_PARTIAL : LibraryFine::STATUS_PENDING;
        } elseif ($paid <= 0 && $waived > 0 && $waived >= $total) {
            $status = LibraryFine::STATUS_WAIVED;
        } else {
            $status = LibraryFine::STATUS_PAID;
        }

        $fine->update([
            'total_amount' => $total,
            'waived_amount' => $waived,
            'paid_amount' => $paid,
            'balance_amount' => $balance,
            'status' => $status,
        ]);

        // Settled lost-book fines (payment or full waiver) move the lost record to paid.
        if ($fine->type === LibraryFine::TYPE_LOST && $fine->source_id && $balance <= 0.009) {
            LibraryLostBook::where('tenant_id', $fine->tenant_id)
                ->where('id', $fine->source_id)
                ->where('status', LibraryLostBook::STATUS_PENDING)
                ->update(['status' => LibraryLostBook::STATUS_PAID]);
        }

        return $fine->fresh();
    }

    // ── Fine Creation (Overdue / Damage / Lost) ─────────────────

    public function createDamageFine(LibraryIssue $issue, LibraryDamageAssessment $assessment, float $amount): ?LibraryFine
    {
        $amount = round($amount, 2);
        if ($amount <= 0) {
            return null;
        }

        $fine = LibraryFine::create([
            'tenant_id' => $issue->tenant_id,
            'fine_number' => $this->generateFineNumber($issue->tenant_id),
            'member_id' => $issue->member_id,
            'issue_id' => $issue->id,
            'book_id' => $issue->book_id,
            'copy_id' => $issue->copy_id,
            'type' => LibraryFine::TYPE_DAMAGE,
            'source_id' => $assessment->id,
            'fine_date' => now()->toDateString(),
            'total_amount' => $amount,
            'balance_amount' => $amount,
            'status' => LibraryFine::STATUS_PENDING,
            'is_finalized' => true,
            'notes' => 'Damage assessment: '.$assessment->condition_category,
        ]);

        $assessment->update([
            'fine_amount' => $amount,
            'fine_id' => $fine->id,
        ]);

        return $this->recalculateFine($fine);
    }

    public function createLostFine(LibraryLostBook $lost): LibraryFine
    {
        $amount = round((float) $lost->fine_amount, 2);

        $fine = LibraryFine::create([
            'tenant_id' => $lost->tenant_id,
            'fine_number' => $this->generateFineNumber($lost->tenant_id),
            'member_id' => $lost->member_id,
            'issue_id' => $lost->issue_id,
            'book_id' => $lost->book_id,
            'copy_id' => $lost->copy_id,
            'type' => LibraryFine::TYPE_LOST,
            'source_id' => $lost->id,
            'fine_date' => now()->toDateString(),
            'total_amount' => $amount,
            'balance_amount' => $amount,
            'status' => LibraryFine::STATUS_PENDING,
            'is_finalized' => true,
            'notes' => 'Lost book fine ('.$lost->price_source.' price + processing fee)',
        ]);

        $lost->update(['fine_id' => $fine->id]);

        return $this->recalculateFine($fine);
    }

    // ── Payments ────────────────────────────────────────────────

    public function recordPayment(LibraryFine $fine, array $data, ?string $receivedBy = null): LibraryFinePayment
    {
        $fine = $this->recalculateFine($fine);
        $balance = (float) $fine->balance_amount;

        if ($balance <= 0.009) {
            throw new InvalidArgumentException('This fine has no outstanding balance.');
        }

        $amount = round((float) ($data['amount'] ?? 0), 2);
        if ($amount <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero.');
        }
        if ($amount > $balance + 0.009) {
            throw new InvalidArgumentException('Payment amount exceeds the outstanding balance of '.number_format($balance, 2).'.');
        }

        $method = $data['payment_method'] ?? 'cash';
        if (! in_array($method, LibraryFine::PAYMENT_METHODS, true)) {
            throw new InvalidArgumentException('Invalid payment method.');
        }

        $fine->loadMissing('member');

        return DB::transaction(function () use ($fine, $amount, $method, $data, $receivedBy) {
            $receiptNumber = $this->generateReceiptNumber($fine->tenant_id);
            $walletId = null;

            if ($method === 'wallet') {
                $wallet = $this->resolveMemberWallet($fine->member);
                if (! $wallet) {
                    throw new InvalidArgumentException('No active canteen wallet found for this member.');
                }

                $wallet = CanteenWallet::where('id', $wallet->id)->lockForUpdate()->first();
                if (! $wallet || $wallet->status !== CanteenWallet::STATUS_ACTIVE) {
                    throw new InvalidArgumentException('Member wallet is not active.');
                }
                if (round((float) $wallet->balance, 2) < $amount) {
                    throw new InvalidArgumentException('Insufficient canteen wallet balance.');
                }

                $newBalance = round((float) $wallet->balance - $amount, 2);
                $wallet->update([
                    'balance' => $newBalance,
                    'last_transaction_at' => now(),
                ]);

                CanteenWalletTransaction::create([
                    'tenant_id' => $wallet->tenant_id,
                    'wallet_id' => $wallet->id,
                    'txn_type' => CanteenWalletTransaction::TXN_PURCHASE,
                    'amount' => -$amount,
                    'balance_after' => $newBalance,
                    'payment_method' => 'wallet',
                    'reference_no' => $receiptNumber,
                    'performed_by' => $receivedBy,
                    'note' => 'Library fine payment '.$fine->fine_number,
                ]);
                $walletId = $wallet->id;
            }

            $payment = LibraryFinePayment::create([
                'tenant_id' => $fine->tenant_id,
                'fine_id' => $fine->id,
                'member_id' => $fine->member_id,
                'receipt_number' => $receiptNumber,
                'amount' => $amount,
                'payment_method' => $method,
                'reference_no' => $data['reference_no'] ?? null,
                'paid_at' => ! empty($data['paid_at']) ? Carbon::parse($data['paid_at']) : now(),
                'received_by' => $receivedBy,
                'notes' => $data['notes'] ?? ($walletId ? 'Paid via wallet '.$walletId : null),
            ]);

            $freshFine = $this->recalculateFine($fine->fresh());

            $this->syncMemberPrivilege($fine->member()->firstOrFail());

            return $payment->fresh();
        });
    }

    private function resolveMemberWallet(LibraryMember $member): ?CanteenWallet
    {
        $userIds = [];
        if ($member->user_id) {
            $userIds[] = $member->user_id;
        }
        if ($member->student_id) {
            $resolved = User::where('tenant_id', $member->tenant_id)
                ->where('profile_id', $member->student_id)
                ->value('id');
            if ($resolved) {
                $userIds[] = $resolved;
            }
        }

        if (! $member->student_id && $userIds === []) {
            return null;
        }

        return CanteenWallet::where('tenant_id', $member->tenant_id)
            ->where('status', CanteenWallet::STATUS_ACTIVE)
            ->where(function ($q) use ($member, $userIds) {
                if ($member->student_id) {
                    $q->where('student_id', $member->student_id);
                }
                if ($userIds !== []) {
                    $q->orWhereIn('user_id', $userIds);
                }
            })
            ->orderByDesc('balance')
            ->first();
    }

    // ── Waivers ─────────────────────────────────────────────────

    public function waiveFine(LibraryFine $fine, array $data, User $actor, bool $autoApprove = false): LibraryFineWaiver
    {
        $fine = $this->recalculateFine($fine);
        $balance = (float) $fine->balance_amount;

        if ($balance <= 0.009) {
            throw new InvalidArgumentException('This fine has no outstanding balance to waive.');
        }

        $type = $data['waiver_type'] ?? null;
        if (! in_array($type, LibraryFineWaiver::TYPES, true)) {
            throw new InvalidArgumentException('Invalid waiver type.');
        }

        $category = $data['reason_category'] ?? null;
        if (! in_array($category, LibraryFineWaiver::REASON_CATEGORIES, true)) {
            throw new InvalidArgumentException('A valid waiver reason category is required.');
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw new InvalidArgumentException('Waiver reason is required.');
        }

        $waiverValue = null;
        if ($type === LibraryFineWaiver::TYPE_FULL) {
            $amount = $balance;
        } elseif ($type === LibraryFineWaiver::TYPE_PARTIAL) {
            $waiverValue = round((float) ($data['waiver_value'] ?? 0), 2);
            if ($waiverValue <= 0 || $waiverValue > $balance + 0.009) {
                throw new InvalidArgumentException('Partial waiver amount must be greater than zero and not exceed the balance.');
            }
            $amount = $waiverValue;
        } else {
            $waiverValue = round((float) ($data['waiver_value'] ?? 0), 2);
            if ($waiverValue <= 0 || $waiverValue > 100) {
                throw new InvalidArgumentException('Percentage waiver must be between 1 and 100.');
            }
            $amount = round($balance * $waiverValue / 100, 2);
            if ($amount <= 0) {
                throw new InvalidArgumentException('Waiver amount must be greater than zero.');
            }
        }

        $settings = $this->settings($fine->tenant_id);
        $needsApproval = false;
        if (! $autoApprove && ! $this->userIsAdmin($actor)) {
            $max = $settings->waive_librarian_max_amount;
            if ($max !== null && $amount > (float) $max) {
                $needsApproval = true;
            }
        }

        $status = $needsApproval ? LibraryFineWaiver::STATUS_PENDING : LibraryFineWaiver::STATUS_APPROVED;

        $waiver = LibraryFineWaiver::create([
            'tenant_id' => $fine->tenant_id,
            'fine_id' => $fine->id,
            'member_id' => $fine->member_id,
            'waiver_type' => $type,
            'waiver_value' => $waiverValue,
            'amount' => $amount,
            'reason_category' => $category,
            'reason' => $reason,
            'status' => $status,
            'requested_by' => $actor->id,
            'approved_by' => $status === LibraryFineWaiver::STATUS_APPROVED ? $actor->id : null,
            'approved_at' => $status === LibraryFineWaiver::STATUS_APPROVED ? now() : null,
        ]);

        if ($status === LibraryFineWaiver::STATUS_APPROVED) {
            $this->recalculateFine($fine->fresh());
            $fine->loadMissing('member');
            if ($fine->member) {
                $this->syncMemberPrivilege($fine->member);
            }
        }

        return $waiver->fresh();
    }

    public function approveWaiver(LibraryFineWaiver $waiver, User $actor): LibraryFineWaiver
    {
        if ($waiver->status !== LibraryFineWaiver::STATUS_PENDING) {
            throw new InvalidArgumentException('Only pending waivers can be approved.');
        }

        DB::transaction(function () use ($waiver, $actor) {
            $fine = $waiver->fine()->firstOrFail();
            $fine = $this->recalculateFine($fine);
            if ((float) $waiver->amount > (float) $fine->balance_amount + 0.009) {
                throw new InvalidArgumentException('Waiver amount exceeds the current fine balance.');
            }

            $waiver->update([
                'status' => LibraryFineWaiver::STATUS_APPROVED,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            $this->recalculateFine($fine->fresh());
            $fine->loadMissing('member');
            if ($fine->member) {
                $this->syncMemberPrivilege($fine->member);
            }
        });

        return $waiver->fresh();
    }

    public function rejectWaiver(LibraryFineWaiver $waiver, User $actor, ?string $reason = null): LibraryFineWaiver
    {
        if ($waiver->status !== LibraryFineWaiver::STATUS_PENDING) {
            throw new InvalidArgumentException('Only pending waivers can be rejected.');
        }

        $waiver->update([
            'status' => LibraryFineWaiver::STATUS_REJECTED,
            'rejected_by' => $actor->id,
            'rejected_at' => now(),
            'rejection_reason' => $reason,
        ]);

        return $waiver->fresh();
    }

    public function monthlyWaiveReport(string $tenantId, ?int $month = null, ?int $year = null): array
    {
        $month = $month ?: (int) now()->month;
        $year = $year ?: (int) now()->year;
        $start = Carbon::create($year, $month, 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $waivers = LibraryFineWaiver::where('tenant_id', $tenantId)
            ->where('status', LibraryFineWaiver::STATUS_APPROVED)
            ->whereBetween('approved_at', [$start, $end])
            ->with([
                'fine:id,fine_number,type,member_id,book_id,issue_id,overdue_days,total_amount',
                'fine.book:id,title_bn,title_en',
                'fine.issue:id,due_date,issue_date',
                'member:id,member_id,member_type,name_bn,name_en',
                'requester:id,name_bn,name_en',
                'approver:id,name_bn,name_en',
            ])
            ->orderByDesc('approved_at')
            ->get();

        $byReason = [];
        $byMemberType = [];
        foreach ($waivers as $waiver) {
            $byReason[$waiver->reason_category] = $byReason[$waiver->reason_category] ?? ['count' => 0, 'amount' => 0.0];
            $byReason[$waiver->reason_category]['count']++;
            $byReason[$waiver->reason_category]['amount'] = round($byReason[$waiver->reason_category]['amount'] + (float) $waiver->amount, 2);

            $type = $waiver->member?->member_type ?? 'unknown';
            $byMemberType[$type] = $byMemberType[$type] ?? ['count' => 0, 'amount' => 0.0];
            $byMemberType[$type]['count']++;
            $byMemberType[$type]['amount'] = round($byMemberType[$type]['amount'] + (float) $waiver->amount, 2);
        }

        return [
            'month' => $month,
            'year' => $year,
            'period' => ['from' => $start->toDateString(), 'to' => $end->toDateString()],
            'summary' => [
                'total_waivers' => $waivers->count(),
                'total_waived_amount' => round((float) $waivers->sum('amount'), 2),
            ],
            'by_reason_category' => $byReason,
            'by_member_type' => $byMemberType,
            'waivers' => $waivers,
        ];
    }

    // ── Damage Dispute ──────────────────────────────────────────

    public function createDamageDispute(LibraryFine $fine, LibraryMember $member, array $data): LibraryDamageDispute
    {
        if ($fine->type !== LibraryFine::TYPE_DAMAGE || ! $fine->source_id) {
            throw new InvalidArgumentException('Only damage fines can be disputed.');
        }

        if ($fine->member_id !== $member->id) {
            throw new InvalidArgumentException('This fine does not belong to this member.');
        }

        $assessment = LibraryDamageAssessment::where('tenant_id', $fine->tenant_id)->find($fine->source_id);
        if (! $assessment) {
            throw new InvalidArgumentException('Damage assessment record not found.');
        }

        $fine = $this->recalculateFine($fine);
        if ((float) $fine->balance_amount <= 0.009) {
            throw new InvalidArgumentException('This fine has no outstanding balance to dispute.');
        }

        $hasPending = LibraryDamageDispute::where('tenant_id', $fine->tenant_id)
            ->where('fine_id', $fine->id)
            ->where('status', LibraryDamageDispute::STATUS_PENDING)
            ->exists();
        if ($hasPending) {
            throw new InvalidArgumentException('A dispute for this fine is already pending review.');
        }

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            throw new InvalidArgumentException('Dispute reason is required.');
        }

        return LibraryDamageDispute::create([
            'tenant_id' => $fine->tenant_id,
            'damage_assessment_id' => $assessment->id,
            'fine_id' => $fine->id,
            'member_id' => $member->id,
            'reason' => $reason,
            'evidence_photo_paths' => array_values((array) ($data['evidence_photo_paths'] ?? [])),
            'status' => LibraryDamageDispute::STATUS_PENDING,
            'waived_amount' => 0,
        ]);
    }

    public function reviewDamageDispute(LibraryDamageDispute $dispute, array $data, User $actor): LibraryDamageDispute
    {
        if ($dispute->status !== LibraryDamageDispute::STATUS_PENDING) {
            throw new InvalidArgumentException('This dispute decision is final and cannot be changed.');
        }

        $decision = $data['decision'] ?? null;
        if (! in_array($decision, LibraryDamageDispute::DECISIONS, true)) {
            throw new InvalidArgumentException('Invalid dispute decision.');
        }

        return DB::transaction(function () use ($dispute, $data, $actor, $decision) {
            $fine = $this->recalculateFine($dispute->fine()->firstOrFail());
            $balance = (float) $fine->balance_amount;

            if ($decision === LibraryDamageDispute::STATUS_UPHELD) {
                $waived = 0.0;
            } elseif ($decision === LibraryDamageDispute::STATUS_WAIVED) {
                $waived = $balance;
            } else {
                $waived = round((float) ($data['waived_amount'] ?? 0), 2);
                if ($waived <= 0 || $waived > $balance + 0.009) {
                    throw new InvalidArgumentException('Partially waived amount must be greater than zero and not exceed the outstanding balance.');
                }
            }

            if ($waived > 0) {
                if ($waived > $balance + 0.009) {
                    throw new InvalidArgumentException('Waived amount exceeds the outstanding fine balance.');
                }

                LibraryFineWaiver::create([
                    'tenant_id' => $fine->tenant_id,
                    'fine_id' => $fine->id,
                    'member_id' => $fine->member_id,
                    'waiver_type' => LibraryFineWaiver::TYPE_PARTIAL,
                    'waiver_value' => $waived,
                    'amount' => $waived,
                    'reason_category' => 'special_circumstance',
                    'reason' => 'Damage fine dispute decision: '.$dispute->reason,
                    'status' => LibraryFineWaiver::STATUS_APPROVED,
                    'requested_by' => $actor->id,
                    'approved_by' => $actor->id,
                    'approved_at' => now(),
                ]);

                $fine = $this->recalculateFine($fine->fresh());
                $fine->loadMissing('member');
                if ($fine->member) {
                    $this->syncMemberPrivilege($fine->member);
                }
            }

            $dispute->update([
                'status' => $decision,
                'waived_amount' => $waived,
                'decision_notes' => $data['decision_notes'] ?? null,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);

            return $dispute->fresh();
        });
    }

    // ── Privilege Sync / Reports / Receipts ─────────────────────

    public function syncMemberPrivilege(LibraryMember $member): bool
    {
        if (! $member->borrowing_suspended) {
            return false;
        }

        $overdueCount = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->where('due_date', '<', now()->toDateString())
            ->count();

        if ($overdueCount > 0 || $this->outstandingFineTotal($member) > 0.009) {
            return false;
        }

        $member->update([
            'borrowing_suspended' => false,
            'borrowing_suspended_at' => null,
            'borrowing_suspended_until' => null,
            'borrowing_suspend_reason' => null,
            'borrowing_suspended_by' => null,
        ]);

        return true;
    }

    public function fineDashboard(string $tenantId): array
    {
        $todayStart = now()->startOfDay();
        $todayEnd = now()->endOfDay();
        $monthStart = now()->startOfMonth();
        $monthEnd = now()->endOfMonth();

        $outstandingQuery = LibraryFine::where('tenant_id', $tenantId)
            ->whereIn('status', [LibraryFine::STATUS_PENDING, LibraryFine::STATUS_PARTIAL]);

        $collectedToday = round((float) LibraryFinePayment::where('tenant_id', $tenantId)
            ->whereBetween('paid_at', [$todayStart, $todayEnd])->sum('amount'), 2);

        $collectedMonth = round((float) LibraryFinePayment::where('tenant_id', $tenantId)
            ->whereBetween('paid_at', [$monthStart, $monthEnd])->sum('amount'), 2);

        $waivedMonth = round((float) LibraryFineWaiver::where('tenant_id', $tenantId)
            ->where('status', LibraryFineWaiver::STATUS_APPROVED)
            ->whereBetween('approved_at', [$monthStart, $monthEnd])->sum('amount'), 2);

        $methodBreakdown = LibraryFinePayment::where('tenant_id', $tenantId)
            ->whereBetween('paid_at', [$monthStart, $monthEnd])
            ->selectRaw('payment_method, COUNT(*) as count, SUM(amount) as total')
            ->groupBy('payment_method')
            ->get()
            ->map(fn ($row) => [
                'payment_method' => $row->payment_method,
                'count' => (int) $row->count,
                'total' => round((float) $row->total, 2),
            ])
            ->values();

        $typeBreakdown = (clone $outstandingQuery)
            ->selectRaw('type, COUNT(*) as count, SUM(balance_amount) as balance')
            ->groupBy('type')
            ->get()
            ->map(fn ($row) => [
                'type' => $row->type,
                'count' => (int) $row->count,
                'balance' => round((float) $row->balance, 2),
            ])
            ->values();

        $recentPayments = LibraryFinePayment::where('tenant_id', $tenantId)
            ->with([
                'member:id,member_id,member_type,name_bn,name_en',
                'fine:id,fine_number,type,total_amount',
                'receiver:id,name_bn,name_en',
            ])
            ->orderByDesc('paid_at')
            ->limit(10)
            ->get();

        return [
            'today' => [
                'collected' => $collectedToday,
                'payments_count' => LibraryFinePayment::where('tenant_id', $tenantId)
                    ->whereBetween('paid_at', [$todayStart, $todayEnd])->count(),
            ],
            'this_month' => [
                'collected' => $collectedMonth,
                'waived' => $waivedMonth,
                'payments_count' => LibraryFinePayment::where('tenant_id', $tenantId)
                    ->whereBetween('paid_at', [$monthStart, $monthEnd])->count(),
                'by_method' => $methodBreakdown,
            ],
            'outstanding' => [
                'total_balance' => round((float) (clone $outstandingQuery)->sum('balance_amount'), 2),
                'fines_count' => (clone $outstandingQuery)->count(),
                'members_count' => (clone $outstandingQuery)->distinct()->count('member_id'),
                'by_type' => $typeBreakdown,
            ],
            'status_counts' => [
                'pending' => LibraryFine::where('tenant_id', $tenantId)->where('status', LibraryFine::STATUS_PENDING)->count(),
                'partial' => LibraryFine::where('tenant_id', $tenantId)->where('status', LibraryFine::STATUS_PARTIAL)->count(),
                'paid' => LibraryFine::where('tenant_id', $tenantId)->where('status', LibraryFine::STATUS_PAID)->count(),
                'waived' => LibraryFine::where('tenant_id', $tenantId)->where('status', LibraryFine::STATUS_WAIVED)->count(),
            ],
            'waivers' => [
                'pending_approval' => LibraryFineWaiver::where('tenant_id', $tenantId)
                    ->where('status', LibraryFineWaiver::STATUS_PENDING)->count(),
            ],
            'recent_payments' => $recentPayments,
        ];
    }

    public function statementForMember(LibraryMember $member): array
    {
        $fines = LibraryFine::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->with([
                'issue:id,issue_date,due_date,return_date,status,condition_at_return',
                'book:id,title_bn,title_en',
                'copy:id,accession_number,purchase_price',
                'payments',
                'waivers',
            ])
            ->orderByDesc('created_at')
            ->get();

        $lines = $fines->map(fn (LibraryFine $fine) => [
            'fine_id' => $fine->id,
            'fine_number' => $fine->fine_number,
            'type' => $fine->type,
            'book_title' => $fine->book?->displayTitle(),
            'accession_number' => $fine->copy?->accession_number,
            'issue_date' => $fine->issue?->issue_date?->toDateString(),
            'due_date' => $fine->issue?->due_date?->toDateString(),
            'overdue_days' => $fine->overdue_days,
            'fine_rate' => $fine->fine_per_day !== null ? (float) $fine->fine_per_day : null,
            'total_fine' => (float) $fine->total_amount,
            'waived' => (float) $fine->waived_amount,
            'paid' => (float) $fine->paid_amount,
            'balance' => (float) $fine->balance_amount,
            'status' => $fine->status,
            'fine_date' => $fine->fine_date?->toDateString(),
            'payments' => $fine->payments,
            'waivers' => $fine->waivers,
        ])->values();

        return [
            'member' => [
                'id' => $member->id,
                'member_id' => $member->member_id,
                'member_type' => $member->member_type,
                'name' => $member->displayName(),
                'name_bn' => $member->name_bn,
                'name_en' => $member->name_en,
                'class_id' => $member->class_id,
                'phone' => $member->phone,
            ],
            'summary' => [
                'total_fines' => $fines->count(),
                'total_fine_amount' => round((float) $fines->sum('total_amount'), 2),
                'total_waived' => round((float) $fines->sum('waived_amount'), 2),
                'total_paid' => round((float) $fines->sum('paid_amount'), 2),
                'total_balance' => round((float) $fines->sum('balance_amount'), 2),
            ],
            'statement' => $lines,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function receiptData(LibraryFinePayment $payment): array
    {
        $payment->load([
            'fine.book:id,title_bn,title_en',
            'fine.copy:id,accession_number',
            'fine.issue:id,issue_date,due_date,overdue_days',
            'fine.member:id,member_id,member_type,name_bn,name_en',
            'member:id,member_id,member_type,name_bn,name_en',
            'receiver:id,name_bn,name_en',
        ]);

        $fine = $payment->fine;

        return [
            'receipt_number' => $payment->receipt_number,
            'payment_date' => $payment->paid_at?->toIso8601String(),
            'payment_method' => $payment->payment_method,
            'reference_no' => $payment->reference_no,
            'amount' => (float) $payment->amount,
            'book' => [
                'title' => $fine?->book?->displayTitle(),
                'accession_number' => $fine?->copy?->accession_number,
                'issue_date' => $fine?->issue?->issue_date?->toDateString(),
                'due_date' => $fine?->issue?->due_date?->toDateString(),
                'overdue_days' => $fine?->overdue_days,
            ],
            'fine' => [
                'fine_number' => $fine?->fine_number,
                'type' => $fine?->type,
                'total_amount' => $fine ? (float) $fine->total_amount : null,
                'paid_amount' => $fine ? (float) $fine->paid_amount : null,
                'waived_amount' => $fine ? (float) $fine->waived_amount : null,
                'balance_amount' => $fine ? (float) $fine->balance_amount : null,
                'status' => $fine?->status,
            ],
            'member' => [
                'member_id' => $payment->member?->member_id,
                'name' => $payment->member?->displayName(),
                'member_type' => $payment->member?->member_type,
            ],
            'librarian' => [
                'id' => $payment->receiver?->id,
                'name' => $payment->receiver?->name_bn ?: $payment->receiver?->name_en,
            ],
        ];
    }

    // ── Helpers ─────────────────────────────────────────────────

    public function generateFineNumber(string $tenantId): string
    {
        $sequence = LibraryFine::where('tenant_id', $tenantId)->count() + 1;
        do {
            $candidate = 'LF-'.now()->format('Ymd').'-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
            $exists = LibraryFine::where('tenant_id', $tenantId)->where('fine_number', $candidate)->exists();
            $sequence++;
        } while ($exists);

        return $candidate;
    }

    public function generateReceiptNumber(string $tenantId): string
    {
        $sequence = LibraryFinePayment::where('tenant_id', $tenantId)->count() + 1;
        do {
            $candidate = 'FPR-'.now()->format('Ymd').'-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
            $exists = LibraryFinePayment::where('tenant_id', $tenantId)->where('receipt_number', $candidate)->exists();
            $sequence++;
        } while ($exists);

        return $candidate;
    }

    public function userIsAdmin(User $user): bool
    {
        if (in_array($user->user_type, ['super_admin', 'tenant_admin', 'admin'], true)) {
            return true;
        }

        try {
            return $user->roles()->whereIn('slug', ['super_admin', 'school_admin', 'principal', 'admin'])->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
