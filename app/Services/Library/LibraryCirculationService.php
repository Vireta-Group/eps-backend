<?php

namespace App\Services\Library;

use App\Models\LibraryBook;
use App\Models\LibraryBookCopy;
use App\Models\LibraryCopyHistory;
use App\Models\LibraryDamageAssessment;
use App\Models\LibraryIssue;
use App\Models\LibraryIssueRenewal;
use App\Models\LibraryLostBook;
use App\Models\LibraryMember;
use App\Models\LibraryReservation;
use App\Models\LibrarySetting;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LibraryCirculationService
{
    public const EVENT_BOOK_ISSUED = 'library.book.issued';

    public const EVENT_BOOK_RENEWED = 'library.book.renewed';

    public const EVENT_RESERVATION_AVAILABLE = 'library.reservation.available';

    public const EVENT_RESERVATION_CONFIRMED = 'library.reservation.confirmed';

    public const EVENT_OVERDUE = 'library.overdue';

    public const EVENT_DUE = 'library.due';

    public const EVENT_RESERVATION_EXPIRY = 'library.reservation.expiry';

    public function __construct(
        protected LibraryMemberService $members,
        protected LibraryFineService $fines,
        protected NotificationEngine $notifications
    ) {}

    // ── Eligibility Check ───────────────────────────────────────

    /**
     * @return array{eligible: bool, blocked: bool, reasons: array<int, string>, policy: array, active_borrowings: int, remaining_borrowings: int, overdue_books: int, outstanding_fine: float, borrowing_suspended: bool}
     */
    public function eligibility(LibraryMember $member): array
    {
        $settings = $this->fines->settings($member->tenant_id);
        $policy = $this->members->resolvePolicy($member, $settings);

        $activeBorrowings = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->count();

        $overdueBooks = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->where('due_date', '<', now()->toDateString())
            ->count();

        $outstandingFine = $this->fines->outstandingFineTotal($member);
        $reasons = [];

        if (! $member->isActive()) {
            $reasons[] = 'Member status is '.$member->status.($member->status_reason ? ' ('.$member->status_reason.')' : '').'.';
        }

        if ($member->membership_expiry_date && $member->membership_expiry_date->copy()->endOfDay()->isPast()) {
            $reasons[] = 'Membership expired on '.$member->membership_expiry_date->toDateString().'.';
        }

        if ($member->hasActiveBorrowingSuspension()) {
            $reason = 'Borrowing privilege is suspended';
            if ($member->borrowing_suspend_reason) {
                $reason .= ': '.$member->borrowing_suspend_reason;
            }
            if ($member->borrowing_suspended_until) {
                $reason .= ' (until '.$member->borrowing_suspended_until->format('d-m-Y').')';
            }
            $reasons[] = $reason.'.';
        }

        if ($activeBorrowings >= $policy['max_books']) {
            $reasons[] = 'Borrowing limit reached ('.$policy['max_books'].' book(s)).';
        }

        if ($overdueBooks > 0) {
            $reasons[] = 'Member has '.$overdueBooks.' overdue book(s).';
        }

        if ($outstandingFine > 0.009) {
            $reasons[] = 'Member has outstanding fine of '.number_format($outstandingFine, 2).'.';
        }

        return [
            'eligible' => $reasons === [],
            'blocked' => $reasons !== [],
            'reasons' => $reasons,
            'policy' => $policy,
            'active_borrowings' => $activeBorrowings,
            'remaining_borrowings' => max(0, $policy['max_books'] - $activeBorrowings),
            'overdue_books' => $overdueBooks,
            'outstanding_fine' => $outstandingFine,
            'borrowing_suspended' => $member->hasActiveBorrowingSuspension(),
        ];
    }

    // ── Issue ───────────────────────────────────────────────────

    public function issue(LibraryMember $member, LibraryBookCopy $copy, array $data = [], ?string $issuedBy = null): LibraryIssue
    {
        if ($copy->tenant_id !== $member->tenant_id) {
            throw new InvalidArgumentException('Member and book copy must belong to the same tenant.');
        }

        $eligibility = $this->eligibility($member);
        if (! $eligibility['eligible']) {
            throw new InvalidArgumentException(implode(' ', $eligibility['reasons']));
        }

        $settings = $this->fines->settings($member->tenant_id);
        $policy = $eligibility['policy'];

        $heldForMember = null;
        $waitingForMember = null;

        if ($copy->status === LibraryBookCopy::STATUS_RESERVED) {
            $heldForMember = LibraryReservation::where('tenant_id', $copy->tenant_id)
                ->where('copy_id', $copy->id)
                ->where('member_id', $member->id)
                ->where('status', LibraryReservation::STATUS_HELD)
                ->where(function ($q) {
                    $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->first();

            if (! $heldForMember) {
                throw new InvalidArgumentException('This copy is reserved for another member.');
            }
        } elseif ($copy->status !== LibraryBookCopy::STATUS_AVAILABLE) {
            throw new InvalidArgumentException('Book copy is not available for issue (current status: '.$copy->status.').');
        } else {
            $earliestWaiting = LibraryReservation::where('tenant_id', $copy->tenant_id)
                ->where('book_id', $copy->book_id)
                ->where('status', LibraryReservation::STATUS_WAITING)
                ->orderByDesc('priority')
                ->orderBy('reserved_at')
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            if ($earliestWaiting && $earliestWaiting->member_id !== $member->id) {
                throw new InvalidArgumentException('This book has a waiting reservation queue. Please promote the queue / issue to the first waiting member.');
            }

            if ($earliestWaiting) {
                $waitingForMember = $earliestWaiting;
            }
        }

        $issueDate = ! empty($data['issue_date'])
            ? Carbon::parse($data['issue_date'])->startOfDay()
            : now()->startOfDay();

        $periodDays = isset($data['borrowing_days']) && $data['borrowing_days'] !== null
            ? (int) $data['borrowing_days']
            : (int) $policy['max_days'];

        if ($periodDays < 1 || $periodDays > (int) $policy['max_days']) {
            throw new InvalidArgumentException('Borrowing period must be between 1 and '.$policy['max_days'].' day(s).');
        }

        $dueDate = $this->fines->calculateDueDate($member->tenant_id, $issueDate, $periodDays, $settings);

        $issue = DB::transaction(function () use ($member, $copy, $issueDate, $dueDate, $periodDays, $policy, $issuedBy, $heldForMember, $waitingForMember, $data) {
            $oldStatus = $copy->status;

            $issue = LibraryIssue::create([
                'tenant_id' => $member->tenant_id,
                'issue_number' => $this->generateIssueNumber($member->tenant_id),
                'member_id' => $member->id,
                'book_id' => $copy->book_id,
                'copy_id' => $copy->id,
                'issue_date' => $issueDate->toDateString(),
                'issued_at' => now(),
                'due_date' => $dueDate->toDateString(),
                'borrowing_period_days' => $periodDays,
                'max_renewals' => (int) $policy['max_renewals'],
                'renewal_count' => 0,
                'fine_per_day' => (float) $policy['fine_per_day'],
                'status' => LibraryIssue::STATUS_ISSUED,
                'condition_at_issue' => $copy->condition,
                'issued_by' => $issuedBy,
                'notes' => $data['notes'] ?? null,
            ]);

            $copy->update([
                'status' => LibraryBookCopy::STATUS_BORROWED,
                'current_borrower_id' => $member->id,
                'expected_return_date' => $dueDate->toDateString(),
            ]);

            LibraryCopyHistory::create([
                'tenant_id' => $member->tenant_id,
                'copy_id' => $copy->id,
                'borrower_id' => $member->id,
                'borrower_name' => $member->displayName(),
                'action' => LibraryCopyHistory::ACTION_ISSUED,
                'issued_at' => now(),
                'from_status' => $oldStatus,
                'to_status' => LibraryBookCopy::STATUS_BORROWED,
                'notes' => 'Issued to '.$member->member_id.' | Due '.$dueDate->toDateString(),
                'created_by' => $issuedBy,
            ]);

            $reservation = $heldForMember ?: $waitingForMember;
            if ($reservation) {
                $reservation->update([
                    'status' => LibraryReservation::STATUS_FULFILLED,
                    'fulfilled_at' => now(),
                    'fulfilled_issue_id' => $issue->id,
                    'copy_id' => $copy->id,
                    'queue_position' => 0,
                ]);
                $this->recalcQueuePositions($reservation->book_id);
            }

            return $issue;
        });

        $issue->load(['member', 'book', 'copy']);

        $librarian = $issuedBy ? User::find($issuedBy) : null;
        $this->members->notifyMember($member, self::EVENT_BOOK_ISSUED, [
            'student_name' => $member->displayName(),
            'book_title' => $issue->book?->displayTitle(),
            'issue_date' => $issueDate->format('d-m-Y'),
            'due_date' => $dueDate->format('d-m-Y'),
            'accession_number' => $copy->accession_number,
            'fine_per_day' => (float) $policy['fine_per_day'],
            'librarian_name' => $librarian?->name_bn ?: $librarian?->name_en,
        ]);

        return $issue->fresh(['member', 'book', 'copy']);
    }

    public function issueReceiptData(LibraryIssue $issue): array
    {
        $issue->load([
            'member:id,member_id,member_type,name_bn,name_en,phone,email',
            'book:id,title_bn,title_en',
            'copy:id,accession_number,barcode,purchase_price',
            'issuer:id,name_bn,name_en',
        ]);

        return [
            'issue_id' => $issue->id,
            'issue_number' => $issue->issue_number,
            'book_title' => $issue->book?->displayTitle(),
            'accession_number' => $issue->copy?->accession_number,
            'issue_date' => $issue->issue_date?->toDateString(),
            'due_return_date' => $issue->due_date?->toDateString(),
            'fine_rate' => (float) $issue->fine_per_day,
            'fine_rate_unit' => 'per_day',
            'librarian_name' => $issue->issuer?->name_bn ?: $issue->issuer?->name_en,
            'member' => [
                'id' => $issue->member?->id,
                'member_id' => $issue->member?->member_id,
                'name' => $issue->member?->displayName(),
                'member_type' => $issue->member?->member_type,
            ],
        ];
    }

    // ── Return ──────────────────────────────────────────────────

    /**
     * @return array{issue: LibraryIssue, copy: LibraryBookCopy, damage_assessment: LibraryDamageAssessment, fine: ?\App\Models\LibraryFine, overdue_fine: ?\App\Models\LibraryFine}
     */
    public function returnBook(LibraryIssue $issue, array $data = [], ?string $returnedBy = null): array
    {
        if ($issue->status !== LibraryIssue::STATUS_ISSUED) {
            throw new InvalidArgumentException('This issue is not active and cannot be returned.');
        }

        $condition = $data['return_condition'] ?? LibraryDamageAssessment::CONDITION_GOOD;
        if (! in_array($condition, LibraryDamageAssessment::CONDITIONS, true)) {
            throw new InvalidArgumentException('Invalid return condition.');
        }

        $returnDate = ! empty($data['return_date'])
            ? Carbon::parse($data['return_date'])->startOfDay()
            : now()->startOfDay();

        $issueDate = Carbon::parse($issue->issue_date->toDateString())->startOfDay();
        if ($returnDate->lt($issueDate)) {
            throw new InvalidArgumentException('Return date cannot be before the issue date.');
        }

        $settings = $this->fines->settings($issue->tenant_id);
        $issue->loadMissing(['member', 'book', 'copy']);
        $copy = $issue->copy;

        if (! $copy) {
            throw new InvalidArgumentException('Book copy record not found.');
        }

        $bookPrice = (float) ($copy->purchase_price ?? 0);
        $repairEstimate = isset($data['repair_estimate']) ? round((float) $data['repair_estimate'], 2) : null;

        [$mappedCondition, $newCopyStatus, $damageAmount] = match ($condition) {
            LibraryDamageAssessment::CONDITION_MINOR => (function () use ($repairEstimate) {
                if ($repairEstimate === null || $repairEstimate <= 0) {
                    throw new InvalidArgumentException('Repair estimate is required for minor damage.');
                }

                return ['fair', LibraryBookCopy::STATUS_AVAILABLE, $repairEstimate];
            })(),
            LibraryDamageAssessment::CONDITION_MAJOR => (function () use ($bookPrice) {
                if ($bookPrice <= 0) {
                    throw new InvalidArgumentException('Book purchase price is required to calculate major damage fine.');
                }

                return ['damaged', LibraryBookCopy::STATUS_DAMAGED, round($bookPrice * 0.5, 2)];
            })(),
            LibraryDamageAssessment::CONDITION_UNUSABLE => (function () use ($bookPrice) {
                if ($bookPrice <= 0) {
                    throw new InvalidArgumentException('Book purchase price is required to calculate unusable damage fine.');
                }

                return ['damaged', LibraryBookCopy::STATUS_WITHDRAWN, round($bookPrice, 2)];
            })(),
            default => ['good', LibraryBookCopy::STATUS_AVAILABLE, 0.0],
        };

        $result = DB::transaction(function () use (
            $issue,
            $copy,
            $condition,
            $returnDate,
            $settings,
            $returnedBy,
            $data,
            $mappedCondition,
            $newCopyStatus,
            $damageAmount,
            $bookPrice,
            $repairEstimate
        ) {
            $overdueDays = $this->fines->overdueDays($issue, $returnDate, $settings);
            $overdueFine = $overdueDays > 0
                ? $this->fines->syncOverdueFine($issue, $settings, $returnDate, true)
                : null;

            $issue->update([
                'status' => LibraryIssue::STATUS_RETURNED,
                'return_date' => $returnDate->toDateString(),
                'returned_at' => now(),
                'returned_by' => $returnedBy,
                'condition_at_return' => $condition,
                'return_condition_notes' => $data['condition_notes'] ?? null,
                'overdue_days' => $overdueDays,
                'is_overdue' => $overdueDays > 0,
            ]);

            $assessment = LibraryDamageAssessment::create([
                'tenant_id' => $issue->tenant_id,
                'issue_id' => $issue->id,
                'member_id' => $issue->member_id,
                'book_id' => $issue->book_id,
                'copy_id' => $issue->copy_id,
                'condition_category' => $condition,
                'before_condition' => $issue->condition_at_issue ?: $copy->condition,
                'after_condition' => $mappedCondition,
                'description' => $data['description'] ?? null,
                'photo_paths' => array_values((array) ($data['photo_paths'] ?? [])),
                'repair_estimate' => $condition === LibraryDamageAssessment::CONDITION_MINOR ? $repairEstimate : null,
                'book_price' => $bookPrice,
                'fine_amount' => $damageAmount,
                'assessed_at' => now(),
                'assessed_by' => $returnedBy,
                'notes' => $data['condition_notes'] ?? null,
            ]);

            $damageFine = null;
            if ($damageAmount > 0) {
                $damageFine = $this->fines->createDamageFine($issue, $assessment, $damageAmount);
            }

            $oldCopyStatus = $copy->status;
            $copy->update([
                'condition' => $mappedCondition,
                'status' => $newCopyStatus,
                'current_borrower_id' => null,
                'expected_return_date' => null,
            ]);

            LibraryCopyHistory::create([
                'tenant_id' => $issue->tenant_id,
                'copy_id' => $copy->id,
                'borrower_id' => $issue->member_id,
                'borrower_name' => $issue->member?->displayName(),
                'action' => LibraryCopyHistory::ACTION_RETURNED,
                'issued_at' => $issue->issued_at,
                'returned_at' => now(),
                'from_status' => $oldCopyStatus,
                'to_status' => $newCopyStatus,
                'notes' => 'Returned | Condition: '.$condition.($overdueDays > 0 ? ' | Overdue '.$overdueDays.' day(s)' : ''),
                'created_by' => $returnedBy,
            ]);

            if ($newCopyStatus === LibraryBookCopy::STATUS_AVAILABLE) {
                $this->promoteReservations($issue->book_id, $settings);
            }

            if ($issue->member) {
                $this->fines->syncMemberPrivilege($issue->member);
            }

            return [
                'issue' => $issue->fresh(['member', 'book', 'copy', 'renewals']),
                'copy' => $copy->fresh(),
                'damage_assessment' => $assessment->fresh('fine'),
                'fine' => $damageFine?->fresh(),
                'overdue_fine' => $overdueFine?->fresh(),
            ];
        });

        return $result;
    }

    // ── Renewal ─────────────────────────────────────────────────

    public function renew(LibraryIssue $issue, array $data = [], ?string $performedBy = null, bool $allowSpecial = false): LibraryIssue
    {
        if ($issue->status !== LibraryIssue::STATUS_ISSUED) {
            throw new InvalidArgumentException('Only active issued books can be renewed.');
        }

        $settings = $this->fines->settings($issue->tenant_id);
        $issue->loadMissing(['member', 'book', 'copy']);

        $renewalType = $data['renewal_type'] ?? LibraryIssueRenewal::TYPE_NORMAL;
        if (! in_array($renewalType, LibraryIssueRenewal::TYPES, true)) {
            throw new InvalidArgumentException('Invalid renewal type.');
        }
        if ($renewalType === LibraryIssueRenewal::TYPE_SPECIAL && ! $allowSpecial) {
            throw new InvalidArgumentException('Only library staff can perform a special renewal.');
        }

        $today = now()->startOfDay();
        $overdueDays = $this->fines->overdueDays($issue, $today, $settings);
        $wasOverdue = $overdueDays > 0;

        if ($renewalType === LibraryIssueRenewal::TYPE_NORMAL) {
            if ((int) $issue->renewal_count >= (int) $issue->max_renewals) {
                throw new InvalidArgumentException('Maximum renewal limit reached ('.$issue->max_renewals.').');
            }
            if ($wasOverdue) {
                throw new InvalidArgumentException('Overdue books cannot be renewed through normal renewal.');
            }
            if ($issue->member && $this->fines->outstandingFineTotal($issue->member) > 0.009) {
                throw new InvalidArgumentException('Member has outstanding fines. Clear fines before renewal.');
            }
            $reservedByAnother = LibraryReservation::where('tenant_id', $issue->tenant_id)
                ->where('book_id', $issue->book_id)
                ->where('member_id', '!=', $issue->member_id)
                ->whereIn('status', LibraryReservation::ACTIVE_STATUSES)
                ->exists();
            if ($reservedByAnother) {
                throw new InvalidArgumentException('This book is reserved by another member and cannot be renewed.');
            }
        }

        $maxDays = (int) ($issue->borrowing_period_days ?: ($this->members->resolvePolicy($issue->member, $settings)['max_days'] ?? 14));
        $maxDays = max(1, $maxDays);
        $days = isset($data['days']) && $data['days'] !== null ? (int) $data['days'] : $maxDays;
        if ($days < 1 || $days > $maxDays) {
            throw new InvalidArgumentException('Renewal period must be between 1 and '.$maxDays.' day(s).');
        }

        if ($renewalType === LibraryIssueRenewal::TYPE_SPECIAL && $wasOverdue) {
            // Lock accrued overdue fine; extension starts fresh from today.
            $this->fines->syncOverdueFine($issue, $settings, $today, true);
        }

        $previousDueDate = Carbon::parse($issue->due_date->toDateString())->startOfDay();
        $baseDate = ($renewalType === LibraryIssueRenewal::TYPE_SPECIAL && $wasOverdue) ? $today : $previousDueDate;
        $newDueDate = $this->fines->calculateDueDate($issue->tenant_id, $baseDate, $days, $settings);

        $issue = DB::transaction(function () use ($issue, $newDueDate, $previousDueDate, $renewalType, $days, $wasOverdue, $performedBy, $data, $overdueDays) {
            $newCount = (int) $issue->renewal_count + 1;

            $issue->update([
                'due_date' => $newDueDate->toDateString(),
                'renewal_count' => $newCount,
                'is_overdue' => false,
                'overdue_days' => 0,
                'overdue_flagged_at' => null,
                'reminder_3day_sent_at' => null,
                'reminder_1day_sent_at' => null,
                'reminder_due_sent_at' => null,
                'last_overdue_notified_on' => null,
                'admin_alert_sent_at' => null,
                'parent_notified_at' => null,
            ]);

            LibraryIssueRenewal::create([
                'tenant_id' => $issue->tenant_id,
                'issue_id' => $issue->id,
                'member_id' => $issue->member_id,
                'previous_due_date' => $previousDueDate->toDateString(),
                'new_due_date' => $newDueDate->toDateString(),
                'renewal_type' => $renewalType,
                'days' => $days,
                'renew_number' => $newCount,
                'was_overdue' => $wasOverdue,
                'reason' => $data['reason'] ?? null,
                'performed_by' => $performedBy,
            ]);

            $copy = $issue->copy;
            if ($copy) {
                $copy->update(['expected_return_date' => $newDueDate->toDateString()]);

                LibraryCopyHistory::create([
                    'tenant_id' => $issue->tenant_id,
                    'copy_id' => $copy->id,
                    'borrower_id' => $issue->member_id,
                    'borrower_name' => $issue->member?->displayName(),
                    'action' => LibraryCopyHistory::ACTION_RENEWED,
                    'from_status' => $copy->status,
                    'to_status' => $copy->status,
                    'notes' => ucfirst($renewalType).' renewal #'.$newCount.' | '.$previousDueDate->toDateString().' -> '.$newDueDate->toDateString(),
                    'created_by' => $performedBy,
                ]);
            }

            return $issue->fresh(['member', 'book', 'copy']);
        });

        if ($issue->member) {
            $this->members->notifyMember($issue->member, self::EVENT_BOOK_RENEWED, [
                'student_name' => $issue->member->displayName(),
                'book_title' => $issue->book?->displayTitle(),
                'due_date' => $newDueDate->format('d-m-Y'),
                'renewal_type' => $renewalType,
            ]);
        }

        return $issue;
    }

    // ── Reservations / Hold Queue ───────────────────────────────

    public function reserve(LibraryMember $member, LibraryBook $book, array $data = []): LibraryReservation
    {
        if ($book->tenant_id !== $member->tenant_id) {
            throw new InvalidArgumentException('Member and book must belong to the same tenant.');
        }

        if (! $member->isActive()) {
            throw new InvalidArgumentException('Member status is '.$member->status.'. Only active members can reserve books.');
        }
        if ($member->membership_expiry_date && $member->membership_expiry_date->copy()->endOfDay()->isPast()) {
            throw new InvalidArgumentException('Membership has expired.');
        }
        if ($member->hasActiveBorrowingSuspension()) {
            throw new InvalidArgumentException('Borrowing privilege is suspended.');
        }

        $settings = $this->fines->settings($member->tenant_id);
        $policy = $this->members->resolvePolicy($member, $settings);

        $existingReservation = LibraryReservation::where('tenant_id', $member->tenant_id)
            ->where('book_id', $book->id)
            ->where('member_id', $member->id)
            ->whereIn('status', LibraryReservation::ACTIVE_STATUSES)
            ->exists();
        if ($existingReservation) {
            throw new InvalidArgumentException('You already have an active reservation for this book.');
        }

        $activeIssue = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('book_id', $book->id)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->exists();
        if ($activeIssue) {
            throw new InvalidArgumentException('This book is already issued to this member.');
        }

        $activeReservations = LibraryReservation::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->whereIn('status', LibraryReservation::ACTIVE_STATUSES)
            ->count();
        if ($activeReservations >= $policy['max_reservations']) {
            throw new InvalidArgumentException('Reservation limit reached ('.$policy['max_reservations'].').');
        }

        $reservation = DB::transaction(function () use ($member, $book, $data) {
            $nextPosition = (int) LibraryReservation::where('tenant_id', $member->tenant_id)
                ->where('book_id', $book->id)
                ->where('status', LibraryReservation::STATUS_WAITING)
                ->max('queue_position') + 1;

            return LibraryReservation::create([
                'tenant_id' => $member->tenant_id,
                'book_id' => $book->id,
                'member_id' => $member->id,
                'queue_position' => $nextPosition,
                'priority' => max(0, (int) ($data['priority'] ?? 0)),
                'status' => LibraryReservation::STATUS_WAITING,
                'reserved_at' => now(),
            ]);
        });

        $this->promoteReservations($book->id, $settings);

        $reservation = $reservation->fresh(['book', 'member', 'copy']);

        if ($reservation->status === LibraryReservation::STATUS_WAITING) {
            $maxDue = LibraryIssue::where('tenant_id', $member->tenant_id)
                ->where('book_id', $book->id)
                ->where('status', LibraryIssue::STATUS_ISSUED)
                ->max('due_date');
            $estimated = $maxDue
                ? Carbon::parse($maxDue)->startOfDay()
                    ->addDays(max(0, (int) $reservation->queue_position - 1) * 14)
                    ->toDateString()
                : null;

            $this->members->notifyMember($member, self::EVENT_RESERVATION_CONFIRMED, [
                'book_title' => $book->displayTitle(),
                'resource_title' => $book->displayTitle(),
                'queue_position' => (int) $reservation->queue_position,
                'estimated_available_date' => $estimated ?? now()->toDateString(),
            ]);
        }

        return $reservation;
    }

    /**
     * Expire timed-out holds, then promote waiting queue members to
     * available copies (FIFO) and notify them.
     *
     * @return array<int, LibraryReservation>
     */
    public function promoteReservations(string $bookId, ?LibrarySetting $settings = null): array
    {
        $book = LibraryBook::find($bookId);
        if (! $book) {
            return [];
        }

        $settings ??= $this->fines->settings($book->tenant_id);
        $tenantId = $book->tenant_id;

        // Expire timed-out holds for this book and release their copies.
        $expiredHolds = LibraryReservation::where('tenant_id', $tenantId)
            ->where('book_id', $bookId)
            ->where('status', LibraryReservation::STATUS_HELD)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($expiredHolds as $hold) {
            $this->releaseHeldCopy($hold, 'Reservation hold expired');
            $hold->update(['status' => LibraryReservation::STATUS_EXPIRED, 'queue_position' => 0]);
        }

        $holdDays = max(1, (int) ($settings->reservation_hold_days ?? 3));
        $promoted = [];

        while (true) {
            $copy = LibraryBookCopy::where('tenant_id', $tenantId)
                ->where('book_id', $bookId)
                ->where('status', LibraryBookCopy::STATUS_AVAILABLE)
                ->orderBy('copy_number')
                ->orderBy('id')
                ->first();

            if (! $copy) {
                break;
            }

            $next = LibraryReservation::where('tenant_id', $tenantId)
                ->where('book_id', $bookId)
                ->where('status', LibraryReservation::STATUS_WAITING)
                ->orderByDesc('priority')
                ->orderBy('reserved_at')
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            if (! $next) {
                break;
            }

            $expiresAt = now()->addDays($holdDays);
            $next->update([
                'status' => LibraryReservation::STATUS_HELD,
                'copy_id' => $copy->id,
                'queue_position' => 0,
                'priority' => 0,
                'ready_at' => now(),
                'expires_at' => $expiresAt,
                'notified_at' => now(),
                'reminder_sent_at' => null,
            ]);

            $oldStatus = $copy->status;
            $copy->update([
                'status' => LibraryBookCopy::STATUS_RESERVED,
                'current_borrower_id' => null,
                'expected_return_date' => null,
            ]);

            $next->loadMissing('member');
            LibraryCopyHistory::create([
                'tenant_id' => $tenantId,
                'copy_id' => $copy->id,
                'borrower_id' => $next->member_id,
                'borrower_name' => $next->member?->displayName(),
                'action' => LibraryCopyHistory::ACTION_STATUS_CHANGE,
                'from_status' => $oldStatus,
                'to_status' => LibraryBookCopy::STATUS_RESERVED,
                'notes' => 'Reserved hold for '.$next->member?->member_id.' until '.$expiresAt->format('d-m-Y h:i A'),
            ]);

            if ($next->member) {
                $this->members->notifyMember($next->member, self::EVENT_RESERVATION_AVAILABLE, [
                    'resource_title' => $book->displayTitle(),
                    'book_title' => $book->displayTitle(),
                    'expires_at' => $expiresAt->format('d-m-Y h:i A'),
                ]);
            }

            $promoted[] = $next->fresh(['book', 'member', 'copy']);
        }

        $this->recalcQueuePositions($bookId);

        return $promoted;
    }

    private function releaseHeldCopy(LibraryReservation $reservation, string $note): void
    {
        if (! $reservation->copy_id) {
            return;
        }

        $copy = LibraryBookCopy::where('tenant_id', $reservation->tenant_id)->find($reservation->copy_id);
        if (! $copy || $copy->status !== LibraryBookCopy::STATUS_RESERVED || $copy->current_borrower_id) {
            return;
        }

        $reservation->loadMissing('member');
        $copy->update(['status' => LibraryBookCopy::STATUS_AVAILABLE]);

        LibraryCopyHistory::create([
            'tenant_id' => $reservation->tenant_id,
            'copy_id' => $copy->id,
            'borrower_id' => $reservation->member_id,
            'borrower_name' => $reservation->member?->displayName(),
            'action' => LibraryCopyHistory::ACTION_STATUS_CHANGE,
            'from_status' => LibraryBookCopy::STATUS_RESERVED,
            'to_status' => LibraryBookCopy::STATUS_AVAILABLE,
            'notes' => $note,
        ]);
    }

    public function recalcQueuePositions(string $bookId): void
    {
        $waiting = LibraryReservation::where('book_id', $bookId)
            ->where('status', LibraryReservation::STATUS_WAITING)
            ->orderByDesc('priority')
            ->orderBy('reserved_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($waiting as $index => $reservation) {
            $position = $index + 1;
            if ((int) $reservation->queue_position !== $position) {
                $reservation->update(['queue_position' => $position]);
            }
        }
    }

    public function cancelReservation(LibraryReservation $reservation, ?string $reason = null): LibraryReservation
    {
        if (! in_array($reservation->status, LibraryReservation::ACTIVE_STATUSES, true)) {
            throw new InvalidArgumentException('Only waiting or held reservations can be cancelled.');
        }

        $wasHeld = $reservation->status === LibraryReservation::STATUS_HELD;
        $bookId = $reservation->book_id;

        DB::transaction(function () use ($reservation, $wasHeld, $reason) {
            if ($wasHeld) {
                $this->releaseHeldCopy($reservation, 'Reservation cancelled');
            }

            $reservation->update([
                'status' => LibraryReservation::STATUS_CANCELLED,
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'queue_position' => 0,
            ]);
        });

        if ($wasHeld) {
            $this->promoteReservations($bookId);
        } else {
            $this->recalcQueuePositions($bookId);
        }

        return $reservation->fresh(['book', 'member', 'copy']);
    }

    public function updateHold(LibraryReservation $reservation, array $data): LibraryReservation
    {
        if ($reservation->status !== LibraryReservation::STATUS_HELD) {
            throw new InvalidArgumentException('Only held reservations can be updated.');
        }

        if (! empty($data['expires_at'])) {
            $expiresAt = Carbon::parse($data['expires_at']);
        } elseif (! empty($data['hold_days'])) {
            $days = (int) $data['hold_days'];
            if ($days < 1 || $days > 60) {
                throw new InvalidArgumentException('Hold period must be between 1 and 60 days.');
            }
            $expiresAt = now()->addDays($days);
        } else {
            throw new InvalidArgumentException('Provide hold_days or expires_at.');
        }

        if ($expiresAt->isPast()) {
            throw new InvalidArgumentException('Hold expiry must be in the future.');
        }

        $reservation->update([
            'expires_at' => $expiresAt,
            'reminder_sent_at' => null,
        ]);

        return $reservation->fresh(['book', 'member', 'copy']);
    }

    /**
     * Expire holds + send expiry reminders + promote next waiting members.
     *
     * @return array{expired_holds: int, promoted_reservations: int, expiry_reminders_sent: int}
     */
    public function expireHolds(string $tenantId): array
    {
        $summary = [
            'expired_holds' => 0,
            'promoted_reservations' => 0,
            'expiry_reminders_sent' => 0,
        ];

        $bookIds = LibraryReservation::where('tenant_id', $tenantId)
            ->where('status', LibraryReservation::STATUS_HELD)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->pluck('book_id')
            ->unique()
            ->values();

        foreach ($bookIds as $bookId) {
            $expiredCount = LibraryReservation::where('tenant_id', $tenantId)
                ->where('book_id', $bookId)
                ->where('status', LibraryReservation::STATUS_HELD)
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', now())
                ->count();

            $promoted = $this->promoteReservations($bookId);
            $summary['expired_holds'] += $expiredCount;
            $summary['promoted_reservations'] += count($promoted);
        }

        $settings = $this->fines->settings($tenantId);
        $reminderHours = max(1, (int) ($settings->reservation_reminder_hours ?? 24));

        $imminent = LibraryReservation::where('tenant_id', $tenantId)
            ->where('status', LibraryReservation::STATUS_HELD)
            ->whereNull('reminder_sent_at')
            ->whereNotNull('expires_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', now()->addHours($reminderHours))
            ->with(['book:id,title_bn,title_en', 'member'])
            ->get();

        foreach ($imminent as $reservation) {
            if ($reservation->member && $reservation->book) {
                $this->members->notifyMember($reservation->member, self::EVENT_RESERVATION_EXPIRY, [
                    'resource_title' => $reservation->book->displayTitle(),
                    'book_title' => $reservation->book->displayTitle(),
                    'expires_at' => $reservation->expires_at?->format('d-m-Y h:i A'),
                ]);
            }
            $reservation->update(['reminder_sent_at' => now()]);
            $summary['expiry_reminders_sent']++;
        }

        return $summary;
    }

    // ── Lost Book ───────────────────────────────────────────────

    /**
     * @return array{lost_book: LibraryLostBook, fine: \App\Models\LibraryFine, issue: LibraryIssue}
     */
    public function markLost(LibraryIssue $issue, array $data = [], ?string $actorId = null, bool $byLibrarian = false): array
    {
        if ($issue->status !== LibraryIssue::STATUS_ISSUED) {
            throw new InvalidArgumentException('Only active issued books can be marked lost.');
        }

        $issue->loadMissing(['member', 'book', 'copy']);
        $copy = $issue->copy;
        if (! $copy) {
            throw new InvalidArgumentException('Book copy record not found.');
        }

        $settings = $this->fines->settings($issue->tenant_id);
        $today = now()->startOfDay();
        $daysOverdue = $this->fines->overdueDays($issue, $today, $settings);

        if ($byLibrarian && $daysOverdue < 30) {
            throw new InvalidArgumentException('A book can be marked lost by librarian only after 30 days overdue (currently '.$daysOverdue.' day(s)).');
        }

        $priceSource = $data['price_source'] ?? 'purchase';
        if (! in_array($priceSource, ['purchase', 'market'], true)) {
            throw new InvalidArgumentException('Invalid price source.');
        }

        if ($priceSource === 'market') {
            $price = isset($data['market_price']) ? (float) $data['market_price'] : 0.0;
            if ($price <= 0 && isset($data['book_price'])) {
                $price = (float) $data['book_price'];
            }
            if ($price <= 0) {
                throw new InvalidArgumentException('Market price is required when price source is market.');
            }
        } else {
            $price = (float) ($copy->purchase_price ?? 0);
            if ($price <= 0 && isset($data['book_price'])) {
                $price = (float) $data['book_price'];
            }
            if ($price <= 0) {
                throw new InvalidArgumentException('Purchase price is not set for this copy. Provide a book price.');
            }
        }
        $price = round($price, 2);

        $processingFee = isset($data['processing_fee'])
            ? round((float) $data['processing_fee'], 2)
            : round((float) ($settings->lost_processing_fee ?? 0), 2);
        if ($processingFee < 0) {
            throw new InvalidArgumentException('Processing fee cannot be negative.');
        }

        $fineAmount = round($price + $processingFee, 2);
        $lostDate = ! empty($data['lost_date'])
            ? Carbon::parse($data['lost_date'])->startOfDay()
            : $today;

        return DB::transaction(function () use (
            $issue,
            $copy,
            $priceSource,
            $price,
            $processingFee,
            $fineAmount,
            $lostDate,
            $daysOverdue,
            $today,
            $settings,
            $actorId,
            $byLibrarian,
            $data
        ) {
            if ($daysOverdue > 0) {
                $this->fines->syncOverdueFine($issue, $settings, $today, true);
            }

            $lost = LibraryLostBook::create([
                'tenant_id' => $issue->tenant_id,
                'issue_id' => $issue->id,
                'member_id' => $issue->member_id,
                'book_id' => $issue->book_id,
                'copy_id' => $issue->copy_id,
                'reported_by_type' => $byLibrarian ? LibraryLostBook::REPORTED_BY_LIBRARIAN : LibraryLostBook::REPORTED_BY_MEMBER,
                'reported_by' => $actorId,
                'reported_at' => now(),
                'lost_date' => $lostDate->toDateString(),
                'days_overdue' => $daysOverdue,
                'price_source' => $priceSource,
                'book_price' => $price,
                'processing_fee' => $processingFee,
                'fine_amount' => $fineAmount,
                'status' => LibraryLostBook::STATUS_PENDING,
                'notes' => $data['notes'] ?? null,
            ]);

            $issue->update([
                'status' => LibraryIssue::STATUS_LOST,
                'overdue_days' => $daysOverdue,
                'is_overdue' => $daysOverdue > 0,
            ]);

            $oldStatus = $copy->status;
            $copy->update([
                'status' => LibraryBookCopy::STATUS_LOST,
                'current_borrower_id' => null,
                'expected_return_date' => null,
            ]);

            LibraryCopyHistory::create([
                'tenant_id' => $issue->tenant_id,
                'copy_id' => $copy->id,
                'borrower_id' => $issue->member_id,
                'borrower_name' => $issue->member?->displayName(),
                'action' => LibraryCopyHistory::ACTION_STATUS_CHANGE,
                'from_status' => $oldStatus,
                'to_status' => LibraryBookCopy::STATUS_LOST,
                'notes' => 'Marked lost ('.$priceSource.' price '.number_format($price, 2).' + fee '.number_format($processingFee, 2).')',
                'created_by' => $actorId,
            ]);

            $fine = $this->fines->createLostFine($lost);

            return [
                'lost_book' => $lost->fresh(['issue', 'book', 'copy', 'member', 'fine']),
                'fine' => $fine->fresh(),
                'issue' => $issue->fresh(['member', 'book', 'copy']),
            ];
        });
    }

    public function recoverLostBook(LibraryLostBook $lost, array $data = [], ?string $actorId = null): LibraryLostBook
    {
        if ($lost->status === LibraryLostBook::STATUS_RECOVERED) {
            throw new InvalidArgumentException('This lost book is already marked as recovered.');
        }

        if ($lost->status !== LibraryLostBook::STATUS_PAID) {
            throw new InvalidArgumentException('Lost book fine must be paid/settled before recovery.');
        }

        $action = $data['recovery_action'] ?? null;
        if (! in_array($action, LibraryLostBook::RECOVERY_ACTIONS, true)) {
            throw new InvalidArgumentException('Invalid recovery action.');
        }

        $condition = $data['recovery_condition'] ?? 'good';
        if (! in_array($condition, LibraryBookCopy::CONDITIONS, true)) {
            throw new InvalidArgumentException('Invalid recovery condition.');
        }

        $refundAmount = round((float) ($data['refund_amount'] ?? 0), 2);
        if ($refundAmount < 0) {
            throw new InvalidArgumentException('Refund amount cannot be negative.');
        }

        $fine = $lost->fine_id ? \App\Models\LibraryFine::find($lost->fine_id) : null;
        $maxRefund = $fine ? (float) $fine->paid_amount : 0.0;
        if ($refundAmount > $maxRefund + 0.009) {
            throw new InvalidArgumentException('Refund amount cannot exceed the paid fine amount ('.number_format($maxRefund, 2).').');
        }

        return DB::transaction(function () use ($lost, $action, $condition, $refundAmount, $actorId, $data) {
            $copy = LibraryBookCopy::where('tenant_id', $lost->tenant_id)->find($lost->copy_id);
            $oldStatus = $copy?->status;

            $lost->update([
                'status' => LibraryLostBook::STATUS_RECOVERED,
                'recovered_at' => now(),
                'recovery_condition' => $condition,
                'recovery_action' => $action,
                'refund_amount' => $refundAmount,
                'refund_notes' => $data['refund_notes'] ?? null,
                'recovered_by' => $actorId,
            ]);

            if ($copy) {
                if ($action === 'return_to_stock') {
                    $copy->update([
                        'condition' => $condition,
                        'status' => LibraryBookCopy::STATUS_AVAILABLE,
                        'current_borrower_id' => null,
                        'expected_return_date' => null,
                    ]);

                    LibraryCopyHistory::create([
                        'tenant_id' => $lost->tenant_id,
                        'copy_id' => $copy->id,
                        'action' => LibraryCopyHistory::ACTION_STATUS_CHANGE,
                        'from_status' => $oldStatus,
                        'to_status' => LibraryBookCopy::STATUS_AVAILABLE,
                        'notes' => 'Lost book recovered | Condition: '.$condition.' | Refund: '.number_format($refundAmount, 2),
                        'created_by' => $actorId,
                    ]);

                    $this->promoteReservations($lost->book_id);
                } else {
                    $copy->update([
                        'condition' => $condition,
                        'status' => LibraryBookCopy::STATUS_WITHDRAWN,
                        'current_borrower_id' => null,
                        'expected_return_date' => null,
                    ]);

                    LibraryCopyHistory::create([
                        'tenant_id' => $lost->tenant_id,
                        'copy_id' => $copy->id,
                        'action' => LibraryCopyHistory::ACTION_STATUS_CHANGE,
                        'from_status' => $oldStatus,
                        'to_status' => LibraryBookCopy::STATUS_WITHDRAWN,
                        'notes' => 'Lost book recovered and withdrawn | Condition: '.$condition.' | Refund: '.number_format($refundAmount, 2),
                        'created_by' => $actorId,
                    ]);
                }
            }

            return $lost->fresh(['issue', 'book', 'copy', 'member', 'fine']);
        });
    }

    // ── Borrowing Privilege Suspend / Restore ───────────────────

    public function suspendBorrowing(LibraryMember $member, string $reason, ?string $until = null, ?string $actorId = null): LibraryMember
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('A reason is required to suspend borrowing privilege.');
        }

        $untilDate = null;
        if ($until !== null && $until !== '') {
            $untilDate = Carbon::parse($until)->endOfDay();
            if ($untilDate->isPast()) {
                throw new InvalidArgumentException('Suspend-until date must be in the future.');
            }
        }

        $member->update([
            'borrowing_suspended' => true,
            'borrowing_suspended_at' => now(),
            'borrowing_suspended_until' => $untilDate,
            'borrowing_suspend_reason' => $reason,
            'borrowing_suspended_by' => $actorId,
        ]);

        return $member->fresh();
    }

    public function restoreBorrowing(LibraryMember $member, ?string $actorId = null): LibraryMember
    {
        $member->update([
            'borrowing_suspended' => false,
            'borrowing_suspended_at' => null,
            'borrowing_suspended_until' => null,
            'borrowing_suspend_reason' => null,
            'borrowing_suspended_by' => null,
        ]);

        return $member->fresh();
    }

    // ── Scheduled Overdue Processing ────────────────────────────

    public function processTenant(string $tenantId): array
    {
        $summary = [
            'flagged_overdue' => 0,
            'fines_synced' => 0,
            'due_reminders_sent' => 0,
            'overdue_notifications_sent' => 0,
            'admin_alerts_sent' => 0,
            'parent_notifications_sent' => 0,
            'expired_holds' => 0,
            'promoted_reservations' => 0,
            'expiry_reminders_sent' => 0,
            'privileges_restored' => 0,
        ];

        $settings = $this->fines->settings($tenantId);
        $today = now()->startOfDay();

        $issues = LibraryIssue::where('tenant_id', $tenantId)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->where('due_date', '<=', $today->copy()->addDays(3)->toDateString())
            ->with(['member', 'book', 'copy'])
            ->get();

        foreach ($issues as $issue) {
            if (! $issue->member) {
                continue;
            }

            $dueDate = Carbon::parse($issue->due_date->toDateString())->startOfDay();
            $overdueDays = $this->fines->overdueDays($issue, $today, $settings);

            if ($overdueDays > 0) {
                $updates = [];
                if (! $issue->is_overdue || ! $issue->overdue_flagged_at) {
                    $updates['is_overdue'] = true;
                    $updates['overdue_flagged_at'] = now();
                    $summary['flagged_overdue']++;
                }
                if ((int) $issue->overdue_days !== $overdueDays) {
                    $updates['overdue_days'] = $overdueDays;
                }
                if ($updates !== []) {
                    $issue->update($updates);
                }

                $fine = $this->fines->syncOverdueFine($issue->fresh(['copy']), $settings, $today, false);
                $summary['fines_synced']++;

                $member = $issue->member;
                $fineAmount = $fine ? (float) $fine->balance_amount : $this->fines->calculateOverdueAmount($issue, $overdueDays, $settings);
                $variables = [
                    'student_name' => $member->displayName(),
                    'book_title' => $issue->book?->displayTitle(),
                    'due_date' => $dueDate->format('d-m-Y'),
                    'overdue_days' => $overdueDays,
                    'fine_amount' => $fineAmount,
                ];

                // Daily overdue notification (max 7 days after due date)
                if ($overdueDays <= 7
                    && (! $issue->last_overdue_notified_on || $issue->last_overdue_notified_on->toDateString() !== $today->toDateString())) {
                    $this->members->notifyMember($member, self::EVENT_OVERDUE, $variables);
                    $issue->update(['last_overdue_notified_on' => $today->toDateString()]);
                    $issue->last_overdue_notified_on = $today->copy();
                    $summary['overdue_notifications_sent']++;
                }

                // 7 days: admin alert
                if ($overdueDays >= 7 && ! $issue->admin_alert_sent_at) {
                    $this->notifications->trigger($tenantId, 'library.overdue.admin', $variables + [
                        'member_name' => $member->displayName(),
                        'member_id' => $member->member_id,
                        'accession_number' => $issue->copy?->accession_number,
                    ]);
                    $issue->update(['admin_alert_sent_at' => now()]);
                    $summary['admin_alerts_sent']++;
                }

                // 14 days: parent notification (student)
                if ($overdueDays >= 14 && $member->member_type === LibraryMember::TYPE_STUDENT
                    && $member->student_id && ! $issue->parent_notified_at) {
                    $this->notifications->trigger($tenantId, 'library.overdue.parent', $variables, [
                        'student_ids' => [$member->student_id],
                    ]);
                    $issue->update(['parent_notified_at' => now()]);
                    $summary['parent_notifications_sent']++;
                }

                continue;
            }

            // Not overdue yet: due date reminders (3 days / 1 day / due day)
            if ($issue->is_overdue) {
                $issue->update(['is_overdue' => false, 'overdue_days' => 0]);
            }

            if (! $dueDate->gte($today)) {
                continue;
            }

            $daysUntil = (int) round($today->diffInDays($dueDate));
            $dueVars = [
                'student_name' => $issue->member->displayName(),
                'book_title' => $issue->book?->displayTitle(),
                'due_date' => $dueDate->format('d-m-Y'),
            ];

            if ($daysUntil <= 3 && $daysUntil > 1 && ! $issue->reminder_3day_sent_at) {
                $this->members->notifyMember($issue->member, self::EVENT_DUE, $dueVars + ['reminder_stage' => '3_days_before']);
                $issue->update(['reminder_3day_sent_at' => now()]);
                $summary['due_reminders_sent']++;
            } elseif ($daysUntil <= 1 && $daysUntil > 0 && ! $issue->reminder_1day_sent_at) {
                $this->members->notifyMember($issue->member, self::EVENT_DUE, $dueVars + ['reminder_stage' => '1_day_before']);
                $issue->update(['reminder_1day_sent_at' => now()]);
                $summary['due_reminders_sent']++;
            } elseif ($daysUntil === 0 && ! $issue->reminder_due_sent_at) {
                $this->members->notifyMember($issue->member, self::EVENT_DUE, $dueVars + ['reminder_stage' => 'due_date']);
                $issue->update(['reminder_due_sent_at' => now()]);
                $summary['due_reminders_sent']++;
            }
        }

        // Holds: expire + promote + reminders
        $holdSummary = $this->expireHolds($tenantId);
        $summary['expired_holds'] += $holdSummary['expired_holds'];
        $summary['promoted_reservations'] += $holdSummary['promoted_reservations'];
        $summary['expiry_reminders_sent'] += $holdSummary['expiry_reminders_sent'];

        // Auto-restore borrowing privilege when dues/overdues cleared
        $suspendedMembers = LibraryMember::where('tenant_id', $tenantId)
            ->where('borrowing_suspended', true)
            ->get();

        foreach ($suspendedMembers as $member) {
            if ($member->borrowing_suspended_until && $member->borrowing_suspended_until->isPast()) {
                $member->update([
                    'borrowing_suspended' => false,
                    'borrowing_suspended_at' => null,
                    'borrowing_suspended_until' => null,
                    'borrowing_suspend_reason' => null,
                    'borrowing_suspended_by' => null,
                ]);
                $summary['privileges_restored']++;
                continue;
            }
            if ($this->fines->syncMemberPrivilege($member)) {
                $summary['privileges_restored']++;
            }
        }

        return $summary;
    }

    // ── Overdue Reports ─────────────────────────────────────────

    public function overdueReports(string $tenantId): array
    {
        $today = now()->startOfDay();
        $settings = $this->fines->settings($tenantId);

        $issues = LibraryIssue::where('tenant_id', $tenantId)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->where('due_date', '<', $today->toDateString())
            ->with([
                'member:id,member_id,member_type,name_bn,name_en,class_id,section_id,department,phone,email',
                'member.schoolClass:id,class_name,class_name_bn',
                'book:id,title_bn,title_en',
                'copy:id,accession_number,purchase_price,condition,status',
            ])
            ->get();

        $rows = $issues->map(function (LibraryIssue $issue) use ($today, $settings) {
            $days = $this->fines->overdueDays($issue, $today, $settings);
            $amount = $this->fines->calculateOverdueAmount($issue, $days, $settings);
            $price = (float) ($issue->copy?->purchase_price ?? 0);

            return [
                'issue_id' => $issue->id,
                'issue_number' => $issue->issue_number,
                'member_id' => $issue->member?->member_id,
                'member_name' => $issue->member?->displayName(),
                'member_type' => $issue->member?->member_type,
                'class_name' => $issue->member?->schoolClass?->class_name,
                'department' => $issue->member?->department,
                'book_title' => $issue->book?->displayTitle(),
                'accession_number' => $issue->copy?->accession_number,
                'book_price' => $price,
                'issue_date' => $issue->issue_date?->toDateString(),
                'due_date' => $issue->due_date?->toDateString(),
                'overdue_days' => $days,
                'fine_amount' => $amount,
                'fine_per_day' => (float) $issue->fine_per_day,
                'phone' => $issue->member?->phone,
                'email' => $issue->member?->email,
            ];
        })->values();

        $byMemberType = $rows->groupBy('member_type')
            ->map(fn ($group, $type) => [
                'member_type' => $type,
                'count' => $group->count(),
                'fine_amount' => round((float) $group->sum('fine_amount'), 2),
            ])
            ->values();

        $byClassOrDepartment = $rows->groupBy(function ($row) {
            if ($row['member_type'] === LibraryMember::TYPE_STUDENT) {
                return 'class:'.($row['class_name'] ?: 'Unassigned');
            }

            return 'department:'.($row['department'] ?: 'Unassigned');
        })->map(function ($group, $key) {
            [$type, $label] = array_pad(explode(':', $key, 2), 2, '');

            return [
                'type' => $type,
                'label' => $label,
                'count' => $group->count(),
                'fine_amount' => round((float) $group->sum('fine_amount'), 2),
            ];
        })->values();

        $longestOverdue = $rows->sortByDesc('overdue_days')->take(10)->values();
        $highValueOverdue = $rows->sortByDesc('book_price')->take(10)->values();

        return [
            'summary' => [
                'total_overdue_books' => $rows->count(),
                'total_overdue_members' => $rows->pluck('member_id')->filter()->unique()->count(),
                'total_fine_amount' => round((float) $rows->sum('fine_amount'), 2),
            ],
            'by_member_type' => $byMemberType,
            'by_class_or_department' => $byClassOrDepartment,
            'longest_overdue_books' => $longestOverdue,
            'high_value_overdue_books' => $highValueOverdue,
            'current_overdue_list' => $rows,
        ];
    }

    // ── Helpers ─────────────────────────────────────────────────

    public function generateIssueNumber(string $tenantId): string
    {
        $sequence = LibraryIssue::where('tenant_id', $tenantId)->count() + 1;
        do {
            $candidate = 'LIBI-'.now()->format('Ymd').'-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
            $exists = LibraryIssue::where('tenant_id', $tenantId)->where('issue_number', $candidate)->exists();
            $sequence++;
        } while ($exists);

        return $candidate;
    }
}
