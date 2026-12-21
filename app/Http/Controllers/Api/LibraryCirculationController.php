<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibraryBookCopy;
use App\Models\LibraryIssue;
use App\Models\LibraryLostBook;
use App\Models\LibraryMember;
use App\Models\LibraryReservation;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryFineService;
use App\Services\Library\LibraryMemberService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 111)]
class LibraryCirculationController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryCirculationService $circulation,
        protected LibraryFineService $fines,
        protected LibraryMemberService $members
    ) {}

    // ── Eligibility ─────────────────────────────────────────────

    public function eligibility(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);
        if (! $this->canAccessMemberRecord($request, $member)) {
            return $this->libraryError('You are not allowed to view this member.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->circulation->eligibility($member),
        ]);
    }

    // ── Issues ──────────────────────────────────────────────────

    public function indexIssues(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryIssue::where('tenant_id', $tenant->id)
            ->with([
                'member:id,member_id,member_type,name_bn,name_en,class_id,phone',
                'book:id,title_bn,title_en',
                'copy:id,accession_number,barcode,condition,status,purchase_price',
            ]);

        if (! $this->members->canActOnBehalf($request->user())) {
            $own = $this->members->resolveMemberForUser($request->user());
            if (! $own) {
                return $this->libraryError('No library member profile is linked to this account.', 403);
            }
            $query->where('member_id', $own->id);
        } elseif ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? '00000000-0000-0000-0000-000000000000');
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($bookId = $request->query('book_id')) {
            $query->where('book_id', $bookId);
        }
        if ($copyId = $request->query('copy_id')) {
            $query->where('copy_id', $copyId);
        }
        if ($request->boolean('overdue') || $request->query('overdue') === '1') {
            $query->where('status', LibraryIssue::STATUS_ISSUED)
                ->where('due_date', '<', now()->toDateString());
        }
        if ($fromDate = $request->query('from_date')) {
            $query->whereDate('issue_date', '>=', $fromDate);
        }
        if ($toDate = $request->query('to_date')) {
            $query->whereDate('issue_date', '<=', $toDate);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('issued_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function issueBook(Request $request): JsonResponse
    {
        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can issue books.', 403);
        }

        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'member_id' => ['required', 'string', 'max:100'],
            'copy_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'barcode' => ['sometimes', 'nullable', 'string', 'max:120'],
            'accession_number' => ['sometimes', 'nullable', 'string', 'max:120'],
            'code' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'issue_date' => ['sometimes', 'nullable', 'date'],
            'borrowing_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $member = $this->members->findByIdentifier($tenant->id, (string) $validated['member_id']);
        if (! $member) {
            return $this->libraryError('Library member not found.', 404);
        }

        $copy = $this->resolveBookCopy($tenant->id, $validated);
        if (! $copy) {
            return $this->libraryError('Book copy not found for the provided identifier.', 404);
        }

        try {
            $issue = $this->circulation->issue($member, $copy, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Book issued successfully.',
            'data' => [
                'issue' => $issue,
                'receipt' => $this->circulation->issueReceiptData($issue->fresh()),
            ],
        ], 201);
    }

    public function showIssue(Request $request, LibraryIssue $issue): JsonResponse
    {
        $this->ensureLibraryTenant($request, $issue->tenant_id);
        if (! $this->canAccessMemberRecord($request, $issue->member_id)) {
            return $this->libraryError('Issue not found.', 404);
        }

        $issue->load([
            'member:id,member_id,member_type,name_bn,name_en,class_id,section_id,department,phone,email',
            'book:id,title_bn,title_en',
            'copy:id,accession_number,barcode,condition,status,purchase_price',
            'renewals.performer:id,name_bn,name_en',
            'fines.payments',
            'fines.waivers',
            'damageAssessment',
            'lostBook',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $issue,
        ]);
    }

    public function issueReceiptData(Request $request, LibraryIssue $issue): JsonResponse
    {
        $this->ensureLibraryTenant($request, $issue->tenant_id);
        if (! $this->canAccessMemberRecord($request, $issue->member_id)) {
            return $this->libraryError('Issue not found.', 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->circulation->issueReceiptData($issue),
        ]);
    }

    public function memberIssues(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);
        if (! $this->canAccessMemberRecord($request, $member)) {
            return $this->libraryError('You are not allowed to view this member.', 403);
        }

        $query = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->with([
                'book:id,title_bn,title_en',
                'copy:id,accession_number,barcode,condition,status,purchase_price',
                'renewals',
                'fines',
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('issued_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
            'summary' => [
                'active' => LibraryIssue::where('tenant_id', $member->tenant_id)
                    ->where('member_id', $member->id)
                    ->where('status', LibraryIssue::STATUS_ISSUED)
                    ->count(),
                'overdue' => LibraryIssue::where('tenant_id', $member->tenant_id)
                    ->where('member_id', $member->id)
                    ->where('status', LibraryIssue::STATUS_ISSUED)
                    ->where('due_date', '<', now()->toDateString())
                    ->count(),
                'total' => LibraryIssue::where('tenant_id', $member->tenant_id)
                    ->where('member_id', $member->id)
                    ->count(),
            ],
        ]);
    }

    public function returnBook(Request $request, LibraryIssue $issue): JsonResponse
    {
        $this->ensureLibraryTenant($request, $issue->tenant_id);

        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can process book returns.', 403);
        }

        $validated = $request->validate([
            'return_condition' => ['sometimes', 'nullable', Rule::in(LibraryIssue::CONDITIONS)],
            'condition' => ['sometimes', 'nullable', Rule::in(LibraryIssue::CONDITIONS)],
            'return_date' => ['sometimes', 'nullable', 'date'],
            'repair_estimate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'condition_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'photo_paths' => ['sometimes', 'array'],
            'photo_paths.*' => ['string', 'max:500'],
            'photos' => ['sometimes', 'array', 'max:5'],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        if (empty($validated['return_condition']) && ! empty($validated['condition'])) {
            $validated['return_condition'] = $validated['condition'];
        }
        unset($validated['condition']);

        $uploaded = $this->storeUploadedPhotos($request, 'photos', $issue->tenant_id, 'damage-photos');
        $validated['photo_paths'] = array_values(array_unique(array_merge(
            $validated['photo_paths'] ?? [],
            $uploaded
        )));
        unset($validated['photos']);

        try {
            $result = $this->circulation->returnBook($issue, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Book returned successfully.',
            'data' => $result,
        ]);
    }

    public function renewIssue(Request $request, LibraryIssue $issue): JsonResponse
    {
        $this->ensureLibraryTenant($request, $issue->tenant_id);

        $isStaff = $this->members->canActOnBehalf($request->user());
        if (! $isStaff && ! $this->canAccessMemberRecord($request, $issue->member_id)) {
            return $this->libraryError('Issue not found.', 404);
        }

        $validated = $request->validate([
            'renewal_type' => ['sometimes', 'nullable', Rule::in(['normal', 'special'])],
            'days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        // Members can only perform normal renewals from the app/portal.
        if (! $isStaff && ($validated['renewal_type'] ?? 'normal') !== 'normal') {
            return $this->libraryError('Only library staff can perform a special renewal.', 403);
        }

        try {
            $issue = $this->circulation->renew($issue, $validated, $request->user()->id, $isStaff);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Book renewed successfully.',
            'data' => $issue,
        ]);
    }

    public function overdueList(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $isStaff = $this->members->canActOnBehalf($request->user());

        $reports = $this->circulation->overdueReports($tenant->id);
        $rows = collect($reports['current_overdue_list']);

        if (! $isStaff) {
            $own = $this->members->resolveMemberForUser($request->user());
            if (! $own) {
                return $this->libraryError('No library member profile is linked to this account.', 403);
            }
            $rows = $rows->where('member_id', $own->member_id)->values();
        } else {
            if ($memberType = $request->query('member_type')) {
                $rows = $rows->where('member_type', $memberType)->values();
            }
            if ($search = trim((string) $request->query('search', ''))) {
                $needle = mb_strtolower($search);
                $rows = $rows->filter(function ($row) use ($needle) {
                    $haystack = mb_strtolower(implode(' ', array_filter([
                        $row['issue_number'] ?? null,
                        $row['member_id'] ?? null,
                        $row['member_name'] ?? null,
                        $row['book_title'] ?? null,
                        $row['accession_number'] ?? null,
                        $row['class_name'] ?? null,
                        $row['department'] ?? null,
                    ])));

                    return str_contains($haystack, $needle);
                })->values();
            }
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'summary' => [
                    'total_overdue_books' => $rows->count(),
                    'total_overdue_members' => $rows->pluck('member_id')->filter()->unique()->count(),
                    'total_fine_amount' => round((float) $rows->sum('fine_amount'), 2),
                ],
                'items' => $rows->values(),
            ],
        ]);
    }

    public function overdueReports(Request $request): JsonResponse
    {
        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can view overdue reports.', 403);
        }

        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->circulation->overdueReports($tenant->id),
        ]);
    }

    // ── Reservations / Hold Queue ───────────────────────────────

    public function indexReservations(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryReservation::where('tenant_id', $tenant->id)
            ->with([
                'book:id,title_bn,title_en',
                'member:id,member_id,member_type,name_bn,name_en,phone',
                'copy:id,accession_number,barcode,status',
            ]);

        if (! $this->members->canActOnBehalf($request->user())) {
            $own = $this->members->resolveMemberForUser($request->user());
            if (! $own) {
                return $this->libraryError('No library member profile is linked to this account.', 403);
            }
            $query->where('member_id', $own->id);
        } elseif ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? '00000000-0000-0000-0000-000000000000');
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($bookId = $request->query('book_id')) {
            $query->where('book_id', $bookId);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByRaw("CASE WHEN status = 'waiting' THEN queue_position ELSE 0 END")
            ->orderByDesc('reserved_at')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function reserveBook(Request $request): JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $tenant = $request->user()->tenant;
        $member = $context['member'];

        $validated = $request->validate([
            'book_id' => ['required', 'uuid'],
            'priority' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
        ]);

        $book = LibraryBook::where('tenant_id', $tenant->id)->find($validated['book_id']);
        if (! $book) {
            return $this->libraryError('Book not found.', 404);
        }

        try {
            $reservation = $this->circulation->reserve($member, $book, $validated);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $isHeld = $reservation->status === LibraryReservation::STATUS_HELD;

        return response()->json([
            'status' => 'success',
            'message' => $isHeld
                ? 'A copy is available and held for you. Collect it within the hold period.'
                : 'Book reserved. You will be notified when a copy becomes available.',
            'data' => $reservation,
        ], 201);
    }

    public function queueStatus(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureLibraryTenant($request, $book->tenant_id);

        $settings = $this->fines->settings($book->tenant_id);

        $active = LibraryReservation::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->whereIn('status', LibraryReservation::ACTIVE_STATUSES)
            ->with([
                'member:id,member_id,member_type,name_bn,name_en',
                'copy:id,accession_number,barcode,status',
            ])
            ->orderByRaw("CASE WHEN status = 'held' THEN 0 ELSE 1 END")
            ->orderBy('queue_position')
            ->orderBy('reserved_at')
            ->get()
            ->map(fn (LibraryReservation $reservation) => [
                'reservation_id' => $reservation->id,
                'status' => $reservation->status,
                'queue_position' => $reservation->queue_position,
                'priority' => $reservation->priority,
                'member_id' => $reservation->member?->member_id,
                'member_name' => $reservation->member?->displayName(),
                'member_type' => $reservation->member?->member_type,
                'copy_id' => $reservation->copy_id,
                'accession_number' => $reservation->copy?->accession_number,
                'reserved_at' => $reservation->reserved_at?->toIso8601String(),
                'ready_at' => $reservation->ready_at?->toIso8601String(),
                'expires_at' => $reservation->expires_at?->toIso8601String(),
            ])
            ->values();

        $copies = LibraryBookCopy::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->get(['id', 'status', 'condition']);

        $waitingCount = $active->where('status', LibraryReservation::STATUS_WAITING)->count();
        $heldCount = $active->where('status', LibraryReservation::STATUS_HELD)->count();

        return response()->json([
            'status' => 'success',
            'data' => [
                'book' => [
                    'id' => $book->id,
                    'title' => $book->displayTitle(),
                    'title_bn' => $book->title_bn,
                    'title_en' => $book->title_en,
                ],
                'settings' => [
                    'hold_days' => (int) ($settings->reservation_hold_days ?? 3),
                ],
                'copies' => [
                    'total' => $copies->count(),
                    'available' => $copies->where('status', LibraryBookCopy::STATUS_AVAILABLE)->count(),
                    'borrowed' => $copies->where('status', LibraryBookCopy::STATUS_BORROWED)->count(),
                    'reserved' => $copies->where('status', LibraryBookCopy::STATUS_RESERVED)->count(),
                ],
                'waiting_count' => $waitingCount,
                'held_count' => $heldCount,
                'queue' => $active,
            ],
        ]);
    }

    public function cancelReservation(Request $request, LibraryReservation $reservation): JsonResponse
    {
        $this->ensureLibraryTenant($request, $reservation->tenant_id);

        if (! $this->canAccessMemberRecord($request, $reservation->member_id)) {
            return $this->libraryError('Reservation not found.', 404);
        }

        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        try {
            $reservation = $this->circulation->cancelReservation($reservation, $validated['reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Reservation cancelled.',
            'data' => $reservation,
        ]);
    }

    public function updateHold(Request $request, LibraryReservation $reservation): JsonResponse
    {
        $this->ensureLibraryTenant($request, $reservation->tenant_id);

        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can manage holds.', 403);
        }

        $validated = $request->validate([
            'hold_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:60'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ]);

        try {
            $reservation = $this->circulation->updateHold($reservation, $validated);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Hold updated.',
            'data' => $reservation,
        ]);
    }

    // ── Lost Books ──────────────────────────────────────────────

    public function indexLostBooks(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryLostBook::where('tenant_id', $tenant->id)
            ->with([
                'member:id,member_id,member_type,name_bn,name_en',
                'book:id,title_bn,title_en',
                'copy:id,accession_number,barcode,status,purchase_price',
                'issue:id,issue_number,issue_date,due_date,status',
                'fine:id,fine_number,status,total_amount,paid_amount,balance_amount',
            ]);

        if (! $this->members->canActOnBehalf($request->user())) {
            $own = $this->members->resolveMemberForUser($request->user());
            if (! $own) {
                return $this->libraryError('No library member profile is linked to this account.', 403);
            }
            $query->where('member_id', $own->id);
        } elseif ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? '00000000-0000-0000-0000-000000000000');
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($request->boolean('pending_only')) {
            $query->where('status', LibraryLostBook::STATUS_PENDING);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('reported_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function markLost(Request $request, LibraryIssue $issue): JsonResponse
    {
        $this->ensureLibraryTenant($request, $issue->tenant_id);

        $isStaff = $this->members->canActOnBehalf($request->user());
        if (! $isStaff && ! $this->canAccessMemberRecord($request, $issue->member_id)) {
            return $this->libraryError('Issue not found.', 404);
        }

        $validated = $request->validate([
            'price_source' => ['sometimes', 'nullable', Rule::in(['purchase', 'market'])],
            'market_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'book_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'processing_fee' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'lost_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        // Staff marking a lost book requires >= 30 days overdue (enforced by service).
        // Members can self-report a lost book at any time.
        try {
            $result = $this->circulation->markLost($issue, $validated, $request->user()->id, $isStaff);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => $isStaff
                ? 'Book marked as lost by librarian. Lost fine has been generated.'
                : 'Lost book reported. Lost fine has been generated.',
            'data' => $result,
        ], 201);
    }

    public function recoverLost(Request $request, LibraryLostBook $lostBook): JsonResponse
    {
        $this->ensureLibraryTenant($request, $lostBook->tenant_id);

        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can record a recovered lost book.', 403);
        }

        $validated = $request->validate([
            'recovery_action' => ['required', Rule::in(LibraryLostBook::RECOVERY_ACTIONS)],
            'recovery_condition' => ['sometimes', 'nullable', Rule::in(LibraryBookCopy::CONDITIONS)],
            'refund_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'refund_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $lostBook = $this->circulation->recoverLostBook($lostBook, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Lost book recovery recorded.',
            'data' => $lostBook,
        ]);
    }

    // ── Borrowing Privilege ─────────────────────────────────────

    public function updateBorrowingPrivilege(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can change borrowing privileges.', 403);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['suspend', 'restore'])],
            'until' => ['sometimes', 'nullable', 'date'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        try {
            if ($validated['action'] === 'suspend') {
                if (empty($validated['reason'])) {
                    return $this->libraryError('A reason is required to suspend borrowing privilege.', 422);
                }
                $member = $this->circulation->suspendBorrowing(
                    $member,
                    (string) $validated['reason'],
                    $validated['until'] ?? null,
                    $request->user()->id
                );
                $message = 'Borrowing privilege suspended.';
            } else {
                $member = $this->circulation->restoreBorrowing($member, $request->user()->id);
                $message = 'Borrowing privilege restored.';
            }
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => [
                'member' => $member,
                'borrowing_eligibility' => $this->circulation->eligibility($member),
            ],
        ]);
    }

    // ── Internal helpers ────────────────────────────────────────

    private function canAccessMemberRecord(Request $request, LibraryMember|string $member): bool
    {
        if ($this->members->canActOnBehalf($request->user())) {
            return true;
        }

        $memberId = $member instanceof LibraryMember ? $member->id : $member;
        $own = $this->members->resolveMemberForUser($request->user());

        return $own !== null && $own->id === $memberId;
    }

    /**
     * Resolve a book copy from copy_id / barcode / accession_number / scanner code
     * (supports raw barcode/accession, QR token or QR JSON payload).
     */
    private function resolveBookCopy(string $tenantId, array $data): ?LibraryBookCopy
    {
        $candidates = [];
        foreach (['copy_id', 'barcode', 'accession_number', 'code'] as $key) {
            if (! empty($data[$key]) && is_string($data[$key])) {
                $candidates[] = trim($data[$key]);
            }
        }

        if (! empty($data['code'])) {
            $raw = trim((string) $data['code']);
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                foreach (['qr_code', 'copy_id', 'barcode', 'accession_number'] as $key) {
                    if (! empty($decoded[$key]) && is_string($decoded[$key])) {
                        $candidates[] = trim($decoded[$key]);
                    }
                }
            }
            if (preg_match('/LIBQ-[A-Z0-9]+-[A-F0-9]+/i', $raw, $m)) {
                $candidates[] = strtoupper($m[0]);
            }
        }

        $candidates = array_values(array_unique(array_filter($candidates, fn ($c) => $c !== '')));
        if ($candidates === []) {
            return null;
        }

        return LibraryBookCopy::where('tenant_id', $tenantId)
            ->where(function ($q) use ($candidates) {
                foreach ($candidates as $candidate) {
                    $q->orWhere('qr_code', $candidate)
                        ->orWhere('barcode', $candidate)
                        ->orWhere('accession_number', $candidate);
                    if (Str::isUuid($candidate)) {
                        $q->orWhere('id', $candidate);
                    }
                }
            })
            ->with(['book:id,title_bn,title_en', 'shelf'])
            ->first();
    }

    /**
     * @return array<int, string>
     */
    private function storeUploadedPhotos(Request $request, string $field, string $tenantId, string $folder): array
    {
        if (! $request->hasFile($field)) {
            return [];
        }

        $files = $request->file($field);
        $files = is_array($files) ? $files : [$files];
        $paths = [];

        foreach ($files as $file) {
            if (! $file || ! $file->isValid()) {
                continue;
            }
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $filename = 'photo_'.Str::uuid()->toString().'.'.$ext;
            $paths[] = $file->storeAs("library/{$tenantId}/{$folder}", $filename, 'public');
        }

        return $paths;
    }
}
