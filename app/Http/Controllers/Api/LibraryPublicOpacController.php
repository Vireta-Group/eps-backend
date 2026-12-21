<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibrarySetting;
use App\Models\Tenant;
use App\Services\Library\LibraryOpacService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 122)]
class LibraryPublicOpacController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryOpacService $opac
    ) {}

    // ── Public Search ───────────────────────────────────────────

    public function search(Request $request, string $tenant): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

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
        ]);

        $result = $this->opac->searchBooks($school->id, $validated, null, null, 'web');

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    public function suggest(Request $request, string $tenant): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        $validated = $request->validate([
            'q' => ['sometimes', 'nullable', 'string', 'max:120'],
            'term' => ['sometimes', 'nullable', 'string', 'max:120'],
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $term = trim((string) ($validated['q'] ?? $validated['term'] ?? ''));
        $suggestions = $this->opac->suggest($school->id, $term, (int) ($validated['limit'] ?? 10));

        return response()->json([
            'status' => 'success',
            'data' => [
                'term' => $term,
                'suggestions' => $suggestions,
            ],
        ]);
    }

    public function popularSearches(Request $request, string $tenant): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        $validated = $request->validate([
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $searches = $this->opac->popularSearches(
            $school->id,
            (int) ($validated['limit'] ?? 10),
            isset($validated['days']) ? (int) $validated['days'] : null
        );

        return response()->json([
            'status' => 'success',
            'data' => ['popular_searches' => $searches],
        ]);
    }

    // ── Public Book Detail / Reviews / Similar ──────────────────

    public function showBook(Request $request, string $tenant, LibraryBook $book): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }
        if ($book->tenant_id !== $school->id) {
            return $this->libraryError('Book not found.', 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->bookDetail($book, null),
        ]);
    }

    public function bookReviews(Request $request, string $tenant, LibraryBook $book): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }
        if ($book->tenant_id !== $school->id) {
            return $this->libraryError('Book not found.', 404);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->listReviews($book, null, $perPage),
        ]);
    }

    public function similarBooks(Request $request, string $tenant, LibraryBook $book): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }
        if ($book->tenant_id !== $school->id) {
            return $this->libraryError('Book not found.', 404);
        }

        $limit = min(30, max(1, (int) $request->query('limit', 8)));

        return response()->json([
            'status' => 'success',
            'data' => ['similar_books' => $this->opac->relatedBooks($book, $limit)],
        ]);
    }

    // ── Internal helpers ────────────────────────────────────────

    private function resolvePublicTenant(string $identifier): Tenant|JsonResponse
    {
        $query = Tenant::query()->where('slug', $identifier);
        if (Str::isUuid($identifier)) {
            $query->orWhere('id', $identifier);
        }

        $tenant = $query->first();
        if (! $tenant) {
            return $this->libraryError('School not found.', 404);
        }

        $settings = LibrarySetting::forTenant($tenant->id);
        if (! $settings->opac_public_enabled) {
            return $this->libraryError('Public OPAC is disabled for this school.', 403);
        }

        return $tenant;
    }
}
