<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibraryCategory;
use App\Models\LibraryTag;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Library Management', description: 'Book catalog, copies, shelves, categories, tags, bulk import, barcode/QR labels, and scanner lookup.', weight: 110)]
class LibraryCategoryController extends Controller
{
    // ── Categories (Main → Sub → Sub-sub) ────────────────────────

    public function indexCategories(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $categories = LibraryCategory::where('tenant_id', $tenant->id)
            ->withCount('books')
            ->when($request->boolean('tree'), fn ($q) => $q->whereNull('parent_id'))
            ->when($request->query('is_active') !== null, fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderBy('display_order')
            ->orderBy('name_en')
            ->get();

        if ($request->boolean('tree')) {
            $all = LibraryCategory::where('tenant_id', $tenant->id)
                ->withCount('books')
                ->orderBy('display_order')
                ->orderBy('name_en')
                ->get();

            $byParent = $all->groupBy('parent_id');
            $build = function ($nodes) use (&$build, $byParent) {
                return $nodes->map(function ($node) use (&$build, $byParent) {
                    $arr = $node->toArray();
                    $children = $byParent->get($node->id, collect());
                    $arr['children'] = $build($children);

                    return $arr;
                })->values();
            };

            $data = $build($all->whereNull('parent_id')->values());
        } else {
            $data = $categories->values();
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'parent_id' => ['nullable', 'uuid'],
            'name_bn' => ['nullable', 'string', 'max:150'],
            'name_en' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'display_order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (! empty($validated['parent_id'])) {
            $parent = LibraryCategory::where('tenant_id', $tenant->id)->find($validated['parent_id']);
            if (! $parent) {
                return $this->error('Parent category not found.', 422);
            }
            if ($this->nodeDepth($parent) >= 3) {
                return $this->error('Category hierarchy supports maximum 3 levels (Main → Sub → Sub-sub).', 422);
            }
        }

        $duplicate = LibraryCategory::where('tenant_id', $tenant->id)
            ->where('name_en', $validated['name_en'])
            ->when(
                empty($validated['parent_id']),
                fn ($q) => $q->whereNull('parent_id'),
                fn ($q) => $q->where('parent_id', $validated['parent_id'])
            )
            ->exists();

        if ($duplicate) {
            return $this->error('A category with this name already exists at this level.', 422);
        }

        $category = LibraryCategory::create($validated + [
            'tenant_id' => $tenant->id,
            'display_order' => $validated['display_order'] ?? 0,
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Category created.',
            'data' => $category->loadCount('books'),
        ], 201);
    }

    public function showCategory(Request $request, LibraryCategory $category): JsonResponse
    {
        $this->ensureTenant($request, $category->tenant_id);

        $category->load(['parent:id,name_bn,name_en', 'children' => fn ($q) => $q->withCount('books'), 'children.children' => fn ($q) => $q->withCount('books')]);
        $category->loadCount('books');

        $descendantIds = $category->descendantsAndSelfIds();
        $category->setAttribute('total_books_count', LibraryBook::where('tenant_id', $category->tenant_id)
            ->whereHas('categories', fn ($q) => $q->whereIn('library_categories.id', $descendantIds))
            ->count());

        return response()->json([
            'status' => 'success',
            'data' => $category,
        ]);
    }

    public function updateCategory(Request $request, LibraryCategory $category): JsonResponse
    {
        $this->ensureTenant($request, $category->tenant_id);
        $tenantId = $category->tenant_id;

        $validated = $request->validate([
            'parent_id' => ['sometimes', 'nullable', 'uuid'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:150'],
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'display_order' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('parent_id', $validated) && $validated['parent_id'] !== null) {
            if ($validated['parent_id'] === $category->id) {
                return $this->error('A category cannot be its own parent.', 422);
            }

            if (in_array($validated['parent_id'], $category->descendantsAndSelfIds(), true)) {
                return $this->error('Cannot move a category under its own descendant.', 422);
            }

            $parent = LibraryCategory::where('tenant_id', $tenantId)->find($validated['parent_id']);
            if (! $parent) {
                return $this->error('Parent category not found.', 422);
            }

            if ($parent->parent_id && LibraryCategory::where('id', $parent->parent_id)->whereNotNull('parent_id')->exists()) {
                return $this->error('Category hierarchy supports maximum 3 levels (Main → Sub → Sub-sub).', 422);
            }

            if ($this->nodeDepth($parent) + $this->subtreeDepth($category->id) > 3) {
                return $this->error('Category hierarchy supports maximum 3 levels (Main → Sub → Sub-sub).', 422);
            }
        }

        $parentId = array_key_exists('parent_id', $validated) ? $validated['parent_id'] : $category->parent_id;
        $nameEn = $validated['name_en'] ?? $category->name_en;

        $duplicate = LibraryCategory::where('tenant_id', $tenantId)
            ->where('id', '!=', $category->id)
            ->where('name_en', $nameEn)
            ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
            ->exists();

        if ($duplicate) {
            return $this->error('A category with this name already exists at this level.', 422);
        }

        $category->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Category updated.',
            'data' => $category->fresh()->loadCount('books'),
        ]);
    }

    public function deleteCategory(Request $request, LibraryCategory $category): JsonResponse
    {
        $this->ensureTenant($request, $category->tenant_id);

        DB::transaction(function () use ($category) {
            LibraryCategory::where('parent_id', $category->id)->update(['parent_id' => null]);
            $category->delete();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Category deleted. Child categories moved to root.',
        ]);
    }

    public function categoryStats(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $categories = LibraryCategory::where('tenant_id', $tenant->id)
            ->with('children:id,parent_id')
            ->withCount('books')
            ->orderBy('display_order')
            ->orderBy('name_en')
            ->get();

        $bookCounts = DB::table('library_book_categories')
            ->join('library_categories', 'library_categories.id', '=', 'library_book_categories.category_id')
            ->where('library_categories.tenant_id', $tenant->id)
            ->select('library_book_categories.category_id', DB::raw('COUNT(*) as total'))
            ->groupBy('library_book_categories.category_id')
            ->pluck('total', 'category_id');

        $childrenByParent = $categories->groupBy('parent_id');

        $collectDescendants = function (string $id) use (&$collectDescendants, $childrenByParent): array {
            $ids = [$id];
            foreach ($childrenByParent->get($id, collect()) as $child) {
                $ids = array_merge($ids, $collectDescendants($child->id));
            }

            return $ids;
        };

        $stats = $categories->map(function ($category) use ($bookCounts, $collectDescendants) {
            $descendantIds = $collectDescendants($category->id);
            $total = 0;
            foreach ($descendantIds as $id) {
                $total += (int) ($bookCounts[$id] ?? 0);
            }

            return [
                'id' => $category->id,
                'parent_id' => $category->parent_id,
                'name_bn' => $category->name_bn,
                'name_en' => $category->name_en,
                'direct_books_count' => (int) ($bookCounts[$category->id] ?? 0),
                'total_books_count' => $total,
            ];
        })->sortByDesc('total_books_count')->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'total_categories' => $categories->count(),
                'total_categorized_books' => $bookCounts->sum(),
                'categories' => $stats,
            ],
        ]);
    }

    // ── Tags (popular, cloud, search) ────────────────────────────

    public function indexTags(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $tags = LibraryTag::where('tenant_id', $tenant->id)
            ->withCount('books')
            ->when($request->query('search'), fn ($q, $s) => $q->where('name', 'ilike', "%{$s}%"))
            ->when($request->query('sort', 'popular') === 'name', fn ($q) => $q->orderBy('name'), fn ($q) => $q->orderByDesc('books_count')->orderBy('name'))
            ->when($request->query('limit'), fn ($q, $limit) => $q->limit(min((int) $limit, 200)))
            ->get();

        $popular = LibraryTag::where('tenant_id', $tenant->id)
            ->withCount('books')
            ->orderByDesc('books_count')
            ->orderBy('name')
            ->limit(10)
            ->get();

        $maxCount = max(1, (int) $tags->max('books_count'));

        $cloud = $tags->map(function ($tag) use ($maxCount) {
            $arr = $tag->toArray();
            $arr['weight'] = round(((int) $tag->books_count) / $maxCount, 2);

            return $arr;
        })->values();

        return response()->json([
            'status' => 'success',
            'data' => $tags->values(),
            'tag_cloud' => $cloud,
            'popular_tags' => $popular,
        ]);
    }

    public function storeTag(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:20'],
        ]);

        $duplicate = LibraryTag::where('tenant_id', $tenant->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
            ->exists();

        if ($duplicate) {
            return $this->error('Tag already exists.', 422);
        }

        $tag = LibraryTag::create([
            'tenant_id' => $tenant->id,
            'name' => trim($validated['name']),
            'color' => $validated['color'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Tag created.',
            'data' => $tag->loadCount('books'),
        ], 201);
    }

    public function updateTag(Request $request, LibraryTag $tag): JsonResponse
    {
        $this->ensureTenant($request, $tag->tenant_id);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'color' => ['sometimes', 'nullable', 'string', 'max:20'],
        ]);

        if (isset($validated['name'])) {
            $duplicate = LibraryTag::where('tenant_id', $tag->tenant_id)
                ->where('id', '!=', $tag->id)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($validated['name']))])
                ->exists();

            if ($duplicate) {
                return $this->error('Tag already exists.', 422);
            }

            $validated['name'] = trim($validated['name']);
        }

        $tag->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Tag updated.',
            'data' => $tag->fresh()->loadCount('books'),
        ]);
    }

    public function deleteTag(Request $request, LibraryTag $tag): JsonResponse
    {
        $this->ensureTenant($request, $tag->tenant_id);

        $tag->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Tag deleted.',
        ]);
    }

    private function nodeDepth(LibraryCategory $category): int
    {
        $depth = 1;
        $current = $category;
        $seen = [];

        while ($current->parent_id && ! isset($seen[$current->id])) {
            $seen[$current->id] = true;
            $parent = LibraryCategory::where('tenant_id', $category->tenant_id)->find($current->parent_id);
            if (! $parent) {
                break;
            }
            $depth++;
            $current = $parent;
        }

        return $depth;
    }

    private function subtreeDepth(string $categoryId, int $guard = 0): int
    {
        if ($guard > 5) {
            return 1;
        }

        $childIds = LibraryCategory::where('parent_id', $categoryId)->pluck('id');
        if ($childIds->isEmpty()) {
            return 1;
        }

        $max = 1;
        foreach ($childIds as $childId) {
            $max = max($max, 1 + $this->subtreeDepth($childId, $guard + 1));
        }

        return $max;
    }

    private function ensureTenant(Request $request, string $tenantId): void
    {
        if ($request->user()->tenant->id !== $tenantId) {
            abort(404);
        }
    }

    private function error(string $message, int $status = 422): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ], $status);
    }
}
