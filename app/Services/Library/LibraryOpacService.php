<?php

namespace App\Services\Library;

use App\Models\LibraryAchievementBadge;
use App\Models\LibraryBook;
use App\Models\LibraryBookCopy;
use App\Models\LibraryBookReview;
use App\Models\LibraryCategory;
use App\Models\LibraryFine;
use App\Models\LibraryFinePayment;
use App\Models\LibraryIssue;
use App\Models\LibraryMember;
use App\Models\LibraryReadingList;
use App\Models\LibraryReadingListItem;
use App\Models\LibraryReadingSession;
use App\Models\LibraryReservation;
use App\Models\LibrarySearchHistory;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LibraryOpacService
{
    public function __construct(
        protected LibraryFineService $fines
    ) {}

    // ── Search ──────────────────────────────────────────────────

    public function searchBooks(
        string $tenantId,
        array $filters,
        ?LibraryMember $member = null,
        ?User $user = null,
        string $source = 'app'
    ): array {
        $query = LibraryBook::where('tenant_id', $tenantId)
            ->with([
                'authors:id,book_id,name,name_bn,role,display_order',
                'categories:id,name_bn,name_en',
                'copies:id,book_id,shelf_id,status',
                'copies.shelf:id,section_name,row_name,shelf_name,position,location_code',
            ])
            ->withCount([
                'copies',
                'copies as available_copies_count' => fn ($q) => $q->where('status', LibraryBookCopy::STATUS_AVAILABLE),
                'copies as borrowed_copies_count' => fn ($q) => $q->where('status', LibraryBookCopy::STATUS_BORROWED),
                'reviews as reviews_count',
                'issues as issues_count',
            ])
            ->withAvg('reviews as average_rating', 'rating');

        $q = trim((string) ($filters['q'] ?? $filters['query'] ?? ''));
        $title = trim((string) ($filters['title'] ?? ''));
        $author = trim((string) ($filters['author'] ?? ''));
        $subject = trim((string) ($filters['subject'] ?? ''));
        $keyword = trim((string) ($filters['keyword'] ?? ''));
        $isbn = trim((string) ($filters['isbn'] ?? ''));

        if ($q !== '') {
            $like = "%{$q}%";
            $query->where(function ($w) use ($like) {
                $w->where('title_bn', 'ilike', $like)
                    ->orWhere('title_en', 'ilike', $like)
                    ->orWhere('subtitle', 'ilike', $like)
                    ->orWhere('subject', 'ilike', $like)
                    ->orWhere('isbn10', 'ilike', $like)
                    ->orWhere('isbn13', 'ilike', $like)
                    ->orWhere('publisher_name', 'ilike', $like)
                    ->orWhere('series_name', 'ilike', $like)
                    ->orWhereRaw('CAST(keywords AS TEXT) ILIKE ?', [$like])
                    ->orWhereHas('tags', fn ($t) => $t->where('name', 'ilike', $like))
                    ->orWhereHas('authors', fn ($a) => $a->where('name', 'ilike', $like)->orWhere('name_bn', 'ilike', $like));
            });
        }

        if ($title !== '') {
            $like = "%{$title}%";
            $query->where(function ($w) use ($like) {
                $w->where('title_bn', 'ilike', $like)
                    ->orWhere('title_en', 'ilike', $like)
                    ->orWhere('subtitle', 'ilike', $like);
            });
        }

        if ($author !== '') {
            $like = "%{$author}%";
            $query->whereHas('authors', fn ($a) => $a->where('name', 'ilike', $like)->orWhere('name_bn', 'ilike', $like));
        }

        if ($subject !== '') {
            $query->where('subject', 'ilike', "%{$subject}%");
        }

        if ($keyword !== '') {
            $like = "%{$keyword}%";
            $query->where(function ($w) use ($like) {
                $w->whereRaw('CAST(keywords AS TEXT) ILIKE ?', [$like])
                    ->orWhere('summary', 'ilike', $like)
                    ->orWhere('subject', 'ilike', $like)
                    ->orWhere('subtitle', 'ilike', $like)
                    ->orWhereHas('tags', fn ($t) => $t->where('name', 'ilike', $like));
            });
        }

        if ($isbn !== '') {
            $query->where(function ($w) use ($isbn) {
                $w->where('isbn10', 'ilike', "%{$isbn}%")
                    ->orWhere('isbn13', 'ilike', "%{$isbn}%");
            });
        }

        if (! empty($filters['publication_year_from'])) {
            $query->where('publication_year', '>=', (int) $filters['publication_year_from']);
        }
        if (! empty($filters['publication_year_to'])) {
            $query->where('publication_year', '<=', (int) $filters['publication_year_to']);
        }
        if (! empty($filters['language'])) {
            $query->where('language', $filters['language']);
        }
        if (! empty($filters['category_id'])) {
            $category = LibraryCategory::where('tenant_id', $tenantId)->find($filters['category_id']);
            if ($category) {
                $query->whereHas('categories', fn ($c) => $c->whereIn('library_categories.id', $category->descendantsAndSelfIds()));
            } else {
                $query->whereRaw('1 = 0');
            }
        }
        if (! empty($filters['class_level'])) {
            $query->where('class_level', 'ilike', '%'.$filters['class_level'].'%');
        }
        if (! empty($filters['available_only']) || ! empty($filters['available'])) {
            $query->whereHas('copies', fn ($c) => $c->where('status', LibraryBookCopy::STATUS_AVAILABLE));
        }
        if (! empty($filters['age_group'])) {
            $query->where('age_group', $filters['age_group']);
        }
        if (! empty($filters['series_name'])) {
            $query->where('series_name', 'ilike', '%'.$filters['series_name'].'%');
        }

        $sort = $filters['sort'] ?? 'relevance';
        match ($sort) {
            'title' => $query->orderByRaw('COALESCE(title_en, title_bn) asc'),
            'newest' => $query->orderByDesc('created_at'),
            'year' => $query->orderByDesc('publication_year'),
            'rating' => $query->orderByDesc('average_rating')->orderByDesc('reviews_count'),
            'popular' => $query->orderByDesc('issues_count'),
            default => $query->orderByDesc('available_copies_count')->orderByDesc('created_at'),
        };

        $perPage = min(100, max(1, (int) ($filters['per_page'] ?? 20)));
        $paginator = $query->paginate($perPage);
        $paginator->through(fn (LibraryBook $book) => $this->searchResultPayload($book));

        $advancedKeys = ['title', 'author', 'subject', 'keyword', 'isbn', 'publication_year_from', 'publication_year_to', 'language', 'category_id', 'class_level', 'available_only'];
        $appliedFilters = [];
        foreach ($advancedKeys as $key) {
            if (isset($filters[$key]) && $filters[$key] !== '' && $filters[$key] !== null) {
                $appliedFilters[$key] = $filters[$key];
            }
        }
        $isAdvanced = $appliedFilters !== [] && ($q === '' || count($appliedFilters) > 0);
        $searchType = $isAdvanced ? 'advanced' : 'simple';

        $logQuery = $q !== '' ? $q : $this->describeFilters($appliedFilters);
        if ($logQuery !== '') {
            LibrarySearchHistory::create([
                'tenant_id' => $tenantId,
                'member_id' => $member?->id,
                'user_id' => $user?->id,
                'query' => mb_substr($logQuery, 0, 500),
                'search_type' => $searchType,
                'filters' => $appliedFilters ?: null,
                'result_count' => $paginator->total(),
                'source' => $source,
            ]);
        }

        $suggestion = null;
        if ($paginator->total() === 0 && $q !== '') {
            $suggestion = $this->didYouMean($tenantId, $q);
        }

        return [
            'results' => $paginator,
            'did_you_mean' => $suggestion,
            'search' => [
                'query' => $q,
                'type' => $searchType,
                'filters' => $appliedFilters,
            ],
        ];
    }

    public function suggest(string $tenantId, string $term, int $limit = 10): array
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return [];
        }
        $like = "%{$term}%";
        $limit = max(1, min(50, $limit));

        $suggestions = [];
        $seen = [];

        $push = function (string $type, string $text, ?string $bookId = null) use (&$suggestions, &$seen, $limit) {
            if (count($suggestions) >= $limit || $text === '') {
                return;
            }
            $key = $type.'|'.mb_strtolower($text);
            if (isset($seen[$key])) {
                return;
            }
            $seen[$key] = true;
            $suggestions[] = ['type' => $type, 'text' => $text, 'book_id' => $bookId];
        };

        $books = LibraryBook::where('tenant_id', $tenantId)
            ->where(function ($q) use ($like) {
                $q->where('title_bn', 'ilike', $like)
                    ->orWhere('title_en', 'ilike', $like)
                    ->orWhere('subject', 'ilike', $like)
                    ->orWhereHas('authors', fn ($a) => $a->where('name', 'ilike', $like)->orWhere('name_bn', 'ilike', $like));
            })
            ->with(['authors:id,book_id,name,name_bn,role,display_order'])
            ->orderByDesc('created_at')
            ->limit(30)
            ->get();

        foreach ($books as $book) {
            $title = $book->displayTitle();
            if (stripos($title, $term) !== false) {
                $push('title', $title, $book->id);
            }
            foreach ($book->authors as $author) {
                $name = $author->name ?: $author->name_bn;
                if ($name && stripos($name, $term) !== false) {
                    $push('author', $name, $book->id);
                }
            }
            if ($book->subject && stripos($book->subject, $term) !== false) {
                $push('subject', $book->subject);
            }
        }

        $popular = LibrarySearchHistory::where('tenant_id', $tenantId)
            ->where('query', 'ilike', $like)
            ->selectRaw('LOWER(query) as normalized, MIN(query) as query_text, COUNT(*) as c')
            ->groupByRaw('LOWER(query)')
            ->orderByDesc('c')
            ->limit(5)
            ->get();

        foreach ($popular as $row) {
            $push('search', (string) $row->query_text);
        }

        return $suggestions;
    }

    public function didYouMean(string $tenantId, string $query): ?string
    {
        $query = trim($query);
        if ($query === '') {
            return null;
        }

        $books = LibraryBook::where('tenant_id', $tenantId)
            ->with(['authors:id,book_id,name,name_bn,role,display_order'])
            ->limit(500)
            ->get(['id', 'title_bn', 'title_en', 'subject', 'keywords']);

        $vocabulary = [];
        foreach ($books as $book) {
            $texts = [$book->title_bn, $book->title_en, $book->subject];
            foreach ($book->authors as $author) {
                $texts[] = $author->name;
                $texts[] = $author->name_bn;
            }
            if (is_array($book->keywords)) {
                foreach ($book->keywords as $kw) {
                    if (is_string($kw)) {
                        $texts[] = $kw;
                    }
                }
            }
            foreach ($texts as $text) {
                if (! $text) {
                    continue;
                }
                foreach (preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                    $word = mb_strtolower($word);
                    if (mb_strlen($word) >= 3) {
                        $vocabulary[$word] = true;
                    }
                }
            }
        }
        $vocabulary = array_keys($vocabulary);
        if ($vocabulary === []) {
            return null;
        }

        $tokens = preg_split('/\s+/u', $query, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $changed = false;
        $correctedTokens = [];

        foreach ($tokens as $token) {
            $clean = preg_replace('/[^\p{L}\p{N}]/u', '', $token);
            if ($clean === null || mb_strlen($clean) < 3 || in_array(mb_strtolower($clean), $vocabulary, true)) {
                $correctedTokens[] = $token;
                continue;
            }

            $maxDistance = max(1, min(3, (int) floor(mb_strlen($clean) / 3)));
            $best = null;
            $bestDistance = $maxDistance + 1;
            $needle = mb_strtolower($clean);

            foreach ($vocabulary as $word) {
                if (abs(mb_strlen($word) - mb_strlen($needle)) > $maxDistance) {
                    continue;
                }
                $distance = $this->levenshteinUtf8($needle, $word);
                if ($distance < $bestDistance) {
                    $bestDistance = $distance;
                    $best = $word;
                    if ($distance === 1) {
                        break;
                    }
                }
            }

            if ($best !== null && $bestDistance <= $maxDistance) {
                $correctedTokens[] = preg_replace('/'.preg_quote($clean, '/').'/u', $best, $token, 1);
                $changed = true;
            } else {
                $correctedTokens[] = $token;
            }
        }

        if (! $changed) {
            return null;
        }

        $candidate = implode(' ', $correctedTokens);

        return $candidate !== $query ? $candidate : null;
    }

    public function relatedBooks(LibraryBook $book, int $limit = 8): array
    {
        $book->loadMissing(['authors:id,book_id,name,name_bn,role,display_order', 'categories:id,name_bn,name_en']);
        $categoryIds = $book->categories->pluck('id')->all();
        $authorNames = $book->authors->pluck('name')->filter()->merge($book->authors->pluck('name_bn')->filter())->all();
        $subject = $book->subject;
        $dewey = $book->dewey_number ? substr($book->dewey_number, 0, 1).'00' : null;

        $query = LibraryBook::where('tenant_id', $book->tenant_id)
            ->where('id', '!=', $book->id)
            ->with([
                'authors:id,book_id,name,name_bn,role,display_order',
                'categories:id,name_bn,name_en',
                'copies:id,book_id,shelf_id,status',
                'copies.shelf:id,section_name,row_name,shelf_name,position,location_code',
            ])
            ->withCount([
                'copies',
                'copies as available_copies_count' => fn ($q) => $q->where('status', LibraryBookCopy::STATUS_AVAILABLE),
                'copies as borrowed_copies_count' => fn ($q) => $q->where('status', LibraryBookCopy::STATUS_BORROWED),
                'reviews as reviews_count',
                'issues as issues_count',
            ])
            ->withAvg('reviews as average_rating', 'rating');

        $hasCriteria = $categoryIds !== [] || $authorNames !== [] || $subject || $dewey;
        if ($hasCriteria) {
            $query->where(function ($w) use ($categoryIds, $authorNames, $subject, $dewey) {
                if ($categoryIds !== []) {
                    $w->whereHas('categories', fn ($c) => $c->whereIn('library_categories.id', $categoryIds));
                }
                if ($authorNames !== []) {
                    $w->orWhereHas('authors', fn ($a) => $a->whereIn('name', $authorNames)->orWhereIn('name_bn', $authorNames));
                }
                if ($subject) {
                    $w->orWhere('subject', 'ilike', '%'.$subject.'%');
                }
                if ($dewey) {
                    $w->orWhere('dewey_number', 'like', $dewey.'%');
                }
            });
        }

        return $query->orderByDesc('average_rating')
            ->orderByDesc('available_copies_count')
            ->orderByDesc('created_at')
            ->limit(max(1, min(30, $limit)))
            ->get()
            ->map(fn (LibraryBook $b) => $this->searchResultPayload($b))
            ->values()
            ->all();
    }

    public function popularSearches(string $tenantId, int $limit = 10, ?int $days = null): array
    {
        $query = LibrarySearchHistory::where('tenant_id', $tenantId)
            ->whereNotNull('query')
            ->where('query', '!=', '');

        if ($days) {
            $query->where('created_at', '>=', now()->subDays($days));
        }

        return $query
            ->selectRaw('LOWER(query) as normalized, MIN(query) as query_text, COUNT(*) as search_count')
            ->groupByRaw('LOWER(query)')
            ->orderByDesc('search_count')
            ->limit(max(1, min(50, $limit)))
            ->get()
            ->map(fn ($row) => [
                'query' => (string) $row->query_text,
                'search_count' => (int) $row->search_count,
            ])
            ->values()
            ->all();
    }

    public function searchHistory(LibraryMember $member, int $limit = 20): array
    {
        return LibrarySearchHistory::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->orderByDesc('created_at')
            ->limit(max(1, min(100, $limit)))
            ->get()
            ->map(fn (LibrarySearchHistory $row) => [
                'id' => $row->id,
                'query' => $row->query,
                'search_type' => $row->search_type,
                'filters' => $row->filters,
                'result_count' => $row->result_count,
                'source' => $row->source,
                'searched_at' => $row->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    // ── Book Detail ─────────────────────────────────────────────

    public function bookDetail(LibraryBook $book, ?LibraryMember $member = null): array
    {
        $book->load([
            'authors:id,book_id,name,name_bn,role,display_order',
            'categories:id,name_bn,name_en',
            'tags:id,name,color',
            'copies:id,book_id,copy_number,accession_number,barcode,status,condition,shelf_id,expected_return_date',
            'copies.shelf:id,section_name,row_name,shelf_name,position,location_code',
        ]);

        $activeIssues = LibraryIssue::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->get(['copy_id', 'due_date'])
            ->keyBy('copy_id');

        $copies = $book->copies->map(function (LibraryBookCopy $copy) use ($activeIssues) {
            $due = $activeIssues->get($copy->id)?->due_date ?? $copy->expected_return_date;

            return [
                'id' => $copy->id,
                'copy_number' => $copy->copy_number,
                'accession_number' => $copy->accession_number,
                'barcode' => $copy->barcode,
                'status' => $copy->status,
                'condition' => $copy->condition,
                'shelf_location' => $copy->shelf?->locationLabel(),
                'expected_return_date' => $copy->status === LibraryBookCopy::STATUS_BORROWED && $due
                    ? Carbon::parse($due)->toDateString()
                    : null,
                'is_available' => $copy->status === LibraryBookCopy::STATUS_AVAILABLE,
                'is_borrowed' => $copy->status === LibraryBookCopy::STATUS_BORROWED,
            ];
        })->values();

        $counts = ['total' => $copies->count()];
        foreach (LibraryBookCopy::STATUSES as $status) {
            $counts[$status] = $copies->where('status', $status)->count();
        }
        $counts['available'] = $counts[LibraryBookCopy::STATUS_AVAILABLE];
        $counts['borrowed'] = $counts[LibraryBookCopy::STATUS_BORROWED];
        $counts['reserved'] = $counts[LibraryBookCopy::STATUS_RESERVED];

        $reviews = LibraryBookReview::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->with(['member:id,member_id,name_bn,name_en'])
            ->orderByDesc('created_at')
            ->limit(20)
            ->get();

        $ratingRows = LibraryBookReview::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->selectRaw('rating, COUNT(*) as c')
            ->groupBy('rating')
            ->pluck('c', 'rating');

        $breakdown = [];
        for ($i = 1; $i <= 5; $i++) {
            $breakdown[$i] = (int) ($ratingRows[$i] ?? 0);
        }
        $reviewsCount = array_sum($breakdown);
        $averageRating = $reviewsCount > 0
            ? round(array_sum(array_map(fn ($rating, $count) => $rating * $count, array_keys($breakdown), $breakdown)) / $reviewsCount, 2)
            : null;

        $myReview = null;
        if ($member) {
            $mine = $reviews->firstWhere('member_id', $member->id)
                ?? LibraryBookReview::where('book_id', $book->id)->where('member_id', $member->id)->first();
            if ($mine) {
                $myReview = [
                    'id' => $mine->id,
                    'rating' => $mine->rating,
                    'review' => $mine->review,
                    'created_at' => $mine->created_at?->toIso8601String(),
                    'updated_at' => $mine->updated_at?->toIso8601String(),
                ];
            }
        }

        return [
            'book' => [
                'id' => $book->id,
                'title_bn' => $book->title_bn,
                'title_en' => $book->title_en,
                'display_title' => $book->displayTitle(),
                'subtitle' => $book->subtitle,
                'authors' => $book->authors->map(fn ($a) => [
                    'id' => $a->id,
                    'name' => $a->name ?: $a->name_bn,
                    'name_bn' => $a->name_bn,
                    'role' => $a->role,
                ])->values(),
                'publisher_name' => $book->publisher_name,
                'publication_place' => $book->publication_place,
                'publication_year' => $book->publication_year,
                'edition' => $book->edition,
                'isbn10' => $book->isbn10,
                'isbn13' => $book->isbn13,
                'issn' => $book->issn,
                'language' => $book->language,
                'total_pages' => $book->total_pages,
                'book_size' => $book->book_size,
                'cover_type' => $book->cover_type,
                'cover_image_path' => $book->cover_image_path,
                'summary' => $book->summary,
                'subject' => $book->subject,
                'keywords' => $book->keywords,
                'dewey_number' => $book->dewey_number,
                'dewey_class_label' => $book->deweyClassLabel(),
                'class_level' => $book->class_level,
                'age_group' => $book->age_group,
                'series_name' => $book->series_name,
                'volume_number' => $book->volume_number,
                'categories' => $book->categories->map(fn ($c) => [
                    'id' => $c->id,
                    'name' => $c->name_en ?: $c->name_bn,
                ])->values(),
                'tags' => $book->tags->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'color' => $t->color])->values(),
            ],
            'availability' => [
                'status' => $counts['available'] > 0
                    ? 'available'
                    : ($counts['borrowed'] > 0 ? 'borrowed' : 'unavailable'),
                'total_copies' => $counts['total'],
                'available_copies' => $counts['available'],
                'borrowed_copies' => $counts['borrowed'],
                'reserved_copies' => $counts['reserved'],
                'lost_damaged' => $counts[LibraryBookCopy::STATUS_LOST] + $counts[LibraryBookCopy::STATUS_DAMAGED],
                'expected_return_date' => $copies->whereNotNull('expected_return_date')->sortBy('expected_return_date')->first()['expected_return_date'] ?? null,
            ],
            'copies' => $copies->all(),
            'rating' => [
                'average_rating' => $averageRating,
                'reviews_count' => $reviewsCount,
                'rating_breakdown' => $breakdown,
            ],
            'reviews' => $reviews->map(fn (LibraryBookReview $r) => $this->reviewPayload($r))->values()->all(),
            'my_review' => $myReview,
            'reservation_info' => $this->reservationInfo($book, $member),
            'similar_books' => $this->relatedBooks($book, 6),
        ];
    }

    public function listReviews(LibraryBook $book, ?LibraryMember $member = null, int $perPage = 20): array
    {
        $paginator = LibraryBookReview::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->with(['member:id,member_id,name_bn,name_en'])
            ->orderByDesc('created_at')
            ->paginate(min(100, max(1, $perPage)));

        $memberId = $member?->id;
        $paginator->through(function (LibraryBookReview $review) use ($memberId) {
            $payload = $this->reviewPayload($review);
            $payload['is_mine'] = $memberId !== null && $review->member_id === $memberId;

            return $payload;
        });

        $ratingRows = LibraryBookReview::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->selectRaw('rating, COUNT(*) as c')
            ->groupBy('rating')
            ->pluck('c', 'rating');
        $breakdown = [];
        for ($i = 1; $i <= 5; $i++) {
            $breakdown[$i] = (int) ($ratingRows[$i] ?? 0);
        }
        $count = array_sum($breakdown);

        return [
            'reviews' => $paginator,
            'summary' => [
                'reviews_count' => $count,
                'average_rating' => $count > 0
                    ? round(array_sum(array_map(fn ($rating, $c) => $rating * $c, array_keys($breakdown), $breakdown)) / $count, 2)
                    : null,
                'rating_breakdown' => $breakdown,
            ],
        ];
    }

    public function upsertReview(LibraryMember $member, LibraryBook $book, array $data): LibraryBookReview
    {
        if ($book->tenant_id !== $member->tenant_id) {
            throw new InvalidArgumentException('Book and member must belong to the same tenant.');
        }

        $review = LibraryBookReview::updateOrCreate(
            ['book_id' => $book->id, 'member_id' => $member->id],
            [
                'tenant_id' => $member->tenant_id,
                'rating' => (int) $data['rating'],
                'review' => $data['review'] ?? null,
            ]
        );

        return $review->fresh(['member:id,member_id,name_bn,name_en']);
    }

    public function reservationInfo(LibraryBook $book, ?LibraryMember $member = null): array
    {
        $settings = $this->fines->settings($book->tenant_id);

        $waitingCount = LibraryReservation::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->where('status', LibraryReservation::STATUS_WAITING)
            ->count();
        $heldCount = LibraryReservation::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->where('status', LibraryReservation::STATUS_HELD)
            ->count();
        $availableCopies = LibraryBookCopy::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->where('status', LibraryBookCopy::STATUS_AVAILABLE)
            ->count();
        $totalCopies = LibraryBookCopy::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->whereNotIn('status', [LibraryBookCopy::STATUS_WITHDRAWN])
            ->count();

        $myReservation = null;
        $canReserve = true;
        $reason = null;

        if ($member) {
            $active = LibraryReservation::where('tenant_id', $book->tenant_id)
                ->where('book_id', $book->id)
                ->where('member_id', $member->id)
                ->whereIn('status', LibraryReservation::ACTIVE_STATUSES)
                ->orderByDesc('reserved_at')
                ->first();
            if ($active) {
                $myReservation = $this->reservationPayload($active);
                $canReserve = false;
                $reason = 'You already have an active reservation for this book.';
            } elseif (LibraryIssue::where('tenant_id', $book->tenant_id)
                ->where('member_id', $member->id)
                ->where('book_id', $book->id)
                ->where('status', LibraryIssue::STATUS_ISSUED)
                ->exists()) {
                $canReserve = false;
                $reason = 'This book is already issued to you.';
            }
        }

        return [
            'can_reserve' => $member ? $canReserve : null,
            'reason' => $reason,
            'available_copies' => $availableCopies,
            'total_copies' => $totalCopies,
            'waiting_queue' => $waitingCount,
            'held_count' => $heldCount,
            'next_queue_position' => $availableCopies > 0 ? 0 : $waitingCount + 1,
            'estimated_available_date' => $this->estimatedAvailableDate($book, $waitingCount > 0 ? $waitingCount + 1 : null),
            'pickup_hold_days' => (int) ($settings->reservation_hold_days ?? 3),
            'my_reservation' => $myReservation,
            'queue_policy' => 'Available copy is held for pickup; borrowed book joins the waiting queue.',
        ];
    }

    public function estimatedAvailableDate(LibraryBook $book, ?int $queuePosition = null): ?string
    {
        $available = LibraryBookCopy::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->where('status', LibraryBookCopy::STATUS_AVAILABLE)
            ->exists();

        if ($available) {
            return now()->toDateString();
        }

        $maxDue = LibraryIssue::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->max('due_date');

        if (! $maxDue) {
            return null;
        }

        $date = Carbon::parse($maxDue)->startOfDay();
        if ($queuePosition && $queuePosition > 1) {
            $date->addDays(($queuePosition - 1) * 14);
        }

        return $date->toDateString();
    }

    public function reservationPayload(LibraryReservation $reservation): array
    {
        $reservation->loadMissing(['book:id,title_bn,title_en', 'copy:id,accession_number,barcode,status']);

        $isHeld = $reservation->status === LibraryReservation::STATUS_HELD;
        $estimated = $isHeld
            ? (($reservation->ready_at ?? now())->toDateString())
            : $this->estimatedAvailableDate($reservation->book, (int) $reservation->queue_position);

        return [
            'id' => $reservation->id,
            'book_id' => $reservation->book_id,
            'book_title' => $reservation->book?->displayTitle(),
            'status' => $reservation->status,
            'queue_position' => (int) $reservation->queue_position,
            'priority' => (int) $reservation->priority,
            'copy_id' => $reservation->copy_id,
            'accession_number' => $reservation->copy?->accession_number,
            'reserved_at' => $reservation->reserved_at?->toIso8601String(),
            'ready_at' => $reservation->ready_at?->toIso8601String(),
            'expires_at' => $reservation->expires_at?->toIso8601String(),
            'estimated_available_date' => $estimated,
            'fulfilled_at' => $reservation->fulfilled_at?->toIso8601String(),
            'cancelled_at' => $reservation->cancelled_at?->toIso8601String(),
            'cancel_reason' => $reservation->cancel_reason,
        ];
    }

    // ── Reading Lists ───────────────────────────────────────────

    public function listReadingLists(LibraryMember $member): array
    {
        return LibraryReadingList::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->with(['items.book.authors:id,book_id,name,name_bn,role,display_order', 'items.book.categories:id,name_bn,name_en'])
            ->withCount('items')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (LibraryReadingList $list) => $this->readingListPayload($list, true))
            ->values()
            ->all();
    }

    public function showReadingList(LibraryReadingList $list): array
    {
        $list->load([
            'items.book.authors:id,book_id,name,name_bn,role,display_order',
            'items.book.categories:id,name_bn,name_en',
        ])->loadCount('items');

        return $this->readingListPayload($list, true);
    }

    public function createReadingList(LibraryMember $member, array $data): LibraryReadingList
    {
        $list = LibraryReadingList::create([
            'tenant_id' => $member->tenant_id,
            'member_id' => $member->id,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
        ]);

        $list->loadCount('items');

        return $list->fresh();
    }

    public function updateReadingList(LibraryReadingList $list, array $data): LibraryReadingList
    {
        $updates = [];
        if (array_key_exists('name', $data)) {
            $updates['name'] = $data['name'];
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = $data['description'];
        }
        if ($updates !== []) {
            $list->update($updates);
        }

        return $list->fresh()->loadCount('items');
    }

    public function deleteReadingList(LibraryReadingList $list): void
    {
        LibraryReadingListItem::where('reading_list_id', $list->id)->delete();
        $list->delete();
    }

    public function addBookToList(LibraryReadingList $list, LibraryBook $book, ?string $notes = null): LibraryReadingListItem
    {
        if ($list->tenant_id !== $book->tenant_id) {
            throw new InvalidArgumentException('Book and reading list must belong to the same tenant.');
        }

        $item = LibraryReadingListItem::where('reading_list_id', $list->id)
            ->where('book_id', $book->id)
            ->first();

        if ($item) {
            if ($notes !== null) {
                $item->update(['notes' => $notes]);
            }

            return $item->fresh(['book']);
        }

        return LibraryReadingListItem::create([
            'tenant_id' => $list->tenant_id,
            'reading_list_id' => $list->id,
            'book_id' => $book->id,
            'notes' => $notes,
            'added_at' => now(),
        ])->fresh(['book']);
    }

    public function removeBookFromList(LibraryReadingList $list, LibraryBook $book): bool
    {
        return LibraryReadingListItem::where('reading_list_id', $list->id)
            ->where('book_id', $book->id)
            ->delete() > 0;
    }

    private function readingListPayload(LibraryReadingList $list, bool $withItems = false): array
    {
        $payload = [
            'id' => $list->id,
            'member_id' => $list->member_id,
            'name' => $list->name,
            'description' => $list->description,
            'items_count' => (int) ($list->items_count ?? $list->items->count()),
            'created_at' => $list->created_at?->toIso8601String(),
            'updated_at' => $list->updated_at?->toIso8601String(),
        ];

        if ($withItems) {
            $payload['items'] = $list->items
                ->sortByDesc('added_at')
                ->map(fn (LibraryReadingListItem $item) => [
                    'id' => $item->id,
                    'reading_list_id' => $item->reading_list_id,
                    'book_id' => $item->book_id,
                    'notes' => $item->notes,
                    'added_at' => $item->added_at?->toIso8601String(),
                    'book' => $item->book ? $this->searchResultPayload($item->book) : null,
                ])
                ->values()
                ->all();
        }

        return $payload;
    }

    // ── Reading Statistics & Achievement Badges ─────────────────

    public function readingStats(LibraryMember $member): array
    {
        $tenantId = $member->tenant_id;

        $returnedQuery = LibraryIssue::where('tenant_id', $tenantId)
            ->where('member_id', $member->id)
            ->where('status', LibraryIssue::STATUS_RETURNED);

        $lifetime = (clone $returnedQuery)->count();
        $thisYear = (clone $returnedQuery)
            ->whereBetween('return_date', [
                now()->startOfYear()->toDateString(),
                now()->endOfYear()->toDateString(),
            ])
            ->count();

        $favorite = DB::table('library_issues as li')
            ->join('library_book_categories as lbc', 'lbc.book_id', '=', 'li.book_id')
            ->join('library_categories as lc', 'lc.id', '=', 'lbc.category_id')
            ->where('li.tenant_id', $tenantId)
            ->where('li.member_id', $member->id)
            ->where('li.status', LibraryIssue::STATUS_RETURNED)
            ->selectRaw('lc.id as category_id, lc.name_en, lc.name_bn, COUNT(*) as c')
            ->groupBy('lc.id', 'lc.name_en', 'lc.name_bn')
            ->orderByDesc('c')
            ->first();

        $favoriteCategory = $favorite ? ($favorite->name_en ?: $favorite->name_bn) : null;

        $firstIssueDate = LibraryIssue::where('tenant_id', $tenantId)
            ->where('member_id', $member->id)
            ->min('issue_date');

        $startDate = $firstIssueDate
            ? Carbon::parse($firstIssueDate)->startOfDay()
            : ($member->membership_start_date ? Carbon::parse($member->membership_start_date)->startOfDay() : now()->startOfDay());
        $monthsActive = max(1, (int) floor(abs($startDate->diffInDays(now()->startOfDay())) / 30.44) + 1);
        $averagePerMonth = round($lifetime / $monthsActive, 2);

        $digitalCompleted = DB::table('library_reading_progress')
            ->where('tenant_id', $tenantId)
            ->where('member_id', $member->id)
            ->whereNotNull('completed_at')
            ->count();

        $activityDates = [];
        foreach ((clone $returnedQuery)->whereNotNull('return_date')->pluck('return_date') as $date) {
            $activityDates[Carbon::parse($date)->toDateString()] = true;
        }
        foreach (LibraryReadingSession::where('tenant_id', $tenantId)
            ->where('member_id', $member->id)
            ->whereNotNull('started_at')
            ->pluck('started_at') as $startedAt) {
            $activityDates[Carbon::parse($startedAt)->toDateString()] = true;
        }

        $streak = 0;
        $cursor = now()->startOfDay();
        if (! isset($activityDates[$cursor->toDateString()])) {
            $cursor->subDay();
        }
        while (isset($activityDates[$cursor->toDateString()])) {
            $streak++;
            $cursor->subDay();
        }

        $badgeData = $this->badges($member);

        return [
            'member' => [
                'id' => $member->id,
                'member_id' => $member->member_id,
                'name' => $member->displayName(),
            ],
            'total_books_read' => $lifetime,
            'this_year_books' => $thisYear,
            'favorite_category' => $favoriteCategory,
            'average_books_per_month' => $averagePerMonth,
            'reading_streak_days' => $streak,
            'digital_books_completed' => $digitalCompleted,
            'months_active' => $monthsActive,
            'badges' => $badgeData['badges'],
            'earned_badges' => array_values(array_filter($badgeData['badges'], fn ($b) => $b['earned'])),
            'next_badges' => array_values(array_filter($badgeData['badges'], fn ($b) => ! $b['earned'])),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function badges(LibraryMember $member): array
    {
        $this->ensureBuiltinBadges($member->tenant_id);
        $booksRead = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', LibraryIssue::STATUS_RETURNED)
            ->count();

        $badges = LibraryAchievementBadge::where('tenant_id', $member->tenant_id)
            ->where('is_active', true)
            ->orderBy('threshold_books')
            ->orderBy('name')
            ->get();

        return [
            'total_books_read' => $booksRead,
            'badges' => $badges->map(function (LibraryAchievementBadge $badge) use ($booksRead) {
                $threshold = max(1, (int) $badge->threshold_books);
                $earned = $booksRead >= $threshold;

                return [
                    'id' => $badge->id,
                    'name' => $badge->name,
                    'description' => $badge->description,
                    'icon' => $badge->icon,
                    'threshold_books' => $threshold,
                    'is_builtin' => $badge->is_builtin,
                    'earned' => $earned,
                    'progress' => min($booksRead, $threshold),
                    'progress_percent' => min(100, (int) round(($booksRead / $threshold) * 100)),
                    'remaining' => max(0, $threshold - $booksRead),
                ];
            })->values()->all(),
        ];
    }

    public function ensureBuiltinBadges(string $tenantId): void
    {
        $builtins = [
            [
                'name' => 'Book Worm',
                'description' => 'Read 10 books',
                'icon' => 'book',
                'threshold_books' => 10,
            ],
            [
                'name' => 'Avid Reader',
                'description' => 'Read 50 books',
                'icon' => 'award',
                'threshold_books' => 50,
            ],
        ];

        foreach ($builtins as $badge) {
            LibraryAchievementBadge::firstOrCreate(
                ['tenant_id' => $tenantId, 'name' => $badge['name']],
                $badge + ['is_builtin' => true, 'is_active' => true]
            );
        }
    }

    public function createBadge(string $tenantId, array $data, ?string $userId): LibraryAchievementBadge
    {
        $name = trim((string) $data['name']);
        if ($name === '') {
            throw new InvalidArgumentException('Badge name is required.');
        }
        $exists = LibraryAchievementBadge::where('tenant_id', $tenantId)->where('name', $name)->exists();
        if ($exists) {
            throw new InvalidArgumentException('A badge with this name already exists.');
        }

        return LibraryAchievementBadge::create([
            'tenant_id' => $tenantId,
            'name' => $name,
            'description' => $data['description'] ?? null,
            'icon' => $data['icon'] ?? null,
            'threshold_books' => max(1, (int) ($data['threshold_books'] ?? 1)),
            'is_builtin' => false,
            'is_active' => $data['is_active'] ?? true,
            'created_by' => $userId,
        ]);
    }

    public function deleteBadge(LibraryAchievementBadge $badge): void
    {
        if ($badge->is_builtin) {
            throw new InvalidArgumentException('Built-in badges cannot be deleted.');
        }

        $badge->delete();
    }

    // ── Borrowing History ───────────────────────────────────────

    public function borrowingHistory(LibraryMember $member, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $paginator = $this->borrowingHistoryQuery($member, $filters)
            ->orderByDesc('issued_at')
            ->paginate(min(100, max(1, $perPage)));

        $settings = $this->fines->settings($member->tenant_id);
        $paginator->through(fn (LibraryIssue $issue) => $this->borrowingHistoryRow($issue, $settings));

        return $paginator;
    }

    public function borrowingHistoryExport(LibraryMember $member, array $filters = []): array
    {
        $settings = $this->fines->settings($member->tenant_id);
        $rows = $this->borrowingHistoryQuery($member, $filters)
            ->orderByDesc('issued_at')
            ->get()
            ->map(fn (LibraryIssue $issue) => $this->borrowingHistoryRow($issue, $settings))
            ->values()
            ->all();

        $columns = [
            ['key' => 'issue_number', 'label' => 'Issue No'],
            ['key' => 'book_title', 'label' => 'Book Title'],
            ['key' => 'author', 'label' => 'Author'],
            ['key' => 'issue_date', 'label' => 'Issue Date'],
            ['key' => 'due_date', 'label' => 'Due Date'],
            ['key' => 'return_date', 'label' => 'Return Date'],
            ['key' => 'overdue_days', 'label' => 'Overdue Days'],
            ['key' => 'fine_amount', 'label' => 'Fine Amount'],
            ['key' => 'fine_balance', 'label' => 'Fine Outstanding'],
            ['key' => 'condition_at_return', 'label' => 'Condition on Return'],
            ['key' => 'status', 'label' => 'Status'],
        ];

        return [
            'document_title' => 'Borrowing History - '.$member->displayName(),
            'format' => 'print_ready_pdf',
            'print_ready' => true,
            'generated_at' => now()->toIso8601String(),
            'member' => [
                'id' => $member->id,
                'member_id' => $member->member_id,
                'name' => $member->displayName(),
                'member_type' => $member->member_type,
            ],
            'filters' => array_filter($filters, fn ($v) => $v !== null && $v !== ''),
            'columns' => $columns,
            'rows' => $rows,
            'summary' => [
                'total_transactions' => count($rows),
                'returned' => count(array_filter($rows, fn ($r) => $r['status'] === LibraryIssue::STATUS_RETURNED)),
                'currently_issued' => count(array_filter($rows, fn ($r) => $r['status'] === LibraryIssue::STATUS_ISSUED)),
                'lost' => count(array_filter($rows, fn ($r) => $r['status'] === LibraryIssue::STATUS_LOST)),
                'total_overdue_days' => array_sum(array_column($rows, 'overdue_days')),
                'total_fine_amount' => round(array_sum(array_column($rows, 'fine_amount')), 2),
                'total_fine_balance' => round(array_sum(array_column($rows, 'fine_balance')), 2),
            ],
        ];
    }

    // ── Member Fine Dashboard ───────────────────────────────────

    public function memberFineDashboard(LibraryMember $member): array
    {
        $settings = $this->fines->settings($member->tenant_id);
        $outstanding = $this->fines->outstandingFineTotal($member);

        $fines = LibraryFine::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->whereIn('status', [LibraryFine::STATUS_PENDING, LibraryFine::STATUS_PARTIAL])
            ->with([
                'book:id,title_bn,title_en',
                'copy:id,accession_number,barcode',
                'issue:id,issue_number,issue_date,due_date,return_date,status,fine_per_day,overdue_days',
            ])
            ->orderByDesc('created_at')
            ->get();

        $breakdown = $fines->map(function (LibraryFine $fine) use ($settings) {
            $issue = $fine->issue;
            $isActiveIssue = $issue && $issue->status === LibraryIssue::STATUS_ISSUED;
            $overdueDays = $isActiveIssue
                ? $this->fines->overdueDays($issue, now(), $settings)
                : (int) $fine->overdue_days;

            return [
                'fine_id' => $fine->id,
                'fine_number' => $fine->fine_number,
                'type' => $fine->type,
                'book_id' => $fine->book_id,
                'book_title' => $fine->book?->displayTitle(),
                'accession_number' => $fine->copy?->accession_number,
                'issue_id' => $fine->issue_id,
                'issue_number' => $issue?->issue_number,
                'due_date' => $issue?->due_date ? Carbon::parse($issue->due_date)->toDateString() : null,
                'overdue_days' => $overdueDays,
                'daily_rate' => round((float) ($issue?->fine_per_day ?? $fine->fine_per_day ?? 0), 2),
                'total_fine' => round((float) $fine->total_amount, 2),
                'paid_amount' => round((float) $fine->paid_amount, 2),
                'waived_amount' => round((float) $fine->waived_amount, 2),
                'balance_amount' => round((float) $fine->balance_amount, 2),
                'status' => $fine->status,
                'is_finalized' => $fine->is_finalized,
                'last_calculated_on' => $fine->last_calculated_on?->toDateString(),
            ];
        })->values()->all();

        $today = now()->startOfDay();
        $tomorrow = $today->copy()->addDay();
        $activeIssues = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->with(['book:id,title_bn,title_en', 'copy:id,accession_number'])
            ->get();

        $projections = [];
        $todayTotal = 0.0;
        $tomorrowTotal = 0.0;
        foreach ($activeIssues as $issue) {
            $todayDays = $this->fines->overdueDays($issue, $today, $settings);
            $tomorrowDays = $this->fines->overdueDays($issue, $tomorrow, $settings);
            $todayFine = $this->fines->calculateOverdueAmount($issue, $todayDays, $settings);
            $tomorrowFine = $this->fines->calculateOverdueAmount($issue, $tomorrowDays, $settings);
            $todayTotal += $todayFine;
            $tomorrowTotal += $tomorrowFine;

            $projections[] = [
                'issue_id' => $issue->id,
                'issue_number' => $issue->issue_number,
                'book_title' => $issue->book?->displayTitle(),
                'accession_number' => $issue->copy?->accession_number,
                'due_date' => $issue->due_date ? Carbon::parse($issue->due_date)->toDateString() : null,
                'daily_rate' => round((float) $issue->fine_per_day, 2),
                'today_overdue_days' => $todayDays,
                'today_fine' => $todayFine,
                'tomorrow_overdue_days' => $tomorrowDays,
                'tomorrow_fine' => $tomorrowFine,
                'daily_increment' => round($tomorrowFine - $todayFine, 2),
                'reminder' => 'Fine if returned today: '.number_format($todayFine, 2).'. If returned tomorrow: '.number_format($tomorrowFine, 2).'.',
            ];
        }

        $payments = LibraryFinePayment::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->with(['fine:id,fine_number,type,status', 'receiver:id,name_bn,name_en'])
            ->orderByDesc('paid_at')
            ->paginate(20);

        $payments->through(fn (LibraryFinePayment $payment) => [
            'id' => $payment->id,
            'fine_id' => $payment->fine_id,
            'fine_number' => $payment->fine?->fine_number,
            'receipt_number' => $payment->receipt_number,
            'amount' => round((float) $payment->amount, 2),
            'payment_method' => $payment->payment_method,
            'reference_no' => $payment->reference_no,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'received_by' => $payment->receiver?->name_bn ?: $payment->receiver?->name_en,
            'receipt_available' => true,
            'receipt_endpoint' => '/api/library/fine-payments/'.$payment->id.'/receipt',
        ]);

        return [
            'member' => [
                'id' => $member->id,
                'member_id' => $member->member_id,
                'name' => $member->displayName(),
            ],
            'current_outstanding_fine' => $outstanding,
            'fine_breakdown' => $breakdown,
            'overdue_projections' => $projections,
            'fine_reminder' => [
                'today_total_if_returned' => round($todayTotal, 2),
                'tomorrow_total_if_returned' => round($tomorrowTotal, 2),
                'daily_increase' => round($tomorrowTotal - $todayTotal, 2),
                'message' => 'Fine is increasing daily. Return books on time to avoid extra fine.',
                'daily_update_message' => 'If returned today fine: '.number_format($todayTotal, 2).'. If returned tomorrow: '.number_format($tomorrowTotal, 2).'.',
            ],
            'payment_options' => [
                [
                    'method' => 'wallet',
                    'label' => 'Pay from Wallet',
                    'enabled' => true,
                ],
                [
                    'method' => 'online',
                    'label' => 'Pay via bKash/Nagad',
                    'enabled' => true,
                    'providers' => ['bKash', 'Nagad'],
                    'requires_reference' => true,
                ],
            ],
            'payment_history' => $payments,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    // ── Payload Helpers ─────────────────────────────────────────

    public function searchResultPayload(LibraryBook $book): array
    {
        $book->loadMissing([
            'authors:id,book_id,name,name_bn,role,display_order',
            'categories:id,name_bn,name_en',
            'copies:id,book_id,shelf_id,status',
            'copies.shelf:id,section_name,row_name,shelf_name,position,location_code',
        ]);

        $available = $book->available_copies_count ?? $book->copies->where('status', LibraryBookCopy::STATUS_AVAILABLE)->count();
        $total = $book->copies_count ?? $book->copies->count();
        $borrowed = $book->borrowed_copies_count ?? $book->copies->where('status', LibraryBookCopy::STATUS_BORROWED)->count();

        $locations = collect();
        foreach ($book->copies->where('status', LibraryBookCopy::STATUS_AVAILABLE) as $copy) {
            if ($copy->shelf) {
                $locations->push($copy->shelf->locationLabel());
            }
        }
        if ($locations->isEmpty()) {
            foreach ($book->copies as $copy) {
                if ($copy->shelf) {
                    $locations->push($copy->shelf->locationLabel());
                }
            }
        }

        $averageRating = $book->average_rating ?? $book->reviews()->avg('rating');
        $reviewsCount = $book->reviews_count ?? $book->reviews()->count();

        return [
            'id' => $book->id,
            'title_bn' => $book->title_bn,
            'title_en' => $book->title_en,
            'display_title' => $book->displayTitle(),
            'subtitle' => $book->subtitle,
            'authors' => $book->authors->map(fn ($a) => [
                'id' => $a->id,
                'name' => $a->name ?: $a->name_bn,
                'name_bn' => $a->name_bn,
                'role' => $a->role,
            ])->values()->all(),
            'author_names' => $book->authors->where('role', 'author')->map(fn ($a) => $a->name ?: $a->name_bn)->values()->all(),
            'cover_image_path' => $book->cover_image_path,
            'publisher_name' => $book->publisher_name,
            'publication_place' => $book->publication_place,
            'publication_year' => $book->publication_year,
            'edition' => $book->edition,
            'isbn10' => $book->isbn10,
            'isbn13' => $book->isbn13,
            'language' => $book->language,
            'total_pages' => $book->total_pages,
            'subject' => $book->subject,
            'dewey_number' => $book->dewey_number,
            'dewey_class_label' => $book->deweyClassLabel(),
            'class_level' => $book->class_level,
            'age_group' => $book->age_group,
            'series_name' => $book->series_name,
            'categories' => $book->categories->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->name_en ?: $c->name_bn,
            ])->values()->all(),
            'availability_status' => $available > 0 ? 'available' : ($borrowed > 0 ? 'borrowed' : 'unavailable'),
            'is_available' => $available > 0,
            'available_copies' => (int) $available,
            'total_copies' => (int) $total,
            'available_copies_count' => (int) $available,
            'copies_count' => (int) $total,
            'borrowed_copies_count' => (int) $borrowed,
            'shelf_locations' => $locations->filter()->unique()->values()->all(),
            'average_rating' => $averageRating !== null ? round((float) $averageRating, 2) : null,
            'reviews_count' => (int) $reviewsCount,
        ];
    }

    private function reviewPayload(LibraryBookReview $review): array
    {
        return [
            'id' => $review->id,
            'book_id' => $review->book_id,
            'member_id' => $review->member_id,
            'member_name' => $review->member?->displayName(),
            'rating' => $review->rating,
            'review' => $review->review,
            'created_at' => $review->created_at?->toIso8601String(),
            'updated_at' => $review->updated_at?->toIso8601String(),
        ];
    }

    private function borrowingHistoryQuery(LibraryMember $member, array $filters): Builder
    {
        $query = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->with([
                'book:id,title_bn,title_en,subject',
                'book.authors:id,book_id,name,name_bn,role,display_order',
                'book.categories:id,name_bn,name_en',
                'copy:id,accession_number,barcode,condition,status',
                'fines:id,issue_id,type,total_amount,balance_amount,status',
            ]);

        if (! empty($filters['from_date'])) {
            $query->whereDate('issue_date', '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date'])) {
            $query->whereDate('issue_date', '<=', $filters['to_date']);
        }
        if (! empty($filters['category_id'])) {
            $category = LibraryCategory::where('tenant_id', $member->tenant_id)->find($filters['category_id']);
            if ($category) {
                $ids = $category->descendantsAndSelfIds();
                $query->whereHas('book.categories', fn ($c) => $c->whereIn('library_categories.id', $ids));
            } else {
                $query->whereRaw('1 = 0');
            }
        }
        if (! empty($filters['return_status'])) {
            $status = $filters['return_status'];
            if ($status === 'overdue') {
                $query->where('status', LibraryIssue::STATUS_ISSUED)->whereDate('due_date', '<', now()->toDateString());
            } elseif (in_array($status, ['not_returned', 'active', 'issued'], true)) {
                $query->where('status', LibraryIssue::STATUS_ISSUED);
            } elseif (in_array($status, LibraryIssue::STATUSES, true)) {
                $query->where('status', $status);
            }
        }

        return $query;
    }

    private function borrowingHistoryRow(LibraryIssue $issue, $settings): array
    {
        $authors = $issue->book?->authors ?? collect();
        $author = $authors->where('role', 'author')->first();
        $authorName = $author?->name ?: $author?->name_bn;

        if ($issue->status === LibraryIssue::STATUS_ISSUED) {
            $overdueDays = $this->fines->overdueDays($issue, now(), $settings);
        } elseif ($issue->return_date) {
            $computed = $this->fines->overdueDays($issue, Carbon::parse($issue->return_date), $settings);
            $overdueDays = max((int) $issue->overdue_days, $computed);
        } else {
            $overdueDays = (int) $issue->overdue_days;
        }

        $fines = $issue->relationLoaded('fines') ? $issue->fines : $issue->fines()->get();

        return [
            'id' => $issue->id,
            'issue_number' => $issue->issue_number,
            'book_id' => $issue->book_id,
            'book_title' => $issue->book?->displayTitle(),
            'author' => $authorName,
            'author_names' => $authors->where('role', 'author')->map(fn ($a) => $a->name ?: $a->name_bn)->values()->all(),
            'categories' => $issue->book?->categories?->map(fn ($c) => $c->name_en ?: $c->name_bn)->values()->all() ?? [],
            'accession_number' => $issue->copy?->accession_number,
            'copy_condition' => $issue->copy?->condition,
            'issue_date' => $issue->issue_date ? Carbon::parse($issue->issue_date)->toDateString() : null,
            'due_date' => $issue->due_date ? Carbon::parse($issue->due_date)->toDateString() : null,
            'return_date' => $issue->return_date ? Carbon::parse($issue->return_date)->toDateString() : null,
            'status' => $issue->status,
            'renewal_count' => (int) $issue->renewal_count,
            'overdue_days' => max(0, (int) $overdueDays),
            'fine_amount' => round((float) $fines->sum('total_amount'), 2),
            'fine_balance' => round((float) $fines->sum('balance_amount'), 2),
            'fine_count' => $fines->count(),
            'condition_at_return' => $issue->condition_at_return,
        ];
    }

    private function describeFilters(array $filters): string
    {
        $parts = [];
        foreach (['title', 'author', 'subject', 'keyword', 'isbn'] as $key) {
            if (! empty($filters[$key])) {
                $parts[] = $key.':'.$filters[$key];
            }
        }
        foreach (['publication_year_from', 'publication_year_to', 'language', 'class_level'] as $key) {
            if (! empty($filters[$key])) {
                $parts[] = $key.':'.$filters[$key];
            }
        }
        if (! empty($filters['category_id'])) {
            $parts[] = 'category';
        }
        if (! empty($filters['available_only'])) {
            $parts[] = 'available_only';
        }

        return $parts ? 'advanced:'.implode(' | ', $parts) : '';
    }

    private function levenshteinUtf8(string $a, string $b): int
    {
        $sa = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $sb = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $la = count($sa);
        $lb = count($sb);
        if ($la === 0) {
            return $lb;
        }
        if ($lb === 0) {
            return $la;
        }

        $prev = range(0, $lb);
        for ($i = 1; $i <= $la; $i++) {
            $curr = [$i];
            for ($j = 1; $j <= $lb; $j++) {
                $cost = $sa[$i - 1] === $sb[$j - 1] ? 0 : 1;
                $curr[$j] = min(
                    $prev[$j] + 1,
                    $curr[$j - 1] + 1,
                    $prev[$j - 1] + $cost
                );
            }
            $prev = $curr;
        }

        return $prev[$lb];
    }
}
