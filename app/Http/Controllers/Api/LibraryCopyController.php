<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibraryBookCopy;
use App\Models\LibraryCopyHistory;
use App\Models\LibraryShelf;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Library Management', description: 'Book catalog, copies, shelves, categories, tags, bulk import, barcode/QR labels, and scanner lookup.', weight: 110)]
class LibraryCopyController extends Controller
{
    // ── Copies ───────────────────────────────────────────────────

    public function indexCopies(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureTenant($request, $book->tenant_id);

        $copies = LibraryBookCopy::where('tenant_id', $book->tenant_id)
            ->where('book_id', $book->id)
            ->with(['shelf', 'originalShelf'])
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('condition'), fn ($q, $c) => $q->where('condition', $c))
            ->when($request->query('source'), fn ($q, $s) => $q->where('source', $s))
            ->when($request->query('shelf_id'), fn ($q, $id) => $q->where('shelf_id', $id))
            ->when($request->query('search'), function ($q, $search) {
                $like = "%{$search}%";
                $q->where(function ($w) use ($like) {
                    $w->where('accession_number', 'ilike', $like)
                        ->orWhere('barcode', 'ilike', $like)
                        ->orWhere('vendor_name', 'ilike', $like)
                        ->orWhere('notes', 'ilike', $like);
                });
            })
            ->orderBy('copy_number')
            ->orderBy('accession_number')
            ->get()
            ->map(fn (LibraryBookCopy $copy) => $this->copyPayload($copy));

        return response()->json([
            'status' => 'success',
            'data' => [
                'book' => [
                    'id' => $book->id,
                    'title_bn' => $book->title_bn,
                    'title_en' => $book->title_en,
                    'display_title' => $book->displayTitle(),
                    'isbn10' => $book->isbn10,
                    'isbn13' => $book->isbn13,
                ],
                'summary' => $book->copySummary(),
                'copies' => $copies,
            ],
        ]);
    }

    public function storeCopy(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureTenant($request, $book->tenant_id);

        $tenant = $request->user()->tenant;
        $validated = $request->validate($this->copyRules($tenant->id));

        $accession = $validated['accession_number'] ?? null;
        if ($accession) {
            $exists = LibraryBookCopy::where('tenant_id', $tenant->id)->where('accession_number', $accession)->exists();
            if ($exists) {
                return $this->error('A copy with this accession number already exists.', 422);
            }
        }

        $format = $validated['barcode_format'] ?? 'CODE128';
        $manualBarcode = $validated['barcode'] ?? null;

        if ($manualBarcode) {
            if (! LibraryBookCopy::isValidBarcodeForFormat($manualBarcode, $format)) {
                return $this->error($this->barcodeFormatError($format), 422);
            }
            if (LibraryBookCopy::where('tenant_id', $tenant->id)->where('barcode', $manualBarcode)->exists()) {
                return $this->error('A copy with this barcode already exists.', 422);
            }
        }

        $status = $validated['status'] ?? LibraryBookCopy::STATUS_AVAILABLE;
        $shelfId = $validated['shelf_id'] ?? null;

        $copy = DB::transaction(function () use ($request, $tenant, $book, $validated, $accession, $format, $manualBarcode, $status, $shelfId) {
            $accessionNumber = $accession ?: $this->generateAccessionNumber($tenant->id);
            $barcode = $manualBarcode ?: LibraryBookCopy::generateBarcodeValue($tenant->id, $format, $accessionNumber);
            $copyNumber = $validated['copy_number']
                ?? (((int) LibraryBookCopy::where('book_id', $book->id)->max('copy_number')) + 1);

            $copy = LibraryBookCopy::create([
                'tenant_id' => $tenant->id,
                'book_id' => $book->id,
                'accession_number' => $accessionNumber,
                'accession_date' => $validated['accession_date'] ?? now()->toDateString(),
                'copy_number' => $copyNumber,
                'purchase_price' => $validated['purchase_price'] ?? null,
                'purchase_date' => $validated['purchase_date'] ?? null,
                'vendor_name' => $validated['vendor_name'] ?? null,
                'source' => $validated['source'] ?? 'purchased',
                'condition' => $validated['condition'] ?? 'new',
                'status' => $status,
                'current_borrower_id' => $status === LibraryBookCopy::STATUS_BORROWED ? ($validated['current_borrower_id'] ?? null) : null,
                'expected_return_date' => $status === LibraryBookCopy::STATUS_BORROWED ? ($validated['expected_return_date'] ?? null) : null,
                'shelf_id' => $shelfId,
                'original_shelf_id' => $validated['original_shelf_id'] ?? $shelfId,
                'notes' => $validated['notes'] ?? null,
                'barcode' => $barcode,
                'barcode_format' => $format,
                'qr_code' => LibraryBookCopy::generateQrToken($tenant->id),
                'created_by' => $request->user()->id,
            ]);

            LibraryCopyHistory::create([
                'tenant_id' => $tenant->id,
                'copy_id' => $copy->id,
                'action' => LibraryCopyHistory::ACTION_CREATED,
                'to_status' => $copy->status,
                'to_shelf_id' => $copy->shelf_id,
                'notes' => 'Copy added to library.',
                'created_by' => $request->user()->id,
            ]);

            return $copy;
        });

        $fresh = $copy->fresh();

        return response()->json([
            'status' => 'success',
            'message' => 'Copy created.',
            'data' => array_merge($this->copyPayload($fresh), [
                'capacity_warning' => $this->capacityWarning($fresh->shelf_id),
            ]),
        ], 201);
    }

    public function showCopy(Request $request, LibraryBookCopy $copy): JsonResponse
    {
        $this->ensureTenant($request, $copy->tenant_id);

        $data = $this->copyPayload($copy, true);

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function updateCopy(Request $request, LibraryBookCopy $copy): JsonResponse
    {
        $this->ensureTenant($request, $copy->tenant_id);

        $validated = $request->validate($this->copyRules($copy->tenant_id, true));

        if (array_key_exists('accession_number', $validated)) {
            $exists = LibraryBookCopy::where('tenant_id', $copy->tenant_id)
                ->where('accession_number', $validated['accession_number'])
                ->where('id', '!=', $copy->id)
                ->exists();
            if ($exists) {
                return $this->error('A copy with this accession number already exists.', 422);
            }
        }

        // Barcode resolution (manual or auto regenerate when format changed)
        $updates = $validated;
        if (array_key_exists('barcode', $validated) || array_key_exists('barcode_format', $validated)) {
            $format = $validated['barcode_format'] ?? $copy->barcode_format;
            $barcode = array_key_exists('barcode', $validated) ? $validated['barcode'] : null;

            if ($barcode === null) {
                $barcode = LibraryBookCopy::generateBarcodeValue($copy->tenant_id, $format, $validated['accession_number'] ?? $copy->accession_number);
            } else {
                if (! LibraryBookCopy::isValidBarcodeForFormat($barcode, $format)) {
                    return $this->error($this->barcodeFormatError($format), 422);
                }
                $exists = LibraryBookCopy::where('tenant_id', $copy->tenant_id)
                    ->where('barcode', $barcode)
                    ->where('id', '!=', $copy->id)
                    ->exists();
                if ($exists) {
                    return $this->error('A copy with this barcode already exists.', 422);
                }
            }

            $updates['barcode'] = $barcode;
            $updates['barcode_format'] = $format;
        }

        // Status & borrower normalization
        $newStatus = $validated['status'] ?? $copy->status;
        if (array_key_exists('status', $validated) && $newStatus !== LibraryBookCopy::STATUS_BORROWED) {
            $updates['current_borrower_id'] = null;
            $updates['expected_return_date'] = null;
        }

        // Location: keep original shelf for "return to original / misplaced" tracking
        $newShelfId = array_key_exists('shelf_id', $validated) ? $validated['shelf_id'] : $copy->shelf_id;
        if (! array_key_exists('original_shelf_id', $validated) && $copy->original_shelf_id === null && $newShelfId !== null) {
            $updates['original_shelf_id'] = $newShelfId;
        }

        DB::transaction(function () use ($request, $copy, $updates, $validated, $newShelfId) {
            $fromStatus = $copy->status;
            $fromShelfId = $copy->shelf_id;

            $copy->update($updates);

            if (array_key_exists('status', $validated) && $fromStatus !== $copy->status) {
                LibraryCopyHistory::create([
                    'tenant_id' => $copy->tenant_id,
                    'copy_id' => $copy->id,
                    'action' => LibraryCopyHistory::ACTION_STATUS_CHANGE,
                    'from_status' => $fromStatus,
                    'to_status' => $copy->status,
                    'notes' => $request->input('notes'),
                    'created_by' => $request->user()->id,
                ]);
            }

            if ($fromShelfId !== $newShelfId) {
                LibraryCopyHistory::create([
                    'tenant_id' => $copy->tenant_id,
                    'copy_id' => $copy->id,
                    'action' => LibraryCopyHistory::ACTION_LOCATION_CHANGE,
                    'from_shelf_id' => $fromShelfId,
                    'to_shelf_id' => $newShelfId,
                    'notes' => $request->input('notes'),
                    'created_by' => $request->user()->id,
                ]);
            }
        });

        $fresh = $copy->fresh();

        return response()->json([
            'status' => 'success',
            'message' => 'Copy updated.',
            'data' => array_merge($this->copyPayload($fresh), [
                'capacity_warning' => $this->capacityWarning($fresh->shelf_id),
            ]),
        ]);
    }

    public function deleteCopy(Request $request, LibraryBookCopy $copy): JsonResponse
    {
        $this->ensureTenant($request, $copy->tenant_id);

        if (in_array($copy->status, [LibraryBookCopy::STATUS_BORROWED, LibraryBookCopy::STATUS_RESERVED], true)) {
            return $this->error('Cannot delete a borrowed or reserved copy. Return or release it first.', 422);
        }

        $copy->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Copy deleted.',
        ]);
    }

    public function copySummary(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureTenant($request, $book->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => [
                'book_id' => $book->id,
                'display_title' => $book->displayTitle(),
                'summary' => $book->copySummary(),
            ],
        ]);
    }

    public function copyHistory(Request $request, LibraryBookCopy $copy): JsonResponse
    {
        $this->ensureTenant($request, $copy->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => [
                'copy_id' => $copy->id,
                'accession_number' => $copy->accession_number,
                'history' => $this->historyPayload($copy),
            ],
        ]);
    }

    public function misplacedCopies(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $copies = LibraryBookCopy::where('tenant_id', $tenant->id)
            ->whereNotNull('shelf_id')
            ->whereNotNull('original_shelf_id')
            ->whereColumn('shelf_id', '!=', 'original_shelf_id')
            ->with(['book:id,title_bn,title_en', 'shelf', 'originalShelf'])
            ->orderBy('accession_number')
            ->paginate(min(max($request->integer('per_page', 25), 1), 100));

        $copies->getCollection()->transform(function (LibraryBookCopy $copy) {
            return [
                'copy' => $this->copyPayload($copy),
                'original_location' => $copy->originalShelf ? [
                    'id' => $copy->originalShelf->id,
                    'location_label' => $copy->originalShelf->locationLabel(),
                    'location_code' => $copy->originalShelf->location_code,
                ] : null,
                'current_location' => $copy->shelf ? [
                    'id' => $copy->shelf->id,
                    'location_label' => $copy->shelf->locationLabel(),
                    'location_code' => $copy->shelf->location_code,
                ] : null,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $copies,
        ]);
    }

    // ── Barcode, QR Code, Labels, Scanner ────────────────────────

    public function regenerateBarcode(Request $request, LibraryBookCopy $copy): JsonResponse
    {
        $this->ensureTenant($request, $copy->tenant_id);

        $validated = $request->validate([
            'barcode_format' => ['nullable', Rule::in(LibraryBookCopy::BARCODE_FORMATS)],
        ]);

        $format = $validated['barcode_format'] ?? $copy->barcode_format;
        $barcode = LibraryBookCopy::generateBarcodeValue($copy->tenant_id, $format, $copy->accession_number);

        $copy->update([
            'barcode' => $barcode,
            'barcode_format' => $format,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Barcode generated.',
            'data' => [
                'copy_id' => $copy->id,
                'accession_number' => $copy->accession_number,
                'barcode' => $barcode,
                'barcode_format' => $format,
            ],
        ]);
    }

    public function copyLabel(Request $request, LibraryBookCopy $copy): JsonResponse
    {
        $this->ensureTenant($request, $copy->tenant_id);

        $validated = $request->validate($this->labelRules());
        $size = $this->resolveLabelSize($validated);

        return response()->json([
            'status' => 'success',
            'data' => $this->labelData($request->user()->tenant, $copy, $size),
        ]);
    }

    public function copyQr(Request $request, LibraryBookCopy $copy): JsonResponse
    {
        $this->ensureTenant($request, $copy->tenant_id);

        $payload = $copy->qrPayload();

        return response()->json([
            'status' => 'success',
            'data' => [
                'copy_id' => $copy->id,
                'qr_code' => $copy->qr_code,
                'payload' => $payload,
                'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'scan_endpoint' => '/api/library/scan',
            ],
        ]);
    }

    public function bulkLabels(Request $request): JsonResponse
    {
        $validated = $request->validate(array_merge($this->labelRules(), [
            'copy_ids' => ['nullable', 'array'],
            'copy_ids.*' => ['uuid'],
            'book_ids' => ['nullable', 'array'],
            'book_ids.*' => ['uuid'],
        ]));

        $copyIds = $validated['copy_ids'] ?? [];
        $bookIds = $validated['book_ids'] ?? [];

        if ($copyIds === [] && $bookIds === []) {
            return $this->error('Provide copy_ids or book_ids for bulk label print.', 422);
        }

        $tenant = $request->user()->tenant;
        $size = $this->resolveLabelSize($validated);

        $copies = LibraryBookCopy::where('tenant_id', $tenant->id)
            ->where(function ($q) use ($copyIds, $bookIds) {
                if ($copyIds !== []) {
                    $q->whereIn('id', $copyIds);
                }
                if ($bookIds !== []) {
                    $q->orWhereIn('book_id', $bookIds);
                }
            })
            ->with(['book.authors', 'shelf'])
            ->orderBy('accession_number')
            ->limit(500)
            ->get();

        if ($copies->isEmpty()) {
            return $this->error('No copies found for the given selection.', 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'print_type' => 'bulk',
                'size' => $size,
                'count' => $copies->count(),
                'labels' => $copies->map(fn (LibraryBookCopy $copy) => $this->labelData($tenant, $copy, $size))->values(),
            ],
        ]);
    }

    /**
     * Scanner lookup (USB / Bluetooth / Mobile camera all send scanned code text here).
     * Accepts barcode, accession number, QR token, QR JSON payload, copy UUID.
     */
    public function scanLookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:4000'],
        ]);

        $tenant = $request->user()->tenant;
        $raw = trim($validated['code']);
        $candidates = [$raw];
        $sourceHints = [];

        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            foreach (['qr_code', 'copy_id', 'barcode', 'accession_number'] as $key) {
                if (! empty($decoded[$key]) && is_string($decoded[$key])) {
                    $candidates[] = trim($decoded[$key]);
                    $sourceHints[$key] = trim($decoded[$key]);
                }
            }
        }

        if (preg_match('/LIBQ-[A-Z0-9]+-[A-F0-9]+/i', $raw, $m)) {
            $candidates[] = strtoupper($m[0]);
        }

        $candidates = array_values(array_unique(array_filter($candidates, fn ($c) => $c !== '')));

        $copy = LibraryBookCopy::where('tenant_id', $tenant->id)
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
            ->with(['book.authors', 'book.categories:id,name_bn,name_en', 'book.tags:id,name,color', 'shelf', 'originalShelf'])
            ->first();

        if (! $copy) {
            return $this->error('No book copy found for this scanned code.', 404);
        }

        $identifiedAs = 'code';
        if ($copy->qr_code && in_array($copy->qr_code, $candidates, true)) {
            $identifiedAs = 'qr_code';
        } elseif ($copy->barcode && in_array($copy->barcode, $candidates, true)) {
            $identifiedAs = 'barcode';
        } elseif ($copy->accession_number && in_array($copy->accession_number, $candidates, true)) {
            $identifiedAs = 'accession_number';
        } elseif (in_array($copy->id, $candidates, true)) {
            $identifiedAs = 'copy_id';
        } elseif (isset($sourceHints['qr_code']) && $sourceHints['qr_code'] === $copy->qr_code) {
            $identifiedAs = 'qr_code';
        } elseif (isset($sourceHints['copy_id']) && $sourceHints['copy_id'] === $copy->id) {
            $identifiedAs = 'copy_id';
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'match_type' => 'book_copy',
                'identified_as' => $identifiedAs,
                'copy' => $this->copyPayload($copy),
                'book' => $this->bookBrief($copy->book),
                'borrower' => $copy->current_borrower_id ? [
                    'member_id' => $copy->current_borrower_id,
                    'expected_return_date' => $copy->expected_return_date,
                ] : null,
            ],
        ]);
    }

    // ── Internal helpers ─────────────────────────────────────────

    private function copyRules(string $tenantId, bool $partial = false): array
    {
        $presence = $partial ? ['sometimes'] : [];

        return [
            'accession_number' => $partial ? ['sometimes', 'required', 'string', 'max:60'] : ['nullable', 'string', 'max:60'],
            'accession_date' => [...$presence, 'nullable', 'date'],
            'copy_number' => [...$presence, 'nullable', 'integer', 'min:1'],
            'purchase_price' => [...$presence, 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'purchase_date' => [...$presence, 'nullable', 'date'],
            'vendor_name' => [...$presence, 'nullable', 'string', 'max:150'],
            'source' => [...$presence, 'nullable', Rule::in(LibraryBookCopy::SOURCES)],
            'condition' => [...$presence, 'nullable', Rule::in(LibraryBookCopy::CONDITIONS)],
            'status' => [...$presence, 'nullable', Rule::in(LibraryBookCopy::STATUSES)],
            'current_borrower_id' => [...$presence, 'nullable', 'uuid'],
            'expected_return_date' => [...$presence, 'nullable', 'date'],
            'shelf_id' => [...$presence, 'nullable', 'uuid', Rule::exists('library_shelves', 'id')->where('tenant_id', $tenantId)],
            'original_shelf_id' => [...$presence, 'nullable', 'uuid', Rule::exists('library_shelves', 'id')->where('tenant_id', $tenantId)],
            'notes' => [...$presence, 'nullable', 'string', 'max:2000'],
            'barcode' => [...$presence, 'nullable', 'string', 'max:60'],
            'barcode_format' => [...$presence, 'nullable', Rule::in(LibraryBookCopy::BARCODE_FORMATS)],
        ];
    }

    private function labelRules(): array
    {
        return [
            'size' => ['nullable', Rule::in(['40x20', '50x25', 'custom'])],
            'width_mm' => ['nullable', 'required_if:size,custom', 'numeric', 'min:20', 'max:300'],
            'height_mm' => ['nullable', 'required_if:size,custom', 'numeric', 'min:10', 'max:300'],
        ];
    }

    private function resolveLabelSize(array $validated): array
    {
        $size = $validated['size'] ?? '40x20';

        if ($size === 'custom') {
            return [
                'name' => 'custom',
                'width_mm' => (float) $validated['width_mm'],
                'height_mm' => (float) $validated['height_mm'],
            ];
        }

        $dims = LibraryBookCopy::LABEL_SIZES[$size];

        return [
            'name' => $size,
            'width_mm' => (float) $dims['width_mm'],
            'height_mm' => (float) $dims['height_mm'],
        ];
    }

    private function labelData($tenant, LibraryBookCopy $copy, array $size): array
    {
        $copy->loadMissing(['book.authors', 'shelf']);

        return [
            'label_type' => 'copy',
            'copy_id' => $copy->id,
            'book_id' => $copy->book_id,
            'school_name' => $tenant->name_en,
            'school_name_bn' => $tenant->name_bn,
            'school_logo_url' => $tenant->logo_url,
            'book_title_short' => $copy->book->shortTitle(40),
            'book_title_bn' => $copy->book->title_bn,
            'book_title_en' => $copy->book->title_en,
            'accession_number' => $copy->accession_number,
            'barcode' => $copy->barcode,
            'barcode_format' => $copy->barcode_format,
            'qr_code' => $copy->qr_code,
            'qr_payload' => $copy->qrPayload(),
            'shelf_location' => $copy->shelf?->locationLabel(),
            'size' => $size,
            'width_mm' => $size['width_mm'],
            'height_mm' => $size['height_mm'],
            'label_lines' => [
                $tenant->name_en,
                $copy->book->shortTitle(40),
                $copy->accession_number,
            ],
        ];
    }

    private function copyPayload(LibraryBookCopy $copy, bool $withHistory = false): array
    {
        $copy->loadMissing(['book.authors', 'book.categories:id,name_bn,name_en', 'shelf', 'originalShelf']);

        $data = $copy->toArray();
        $data['is_misplaced'] = $copy->isMisplaced();
        $data['shelf_location'] = $copy->shelf?->locationLabel();
        $data['original_shelf_location'] = $copy->originalShelf?->locationLabel();
        $data['qr_payload'] = $copy->qrPayload();

        if ($copy->relationLoaded('shelf') && $copy->shelf) {
            $data['shelf']['location_label'] = $copy->shelf->locationLabel();
        }
        if ($copy->relationLoaded('originalShelf') && $copy->originalShelf) {
            $data['original_shelf']['location_label'] = $copy->originalShelf->locationLabel();
        }

        if ($withHistory) {
            $data['history'] = $this->historyPayload($copy);
        }

        return $data;
    }

    private function historyPayload(LibraryBookCopy $copy): array
    {
        $shelves = LibraryShelf::where('tenant_id', $copy->tenant_id)
            ->get()
            ->keyBy('id');

        return $copy->histories()
            ->get()
            ->map(function (LibraryCopyHistory $history) use ($shelves) {
                $fromShelf = $history->from_shelf_id ? $shelves->get($history->from_shelf_id) : null;
                $toShelf = $history->to_shelf_id ? $shelves->get($history->to_shelf_id) : null;

                return array_merge($history->toArray(), [
                    'from_shelf_location' => $fromShelf?->locationLabel(),
                    'to_shelf_location' => $toShelf?->locationLabel(),
                ]);
            })
            ->values()
            ->all();
    }

    private function bookBrief(LibraryBook $book): array
    {
        $book->loadMissing(['authors:id,book_id,name,name_bn,role,display_order', 'categories:id,name_bn,name_en', 'tags:id,name,color']);

        $contributors = $book->authors;

        return [
            'id' => $book->id,
            'title_bn' => $book->title_bn,
            'title_en' => $book->title_en,
            'display_title' => $book->displayTitle(),
            'subtitle' => $book->subtitle,
            'authors' => $contributors->where('role', 'author')->values()->values(),
            'editors' => $contributors->where('role', 'editor')->values()->values(),
            'translators' => $contributors->where('role', 'translator')->values()->values(),
            'publisher_name' => $book->publisher_name,
            'publication_year' => $book->publication_year,
            'isbn10' => $book->isbn10,
            'isbn13' => $book->isbn13,
            'dewey_number' => $book->dewey_number,
            'dewey_class_label' => $book->deweyClassLabel(),
            'language' => $book->language,
            'cover_image_path' => $book->cover_image_path,
            'categories' => $book->categories,
            'tags' => $book->tags,
        ];
    }

    private function generateAccessionNumber(string $tenantId): string
    {
        $prefix = 'ACC-'.now()->format('Y').'-';
        $last = LibraryBookCopy::where('tenant_id', $tenantId)
            ->where('accession_number', 'like', $prefix.'%')
            ->orderByDesc('accession_number')
            ->value('accession_number');

        $next = 1;
        if ($last && str_starts_with($last, $prefix)) {
            $next = ((int) substr($last, strlen($prefix))) + 1;
        }

        do {
            $candidate = $prefix.str_pad((string) $next, 5, '0', STR_PAD_LEFT);
            $next++;
        } while (LibraryBookCopy::where('tenant_id', $tenantId)->where('accession_number', $candidate)->exists());

        return $candidate;
    }

    private function barcodeFormatError(string $format): string
    {
        return match ($format) {
            'EAN13' => 'EAN-13 barcode must be 13 digits with a valid checksum.',
            'CODE39' => 'Code 39 barcode allows only A-Z, 0-9 and - . space $ / + % (max 48 chars).',
            default => 'Code 128 barcode must be printable ASCII (max 60 chars).',
        };
    }

    private function capacityWarning(?string $shelfId): ?string
    {
        if (! $shelfId) {
            return null;
        }

        $shelf = LibraryShelf::find($shelfId);
        if (! $shelf || $shelf->capacity === null) {
            return null;
        }

        $occupied = LibraryBookCopy::where('shelf_id', $shelf->id)->count();
        if ($occupied > $shelf->capacity) {
            return "Shelf is over capacity ({$occupied}/{$shelf->capacity}).";
        }
        if ($occupied === $shelf->capacity) {
            return "Shelf capacity reached ({$occupied}/{$shelf->capacity}).";
        }

        return null;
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
