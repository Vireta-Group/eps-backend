<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibraryMember;
use App\Models\LibraryReadingList;
use App\Models\LibraryReservation;
use App\Services\Library\LibraryCirculationService;
use App\Services\Library\LibraryMemberService;
use App\Services\Library\LibraryOpacService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 119)]
class LibraryOpacController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryOpacService $opac,
        protected LibraryCirculationService $circulation,
        protected LibraryMemberService $members
    ) {}

    // ── Search ──────────────────────────────────────────────────

    public function search(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenant = $user->tenant;

        $validated = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:255'],
            'query' => ['sometimes', 'nullable', 'string', 'max:255'],
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'author' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:255'],
            'isbn' => ['sometimes', 'nullable', 'string', 'max:30'],
            'publication_year_from' => ['sometimes', 'nullable', 'integer', 'min:1000', 'max:2100'],
            'publication_year_to' => ['sometimes', 'nullable', 'integer', 'min:1000', 'max:2100'],
            'language' => ['sometimes', 'nullable', 'string', 'max:30'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'class_level' => ['sometimes', 'nullable', 'string', 'max:100'],
            'available_only' => ['sometimes', 'nullable', 'boolean'],
            'age_group' => ['sometimes', 'nullable', 'string', 'max:50'],
            'series_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sort' => ['sometimes', 'nullable', Rule::in(['relevance', 'title', 'newest', 'year', 'rating', 'popular'])],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'source' => ['sometimes', 'nullable', Rule::in(['app', 'portal', 'web'])],
        ]);

        $member = $this->resolveOptionalMember($request);
        $source = $validated['source'] ?? 'app';
        unset($validated['source']);

        $result = $this->opac->searchBooks($tenant->id, $validated, $member, $user, $source);

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    public function suggest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'term' => ['sometimes', 'nullable', 'string', 'max:120'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $term = trim((string) ($validated['q'] ?? $validated['term'] ?? ''));
        $suggestions = $this->opac->suggest(
            $request->user()->tenant_id,
            $term,
            (int) ($validated['limit'] ?? 10)
        );

        return response()->json([
            'status' => 'success',
            'data' => [
                'term' => $term,
                'suggestions' => $suggestions,
            ],
        ]);
    }

    public function popularSearches(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $searches = $this->opac->popularSearches(
            $request->user()->tenant_id,
            (int) ($validated['limit'] ?? 10),
            isset($validated['days']) ? (int) $validated['days'] : null
        );

        return response()->json([
            'status' => 'success',
            'data' => ['popular_searches' => $searches],
        ]);
    }

    public function searchHistory(Request $request): JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $perPage = min(100, max(1, (int) $request->query('limit', 20)));
        $history = $this->opac->searchHistory($context['member'], $perPage);

        return response()->json([
            'status' => 'success',
            'data' => ['history' => $history],
        ]);
    }

    // ── Book Detail / Reviews / Similar ─────────────────────────

    public function showBook(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureLibraryTenant($request, $book->tenant_id);

        $member = $this->resolveOptionalMember($request);

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->bookDetail($book, $member),
        ]);
    }

    public function listReviews(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureLibraryTenant($request, $book->tenant_id);

        $member = $this->resolveOptionalMember($request);
        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->listReviews($book, $member, $perPage),
        ]);
    }

    public function upsertReview(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureLibraryTenant($request, $book->tenant_id);

        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'review' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        try {
            $review = $this->opac->upsertReview($context['member'], $book, $validated);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Review saved.',
            'data' => [
                'id' => $review->id,
                'book_id' => $review->book_id,
                'member_id' => $review->member_id,
                'rating' => $review->rating,
                'review' => $review->review,
                'created_at' => $review->created_at?->toIso8601String(),
                'updated_at' => $review->updated_at?->toIso8601String(),
            ],
        ]);
    }

    public function similarBooks(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureLibraryTenant($request, $book->tenant_id);

        $limit = min(30, max(1, (int) $request->query('limit', 8)));

        return response()->json([
            'status' => 'success',
            'data' => ['similar_books' => $this->opac->relatedBooks($book, $limit)],
        ]);
    }

    // ── Self Reservation (OPAC) ─────────────────────────────────

    public function reservationInfo(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureLibraryTenant($request, $book->tenant_id);

        $member = $this->resolveOptionalMember($request);

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->reservationInfo($book, $member),
        ]);
    }

    public function reserveBook(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureLibraryTenant($request, $book->tenant_id);

        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $validated = $request->validate([
            'priority' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
        ]);

        try {
            $reservation = $this->circulation->reserve($context['member'], $book, $validated);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Book reserved.',
            'data' => $this->opac->reservationPayload($reservation),
        ], 201);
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
            $cancelled = $this->circulation->cancelReservation($reservation, $validated['reason'] ?? null);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Reservation cancelled.',
            'data' => $this->opac->reservationPayload($cancelled),
        ]);
    }

    // ── Reading Lists ───────────────────────────────────────────

    public function indexReadingLists(Request $request): JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        return response()->json([
            'status' => 'success',
            'data' => ['reading_lists' => $this->opac->listReadingLists($context['member'])],
        ]);
    }

    public function storeReadingList(Request $request): JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $list = $this->opac->createReadingList($context['member'], $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Reading list created.',
            'data' => $this->opac->showReadingList($list),
        ], 201);
    }

    public function showReadingList(Request $request, LibraryReadingList $list): JsonResponse
    {
        $this->ensureLibraryTenant($request, $list->tenant_id);
        if ($denied = $this->ensureListAccess($request, $list)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->showReadingList($list),
        ]);
    }

    public function updateReadingList(Request $request, LibraryReadingList $list): JsonResponse
    {
        $this->ensureLibraryTenant($request, $list->tenant_id);
        if ($denied = $this->ensureListAccess($request, $list)) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $list = $this->opac->updateReadingList($list, $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Reading list updated.',
            'data' => $this->opac->showReadingList($list),
        ]);
    }

    public function deleteReadingList(Request $request, LibraryReadingList $list): JsonResponse
    {
        $this->ensureLibraryTenant($request, $list->tenant_id);
        if ($denied = $this->ensureListAccess($request, $list)) {
            return $denied;
        }

        $this->opac->deleteReadingList($list);

        return response()->json([
            'status' => 'success',
            'message' => 'Reading list deleted.',
        ]);
    }

    public function addBookToList(Request $request, LibraryReadingList $list): JsonResponse
    {
        $this->ensureLibraryTenant($request, $list->tenant_id);
        if ($denied = $this->ensureListAccess($request, $list)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $validated = $request->validate([
            'book_id' => [
                'required',
                'uuid',
                Rule::exists('library_books', 'id')->where('tenant_id', $tenant->id),
            ],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $book = LibraryBook::where('tenant_id', $tenant->id)->find($validated['book_id']);
        if (! $book) {
            return $this->libraryError('Book not found.', 404);
        }

        try {
            $item = $this->opac->addBookToList($list, $book, $validated['notes'] ?? null);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Book added to reading list.',
            'data' => [
                'id' => $item->id,
                'reading_list_id' => $item->reading_list_id,
                'book_id' => $item->book_id,
                'notes' => $item->notes,
                'added_at' => $item->added_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function removeBookFromList(Request $request, LibraryReadingList $list, LibraryBook $book): JsonResponse
    {
        $this->ensureLibraryTenant($request, $list->tenant_id);
        if ($denied = $this->ensureListAccess($request, $list)) {
            return $denied;
        }

        $removed = $this->opac->removeBookFromList($list, $book);
        if (! $removed) {
            return $this->libraryError('Book is not in this reading list.', 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Book removed from reading list.',
        ]);
    }

    // ── Internal helpers ────────────────────────────────────────

    private function resolveOptionalMember(Request $request): ?LibraryMember
    {
        $user = $request->user();
        $identifier = $request->input('member_id') ?? $request->query('member_id');

        if ($identifier !== null && $identifier !== '') {
            return $this->members->resolveMemberForUser(
                $user,
                (string) $identifier,
                $this->members->canActOnBehalf($user)
            );
        }

        return $this->members->resolveMemberForUser($user);
    }

    private function canAccessMemberRecord(Request $request, string $memberId): bool
    {
        if ($this->members->canActOnBehalf($request->user())) {
            return true;
        }

        $own = $this->members->resolveMemberForUser($request->user());

        return $own !== null && $own->id === $memberId;
    }

    private function ensureListAccess(Request $request, LibraryReadingList $list): ?JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        if ($context['member']->id !== $list->member_id) {
            return $this->libraryError('Reading list not found.', 404);
        }

        return null;
    }
}
