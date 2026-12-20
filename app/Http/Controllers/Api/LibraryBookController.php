<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibraryBookAuthor;
use App\Models\LibraryCategory;
use App\Models\LibraryImportBatch;
use App\Models\LibraryShelf;
use App\Models\LibraryTag;
use App\Services\Library\SpreadsheetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Throwable;

#[Group('Library Management', description: 'Book catalog, copies, shelves, categories, tags, bulk import, barcode/QR labels, and scanner lookup.', weight: 110)]
class LibraryBookController extends Controller
{
    private const IMPORT_COLUMNS = [
        'title_bn', 'title_en', 'subtitle', 'authors', 'editors', 'translators',
        'publisher_name', 'publication_place', 'publication_year', 'edition',
        'isbn10', 'isbn13', 'issn', 'language', 'total_pages', 'book_size',
        'cover_type', 'summary', 'subject', 'keywords', 'dewey_number',
        'class_level', 'age_group', 'series_name', 'volume_number', 'categories', 'tags',
    ];

    private const BOOK_ATTRIBUTES = [
        'title_bn', 'title_en', 'subtitle', 'publisher_name', 'publication_place',
        'publication_year', 'edition', 'isbn10', 'isbn13', 'issn', 'language',
        'total_pages', 'book_size', 'cover_type', 'cover_image_path',
        'table_of_contents_path', 'summary', 'subject', 'keywords', 'dewey_number',
        'class_level', 'age_group', 'series_name', 'volume_number',
    ];

    // ── Book Catalog ─────────────────────────────────────────────

    public function indexBooks(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryBook::where('tenant_id', $tenant->id)
            ->with([
                'categories:id,name_bn,name_en',
                'tags:id,name,color',
                'authors:id,book_id,name,name_bn,role,display_order',
            ])
            ->withCount([
                'copies',
                'copies as available_copies_count' => fn ($q) => $q->where('status', 'available'),
                'copies as borrowed_copies_count' => fn ($q) => $q->where('status', 'borrowed'),
            ]);

        if ($search = $request->query('search')) {
            $like = "%{$search}%";
            $query->where(function ($q) use ($like, $search) {
                $q->where('title_bn', 'ilike', $like)
                    ->orWhere('title_en', 'ilike', $like)
                    ->orWhere('subtitle', 'ilike', $like)
                    ->orWhere('isbn10', 'ilike', $like)
                    ->orWhere('isbn13', 'ilike', $like)
                    ->orWhere('issn', 'ilike', $like)
                    ->orWhere('subject', 'ilike', $like)
                    ->orWhere('series_name', 'ilike', $like)
                    ->orWhere('publisher_name', 'ilike', $like)
                    ->orWhereHas('authors', fn ($q) => $q->where('name', 'ilike', $like)->orWhere('name_bn', 'ilike', $like));
            });
        }

        if ($categoryId = $request->query('category_id')) {
            $includeDescendants = $request->query('include_descendants', '1') !== '0';
            $categoryIds = [$categoryId];
            if ($includeDescendants) {
                $category = LibraryCategory::where('tenant_id', $tenant->id)->find($categoryId);
                if ($category) {
                    $categoryIds = $category->descendantsAndSelfIds();
                }
            }

            $query->whereHas('categories', fn ($q) => $q->whereIn('library_categories.id', $categoryIds));
        }

        if ($tagId = $request->query('tag_id')) {
            $query->whereHas('tags', fn ($q) => $q->where('library_tags.id', $tagId));
        }

        if ($tagName = $request->query('tag')) {
            $query->whereHas('tags', fn ($q) => $q->whereRaw('LOWER(name) = ?', [mb_strtolower($tagName)]));
        }

        if ($dewey = $request->query('dewey_number')) {
            $query->where('dewey_number', 'like', "{$dewey}%");
        }

        if ($deweyClass = $request->query('dewey_class')) {
            $query->where('dewey_number', 'like', "{$deweyClass}%");
        }

        foreach (['language', 'class_level', 'age_group', 'series_name'] as $filter) {
            if ($value = $request->query($filter)) {
                $query->where($filter, $filter === 'series_name' ? 'ilike' : '=', $filter === 'series_name' ? "%{$value}%" : $value);
            }
        }

        if ($request->query('has_copies') !== null) {
            $request->boolean('has_copies')
                ? $query->has('copies')
                : $query->doesntHave('copies');
        }

        if ($request->query('available') !== null && $request->boolean('available')) {
            $query->whereHas('copies', fn ($q) => $q->where('status', 'available'));
        }

        match ($request->query('sort', 'newest')) {
            'title' => $query->orderByRaw('COALESCE(title_en, title_bn) asc'),
            'title_desc' => $query->orderByRaw('COALESCE(title_en, title_bn) desc'),
            'publication_year' => $query->orderByDesc('publication_year'),
            'oldest' => $query->orderBy('created_at'),
            default => $query->orderByDesc('created_at'),
        };

        $books = $query->paginate(min(max($request->integer('per_page', 25), 1), 100));

        $books->getCollection()->transform(function (LibraryBook $book) {
            $data = $this->bookPayload($book);
            $data['copies_count'] = $book->copies_count;
            $data['available_copies_count'] = $book->available_copies_count;
            $data['borrowed_copies_count'] = $book->borrowed_copies_count;

            return $data;
        });

        return response()->json([
            'status' => 'success',
            'data' => $books,
        ]);
    }

    public function storeBook(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $request->merge($this->normalizeBookInput($request->all()));
        $validated = $request->validate($this->bookRules(false, $tenant->id));

        if (($validated['title_bn'] ?? null) === null && ($validated['title_en'] ?? null) === null) {
            return $this->error('At least one of title_bn or title_en is required.', 422);
        }

        if ($duplicate = $this->findDuplicateIsbn($tenant->id, $validated['isbn10'] ?? null, $validated['isbn13'] ?? null)) {
            return $this->error('Duplicate ISBN: a book with this ISBN already exists ('.$duplicate->displayTitle().').', 422);
        }

        $book = DB::transaction(function () use ($request, $tenant, $validated) {
            $attributes = $this->extractBookAttributes($validated);
            $attributes['language'] = $attributes['language'] ?? 'other';

            $book = LibraryBook::create($attributes + [
                'tenant_id' => $tenant->id,
                'created_by' => $request->user()->id,
            ]);

            $this->syncBookRelations($book, $validated, $tenant->id, $request->user()->id);

            return $book;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Book created.',
            'data' => $this->bookPayload($this->loadBook($book)),
        ], 201);
    }

    public function showBook(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureTenant($request, $book->tenant_id);

        $book = $this->loadBook($book);
        $book->load(['copies.shelf', 'copies.originalShelf']);
        $book->loadCount(['copies as available_copies_count' => fn ($q) => $q->where('status', 'available')]);

        $data = $this->bookPayload($book);
        $data['copies_summary'] = $book->copySummary();
        $data['copies'] = $book->copies
            ->sortBy('copy_number')
            ->values()
            ->map(fn ($copy) => $this->copyBriefPayload($copy));
        $data['shelf_suggestion'] = $book->dewey_number
            ? ($this->suggestShelves($book->tenant_id, $book->dewey_number)[0] ?? null)
            : null;

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function updateBook(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureTenant($request, $book->tenant_id);

        $request->merge($this->normalizeBookInput($request->all(), true));
        $validated = $request->validate($this->bookRules(true, $book->tenant_id));

        $titleBn = array_key_exists('title_bn', $validated) ? $validated['title_bn'] : $book->title_bn;
        $titleEn = array_key_exists('title_en', $validated) ? $validated['title_en'] : $book->title_en;

        if ($titleBn === null && $titleEn === null) {
            return $this->error('At least one of title_bn or title_en is required.', 422);
        }

        $isbn10 = array_key_exists('isbn10', $validated) ? $validated['isbn10'] : $book->isbn10;
        $isbn13 = array_key_exists('isbn13', $validated) ? $validated['isbn13'] : $book->isbn13;

        if ($duplicate = $this->findDuplicateIsbn($book->tenant_id, $isbn10, $isbn13, $book->id)) {
            return $this->error('Duplicate ISBN: a book with this ISBN already exists ('.$duplicate->displayTitle().').', 422);
        }

        DB::transaction(function () use ($request, $book, $validated) {
            $book->update($this->extractBookAttributes($validated));
            $this->syncBookRelations($book, $validated, $book->tenant_id, $request->user()->id);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Book updated.',
            'data' => $this->bookPayload($this->loadBook($book->fresh())),
        ]);
    }

    public function deleteBook(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureTenant($request, $book->tenant_id);

        if ($book->copies()->exists()) {
            return $this->error('This book has physical copies. Remove copies first or withdraw them.', 422);
        }

        $book->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Book deleted.',
        ]);
    }

    // ── ISBN Validation & Google Books Auto-fill ─────────────────

    public function validateIsbn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'isbn' => ['required', 'string', 'max:50'],
        ]);

        $info = $this->analyzeIsbn($request->user()->tenant->id, $validated['isbn']);

        return response()->json([
            'status' => 'success',
            'data' => $info,
        ]);
    }

    public function lookupIsbn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'isbn' => ['required', 'string', 'max:50'],
        ]);

        $info = $this->analyzeIsbn($request->user()->tenant->id, $validated['isbn']);

        if (! $info['valid_format']) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid ISBN format.',
                'data' => $info,
            ], 422);
        }

        if ($info['duplicate']) {
            return response()->json([
                'status' => 'success',
                'message' => 'A book with this ISBN already exists.',
                'data' => array_merge($info, [
                    'source' => 'google_books',
                    'found' => false,
                    'book' => null,
                ]),
            ]);
        }

        $isbnForQuery = $info['isbn13'] ?: $info['isbn10'];

        try {
            $response = Http::timeout(10)->acceptJson()->get('https://www.googleapis.com/books/v1/volumes', [
                'q' => 'isbn:'.$isbnForQuery,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'status' => 'success',
                'message' => 'Google Books API is unavailable right now. Please enter details manually.',
                'data' => array_merge($info, [
                    'source' => 'google_books',
                    'found' => false,
                    'book' => null,
                ]),
            ]);
        }

        if (! $response->successful()) {
            return response()->json([
                'status' => 'success',
                'message' => 'Google Books API returned an error. Please enter details manually.',
                'data' => array_merge($info, [
                    'source' => 'google_books',
                    'found' => false,
                    'book' => null,
                ]),
            ]);
        }

        $items = $response->json('items');
        if (! is_array($items) || count($items) === 0) {
            return response()->json([
                'status' => 'success',
                'message' => 'No book found on Google Books for this ISBN.',
                'data' => array_merge($info, [
                    'source' => 'google_books',
                    'found' => false,
                    'book' => null,
                ]),
            ]);
        }

        $volumeInfo = $items[0]['volumeInfo'] ?? [];
        $identifiers = collect($volumeInfo['industryIdentifiers'] ?? []);
        $googleIsbn13 = $identifiers->firstWhere('type', 'ISBN_13')['identifier'] ?? null;
        $googleIsbn10 = $identifiers->firstWhere('type', 'ISBN_10')['identifier'] ?? null;
        $googleIsbn13 = $googleIsbn13 ? LibraryBook::normalizeIsbn($googleIsbn13) : null;
        $googleIsbn10 = $googleIsbn10 ? LibraryBook::normalizeIsbn($googleIsbn10) : null;

        $publishedDate = (string) ($volumeInfo['publishedDate'] ?? '');
        $publicationYear = preg_match('/^\d{4}/', $publishedDate) ? (int) substr($publishedDate, 0, 4) : null;

        $image = $volumeInfo['imageLinks']['extraLarge']
            ?? $volumeInfo['imageLinks']['large']
            ?? $volumeInfo['imageLinks']['medium']
            ?? $volumeInfo['imageLinks']['thumbnail']
            ?? $volumeInfo['imageLinks']['smallThumbnail']
            ?? null;
        if ($image) {
            $image = preg_replace('/^http:\/\//i', 'https://', $image);
        }

        $language = $this->mapGoogleLanguage((string) ($volumeInfo['language'] ?? ''));
        $subjects = $volumeInfo['categories'] ?? [];

        return response()->json([
            'status' => 'success',
            'data' => array_merge($info, [
                'source' => 'google_books',
                'found' => true,
                'book' => [
                    'title' => $volumeInfo['title'] ?? null,
                    'title_bn' => null,
                    'title_en' => $volumeInfo['title'] ?? null,
                    'subtitle' => $volumeInfo['subtitle'] ?? null,
                    'authors' => $volumeInfo['authors'] ?? [],
                    'editors' => [],
                    'translators' => [],
                    'publisher_name' => $volumeInfo['publisher'] ?? null,
                    'publication_place' => null,
                    'publication_year' => $publicationYear,
                    'edition' => null,
                    'isbn10' => $googleIsbn10 ?: $info['isbn10'],
                    'isbn13' => $googleIsbn13 ?: $info['isbn13'],
                    'language' => $language,
                    'total_pages' => isset($volumeInfo['pageCount']) ? (int) $volumeInfo['pageCount'] : null,
                    'cover_image_path' => $image,
                    'summary' => $volumeInfo['description'] ?? null,
                    'subject' => is_array($subjects) ? ($subjects[0] ?? null) : null,
                    'keywords' => is_array($subjects) ? array_slice($subjects, 0, 10) : [],
                ],
                'raw' => [
                    'google_id' => $items[0]['id'] ?? null,
                    'preview_link' => $volumeInfo['previewLink'] ?? null,
                    'info_link' => $volumeInfo['infoLink'] ?? null,
                ],
            ]),
        ]);
    }

    // ── Cover / Table of Contents Uploads ────────────────────────

    public function uploadCover(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ]);

        return $this->storeLibraryUpload($request, 'covers', 'cover', 'Cover image uploaded.');
    }

    public function uploadTableOfContents(Request $request): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:pdf,doc,docx', 'max:10240'],
        ]);

        return $this->storeLibraryUpload($request, 'toc', 'toc', 'Table of contents uploaded.');
    }

    // ── Bulk Import (Excel/CSV template, validation, error report, rollback) ──

    public function importTemplate(Request $request, SpreadsheetService $sheets)
    {
        $validated = $request->validate([
            'format' => ['nullable', Rule::in(['csv', 'xlsx'])],
        ]);

        $format = $validated['format'] ?? 'csv';
        $filename = 'library_books_import_template.'.$format;

        if ($format === 'xlsx') {
            $path = $sheets->buildXlsx(self::IMPORT_COLUMNS);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        $bytes = $sheets->csvBytes(self::IMPORT_COLUMNS);

        return response($bytes, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function importBooks(Request $request, SpreadsheetService $sheets): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,csv,txt', 'max:10240'],
        ]);

        $tenant = $request->user()->tenant;
        $user = $request->user();

        try {
            $parsed = $sheets->read($validated['file']);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $headers = $parsed['headers'];
        if (! in_array('title_bn', $headers, true) && ! in_array('title_en', $headers, true)) {
            return $this->error('Import file must contain at least title_bn or title_en column. Please use the provided template.', 422);
        }

        $rows = $parsed['rows'];

        $batch = LibraryImportBatch::create([
            'tenant_id' => $tenant->id,
            'type' => 'books',
            'original_filename' => $validated['file']->getClientOriginalName(),
            'total_rows' => count($rows),
            'status' => LibraryImportBatch::STATUS_PROCESSING,
            'created_by' => $user->id,
        ]);

        $errors = [];
        $importedIds = [];
        $seenIsbns = [];
        $summary = [
            'total_rows' => count($rows),
            'imported_books' => 0,
            'failed_rows' => 0,
            'created_categories' => 0,
            'created_tags' => 0,
        ];

        foreach ($rows as $row) {
            $rowNo = $row['row'];
            $rowData = $this->normalizeImportRow($row['data']);

            $validator = Validator::make($rowData, $this->bookRules(false, $tenant->id));

            $rowErrors = [];
            if ($validator->fails()) {
                $rowErrors = $validator->errors()->toArray();
            }

            // Duplicate ISBN checks (within file & database)
            $rowIsbn10 = $rowData['isbn10'] ?? null;
            $rowIsbn13 = $rowData['isbn13'] ?? null;
            foreach (['isbn10' => $rowIsbn10, 'isbn13' => $rowIsbn13] as $field => $value) {
                if (! $value) {
                    continue;
                }
                $key = $field.':'.$value;
                if (isset($seenIsbns[$key])) {
                    $rowErrors[$field][] = "Duplicate ISBN in file (already used in row {$seenIsbns[$key]}).";
                }
            }
            if ($rowErrors === [] && ($rowIsbn10 || $rowIsbn13)) {
                if ($duplicate = $this->findDuplicateIsbn($tenant->id, $rowIsbn10, $rowIsbn13)) {
                    $rowErrors['isbn'][] = 'Duplicate ISBN: already exists in catalog ('.$duplicate->displayTitle().').';
                }
            }

            // Category path validation (max 3 levels, each segment max 150 chars)
            $categoryPaths = $rowData['categories'] ?? [];
            foreach ($categoryPaths as $path) {
                $segments = array_values(array_filter(array_map('trim', explode('>', (string) $path)), fn ($s) => $s !== ''));
                if (count($segments) > 3) {
                    $rowErrors['categories'][] = "Category '{$path}' exceeds 3 levels (Main > Sub > Sub-sub).";
                }
                foreach ($segments as $segment) {
                    if (mb_strlen($segment) > 150) {
                        $rowErrors['categories'][] = 'Category name exceeds 150 characters.';
                    }
                }
            }

            if (($rowData['title_bn'] ?? null) === null && ($rowData['title_en'] ?? null) === null) {
                $rowErrors['title'][] = 'At least one of title_bn or title_en is required.';
            }

            if ($rowErrors !== []) {
                $errors[] = ['row' => $rowNo, 'errors' => $rowErrors];
                continue;
            }

            $rowValidated = $validator->validated();

            try {
                $book = DB::transaction(function () use ($rowValidated, $tenant, $user, $batch, &$summary) {
                    $attributes = $this->extractBookAttributes($rowValidated);
                    $attributes['language'] = $attributes['language'] ?? 'other';

                    $book = LibraryBook::create($attributes + [
                        'tenant_id' => $tenant->id,
                        'import_batch_id' => $batch->id,
                        'created_by' => $user->id,
                    ]);

                    [$categoryIds, $newCategories] = $this->resolveCategoryPaths($tenant->id, $user->id, $rowValidated['categories'] ?? []);
                    $summary['created_categories'] += $newCategories;

                    $tagIds = [];
                    if (! empty($rowValidated['tags'])) {
                        [$tagIds, $newTags] = $this->resolveTagNames($tenant->id, $user->id, $rowValidated['tags']);
                        $summary['created_tags'] += $newTags;
                    }

                    if ($categoryIds !== []) {
                        $book->categories()->sync($categoryIds);
                    }
                    if ($tagIds !== []) {
                        $book->tags()->sync($tagIds);
                    }

                    $this->createAuthorsFromImport($book, $rowValidated, $tenant->id);

                    return $book;
                });

                $importedIds[] = $book->id;
                $summary['imported_books']++;

                if ($rowIsbn10) {
                    $seenIsbns['isbn10:'.$rowIsbn10] = $rowNo;
                }
                if ($rowIsbn13) {
                    $seenIsbns['isbn13:'.$rowIsbn13] = $rowNo;
                }
            } catch (Throwable $e) {
                $errors[] = ['row' => $rowNo, 'errors' => ['row' => [$e->getMessage()]]];
            }
        }

        $summary['failed_rows'] = count($errors);
        $summary['imported_book_ids_count'] = count($importedIds);

        $status = count($importedIds) === 0 && count($errors) > 0
            ? LibraryImportBatch::STATUS_FAILED
            : LibraryImportBatch::STATUS_COMPLETED;

        $batch->update([
            'total_rows' => count($rows),
            'imported_rows' => count($importedIds),
            'failed_rows' => count($errors),
            'status' => $status,
            'summary' => $summary,
            'error_report' => $errors,
            'imported_book_ids' => $importedIds,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => count($importedIds).' book(s) imported, '.count($errors).' row(s) failed.',
            'data' => $batch->fresh(),
        ]);
    }

    public function indexImportBatches(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $batches = LibraryImportBatch::where('tenant_id', $tenant->id)
            ->orderByDesc('created_at')
            ->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return response()->json([
            'status' => 'success',
            'data' => $batches,
        ]);
    }

    public function showImportBatch(Request $request, LibraryImportBatch $batch): JsonResponse
    {
        $this->ensureTenant($request, $batch->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $batch->fresh(),
        ]);
    }

    public function importErrorReport(Request $request, LibraryImportBatch $batch, SpreadsheetService $sheets)
    {
        $this->ensureTenant($request, $batch->tenant_id);

        $rows = [];
        foreach (($batch->error_report ?? []) as $error) {
            $messages = [];
            foreach (($error['errors'] ?? []) as $field => $fieldErrors) {
                foreach ((array) $fieldErrors as $message) {
                    $messages[] = is_string($field) ? "{$field}: {$message}" : $message;
                }
            }
            $rows[] = [$error['row'] ?? '', implode(' | ', $messages)];
        }

        $bytes = $sheets->csvBytes(['row', 'errors'], $rows);
        $filename = 'library_import_batch_'.$batch->id.'_errors.csv';

        return response($bytes, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function rollbackImportBatch(Request $request, LibraryImportBatch $batch): JsonResponse
    {
        $this->ensureTenant($request, $batch->tenant_id);

        if ($batch->status === LibraryImportBatch::STATUS_ROLLED_BACK) {
            return $this->error('This import batch is already rolled back.', 422);
        }

        if ($batch->status === LibraryImportBatch::STATUS_PROCESSING) {
            return $this->error('Import batch is still processing and cannot be rolled back.', 422);
        }

        $books = LibraryBook::where('tenant_id', $batch->tenant_id)
            ->where('import_batch_id', $batch->id)
            ->withCount('copies')
            ->get();

        $deletedIds = [];
        $skipped = [];

        DB::transaction(function () use ($books, &$deletedIds, &$skipped) {
            foreach ($books as $book) {
                if ($book->copies_count > 0) {
                    $skipped[] = [
                        'book_id' => $book->id,
                        'title' => $book->displayTitle(),
                        'copies_count' => $book->copies_count,
                    ];
                    $book->update(['import_batch_id' => null]);
                    continue;
                }

                $deletedIds[] = $book->id;
                $book->delete();
            }
        });

        $summary = $batch->summary ?? [];
        $summary['rollback'] = [
            'rolled_back_at' => now()->toIso8601String(),
            'deleted_books' => count($deletedIds),
            'skipped_books_with_copies' => $skipped,
        ];

        $batch->update([
            'status' => LibraryImportBatch::STATUS_ROLLED_BACK,
            'rolled_back_at' => now(),
            'summary' => $summary,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => count($deletedIds).' book(s) removed from catalog during rollback.',
            'data' => $batch->fresh(),
        ]);
    }

    // ── Internal helpers ─────────────────────────────────────────

    private function bookRules(bool $partial, string $tenantId): array
    {
        $presence = $partial ? ['sometimes'] : [];

        return [
            'title_bn' => [...$presence, 'nullable', 'string', 'max:255'],
            'title_en' => [...$presence, 'nullable', 'string', 'max:255'],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'authors' => ['nullable', 'array', 'max:50'],
            'authors.*.name' => ['required', 'string', 'max:200'],
            'authors.*.name_bn' => ['nullable', 'string', 'max:200'],
            'editors' => ['nullable', 'array', 'max:50'],
            'editors.*.name' => ['required', 'string', 'max:200'],
            'editors.*.name_bn' => ['nullable', 'string', 'max:200'],
            'translators' => ['nullable', 'array', 'max:50'],
            'translators.*.name' => ['required', 'string', 'max:200'],
            'translators.*.name_bn' => ['nullable', 'string', 'max:200'],
            'publisher_name' => ['nullable', 'string', 'max:200'],
            'publication_place' => ['nullable', 'string', 'max:150'],
            'publication_year' => ['nullable', 'integer', 'min:1000', 'max:2100'],
            'edition' => ['nullable', 'string', 'max:50'],
            'isbn10' => [
                'nullable', 'string', 'max:20',
                function ($attribute, $value, $fail) {
                    if ($value !== null && $value !== '' && ! LibraryBook::isValidIsbn10($value)) {
                        $fail('Invalid ISBN-10 format or checksum.');
                    }
                },
            ],
            'isbn13' => [
                'nullable', 'string', 'max:20',
                function ($attribute, $value, $fail) {
                    if ($value !== null && $value !== '' && ! LibraryBook::isValidIsbn13($value)) {
                        $fail('Invalid ISBN-13 format or checksum.');
                    }
                },
            ],
            'issn' => ['nullable', 'string', 'regex:/^\d{4}-?\d{3}[\dXx]$/'],
            'language' => [...$presence, 'nullable', Rule::in(LibraryBook::LANGUAGES)],
            'total_pages' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'book_size' => ['nullable', Rule::in(LibraryBook::BOOK_SIZES)],
            'cover_type' => ['nullable', Rule::in(LibraryBook::COVER_TYPES)],
            'cover_image_path' => ['nullable', 'string', 'max:500'],
            'table_of_contents_path' => ['nullable', 'string', 'max:500'],
            'summary' => ['nullable', 'string', 'max:20000'],
            'subject' => ['nullable', 'string', 'max:150'],
            'keywords' => ['nullable', 'array', 'max:50'],
            'keywords.*' => ['string', 'max:50'],
            'dewey_number' => [
                'nullable', 'string', 'max:20',
                function ($attribute, $value, $fail) {
                    if (! LibraryBook::isValidDewey($value)) {
                        $fail('Invalid Dewey number format. Example: 500 or 530.1');
                    }
                },
            ],
            'class_level' => ['nullable', 'string', 'max:100'],
            'age_group' => ['nullable', Rule::in(LibraryBook::AGE_GROUPS)],
            'series_name' => ['nullable', 'string', 'max:150'],
            'volume_number' => ['nullable', 'string', 'max:30'],
            'category_ids' => ['nullable', 'array'],
            'category_ids.*' => ['uuid', Rule::exists('library_categories', 'id')->where('tenant_id', $tenantId)],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['uuid', Rule::exists('library_tags', 'id')->where('tenant_id', $tenantId)],
            'tags' => ['nullable', 'array', 'max:50'],
            'tags.*' => ['string', 'max:100'],
            'categories' => ['nullable', 'array', 'max:20'],
            'categories.*' => ['string', 'max:500'],
        ];
    }

    private function normalizeBookInput(array $input, bool $partial = false): array
    {
        // ISBN normalization + counterpart derivation
        $raw10 = $input['isbn10'] ?? null;
        $raw13 = $input['isbn13'] ?? null;

        if ($raw10 !== null || $raw13 !== null) {
            $isbn10 = LibraryBook::normalizeIsbn($raw10);
            $isbn13 = LibraryBook::normalizeIsbn($raw13);

            if ($isbn10 && strlen($isbn10) === 13 && ! $isbn13) {
                $isbn13 = $isbn10;
                $isbn10 = null;
            }
            if ($isbn13 && strlen($isbn13) === 10 && ! $isbn10) {
                $isbn10 = $isbn13;
                $isbn13 = null;
            }

            if ($isbn10 && LibraryBook::isValidIsbn10($isbn10) && ! $isbn13) {
                $isbn13 = LibraryBook::isbn10To13($isbn10);
            }
            if ($isbn13 && LibraryBook::isValidIsbn13($isbn13) && ! $isbn10) {
                $isbn10 = LibraryBook::isbn13To10($isbn13);
            }

            $input['isbn10'] = $isbn10;
            $input['isbn13'] = $isbn13;
        }

        // Keywords: accept comma/semicolon separated string or array
        if (array_key_exists('keywords', $input)) {
            $keywords = $input['keywords'];
            if (is_string($keywords)) {
                $keywords = preg_split('/[,;]+/', $keywords);
            }
            if (is_array($keywords)) {
                $input['keywords'] = array_values(array_filter(array_map(function ($k) {
                    if (is_array($k)) {
                        return isset($k['name']) ? trim((string) $k['name']) : null;
                    }

                    return trim((string) $k);
                }, $keywords), fn ($k) => $k !== null && $k !== ''));
            }
        }

        // People fields
        foreach (['authors', 'editors', 'translators'] as $field) {
            if (array_key_exists($field, $input)) {
                $input[$field] = $this->normalizePeopleInput($input[$field]);
            }
        }

        // Tags names
        if (array_key_exists('tags', $input) && ! is_array($input['tags'])) {
            $input['tags'] = $this->splitList((string) ($input['tags'] ?? ''), '/[,;|]+/');
        }

        // Category names/paths (import only)
        if (array_key_exists('categories', $input) && ! is_array($input['categories'])) {
            $input['categories'] = $this->splitList((string) ($input['categories'] ?? ''), '/[;|]+/');
        }

        // Numeric coercion for form-data strings
        foreach (['publication_year', 'total_pages'] as $numeric) {
            if (isset($input[$numeric]) && is_string($input[$numeric]) && ctype_digit(trim($input[$numeric]))) {
                $input[$numeric] = (int) trim($input[$numeric]);
            }
        }

        // Enum normalization for case-insensitive inputs
        if (isset($input['language']) && is_string($input['language'])) {
            $input['language'] = strtolower(trim($input['language']));
        }
        if (isset($input['cover_type']) && is_string($input['cover_type'])) {
            $input['cover_type'] = strtolower(trim($input['cover_type']));
        }
        if (isset($input['age_group']) && is_string($input['age_group'])) {
            $input['age_group'] = strtolower(trim($input['age_group']));
        }
        if (isset($input['book_size']) && is_string($input['book_size'])) {
            $size = strtolower(trim($input['book_size']));
            $input['book_size'] = match ($size) {
                'a4' => 'A4',
                'a5' => 'A5',
                'custom' => 'Custom',
                default => trim($input['book_size']),
            };
        }

        return $input;
    }

    private function normalizePeopleInput($value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        if (is_string($value)) {
            $items = preg_split('/[;|\r\n]+/', $value);
            if ($items === false) {
                $items = [];
            }
            $items = array_values(array_filter(array_map('trim', $items), fn ($i) => $i !== ''));
            if (count($items) === 1 && str_contains($items[0], ',')) {
                $items = array_values(array_filter(array_map('trim', explode(',', $items[0])), fn ($i) => $i !== ''));
            }
            $value = $items;
        }

        if (! is_array($value)) {
            return [];
        }

        $people = [];
        foreach ($value as $item) {
            if (is_string($item) || is_numeric($item)) {
                $name = trim((string) $item);
                if ($name !== '') {
                    $people[] = ['name' => $name, 'name_bn' => null];
                }
            } elseif (is_array($item)) {
                $name = trim((string) ($item['name'] ?? ''));
                $nameBn = isset($item['name_bn']) ? trim((string) $item['name_bn']) : null;
                if ($name === '' && $nameBn) {
                    $name = $nameBn;
                }
                if ($name !== '') {
                    $people[] = ['name' => $name, 'name_bn' => $nameBn === '' ? null : $nameBn];
                }
            }
        }

        return $people;
    }

    private function normalizeImportRow(array $data): array
    {
        $mapped = [];
        foreach (self::IMPORT_COLUMNS as $column) {
            if (array_key_exists($column, $data)) {
                $mapped[$column] = $data[$column];
            }
        }

        // Some header aliases tolerance
        if (! isset($mapped['title_en']) && isset($data['title'])) {
            $mapped['title_en'] = $data['title'];
        }
        if (! isset($mapped['authors']) && isset($data['author'])) {
            $mapped['authors'] = $data['author'];
        }
        if (! isset($mapped['publisher_name']) && isset($data['publisher'])) {
            $mapped['publisher_name'] = $data['publisher'];
        }

        $normalized = $this->normalizeBookInput($mapped, true);

        // Language aliases
        if (isset($normalized['language']) && is_string($normalized['language'])) {
            $normalized['language'] = match ($normalized['language']) {
                'bangla', 'bengali', 'bn' => 'bn',
                'english', 'eng', 'en' => 'en',
                'arabic', 'ar' => 'ar',
                '' => null,
                default => $normalized['language'],
            };
        }

        if (isset($normalized['summary']) && $normalized['summary'] === '') {
            $normalized['summary'] = null;
        }

        // Tags split more liberally for import
        if (isset($normalized['tags']) && is_array($normalized['tags'])) {
            $tags = [];
            foreach ($normalized['tags'] as $tag) {
                foreach ($this->splitList((string) $tag, '/[,;|]+/') as $t) {
                    if (mb_strlen($t) <= 100) {
                        $tags[] = $t;
                    } else {
                        $tags[] = mb_substr($t, 0, 100);
                    }
                }
            }
            $normalized['tags'] = array_values(array_unique($tags));
        }

        // Categories split by ; or | (not > which denotes hierarchy)
        if (isset($normalized['categories']) && is_array($normalized['categories'])) {
            $categories = [];
            foreach ($normalized['categories'] as $category) {
                foreach ($this->splitList((string) $category, '/[;|]+/') as $c) {
                    $categories[] = trim($c);
                }
            }
            $normalized['categories'] = array_values(array_unique(array_filter($categories, fn ($c) => $c !== '')));
        }

        return $normalized;
    }

    /**
     * Split a delimiter separated value into trimmed non-empty strings.
     */
    private function splitList(string $value, string $pattern): array
    {
        if (trim($value) === '') {
            return [];
        }

        $parts = preg_split($pattern, $value);
        if ($parts === false) {
            return [];
        }

        return array_values(array_filter(array_map('trim', $parts), fn ($p) => $p !== ''));
    }

    private function createAuthorsFromImport(LibraryBook $book, array $row, string $tenantId): void
    {
        $order = 0;
        $map = [
            'author' => 'authors',
            'editor' => 'editors',
            'translator' => 'translators',
        ];

        foreach ($map as $role => $field) {
            foreach (($row[$field] ?? []) as $person) {
                $name = $person['name'] ?? $person['name_bn'] ?? null;
                if (! $name) {
                    continue;
                }
                LibraryBookAuthor::create([
                    'tenant_id' => $tenantId,
                    'book_id' => $book->id,
                    'name' => $name,
                    'name_bn' => $person['name_bn'] ?? null,
                    'role' => $role,
                    'display_order' => $order++,
                ]);
            }
        }
    }

    private function extractBookAttributes(array $validated): array
    {
        $attributes = [];
        foreach (self::BOOK_ATTRIBUTES as $key) {
            if (array_key_exists($key, $validated)) {
                if ($key === 'language' && $validated[$key] === null) {
                    continue;
                }
                $attributes[$key] = $validated[$key];
            }
        }

        return $attributes;
    }

    private function syncBookRelations(LibraryBook $book, array $validated, string $tenantId, string $userId): void
    {
        $roleMap = [
            'author' => 'authors',
            'editor' => 'editors',
            'translator' => 'translators',
        ];

        foreach ($roleMap as $role => $field) {
            if (! array_key_exists($field, $validated)) {
                continue;
            }

            $book->authors()->where('role', $role)->delete();
            $order = 0;
            foreach (($validated[$field] ?? []) as $person) {
                $name = $person['name'] ?? $person['name_bn'] ?? null;
                if (! $name) {
                    continue;
                }
                LibraryBookAuthor::create([
                    'tenant_id' => $tenantId,
                    'book_id' => $book->id,
                    'name' => $name,
                    'name_bn' => $person['name_bn'] ?? null,
                    'role' => $role,
                    'display_order' => $order++,
                ]);
            }
        }

        if (array_key_exists('category_ids', $validated)) {
            $book->categories()->sync($validated['category_ids'] ?? []);
        }

        if (array_key_exists('tag_ids', $validated) || array_key_exists('tags', $validated)) {
            $tagIds = $validated['tag_ids'] ?? [];

            if (! empty($validated['tags'])) {
                [$nameTagIds] = $this->resolveTagNames($tenantId, $userId, $validated['tags']);
                $tagIds = array_merge($tagIds, $nameTagIds);
            }

            $book->tags()->sync(array_values(array_unique($tagIds)));
        }
    }

    /**
     * Resolve "Main > Sub > Sub-sub" category paths, creating missing nodes.
     *
     * @return array{0: array<int, string>, 1: int}
     */
    private function resolveCategoryPaths(string $tenantId, string $userId, array $paths): array
    {
        $ids = [];
        $created = 0;

        foreach ($paths as $path) {
            $segments = array_values(array_filter(array_map('trim', explode('>', (string) $path)), fn ($s) => $s !== ''));
            if ($segments === []) {
                continue;
            }

            $parentId = null;
            foreach ($segments as $segment) {
                $existing = LibraryCategory::where('tenant_id', $tenantId)
                    ->when($parentId === null, fn ($q) => $q->whereNull('parent_id'), fn ($q) => $q->where('parent_id', $parentId))
                    ->whereRaw('LOWER(name_en) = ?', [mb_strtolower($segment)])
                    ->first();

                if (! $existing) {
                    $existing = LibraryCategory::create([
                        'tenant_id' => $tenantId,
                        'parent_id' => $parentId,
                        'name_en' => $segment,
                        'name_bn' => null,
                        'is_active' => true,
                        'created_by' => $userId,
                    ]);
                    $created++;
                }

                $parentId = $existing->id;
            }

            if ($parentId) {
                $ids[] = $parentId;
            }
        }

        return [array_values(array_unique($ids)), $created];
    }

    /**
     * Resolve tag names (case-insensitive) creating missing tags.
     *
     * @return array{0: array<int, string>, 1: int}
     */
    private function resolveTagNames(string $tenantId, string $userId, array $names): array
    {
        $ids = [];
        $created = 0;

        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }

            $tag = LibraryTag::where('tenant_id', $tenantId)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
                ->first();

            if (! $tag) {
                $tag = LibraryTag::create([
                    'tenant_id' => $tenantId,
                    'name' => $name,
                    'created_by' => $userId,
                ]);
                $created++;
            }

            $ids[] = $tag->id;
        }

        return [array_values(array_unique($ids)), $created];
    }

    private function analyzeIsbn(string $tenantId, string $raw): array
    {
        $normalized = LibraryBook::normalizeIsbn($raw);
        $isbn10 = null;
        $isbn13 = null;

        if ($normalized && strlen($normalized) === 10 && LibraryBook::isValidIsbn10($normalized)) {
            $isbn10 = $normalized;
            $isbn13 = LibraryBook::isbn10To13($normalized);
        } elseif ($normalized && strlen($normalized) === 13 && LibraryBook::isValidIsbn13($normalized)) {
            $isbn13 = $normalized;
            $isbn10 = LibraryBook::isbn13To10($normalized);
        }

        $valid = $isbn10 !== null || $isbn13 !== null;
        $duplicate = null;

        if ($valid) {
            $duplicate = $this->findDuplicateIsbn($tenantId, $isbn10, $isbn13);
        }

        return [
            'input' => $raw,
            'normalized' => $normalized,
            'valid_format' => $valid,
            'isbn_type' => $isbn10 ? 'isbn10' : ($isbn13 ? 'isbn13' : null),
            'isbn10' => $isbn10,
            'isbn13' => $isbn13,
            'duplicate' => $duplicate !== null,
            'duplicate_book' => $duplicate ? [
                'id' => $duplicate->id,
                'title' => $duplicate->displayTitle(),
                'isbn10' => $duplicate->isbn10,
                'isbn13' => $duplicate->isbn13,
            ] : null,
        ];
    }

    private function findDuplicateIsbn(string $tenantId, ?string $isbn10, ?string $isbn13, ?string $excludeId = null): ?LibraryBook
    {
        if (! $isbn10 && ! $isbn13) {
            return null;
        }

        return LibraryBook::where('tenant_id', $tenantId)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->where(function ($q) use ($isbn10, $isbn13) {
                if ($isbn10) {
                    $q->orWhere('isbn10', $isbn10);
                }
                if ($isbn13) {
                    $q->orWhere('isbn13', $isbn13);
                }
            })
            ->first();
    }

    private function mapGoogleLanguage(string $language): string
    {
        $language = strtolower(trim($language));

        return match (true) {
            $language === 'bn', $language === 'ben', str_starts_with($language, 'ben') => 'bn',
            $language === 'en', $language === 'eng', str_starts_with($language, 'eng') => 'en',
            $language === 'ar', $language === 'ara', str_starts_with($language, 'ara') => 'ar',
            default => 'other',
        };
    }

    private function storeLibraryUpload(Request $request, string $folder, string $prefix, string $message): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $file = $request->file('file');
        $extension = strtolower($file->getClientOriginalExtension());
        $filename = $prefix.'_'.time().'_'.str()->random(6).'.'.$extension;
        $path = $file->storeAs("library/{$tenant->id}/{$folder}", $filename, 'public');

        return response()->json([
            'status' => 'success',
            'message' => $message,
            'data' => [
                'path' => $path,
                'url' => Storage::disk('public')->url($path),
                'filename' => $filename,
            ],
        ], 201);
    }

    private function suggestShelves(string $tenantId, string $dewey): array
    {
        $shelves = LibraryShelf::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->withCount('copies')
            ->orderBy('section_name')
            ->orderBy('row_name')
            ->orderBy('shelf_name')
            ->get();

        $rangeMatches = $shelves->filter(fn (LibraryShelf $shelf) => $shelf->matchesDewey($dewey));

        $matches = $rangeMatches;
        if ($matches->isEmpty()) {
            $mainCode = substr($dewey, 0, 1).'00';
            $label = LibraryBook::DEWEY_CLASSES[$mainCode] ?? null;
            if ($label) {
                $keywords = collect(explode('&', $label))->map(fn ($p) => mb_strtolower(trim($p)))->filter();
                $matches = $shelves->filter(function (LibraryShelf $shelf) use ($keywords) {
                    $section = mb_strtolower($shelf->section_name);

                    return $keywords->contains(fn ($kw) => $kw !== '' && (str_contains($section, $kw) || str_contains($kw, $section)));
                });
            }
        }

        return $matches->take(5)->map(function (LibraryShelf $shelf) use ($rangeMatches) {
            $occupied = $shelf->copies_count ?? 0;

            return [
                'id' => $shelf->id,
                'section_name' => $shelf->section_name,
                'row_name' => $shelf->row_name,
                'shelf_name' => $shelf->shelf_name,
                'position' => $shelf->position,
                'location_code' => $shelf->location_code,
                'location_label' => $shelf->locationLabel(),
                'dewey_from' => $shelf->dewey_from,
                'dewey_to' => $shelf->dewey_to,
                'occupied' => $occupied,
                'capacity' => $shelf->capacity,
                'is_full' => $shelf->capacity !== null && $occupied >= $shelf->capacity,
                'match_type' => $rangeMatches->contains('id', $shelf->id) ? 'dewey_range' : 'section_name',
            ];
        })->values()->all();
    }

    private function loadBook(LibraryBook $book): LibraryBook
    {
        return $book->load([
            'authors:id,book_id,name,name_bn,role,display_order',
            'categories:id,name_bn,name_en',
            'tags:id,name,color',
        ]);
    }

    private function bookPayload(LibraryBook $book): array
    {
        $data = $book->toArray();
        $contributors = $book->relationLoaded('authors') ? $book->authors : $book->authors()->get();

        $data['authors'] = $contributors->where('role', 'author')->values()->values();
        $data['editors'] = $contributors->where('role', 'editor')->values()->values();
        $data['translators'] = $contributors->where('role', 'translator')->values()->values();
        $data['contributors'] = $contributors->values();
        $data['display_title'] = $book->displayTitle();
        $data['dewey_class_label'] = $book->deweyClassLabel();

        return $data;
    }

    private function copyBriefPayload($copy): array
    {
        $copy->loadMissing(['shelf', 'originalShelf']);

        return [
            'id' => $copy->id,
            'book_id' => $copy->book_id,
            'accession_number' => $copy->accession_number,
            'accession_date' => $copy->accession_date,
            'copy_number' => $copy->copy_number,
            'purchase_price' => $copy->purchase_price,
            'purchase_date' => $copy->purchase_date,
            'vendor_name' => $copy->vendor_name,
            'source' => $copy->source,
            'condition' => $copy->condition,
            'status' => $copy->status,
            'current_borrower_id' => $copy->current_borrower_id,
            'expected_return_date' => $copy->expected_return_date,
            'shelf_id' => $copy->shelf_id,
            'original_shelf_id' => $copy->original_shelf_id,
            'shelf' => $copy->shelf ? array_merge($copy->shelf->only([
                'id', 'section_name', 'row_name', 'shelf_name', 'position', 'location_code',
            ]), ['location_label' => $copy->shelf->locationLabel()]) : null,
            'original_shelf' => $copy->originalShelf ? array_merge($copy->originalShelf->only([
                'id', 'section_name', 'row_name', 'shelf_name', 'position', 'location_code',
            ]), ['location_label' => $copy->originalShelf->locationLabel()]) : null,
            'is_misplaced' => $copy->isMisplaced(),
            'notes' => $copy->notes,
            'barcode' => $copy->barcode,
            'barcode_format' => $copy->barcode_format,
            'qr_code' => $copy->qr_code,
        ];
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
