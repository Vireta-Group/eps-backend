<?php

namespace App\Services\Library;

use App\Models\LibraryBook;
use App\Models\LibraryBookCopy;
use App\Models\LibraryCategory;
use App\Models\LibraryDigitalBorrowing;
use App\Models\LibraryDigitalReservation;
use App\Models\LibraryDigitalResource;
use App\Models\LibraryFine;
use App\Models\LibraryFinePayment;
use App\Models\LibraryFineWaiver;
use App\Models\LibraryIssue;
use App\Models\LibraryMember;
use App\Models\LibraryReadingProgress;
use App\Models\LibraryReadingSession;
use App\Models\LibrarySearchHistory;
use App\Models\LibraryWithdrawal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class LibraryReportService
{
    public function __construct(
        protected LibraryAssetService $assets
    ) {}

    // ── Circulation Report ──────────────────────────────────────

    public function circulationReport(string $tenantId, array $filters = []): array
    {
        $to = ! empty($filters['to_date'])
            ? Carbon::parse($filters['to_date'])->startOfDay()
            : now()->startOfDay();
        $from = ! empty($filters['from_date'])
            ? Carbon::parse($filters['from_date'])->startOfDay()
            : $to->copy()->subDays(29);

        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        if (abs($from->diffInDays($to)) > 366) {
            $from = $to->copy()->subDays(366);
        }

        $issuesInRange = LibraryIssue::where('tenant_id', $tenantId)
            ->whereBetween('issue_date', [$from->toDateString(), $to->toDateString()])
            ->get(['id', 'issue_date', 'return_date', 'status', 'member_id', 'book_id']);

        $returnsInRange = LibraryIssue::where('tenant_id', $tenantId)
            ->whereBetween('return_date', [$from->toDateString(), $to->toDateString()])
            ->get(['id', 'return_date']);

        // Daily issue and return counts.
        $dailyIssues = $issuesInRange->countBy(fn ($i) => Carbon::parse($i->issue_date)->toDateString());
        $dailyReturns = $returnsInRange->countBy(fn ($i) => Carbon::parse($i->return_date)->toDateString());

        $daily = [];
        $cursor = $from->copy();
        while ($cursor->lte($to)) {
            $key = $cursor->toDateString();
            $issued = (int) ($dailyIssues[$key] ?? 0);
            $returned = (int) ($dailyReturns[$key] ?? 0);
            $daily[] = [
                'date' => $key,
                'issued' => $issued,
                'returned' => $returned,
                'net' => $issued - $returned,
            ];
            $cursor->addDay();
        }

        // Monthly circulation statistics for the last 12 months.
        $monthStart = now()->startOfMonth()->subMonths(11);
        $issuesMonth = LibraryIssue::where('tenant_id', $tenantId)
            ->whereDate('issue_date', '>=', $monthStart->toDateString())
            ->get(['issue_date'])
            ->countBy(fn ($i) => Carbon::parse($i->issue_date)->format('Y-m'));
        $returnsMonth = LibraryIssue::where('tenant_id', $tenantId)
            ->whereNotNull('return_date')
            ->whereDate('return_date', '>=', $monthStart->toDateString())
            ->get(['return_date'])
            ->countBy(fn ($i) => Carbon::parse($i->return_date)->format('Y-m'));
        $newMembersMonth = LibraryMember::where('tenant_id', $tenantId)
            ->whereDate('created_at', '>=', $monthStart->toDateString())
            ->get(['created_at'])
            ->countBy(fn ($m) => Carbon::parse($m->created_at)->format('Y-m'));

        $monthly = [];
        $month = $monthStart->copy();
        for ($i = 0; $i < 12; $i++) {
            $key = $month->format('Y-m');
            $monthly[] = [
                'month' => $key,
                'issued' => (int) ($issuesMonth[$key] ?? 0),
                'returned' => (int) ($returnsMonth[$key] ?? 0),
                'new_members' => (int) ($newMembersMonth[$key] ?? 0),
            ];
            $month->addMonth();
        }

        // Most borrowed books (all time).
        $bookCounts = LibraryIssue::where('tenant_id', $tenantId)
            ->selectRaw('book_id, COUNT(*) as issue_count')
            ->groupBy('book_id')
            ->orderByDesc('issue_count')
            ->limit(10)
            ->pluck('issue_count', 'book_id');

        $books = LibraryBook::where('tenant_id', $tenantId)
            ->whereIn('id', $bookCounts->keys()->all())
            ->with(['authors:id,book_id,name,name_bn,role,display_order', 'categories:id,name_bn,name_en'])
            ->get()
            ->keyBy('id');

        $mostBorrowedBooks = $bookCounts->map(function ($count, $bookId) use ($books) {
            $book = $books->get($bookId);

            return [
                'book_id' => $bookId,
                'title' => $book?->displayTitle(),
                'title_bn' => $book?->title_bn,
                'title_en' => $book?->title_en,
                'author_names' => $book ? $book->authorsByRole('author') : [],
                'categories' => $book ? $book->categories->map(fn ($c) => $c->name_en ?: $c->name_bn)->values()->all() : [],
                'issue_count' => (int) $count,
            ];
        })->values()->all();

        // Most active members.
        $memberCounts = LibraryIssue::where('tenant_id', $tenantId)
            ->selectRaw('member_id, COUNT(*) as issue_count')
            ->groupBy('member_id')
            ->orderByDesc('issue_count')
            ->limit(10)
            ->pluck('issue_count', 'member_id');

        $members = LibraryMember::where('tenant_id', $tenantId)
            ->whereIn('id', $memberCounts->keys()->all())
            ->get(['id', 'member_id', 'member_type', 'name_bn', 'name_en', 'department', 'roll_number'])
            ->keyBy('id');

        $mostActiveMembers = $memberCounts->map(function ($count, $memberId) use ($members) {
            $member = $members->get($memberId);

            return [
                'member_id' => $member?->member_id,
                'name' => $member?->displayName(),
                'member_type' => $member?->member_type,
                'department' => $member?->department,
                'issue_count' => (int) $count,
            ];
        })->values()->all();

        // Subject-wise circulation.
        $subjectRows = DB::table('library_issues as li')
            ->join('library_books as lb', 'lb.id', '=', 'li.book_id')
            ->where('li.tenant_id', $tenantId)
            ->selectRaw("COALESCE(NULLIF(lb.subject, ''), 'Uncategorized') as subject, COUNT(*) as issue_count, COUNT(DISTINCT lb.id) as book_count")
            ->groupByRaw("COALESCE(NULLIF(lb.subject, ''), 'Uncategorized')")
            ->orderByDesc('issue_count')
            ->get()
            ->map(fn ($row) => [
                'subject' => $row->subject,
                'issue_count' => (int) $row->issue_count,
                'book_count' => (int) $row->book_count,
            ])
            ->values()
            ->all();

        return [
            'period' => [
                'from_date' => $from->toDateString(),
                'to_date' => $to->toDateString(),
            ],
            'summary' => [
                'total_issued' => $issuesInRange->count(),
                'total_returned' => $returnsInRange->count(),
                'currently_out' => LibraryIssue::where('tenant_id', $tenantId)->where('status', LibraryIssue::STATUS_ISSUED)->count(),
                'overdue_now' => LibraryIssue::where('tenant_id', $tenantId)
                    ->where('status', LibraryIssue::STATUS_ISSUED)
                    ->whereDate('due_date', '<', now()->toDateString())
                    ->count(),
                'lost' => LibraryIssue::where('tenant_id', $tenantId)->where('status', LibraryIssue::STATUS_LOST)->count(),
                'average_issued_per_day' => count($daily) > 0
                    ? round($issuesInRange->count() / count($daily), 2)
                    : 0.0,
            ],
            'daily' => $daily,
            'monthly' => $monthly,
            'most_borrowed_books' => $mostBorrowedBooks,
            'most_active_members' => $mostActiveMembers,
            'subject_wise' => $subjectRows,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // ── Collection Analysis ─────────────────────────────────────

    public function collectionAnalysis(string $tenantId): array
    {
        $booksTotal = LibraryBook::where('tenant_id', $tenantId)->count();

        $activeCopies = LibraryBookCopy::where('tenant_id', $tenantId)
            ->whereNotIn('status', [LibraryBookCopy::STATUS_WITHDRAWN])
            ->get(['id', 'book_id', 'status', 'purchase_price', 'purchase_date', 'created_at']);
        $activeCopyIds = $activeCopies->pluck('id')->all();

        // Category-wise book & copy count.
        $categories = LibraryCategory::where('tenant_id', $tenantId)
            ->orderBy('display_order')
            ->get(['id', 'name_bn', 'name_en']);

        $bookCategoryRows = DB::table('library_book_categories as lbc')
            ->join('library_books as lb', 'lb.id', '=', 'lbc.book_id')
            ->where('lb.tenant_id', $tenantId)
            ->selectRaw('lbc.category_id, COUNT(DISTINCT lbc.book_id) as book_count')
            ->groupBy('lbc.category_id')
            ->pluck('book_count', 'category_id');

        $copyCategoryRows = DB::table('library_book_copies as lbcp')
            ->join('library_book_categories as lbc', 'lbc.book_id', '=', 'lbcp.book_id')
            ->where('lbcp.tenant_id', $tenantId)
            ->where('lbcp.status', '!=', LibraryBookCopy::STATUS_WITHDRAWN)
            ->selectRaw('lbc.category_id, COUNT(lbcp.id) as copy_count')
            ->groupBy('lbc.category_id')
            ->pluck('copy_count', 'category_id');

        $assignedBookIds = DB::table('library_book_categories as lbc')
            ->join('library_books as lb', 'lb.id', '=', 'lbc.book_id')
            ->where('lb.tenant_id', $tenantId)
            ->distinct()
            ->pluck('lbc.book_id')
            ->all();
        $assignedActiveCopyIds = $activeCopies->whereIn('book_id', $assignedBookIds);

        $categoryWise = $categories->map(fn (LibraryCategory $cat) => [
            'category_id' => $cat->id,
            'category_name' => $cat->name_en ?: $cat->name_bn,
            'name_bn' => $cat->name_bn,
            'book_count' => (int) ($bookCategoryRows[$cat->id] ?? 0),
            'copy_count' => (int) ($copyCategoryRows[$cat->id] ?? 0),
        ])->values()->all();

        $categoryWise[] = [
            'category_id' => null,
            'category_name' => 'Uncategorized',
            'name_bn' => null,
            'book_count' => max(0, $booksTotal - count($assignedBookIds)),
            'copy_count' => max(0, $activeCopies->count() - $assignedActiveCopyIds->count()),
        ];

        // Language-wise distribution (book counts + active copies).
        $languageRows = LibraryBook::where('tenant_id', $tenantId)
            ->selectRaw("COALESCE(NULLIF(language, ''), 'other') as language, COUNT(*) as book_count")
            ->groupByRaw("COALESCE(NULLIF(language, ''), 'other')")
            ->orderByDesc('book_count')
            ->get();

        $copyBookIds = $activeCopies->pluck('book_id')->unique()->all();
        $bookLanguages = LibraryBook::where('tenant_id', $tenantId)
            ->whereIn('id', $copyBookIds)
            ->pluck('language', 'id');
        $copiesByLanguage = $activeCopies->countBy(fn ($copy) => $bookLanguages->get($copy->book_id) ?: 'other');

        $languageWise = $languageRows->map(fn ($row) => [
            'language' => $row->language,
            'book_count' => (int) $row->book_count,
            'copy_count' => (int) ($copiesByLanguage[$row->language] ?? 0),
        ])->values()->all();

        // Age of collection (active copies).
        $buckets = [
            'less_than_1_year' => ['label' => 'Less than 1 year', 'copies' => 0, 'value' => 0.0],
            '1_to_3_years' => ['label' => '1–3 years', 'copies' => 0, 'value' => 0.0],
            '3_to_5_years' => ['label' => '3–5 years', 'copies' => 0, 'value' => 0.0],
            '5_to_10_years' => ['label' => '5–10 years', 'copies' => 0, 'value' => 0.0],
            'more_than_10_years' => ['label' => '10+ years', 'copies' => 0, 'value' => 0.0],
            'unknown' => ['label' => 'Unknown', 'copies' => 0, 'value' => 0.0],
        ];
        $today = now()->startOfDay();
        foreach ($activeCopies as $copy) {
            $acquired = $copy->purchase_date
                ? Carbon::parse($copy->purchase_date)->startOfDay()
                : ($copy->created_at ? $copy->created_at->copy()->startOfDay() : null);
            $price = (float) ($copy->purchase_price ?? 0);
            if (! $acquired) {
                $buckets['unknown']['copies']++;
                $buckets['unknown']['value'] += $price;
                continue;
            }
            $years = abs($acquired->diffInDays($today)) / 365.25;
            if ($years < 1) {
                $key = 'less_than_1_year';
            } elseif ($years < 3) {
                $key = '1_to_3_years';
            } elseif ($years < 5) {
                $key = '3_to_5_years';
            } elseif ($years < 10) {
                $key = '5_to_10_years';
            } else {
                $key = 'more_than_10_years';
            }
            $buckets[$key]['copies']++;
            $buckets[$key]['value'] += $price;
        }
        $ageOfCollection = array_map(function ($bucket) {
            $bucket['value'] = round($bucket['value'], 2);

            return $bucket;
        }, array_values($buckets));

        // Utilization rate: copies / books never issued.
        $issuedCopyIds = LibraryIssue::where('tenant_id', $tenantId)
            ->whereNotNull('copy_id')
            ->distinct()
            ->pluck('copy_id')
            ->flip();
        $issuedBookIds = LibraryIssue::where('tenant_id', $tenantId)
            ->distinct()
            ->pluck('book_id')
            ->flip();

        $totalCopies = $activeCopies->count();
        $neverIssuedCopies = $activeCopies->filter(fn ($copy) => ! isset($issuedCopyIds[$copy->id]))->count();
        $issuedCopiesCount = $totalCopies - $neverIssuedCopies;

        $books = LibraryBook::where('tenant_id', $tenantId)->pluck('id');
        $neverIssuedBooks = $books->filter(fn ($bookId) => ! isset($issuedBookIds[$bookId]))->count();

        $totalPurchaseValue = round((float) $activeCopies->sum(fn ($c) => (float) ($c->purchase_price ?? 0)), 2);

        return [
            'summary' => [
                'total_books' => $booksTotal,
                'total_copies' => $totalCopies,
                'active_copies' => $activeCopies->whereNotIn('status', [LibraryBookCopy::STATUS_LOST])->count(),
                'withdrawn_or_lost_copies' => LibraryBookCopy::where('tenant_id', $tenantId)
                    ->whereIn('status', [LibraryBookCopy::STATUS_WITHDRAWN, LibraryBookCopy::STATUS_LOST])
                    ->count(),
                'available_copies' => $activeCopies->where('status', LibraryBookCopy::STATUS_AVAILABLE)->count(),
                'total_purchase_value' => $totalPurchaseValue,
            ],
            'category_wise' => $categoryWise,
            'language_wise' => $languageWise,
            'age_of_collection' => $ageOfCollection,
            'utilization' => [
                'total_copies' => $totalCopies,
                'issued_copies' => $issuedCopiesCount,
                'never_issued_copies' => $neverIssuedCopies,
                'never_issued_books' => $neverIssuedBooks,
                'total_books' => $books->count(),
                'utilization_rate_percent' => $totalCopies > 0
                    ? round(($issuedCopiesCount / $totalCopies) * 100, 2)
                    : 0.0,
                'never_issued_rate_percent' => $totalCopies > 0
                    ? round(($neverIssuedCopies / $totalCopies) * 100, 2)
                    : 0.0,
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // ── Member Report ───────────────────────────────────────────

    public function memberReport(string $tenantId): array
    {
        $members = LibraryMember::where('tenant_id', $tenantId)
            ->get(['id', 'member_id', 'member_type', 'name_bn', 'name_en', 'status', 'department', 'class_id', 'roll_number', 'membership_start_date', 'membership_expiry_date']);

        $statusCounts = $members->countBy('status');
        $typeCounts = $members->countBy('member_type');

        $activeMembers = (int) ($statusCounts[LibraryMember::STATUS_ACTIVE] ?? 0);
        $totalMembers = $members->count();

        $issueCounts = LibraryIssue::where('tenant_id', $tenantId)
            ->selectRaw('member_id, COUNT(*) as c')
            ->groupBy('member_id')
            ->pluck('c', 'member_id');

        $everBorrowedIds = $issueCounts->keys()->flip();
        $inactiveNoBorrow = $members->filter(fn ($m) => $m->status !== LibraryMember::STATUS_ACTIVE && ! isset($everBorrowedIds[$m->id]))->count();

        // Overdue members (currently issued & past due).
        $today = now()->toDateString();
        $overdueIssues = LibraryIssue::where('tenant_id', $tenantId)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->whereDate('due_date', '<', $today)
            ->get(['member_id', 'due_date']);

        $membersById = $members->keyBy('id');
        $overdueMembers = $overdueIssues->groupBy('member_id')->map(function ($rows, $memberId) use ($membersById, $today) {
            $member = $membersById->get($memberId);
            $maxDays = $rows->max(fn ($i) => (int) abs(Carbon::parse($i->due_date)->startOfDay()->diffInDays(Carbon::parse($today))));

            return [
                'member_id' => $member?->member_id,
                'name' => $member?->displayName(),
                'member_type' => $member?->member_type,
                'department' => $member?->department,
                'overdue_books' => $rows->count(),
                'max_overdue_days' => $maxDays,
            ];
        })->sortByDesc('overdue_books')->values()->all();

        // Fine outstanding report.
        $fineRows = LibraryFine::where('tenant_id', $tenantId)
            ->whereIn('status', [LibraryFine::STATUS_PENDING, LibraryFine::STATUS_PARTIAL])
            ->selectRaw('member_id, SUM(balance_amount) as outstanding, COUNT(*) as fine_count')
            ->groupBy('member_id')
            ->orderByDesc('outstanding')
            ->get();

        $fineOutstanding = $fineRows->map(function ($row) use ($membersById) {
            $member = $membersById->get($row->member_id);

            return [
                'member_id' => $member?->member_id,
                'name' => $member?->displayName(),
                'member_type' => $member?->member_type,
                'fine_count' => (int) $row->fine_count,
                'outstanding_amount' => round((float) $row->outstanding, 2),
            ];
        })->all();

        // Top borrowers.
        $topBorrowers = $issueCounts->sortDesc()->take(10)->map(function ($count, $memberId) use ($membersById) {
            $member = $membersById->get($memberId);

            return [
                'member_id' => $member?->member_id,
                'name' => $member?->displayName(),
                'member_type' => $member?->member_type,
                'department' => $member?->department,
                'total_borrowed' => (int) $count,
            ];
        })->values()->all();

        $borrowedMemberCount = $issueCounts->count();

        return [
            'summary' => [
                'total_members' => $totalMembers,
                'active_members' => $activeMembers,
                'inactive_members' => $totalMembers - $activeMembers,
                'members_by_status' => $statusCounts->all(),
                'members_by_type' => $typeCounts->all(),
                'members_who_borrowed' => $borrowedMemberCount,
                'members_who_never_borrowed' => max(0, $totalMembers - $borrowedMemberCount),
                'inactive_without_borrowing' => $inactiveNoBorrow,
                'overdue_members_count' => count($overdueMembers),
                'total_fine_outstanding' => round((float) $fineRows->sum('outstanding'), 2),
                'members_with_outstanding_fines' => $fineRows->count(),
                'membership_expired' => $members->filter(fn ($m) => $m->membership_expiry_date && $m->membership_expiry_date->copy()->endOfDay()->isPast())->count(),
            ],
            'active_vs_inactive' => [
                'active' => $activeMembers,
                'inactive' => $totalMembers - $activeMembers,
                'active_percent' => $totalMembers > 0 ? round(($activeMembers / $totalMembers) * 100, 2) : 0.0,
                'inactive_percent' => $totalMembers > 0 ? round((($totalMembers - $activeMembers) / $totalMembers) * 100, 2) : 0.0,
            ],
            'overdue_members' => $overdueMembers,
            'fine_outstanding' => $fineOutstanding,
            'top_borrowers' => $topBorrowers,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // ── Financial Report ────────────────────────────────────────

    public function financialReport(string $tenantId, ?int $year = null): array
    {
        $year = $year ?: (int) now()->year;
        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->endOfDay();

        // Fine collection monthly.
        $payments = LibraryFinePayment::where('tenant_id', $tenantId)
            ->whereBetween('paid_at', [$yearStart, $yearEnd])
            ->get(['amount', 'payment_method', 'paid_at']);

        $collectionByMonth = $payments->groupBy(fn ($p) => Carbon::parse($p->paid_at)->format('Y-m'))
            ->map(fn ($rows) => round((float) $rows->sum('amount'), 2));

        $fineCollectionMonthly = [];
        $months = [
            1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
            7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
        ];
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%04d-%02d', $year, $m);
            $fineCollectionMonthly[] = [
                'month' => $key,
                'month_name' => $months[$m],
                'collected' => (float) ($collectionByMonth[$key] ?? 0),
            ];
        }

        // Fine waiver report.
        $waivers = LibraryFineWaiver::where('tenant_id', $tenantId)
            ->where('status', LibraryFineWaiver::STATUS_APPROVED)
            ->whereBetween('approved_at', [$yearStart, $yearEnd])
            ->get(['amount', 'reason_category', 'waiver_type', 'approved_at']);

        $waiverByReason = $waivers->groupBy('reason_category')
            ->map(fn ($rows) => [
                'reason_category' => $rows->first()->reason_category,
                'count' => $rows->count(),
                'amount' => round((float) $rows->sum('amount'), 2),
            ])->values()->all();

        $waiverMonthly = [];
        $waiverByMonth = $waivers->groupBy(fn ($w) => Carbon::parse($w->approved_at)->format('Y-m'))
            ->map(fn ($rows) => round((float) $rows->sum('amount'), 2));
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%04d-%02d', $year, $m);
            $waiverMonthly[] = [
                'month' => $key,
                'month_name' => $months[$m],
                'waived' => (float) ($waiverByMonth[$key] ?? 0),
            ];
        }

        // Fine type breakdown (total billed in year).
        $finesByType = LibraryFine::where('tenant_id', $tenantId)
            ->whereBetween('fine_date', [$yearStart->toDateString(), $yearEnd->toDateString()])
            ->selectRaw('type, COUNT(*) as count, SUM(total_amount) as total_amount, SUM(paid_amount) as paid_amount, SUM(waived_amount) as waived_amount, SUM(balance_amount) as balance_amount')
            ->groupBy('type')
            ->get()
            ->map(fn ($row) => [
                'type' => $row->type,
                'count' => (int) $row->count,
                'total_amount' => round((float) $row->total_amount, 2),
                'paid_amount' => round((float) $row->paid_amount, 2),
                'waived_amount' => round((float) $row->waived_amount, 2),
                'balance_amount' => round((float) $row->balance_amount, 2),
            ])->values()->all();

        // Purchase vs withdrawal.
        $purchases = LibraryBookCopy::where('tenant_id', $tenantId)
            ->where(function ($q) use ($yearStart, $yearEnd) {
                $q->whereBetween('purchase_date', [$yearStart->toDateString(), $yearEnd->toDateString()])
                    ->orWhere(function ($q2) use ($yearStart, $yearEnd) {
                        $q2->whereNull('purchase_date')->whereBetween('created_at', [$yearStart, $yearEnd]);
                    });
            })
            ->get(['purchase_price', 'purchase_date', 'created_at']);

        $purchaseByMonth = $purchases->groupBy(fn ($c) => Carbon::parse($c->purchase_date ?? $c->created_at)->format('Y-m'))
            ->map(fn ($rows) => [
                'copies' => $rows->count(),
                'amount' => round((float) $rows->sum(fn ($c) => (float) ($c->purchase_price ?? 0)), 2),
            ]);

        $withdrawals = LibraryWithdrawal::where('tenant_id', $tenantId)
            ->where(function ($q) use ($yearStart, $yearEnd) {
                $q->whereBetween('disposal_date', [$yearStart->toDateString(), $yearEnd->toDateString()])
                    ->orWhere(function ($q2) use ($yearStart, $yearEnd) {
                        $q2->whereNull('disposal_date')->whereBetween('created_at', [$yearStart, $yearEnd]);
                    });
            })
            ->get(['disposal_method', 'disposal_income', 'disposal_date', 'created_at', 'income_recorded_at']);

        $withdrawalByMonth = $withdrawals->groupBy(fn ($w) => Carbon::parse($w->disposal_date ?? $w->created_at)->format('Y-m'))
            ->map(fn ($rows) => [
                'copies' => $rows->count(),
                'disposal_income' => round((float) $rows->sum('disposal_income'), 2),
            ]);

        $purchaseVsWithdrawal = [];
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%04d-%02d', $year, $m);
            $purchase = $purchaseByMonth[$key] ?? ['copies' => 0, 'amount' => 0.0];
            $withdrawal = $withdrawalByMonth[$key] ?? ['copies' => 0, 'disposal_income' => 0.0];
            $purchaseVsWithdrawal[] = [
                'month' => $key,
                'month_name' => $months[$m],
                'purchased_copies' => (int) ($purchase['copies'] ?? 0),
                'purchase_amount' => (float) ($purchase['amount'] ?? 0),
                'withdrawn_copies' => (int) ($withdrawal['copies'] ?? 0),
                'disposal_income' => (float) ($withdrawal['disposal_income'] ?? 0),
            ];
        }

        $withdrawalMethods = $withdrawals->groupBy('disposal_method')
            ->map(fn ($rows) => [
                'disposal_method' => $rows->first()->disposal_method,
                'copies' => $rows->count(),
                'disposal_income' => round((float) $rows->sum('disposal_income'), 2),
            ])->values()->all();

        // Asset value report.
        $purchaseValuation = $this->assets->valuationReport($tenantId, 'purchase_price');
        $depreciatedValuation = $this->assets->valuationReport($tenantId, 'depreciation');
        $marketValuation = $this->assets->valuationReport($tenantId, 'market_value');
        $annualAsset = $this->assets->annualReport($tenantId, $year);
        $assetRecord = DB::table('library_asset_depreciations')
            ->where('tenant_id', $tenantId)
            ->where('year', $year)
            ->first();

        return [
            'year' => $year,
            'fine_collection' => [
                'monthly' => $fineCollectionMonthly,
                'total_collected' => round((float) $payments->sum('amount'), 2),
                'payments_count' => $payments->count(),
                'by_method' => $payments->groupBy('payment_method')
                    ->map(fn ($rows) => [
                        'method' => $rows->first()->payment_method,
                        'count' => $rows->count(),
                        'amount' => round((float) $rows->sum('amount'), 2),
                    ])->values()->all(),
                'fines_by_type' => $finesByType,
            ],
            'fine_waivers' => [
                'monthly' => $waiverMonthly,
                'total_waived' => round((float) $waivers->sum('amount'), 2),
                'waivers_count' => $waivers->count(),
                'by_reason' => $waiverByReason,
            ],
            'purchase_vs_withdrawal' => [
                'monthly' => $purchaseVsWithdrawal,
                'total_purchased_copies' => $purchases->count(),
                'total_purchase_amount' => round((float) $purchases->sum(fn ($c) => (float) ($c->purchase_price ?? 0)), 2),
                'total_withdrawn_copies' => $withdrawals->count(),
                'total_disposal_income' => round((float) $withdrawals->sum('disposal_income'), 2),
                'disposal_income_pending_accounts' => round((float) $withdrawals
                    ->filter(fn ($w) => (float) $w->disposal_income > 0 && empty($w->income_recorded_at))
                    ->sum('disposal_income'), 2),
                'withdrawals_by_method' => $withdrawalMethods,
            ],
            'asset_value' => [
                'as_of' => $purchaseValuation['as_of'],
                'depreciation_rate_percent' => $purchaseValuation['depreciation_rate_percent'],
                'purchase_price_based' => $purchaseValuation,
                'current_market_value_based' => $marketValuation,
                'depreciation_based' => $depreciatedValuation,
                'annual_report' => $annualAsset,
                'recorded_status' => $assetRecord ? [
                    'id' => $assetRecord->id,
                    'status' => $assetRecord->status,
                    'net_asset_value' => (float) $assetRecord->net_asset_value,
                    'accounts_recorded_at' => $assetRecord->accounts_recorded_at,
                    'accounts_reference' => $assetRecord->accounts_reference,
                ] : null,
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // ── Usage Analytics ─────────────────────────────────────────

    public function usageAnalytics(string $tenantId, ?int $year = null): array
    {
        $year = $year ?: (int) now()->year;
        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->endOfDay();

        $issues = LibraryIssue::where('tenant_id', $tenantId)
            ->whereBetween('issue_date', [$yearStart->toDateString(), $yearEnd->toDateString()])
            ->get(['id', 'book_id', 'issue_date', 'issued_at']);

        $monthNames = [
            1 => 'January', 2 => 'February', 3 => 'March', 4 => 'April', 5 => 'May', 6 => 'June',
            7 => 'July', 8 => 'August', 9 => 'September', 10 => 'October', 11 => 'November', 12 => 'December',
        ];
        $dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

        // Peak borrowing: month.
        $monthCounts = $issues->countBy(fn ($i) => (int) Carbon::parse($i->issue_date)->month)->all();
        $monthly = [];
        for ($m = 1; $m <= 12; $m++) {
            $monthly[] = ['month' => $m, 'month_name' => $monthNames[$m], 'count' => (int) ($monthCounts[$m] ?? 0)];
        }
        uasort($monthCounts, fn ($a, $b) => $b <=> $a);
        $peakMonthKey = array_key_first($monthCounts);

        // Peak borrowing: day of week (from issued_at, fallback issue_date).
        $dayCounts = $issues->countBy(fn ($i) => (int) Carbon::parse($i->issued_at ?? $i->issue_date)->dayOfWeek)->all();
        $dayOfWeek = [];
        for ($d = 0; $d < 7; $d++) {
            $dayOfWeek[] = ['day' => $d, 'day_name' => $dayNames[$d], 'count' => (int) ($dayCounts[$d] ?? 0)];
        }
        uasort($dayCounts, fn ($a, $b) => $b <=> $a);
        $peakDayKey = array_key_first($dayCounts);

        // Peak borrowing: hour (from issued_at).
        $hourCounts = $issues->filter(fn ($i) => $i->issued_at)
            ->countBy(fn ($i) => (int) Carbon::parse($i->issued_at)->hour)
            ->all();
        $hours = [];
        for ($h = 0; $h < 24; $h++) {
            $hours[] = ['hour' => $h, 'label' => sprintf('%02d:00', $h), 'count' => (int) ($hourCounts[$h] ?? 0)];
        }
        uasort($hourCounts, fn ($a, $b) => $b <=> $a);
        $peakHourKey = array_key_first($hourCounts);

        // Popular categories.
        $popularCategories = DB::table('library_issues as li')
            ->join('library_book_categories as lbc', 'lbc.book_id', '=', 'li.book_id')
            ->join('library_categories as lc', 'lc.id', '=', 'lbc.category_id')
            ->where('li.tenant_id', $tenantId)
            ->whereBetween('li.issue_date', [$yearStart->toDateString(), $yearEnd->toDateString()])
            ->selectRaw('lc.id as category_id, lc.name_en, lc.name_bn, COUNT(*) as issue_count')
            ->groupBy('lc.id', 'lc.name_en', 'lc.name_bn')
            ->orderByDesc('issue_count')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'category_id' => $row->category_id,
                'category_name' => $row->name_en ?: $row->name_bn,
                'issue_count' => (int) $row->issue_count,
            ])->values()->all();

        // Seasonal trends: monthly counts for the last 24 months + per-month averages.
        $trendStart = now()->startOfMonth()->subMonths(23);
        $trendIssues = LibraryIssue::where('tenant_id', $tenantId)
            ->whereDate('issue_date', '>=', $trendStart->toDateString())
            ->get(['issue_date'])
            ->countBy(fn ($i) => Carbon::parse($i->issue_date)->format('Y-m'));

        $monthlyTrend = [];
        $cursor = $trendStart->copy();
        for ($i = 0; $i < 24; $i++) {
            $key = $cursor->format('Y-m');
            $monthlyTrend[] = [
                'month' => $key,
                'month_name' => $cursor->format('F'),
                'season' => $this->seasonForMonth($cursor->month),
                'count' => (int) ($trendIssues[$key] ?? 0),
            ];
            $cursor->addMonth();
        }

        $seasonalBuckets = ['Winter' => [], 'Spring' => [], 'Summer' => [], 'Autumn' => []];
        foreach ($monthlyTrend as $row) {
            $seasonalBuckets[$row['season']][] = $row['count'];
        }
        $seasonalTrends = [];
        foreach ($seasonalBuckets as $season => $counts) {
            $seasonalTrends[] = [
                'season' => $season,
                'months_sampled' => count($counts),
                'total_issues' => array_sum($counts),
                'average_per_month' => count($counts) > 0 ? round(array_sum($counts) / count($counts), 2) : 0.0,
            ];
        }

        // OPAC usage statistics.
        $searchQuery = LibrarySearchHistory::where('tenant_id', $tenantId);
        $totalSearches = (clone $searchQuery)->count();
        $searchesThisYear = (clone $searchQuery)->whereBetween('created_at', [$yearStart, $yearEnd])->count();
        $zeroResultSearches = (clone $searchQuery)->where('result_count', 0)->count();
        $uniqueMembers = (clone $searchQuery)->whereNotNull('member_id')->distinct()->count('member_id');
        $uniqueUsers = (clone $searchQuery)->whereNotNull('user_id')->distinct()->count('user_id');

        $searchTypes = (clone $searchQuery)
            ->selectRaw('search_type, COUNT(*) as c')
            ->groupBy('search_type')
            ->pluck('c', 'search_type');

        $searchSources = (clone $searchQuery)
            ->selectRaw('source, COUNT(*) as c')
            ->groupBy('source')
            ->pluck('c', 'source');

        $topQueries = (clone $searchQuery)
            ->whereNotNull('query')
            ->where('query', '!=', '')
            ->selectRaw('LOWER(query) as normalized, MIN(query) as query_text, COUNT(*) as search_count')
            ->groupByRaw('LOWER(query)')
            ->orderByDesc('search_count')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'query' => (string) $row->query_text,
                'search_count' => (int) $row->search_count,
            ])->values()->all();

        $searchesByMonth = (clone $searchQuery)
            ->whereBetween('created_at', [$yearStart, $yearEnd])
            ->get(['created_at'])
            ->countBy(fn ($s) => Carbon::parse($s->created_at)->format('Y-m'));
        $opacMonthly = [];
        for ($m = 1; $m <= 12; $m++) {
            $key = sprintf('%04d-%02d', $year, $m);
            $opacMonthly[] = [
                'month' => $key,
                'month_name' => $monthNames[$m],
                'searches' => (int) ($searchesByMonth[$key] ?? 0),
            ];
        }

        // Digital resource usage.
        $digitalBorrowings = LibraryDigitalBorrowing::where('tenant_id', $tenantId)
            ->whereBetween('borrowed_at', [$yearStart, $yearEnd])
            ->get(['id', 'resource_id', 'status', 'borrowed_at', 'returned_at']);
        $digitalSessions = LibraryReadingSession::where('tenant_id', $tenantId)
            ->whereBetween('started_at', [$yearStart, $yearEnd])
            ->get(['id', 'resource_id', 'member_id', 'duration_seconds']);
        $digitalProgress = LibraryReadingProgress::where('tenant_id', $tenantId)
            ->whereBetween('last_read_at', [$yearStart, $yearEnd])
            ->get(['id', 'resource_id', 'member_id', 'completed_at', 'total_reading_seconds']);

        $resourceIds = $digitalBorrowings->pluck('resource_id')
            ->merge($digitalSessions->pluck('resource_id'))
            ->merge($digitalProgress->pluck('resource_id'))
            ->unique()->values()->all();
        $resources = LibraryDigitalResource::where('tenant_id', $tenantId)
            ->whereIn('id', $resourceIds)
            ->get(['id', 'title', 'title_bn', 'file_type', 'category_id'])
            ->keyBy('id');

        $topDigitalResources = $resources->map(function (LibraryDigitalResource $resource) use ($digitalBorrowings, $digitalSessions, $digitalProgress) {
            $borrowCount = $digitalBorrowings->where('resource_id', $resource->id)->count();
            $sessions = $digitalSessions->where('resource_id', $resource->id);
            $seconds = (int) $sessions->sum('duration_seconds');
            $completed = $digitalProgress->where('resource_id', $resource->id)->whereNotNull('completed_at')->count();

            return [
                'resource_id' => $resource->id,
                'title' => $resource->title_bn ?: $resource->title,
                'file_type' => $resource->file_type,
                'borrowings' => $borrowCount,
                'reading_sessions' => $sessions->count(),
                'total_reading_seconds' => $seconds,
                'total_reading_minutes' => round($seconds / 60, 2),
                'completed_reads' => $completed,
                'engagement_score' => $borrowCount * 3 + $sessions->count() + $completed * 2,
            ];
        })->sortByDesc('engagement_score')->take(10)->values()->all();

        $digitalByType = $resources->groupBy('file_type')->map(fn ($rows) => [
            'file_type' => $rows->first()->file_type,
            'resources_used' => $rows->count(),
            'borrowings' => $digitalBorrowings->whereIn('resource_id', $rows->pluck('id'))->count(),
        ])->values()->all();

        $totalReadingSeconds = (int) $digitalSessions->sum('duration_seconds');

        return [
            'year' => $year,
            'peak_borrowing' => [
                'month' => $peakMonthKey !== null ? [
                    'month' => $peakMonthKey,
                    'month_name' => $monthNames[$peakMonthKey],
                    'count' => (int) ($monthCounts[$peakMonthKey] ?? 0),
                ] : null,
                'day_of_week' => $peakDayKey !== null ? [
                    'day' => $peakDayKey,
                    'day_name' => $dayNames[$peakDayKey],
                    'count' => (int) ($dayCounts[$peakDayKey] ?? 0),
                ] : null,
                'hour' => $peakHourKey !== null ? [
                    'hour' => $peakHourKey,
                    'label' => sprintf('%02d:00', $peakHourKey),
                    'count' => (int) ($hourCounts[$peakHourKey] ?? 0),
                ] : null,
            ],
            'by_month' => $monthly,
            'by_day_of_week' => $dayOfWeek,
            'by_hour' => $hours,
            'popular_categories' => $popularCategories,
            'seasonal_trends' => [
                'monthly_last_24_months' => $monthlyTrend,
                'seasons' => $seasonalTrends,
            ],
            'opac_usage' => [
                'total_searches' => $totalSearches,
                'searches_this_year' => $searchesThisYear,
                'zero_result_searches' => $zeroResultSearches,
                'zero_result_rate_percent' => $totalSearches > 0 ? round(($zeroResultSearches / $totalSearches) * 100, 2) : 0.0,
                'unique_members' => $uniqueMembers,
                'unique_users' => $uniqueUsers,
                'by_search_type' => $searchTypes->all(),
                'by_source' => $searchSources->all(),
                'top_queries' => $topQueries,
                'monthly' => $opacMonthly,
            ],
            'digital_usage' => [
                'total_active_digital_resources' => LibraryDigitalResource::where('tenant_id', $tenantId)->where('is_active', true)->count(),
                'resources_used' => $resources->count(),
                'borrowings' => $digitalBorrowings->count(),
                'returned' => $digitalBorrowings->where('status', LibraryDigitalBorrowing::STATUS_RETURNED)->count(),
                'expired' => $digitalBorrowings->where('status', LibraryDigitalBorrowing::STATUS_EXPIRED)->count(),
                'reading_sessions' => $digitalSessions->count(),
                'unique_readers' => $digitalSessions->pluck('member_id')->unique()->count(),
                'total_reading_seconds' => $totalReadingSeconds,
                'total_reading_hours' => round($totalReadingSeconds / 3600, 2),
                'completed_reads' => $digitalProgress->whereNotNull('completed_at')->count(),
                'active_borrowings_now' => LibraryDigitalBorrowing::where('tenant_id', $tenantId)->where('status', LibraryDigitalBorrowing::STATUS_ACTIVE)->count(),
                'digital_reservations_active' => LibraryDigitalReservation::where('tenant_id', $tenantId)
                    ->whereIn('status', [LibraryDigitalReservation::STATUS_WAITING, LibraryDigitalReservation::STATUS_AVAILABLE])
                    ->count(),
                'by_file_type' => $digitalByType,
                'top_resources' => $topDigitalResources,
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function seasonForMonth(int $month): string
    {
        return match (true) {
            in_array($month, [12, 1, 2], true) => 'Winter',
            in_array($month, [3, 4, 5], true) => 'Spring',
            in_array($month, [6, 7, 8], true) => 'Summer',
            default => 'Autumn',
        };
    }
}
