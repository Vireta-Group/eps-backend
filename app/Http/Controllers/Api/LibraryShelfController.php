<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibraryBookCopy;
use App\Models\LibraryShelf;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Library Management', description: 'Book catalog, copies, shelves, categories, tags, bulk import, barcode/QR labels, and scanner lookup.', weight: 110)]
class LibraryShelfController extends Controller
{
    public function indexShelves(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $shelves = LibraryShelf::where('tenant_id', $tenant->id)
            ->withCount('copies')
            ->when($request->query('section_name'), fn ($q, $s) => $q->where('section_name', 'ilike', "%{$s}%"))
            ->when($request->query('is_active') !== null, fn ($q) => $q->where('is_active', $request->boolean('is_active')))
            ->orderBy('section_name')
            ->orderBy('row_name')
            ->orderBy('shelf_name')
            ->orderBy('position')
            ->get()
            ->map(fn (LibraryShelf $shelf) => $this->shelfPayload($shelf));

        return response()->json([
            'status' => 'success',
            'data' => $shelves,
        ]);
    }

    public function storeShelf(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate($this->shelfRules());

        if (! LibraryBook::isValidDewey($validated['dewey_from'] ?? null) || ! LibraryBook::isValidDewey($validated['dewey_to'] ?? null)) {
            return $this->error('Dewey range must be a valid Dewey number (e.g. 500 or 530.1).', 422);
        }

        if (! empty($validated['dewey_from']) && ! empty($validated['dewey_to']) && (float) $validated['dewey_from'] > (float) $validated['dewey_to']) {
            return $this->error('Dewey range start cannot be greater than end.', 422);
        }

        $validated['location_code'] = $validated['location_code']
            ?? $this->buildLocationCode($validated);

        $shelf = LibraryShelf::create($validated + [
            'tenant_id' => $tenant->id,
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Shelf created.',
            'data' => $this->shelfPayload($shelf->loadCount('copies')),
        ], 201);
    }

    public function showShelf(Request $request, LibraryShelf $shelf): JsonResponse
    {
        $this->ensureTenant($request, $shelf->tenant_id);

        $shelf->load([
            'copies' => fn ($q) => $q->with(['book:id,title_bn,title_en', 'originalShelf:id,section_name,row_name,shelf_name,position'])
                ->orderBy('accession_number'),
        ])->loadCount('copies');

        $data = $this->shelfPayload($shelf);
        $data['copies'] = $shelf->copies->map(fn (LibraryBookCopy $copy) => [
            'id' => $copy->id,
            'accession_number' => $copy->accession_number,
            'copy_number' => $copy->copy_number,
            'status' => $copy->status,
            'condition' => $copy->condition,
            'book' => $copy->book,
            'is_misplaced' => $copy->isMisplaced(),
            'original_location' => $copy->originalShelf?->locationLabel(),
        ])->values();
        $data['misplaced_count'] = $shelf->copies->filter(fn ($c) => $c->isMisplaced())->count();

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function updateShelf(Request $request, LibraryShelf $shelf): JsonResponse
    {
        $this->ensureTenant($request, $shelf->tenant_id);

        $validated = $request->validate($this->shelfRules(true));

        $deweyFrom = array_key_exists('dewey_from', $validated) ? $validated['dewey_from'] : $shelf->dewey_from;
        $deweyTo = array_key_exists('dewey_to', $validated) ? $validated['dewey_to'] : $shelf->dewey_to;

        if (! LibraryBook::isValidDewey($deweyFrom) || ! LibraryBook::isValidDewey($deweyTo)) {
            return $this->error('Dewey range must be a valid Dewey number (e.g. 500 or 530.1).', 422);
        }

        if ($deweyFrom !== null && $deweyTo !== null && (float) $deweyFrom > (float) $deweyTo) {
            return $this->error('Dewey range start cannot be greater than end.', 422);
        }

        if (! array_key_exists('location_code', $validated) || $validated['location_code'] === null) {
            $locationChanged = collect(['section_name', 'row_name', 'shelf_name', 'position'])
                ->contains(fn ($field) => array_key_exists($field, $validated));

            if ($locationChanged) {
                $validated['location_code'] = $this->buildLocationCode(array_merge($shelf->only([
                    'section_name', 'row_name', 'shelf_name', 'position',
                ]), $validated));
            } else {
                $validated['location_code'] = $shelf->location_code;
            }
        }

        $shelf->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Shelf updated.',
            'data' => $this->shelfPayload($shelf->fresh()->loadCount('copies')),
        ]);
    }

    public function deleteShelf(Request $request, LibraryShelf $shelf): JsonResponse
    {
        $this->ensureTenant($request, $shelf->tenant_id);

        $shelf->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Shelf deleted. Copies previously assigned here are now unlocated.',
        ]);
    }

    /**
     * Dewey number অনুযায়ী Auto Shelf Suggestion.
     */
    public function suggestShelf(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'dewey_number' => ['required', 'string', 'max:20'],
        ]);

        $dewey = trim($validated['dewey_number']);

        if (! LibraryBook::isValidDewey($dewey)) {
            return $this->error('Invalid Dewey number format. Example: 500 or 530.1', 422);
        }

        $shelves = LibraryShelf::where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->withCount('copies')
            ->orderBy('section_name')
            ->orderBy('row_name')
            ->orderBy('shelf_name')
            ->get();

        $rangeMatches = $shelves->filter(fn (LibraryShelf $shelf) => $shelf->matchesDewey($dewey));

        $mainClassCode = substr($dewey, 0, 1).'00';
        $mainClassLabel = LibraryBook::DEWEY_CLASSES[$mainClassCode] ?? null;

        $sectionMatches = collect();
        if ($rangeMatches->isEmpty() && $mainClassLabel) {
            $keywords = collect(explode('&', $mainClassLabel))
                ->map(fn ($part) => mb_strtolower(trim($part)))
                ->filter()
                ->values();

            $sectionMatches = $shelves->filter(function (LibraryShelf $shelf) use ($keywords) {
                $section = mb_strtolower($shelf->section_name);

                return $keywords->contains(fn ($kw) => $section === $kw || str_contains($section, $kw) || str_contains($kw, $section));
            });
        }

        $matches = $rangeMatches->isNotEmpty()
            ? $rangeMatches->map(fn ($s) => ['match_type' => 'dewey_range'] + $this->shelfPayload($s))
            : $sectionMatches->map(fn ($s) => ['match_type' => 'section_name'] + $this->shelfPayload($s));

        return response()->json([
            'status' => 'success',
            'data' => [
                'dewey_number' => $dewey,
                'main_class' => [
                    'code' => $mainClassCode,
                    'label' => $mainClassLabel,
                ],
                'suggestions' => $matches->values(),
            ],
        ]);
    }

    /**
     * Location Label Print data.
     */
    public function shelfLabel(Request $request, LibraryShelf $shelf): JsonResponse
    {
        $this->ensureTenant($request, $shelf->tenant_id);

        $tenant = $request->user()->tenant;
        $shelf->loadCount('copies');
        $payload = $this->shelfPayload($shelf);

        return response()->json([
            'status' => 'success',
            'data' => [
                'label_type' => 'location',
                'school_name' => $tenant->name_en,
                'school_name_bn' => $tenant->name_bn,
                'school_logo_url' => $tenant->logo_url,
                'section_name' => $shelf->section_name,
                'row_name' => $shelf->row_name,
                'shelf_name' => $shelf->shelf_name,
                'position' => $shelf->position,
                'location_code' => $shelf->location_code,
                'location_label' => $shelf->locationLabel(),
                'qr_payload' => [
                    'type' => 'library_shelf',
                    'shelf_id' => $shelf->id,
                    'location_code' => $shelf->location_code,
                    'location_label' => $shelf->locationLabel(),
                ],
                'shelf' => $payload,
            ],
        ]);
    }

    public function deweyClasses(Request $request): JsonResponse
    {
        $request->validate([
            'number' => ['nullable', 'string', 'max:20'],
        ]);

        $classes = collect(LibraryBook::DEWEY_CLASSES)->map(fn ($label, $code) => [
            'code' => $code,
            'label' => $label,
        ])->values();

        $data = [
            'classes' => $classes,
            'sub_class_supported' => true,
            'sub_class_example' => '530.1',
            'sub_class_pattern' => 'NNN or NNN.NNNN',
        ];

        if ($request->query('number') !== null) {
            $number = trim((string) $request->query('number'));
            $valid = LibraryBook::isValidDewey($number);
            $mainCode = $valid ? substr($number, 0, 1).'00' : null;

            $data['validation'] = [
                'dewey_number' => $number,
                'is_valid' => $valid,
                'main_class_code' => $mainCode,
                'main_class_label' => $mainCode ? (LibraryBook::DEWEY_CLASSES[$mainCode] ?? null) : null,
                'sub_class' => $valid && str_contains($number, '.') ? substr($number, strpos($number, '.') + 1) : null,
            ];
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    private function shelfRules(bool $partial = false): array
    {
        $required = $partial ? ['sometimes', 'required'] : ['required'];

        return [
            'section_name' => [...$required, 'string', 'max:100'],
            'row_name' => [...$required, 'string', 'max:100'],
            'shelf_name' => [...$required, 'string', 'max:100'],
            'position' => ['nullable', 'string', 'max:50'],
            'location_code' => ['nullable', 'string', 'max:100'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'dewey_from' => ['nullable', 'string', 'max:20'],
            'dewey_to' => ['nullable', 'string', 'max:20'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    private function buildLocationCode(array $data): string
    {
        $parts = array_filter([
            $data['section_name'] ?? null,
            $data['row_name'] ?? null,
            $data['shelf_name'] ?? null,
            $data['position'] ?? null,
        ], fn ($p) => $p !== null && $p !== '');

        return strtoupper(implode('-', array_map(fn ($p) => preg_replace('/\s+/', '_', trim((string) $p)), $parts)));
    }

    private function shelfPayload(LibraryShelf $shelf): array
    {
        $data = $shelf->toArray();
        $occupied = $shelf->copies_count ?? $shelf->copies()->count();
        $capacity = $shelf->capacity;

        $data['occupied'] = $occupied;
        $data['available_capacity'] = $capacity !== null ? max(0, $capacity - $occupied) : null;
        $data['is_full'] = $capacity !== null && $occupied >= $capacity;
        $data['utilization_percent'] = $capacity ? round(($occupied / $capacity) * 100, 1) : null;
        $data['location_label'] = $shelf->locationLabel();

        return $data;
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
