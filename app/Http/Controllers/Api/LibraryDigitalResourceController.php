<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryCategory;
use App\Models\LibraryDigitalResource;
use App\Models\LibraryReadingBookmark;
use App\Models\LibraryReadingProgress;
use App\Models\LibraryReadingSession;
use App\Models\SchoolClass;
use App\Services\Library\LibraryDigitalService;
use App\Services\Library\LibraryMemberService;
use App\Services\Library\LibraryVirusScanService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 111)]
class LibraryDigitalResourceController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryDigitalService $digital,
        protected LibraryMemberService $members,
        protected LibraryVirusScanService $scanner
    ) {}

    private const EXTENSIONS_BY_TYPE = [
        'pdf' => ['pdf'],
        'epub' => ['epub'],
        'mobi' => ['mobi'],
        'docx' => ['docx'],
        'ppt' => ['ppt', 'pptx'],
        'mp4' => ['mp4'],
        'mp3' => ['mp3'],
        'image' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
        'link' => [],
    ];

    // ── Digital Resource Catalog ────────────────────────────────

    public function indexResources(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $settings = $this->digital->settings($tenant->id);

        $query = $this->catalogQuery($request, $tenant->id);

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->paginate($perPage);

        $paginator->getCollection()->transform(fn ($resource) => $this->presentResource($resource, $settings));

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function popularResources(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $settings = $this->digital->settings($tenant->id);

        $resources = $this->catalogQuery($request, $tenant->id)
            ->orderByDesc('total_borrowings_count')
            ->orderByDesc('total_reading_seconds')
            ->orderByDesc('created_at')
            ->limit(min(50, max(1, (int) $request->query('limit', 10))))
            ->get()
            ->map(fn ($resource) => $this->presentResource($resource, $settings))
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => $resources,
        ]);
    }

    private function catalogQuery(Request $request, string $tenantId)
    {
        $settings = $this->digital->settings($tenantId);
        $newDays = (int) config('library.new_addition_days', 30);

        $query = LibraryDigitalResource::where('tenant_id', $tenantId)
            ->with('category:id,name_bn,name_en')
            ->withCount([
                'borrowings as active_borrowings_count' => fn ($q) => $q->where('status', 'active')->where('due_at', '>', now()),
                'borrowings as total_borrowings_count',
                'reservations as waiting_reservations_count' => fn ($q) => $q->where('status', 'waiting'),
                'reservations as available_reservations_count' => fn ($q) => $q->where('status', 'available')
                    ->where(fn ($q2) => $q2->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            ])
            ->withSum('readingProgress as total_reading_seconds', 'total_reading_seconds');

        if ($search = $request->query('search')) {
            $like = "%{$search}%";
            $query->where(function ($q) use ($like) {
                $q->where('title', 'ilike', $like)
                    ->orWhere('title_bn', 'ilike', $like)
                    ->orWhere('author', 'ilike', $like)
                    ->orWhere('subject', 'ilike', $like);
            });
        }

        if ($categoryId = $request->query('category_id')) {
            $category = LibraryCategory::where('tenant_id', $tenantId)->find($categoryId);
            if ($category) {
                $categoryIds = $category->descendantsAndSelfIds();
                $query->whereIn('category_id', $categoryIds);
            } else {
                $query->where('category_id', $categoryId);
            }
        }

        foreach (['file_type', 'source', 'license_type', 'access_level', 'class_level'] as $filter) {
            if ($value = $request->query($filter)) {
                $query->where($filter, $value);
            }
        }

        if ($request->query('is_active') !== null) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->boolean('new_only')) {
            $query->where('created_at', '>=', now()->subDays($newDays));
        }

        if ($request->query('popular') !== null && $request->boolean('popular')) {
            $query->orderByDesc('total_borrowings_count')->orderByDesc('total_reading_seconds');
        }

        $sort = (string) $request->query('sort', 'newest');
        if ($sort === 'title') {
            $query->orderBy('title');
        } elseif ($sort === 'popular') {
            $query->orderByDesc('total_borrowings_count')->orderByDesc('total_reading_seconds');
        } elseif ($sort === 'oldest') {
            $query->orderBy('created_at');
        } else {
            $query->orderByDesc('created_at');
        }

        return $query;
    }

    private function presentResource(LibraryDigitalResource $resource, $settings): array
    {
        $data = $resource->toArray();
        $maxAccess = $resource->effectiveMaxSimultaneousAccess($settings);
        $active = (int) ($resource->active_borrowings_count ?? 0);
        $reserved = (int) ($resource->available_reservations_count ?? 0);

        $data['is_new'] = $resource->isNewAddition((int) config('library.new_addition_days', 30));
        $data['effective_max_simultaneous_access'] = $maxAccess;
        $data['available_seats'] = max(0, $maxAccess - $active - $reserved);
        $data['available_seats_count'] = $data['available_seats'];
        $data['waiting_reservations_count'] = (int) ($resource->waiting_reservations_count ?? 0);
        $data['total_borrowings_count'] = (int) ($resource->total_borrowings_count ?? 0);
        $data['total_reading_seconds'] = (int) ($resource->total_reading_seconds ?? 0);
        $data['stream_url'] = $resource->isExternalLink()
            ? null
            : url("/api/library/digital-resources/{$resource->id}/stream");

        return $data;
    }

    // ── Resource CRUD / Upload ──────────────────────────────────

    public function storeResource(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $settings = $this->digital->settings($tenant->id);

        $validated = $request->validate($this->resourceRules($settings, true));

        $categoryError = $this->validateCategoryAndClasses($tenant->id, $validated);
        if ($categoryError) {
            return $categoryError;
        }

        $fileType = $validated['file_type'];

        if ($fileType === 'link') {
            if (empty($validated['external_url'])) {
                return $this->libraryError('External URL is required for a link resource.', 422);
            }

            $resource = LibraryDigitalResource::create($this->resourceAttributes($validated, $request) + [
                'tenant_id' => $tenant->id,
                'file_path' => null,
                'file_name' => null,
                'mime_type' => null,
                'file_size_bytes' => null,
                'upload_date' => now(),
                'virus_scan_status' => LibraryDigitalResource::SCAN_SKIPPED,
                'virus_scanned_at' => now(),
                'virus_scan_details' => 'External link resource (no file to scan).',
                'storage_disk' => null,
                'class_ids' => $this->normalizeClassIds($validated),
                'created_by' => $request->user()->id,
            ]);
        } else {
            if (! $request->hasFile('file')) {
                return $this->libraryError('A file is required for this resource type.', 422);
            }

            $upload = $request->file('file');
            $extError = $this->validateUploadExtension($upload, $fileType);
            if ($extError) {
                return $extError;
            }

            $scan = $this->scanner->scan($upload, (bool) $settings->virus_scan_enabled);
            if ($scan['status'] === LibraryDigitalResource::SCAN_INFECTED) {
                return $this->libraryError('Virus scan detected a threat: '.$scan['details'], 422);
            }
            if ($scan['status'] === LibraryDigitalResource::SCAN_FAILED) {
                return $this->libraryError('Virus scan failed: '.$scan['details'], 422);
            }

            $disk = config('library.storage_disk', 'local');
            $extension = strtolower($upload->getClientOriginalExtension());
            $filename = Str::uuid()->toString().'.'.$extension;
            $path = $upload->storeAs("library/{$tenant->id}/digital", $filename, $disk);

            if (! $path) {
                return $this->libraryError('Unable to store the uploaded file.', 500);
            }

            $resource = LibraryDigitalResource::create($this->resourceAttributes($validated, $request) + [
                'tenant_id' => $tenant->id,
                'file_path' => $path,
                'file_name' => Str::limit($upload->getClientOriginalName(), 255, ''),
                'mime_type' => $upload->getMimeType(),
                'file_size_bytes' => $upload->getSize(),
                'upload_date' => now(),
                'virus_scan_status' => $scan['status'],
                'virus_scanned_at' => $scan['scanned_at'],
                'virus_scan_details' => $scan['details'],
                'storage_disk' => $disk,
                'class_ids' => $this->normalizeClassIds($validated),
                'created_by' => $request->user()->id,
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Digital resource uploaded.',
            'data' => $this->presentResource($this->loadResource($resource->id), $settings),
        ], 201);
    }

    public function showResource(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $tenant = $request->user()->tenant;
        $settings = $this->digital->settings($tenant->id);

        $resource = $this->loadResource($resource->id);
        $data = $this->presentResource($resource, $settings);

        $context = $this->resolveMemberContext($request, $this->members);
        if ($context['member']) {
            $member = $context['member'];
            $access = $this->digital->checkAccess($member, $resource, $request->user());
            $data['access'] = [
                'allowed' => $access['allowed'],
                'reason' => $access['reason'],
                'code' => $access['code'],
                'via' => $access['borrowing'] ? 'borrowing' : ($access['reservation'] ? 'reservation' : null),
                'borrowing_id' => $access['borrowing']?->id,
                'due_at' => $access['borrowing']?->due_at?->toIso8601String(),
                'reservation_id' => $access['reservation']?->id,
                'reservation_expires_at' => $access['reservation']?->expires_at?->toIso8601String(),
            ];
            $data['my_progress'] = LibraryReadingProgress::where('member_id', $member->id)->where('resource_id', $resource->id)->first();
            $data['my_reservations'] = $resource->reservations()
                ->where('member_id', $member->id)
                ->whereIn('status', ['waiting', 'available'])
                ->get();
            $data['my_bookmarks_count'] = LibraryReadingBookmark::where('member_id', $member->id)->where('resource_id', $resource->id)->count();
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function updateResource(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $tenant = $request->user()->tenant;
        $settings = $this->digital->settings($tenant->id);

        $validated = $request->validate($this->resourceRules($settings, false));

        $effective = $validated + [
            'access_level' => $resource->access_level,
            'license_type' => $resource->license_type,
            'class_ids' => $resource->class_ids ?? [],
        ];

        $categoryError = $this->validateCategoryAndClasses($tenant->id, $effective);
        if ($categoryError) {
            return $categoryError;
        }

        $newFileType = $validated['file_type'] ?? $resource->file_type;
        $oldDisk = $resource->storage_disk ?: config('library.storage_disk', 'local');
        $oldPath = $resource->file_path;
        $updates = [];
        $deleteOldFile = false;

        if ($newFileType !== $resource->file_type && $newFileType !== 'link' && ! $request->hasFile('file')) {
            return $this->libraryError('A new file is required when changing the resource file type.', 422);
        }

        if ($request->hasFile('file')) {
            if ($newFileType === 'link') {
                return $this->libraryError('A link resource cannot have an uploaded file.', 422);
            }
            $upload = $request->file('file');
            $extError = $this->validateUploadExtension($upload, $newFileType);
            if ($extError) {
                return $extError;
            }
            $scan = $this->scanner->scan($upload, (bool) $settings->virus_scan_enabled);
            if ($scan['status'] === LibraryDigitalResource::SCAN_INFECTED) {
                return $this->libraryError('Virus scan detected a threat: '.$scan['details'], 422);
            }
            if ($scan['status'] === LibraryDigitalResource::SCAN_FAILED) {
                return $this->libraryError('Virus scan failed: '.$scan['details'], 422);
            }

            $disk = config('library.storage_disk', 'local');
            $extension = strtolower($upload->getClientOriginalExtension());
            $filename = Str::uuid()->toString().'.'.$extension;
            $path = $upload->storeAs("library/{$tenant->id}/digital", $filename, $disk);
            if (! $path) {
                return $this->libraryError('Unable to store the uploaded file.', 500);
            }

            $updates = array_merge($updates, [
                'file_path' => $path,
                'file_name' => Str::limit($upload->getClientOriginalName(), 255, ''),
                'mime_type' => $upload->getMimeType(),
                'file_size_bytes' => $upload->getSize(),
                'storage_disk' => $disk,
                'upload_date' => now(),
                'external_url' => null,
                'virus_scan_status' => $scan['status'],
                'virus_scanned_at' => $scan['scanned_at'],
                'virus_scan_details' => $scan['details'],
            ]);
            $deleteOldFile = $oldPath !== null;
        } elseif ($newFileType === 'link' && $resource->file_type !== 'link') {
            $updates = array_merge($updates, [
                'file_path' => null,
                'file_name' => null,
                'mime_type' => null,
                'file_size_bytes' => null,
                'storage_disk' => null,
                'virus_scan_status' => LibraryDigitalResource::SCAN_SKIPPED,
                'virus_scanned_at' => now(),
                'virus_scan_details' => 'External link resource (no file to scan).',
            ]);
            $deleteOldFile = $oldPath !== null;
        } elseif ($resource->file_type === 'link' && $newFileType !== 'link' && ! $request->hasFile('file') && ! $resource->file_path) {
            return $this->libraryError('A file is required when switching from a link resource to a file resource.', 422);
        }

        if ($newFileType === 'link') {
            $externalUrl = $validated['external_url'] ?? $resource->external_url;
            if (! $externalUrl) {
                return $this->libraryError('External URL is required for a link resource.', 422);
            }
            $updates['external_url'] = $externalUrl;
        }

        $attributes = $this->resourceAttributes($validated, $request);
        if (array_key_exists('class_ids', $validated)) {
            $attributes['class_ids'] = $this->normalizeClassIds($validated);
        }

        $resource->update($attributes + $updates);

        if ($deleteOldFile && $oldPath) {
            try {
                Storage::disk($oldDisk)->delete($oldPath);
            } catch (\Throwable) {
                // Old file cleanup is best-effort; DB update already succeeded.
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Digital resource updated.',
            'data' => $this->presentResource($this->loadResource($resource->id), $settings),
        ]);
    }

    public function deleteResource(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);

        $activeBorrowings = $resource->borrowings()
            ->where('status', 'active')
            ->where('due_at', '>', now())
            ->count();
        if ($activeBorrowings > 0) {
            return $this->libraryError('Active digital borrowings exist for this resource. Wait for them to return or expire before deleting.', 422);
        }

        $activeReservations = $resource->reservations()
            ->whereIn('status', ['waiting', 'available'])
            ->count();
        if ($activeReservations > 0) {
            return $this->libraryError('Active reservations exist for this resource. Cancel or resolve them before deleting.', 422);
        }

        if ($resource->file_path) {
            try {
                Storage::disk($resource->storage_disk ?: config('library.storage_disk', 'local'))->delete($resource->file_path);
            } catch (\Throwable) {
                // Best-effort cleanup.
            }
        }

        $resource->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Digital resource deleted.',
        ]);
    }

    private function resourceRules($settings, bool $creating): array
    {
        $maxKb = max(1, (int) $settings->digital_max_file_size_mb) * 1024;
        $required = $creating ? 'required' : 'sometimes';

        return [
            'title' => [$required, 'string', 'max:255'],
            'title_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'author' => ['sometimes', 'nullable', 'string', 'max:200'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:150'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'class_level' => ['sometimes', 'nullable', 'string', 'max:100'],
            'file_type' => [$required, Rule::in(LibraryDigitalResource::FILE_TYPES)],
            'source' => ['sometimes', Rule::in(LibraryDigitalResource::SOURCES)],
            'license_type' => ['sometimes', Rule::in(LibraryDigitalResource::LICENSE_TYPES)],
            'copyright_note' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'access_level' => ['sometimes', Rule::in(LibraryDigitalResource::ACCESS_LEVELS)],
            'class_ids' => ['sometimes', 'nullable', 'array'],
            'class_ids.*' => ['uuid'],
            'external_url' => ['sometimes', 'nullable', 'url', 'max:1000'],
            'max_simultaneous_access' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'total_pages' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'access_time_limit_minutes' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'download_prevented' => ['sometimes', 'boolean'],
            'print_prevented' => ['sometimes', 'boolean'],
            'copy_prevented' => ['sometimes', 'boolean'],
            'screen_recording_detect' => ['sometimes', 'boolean'],
            'watermark_enabled' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'is_demo' => ['sometimes', 'boolean'],
            'file' => ['sometimes', 'file', 'max:'.$maxKb],
        ];
    }

    private function resourceAttributes(array $validated, Request $request): array
    {
        $fields = [
            'title', 'title_bn', 'author', 'subject', 'category_id', 'class_level',
            'file_type', 'source', 'license_type', 'copyright_note', 'access_level',
            'external_url', 'max_simultaneous_access', 'total_pages',
            'access_time_limit_minutes', 'download_prevented', 'print_prevented',
            'copy_prevented', 'screen_recording_detect', 'watermark_enabled',
            'is_active', 'is_demo',
        ];
        $attributes = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $validated)) {
                $attributes[$field] = $validated[$field];
            }
        }

        if (array_key_exists('class_ids', $validated)) {
            $attributes['class_ids'] = $this->normalizeClassIds($validated);
        }

        return $attributes;
    }

    private function normalizeClassIds(array $validated): ?array
    {
        if (! array_key_exists('class_ids', $validated) || ! is_array($validated['class_ids'])) {
            return null;
        }

        return array_values(array_unique(array_filter($validated['class_ids'])));
    }

    private function validateCategoryAndClasses(string $tenantId, array $validated): ?JsonResponse
    {
        if (! empty($validated['category_id'])) {
            $exists = LibraryCategory::where('tenant_id', $tenantId)->where('id', $validated['category_id'])->exists();
            if (! $exists) {
                return $this->libraryError('Category not found for this tenant.', 422);
            }
        }

        $classIds = $this->normalizeClassIds($validated) ?? [];
        if ($classIds !== []) {
            $validCount = SchoolClass::where('tenant_id', $tenantId)->whereIn('id', $classIds)->count();
            if ($validCount !== count($classIds)) {
                return $this->libraryError('One or more class_ids are invalid for this tenant.', 422);
            }
        }

        if (($validated['access_level'] ?? null) === 'specific_class' && $classIds === []) {
            return $this->libraryError('class_ids is required when access_level is specific_class.', 422);
        }

        if (($validated['license_type'] ?? null) === 'restricted_class_only' && $classIds === []) {
            return $this->libraryError('class_ids is required for restricted_class_only license.', 422);
        }

        return null;
    }

    private function validateUploadExtension(UploadedFile $upload, string $fileType): ?JsonResponse
    {
        $allowed = self::EXTENSIONS_BY_TYPE[$fileType] ?? [];
        $ext = strtolower($upload->getClientOriginalExtension());
        if (! in_array($ext, $allowed, true)) {
            return $this->libraryError(
                'Unsupported file extension (.'.$ext.') for file_type '.$fileType.'. Allowed: '.implode(', ', $allowed).'.',
                422
            );
        }

        return null;
    }

    private function loadResource(string $id): LibraryDigitalResource
    {
        return LibraryDigitalResource::with('category:id,name_bn,name_en')
            ->withCount([
                'borrowings as active_borrowings_count' => fn ($q) => $q->where('status', 'active')->where('due_at', '>', now()),
                'borrowings as total_borrowings_count',
                'reservations as waiting_reservations_count' => fn ($q) => $q->where('status', 'waiting'),
                'reservations as available_reservations_count' => fn ($q) => $q->where('status', 'available')
                    ->where(fn ($q2) => $q2->whereNull('expires_at')->orWhere('expires_at', '>', now())),
            ])
            ->withSum('readingProgress as total_reading_seconds', 'total_reading_seconds')
            ->findOrFail($id);
    }

    // ── Online Reading / Streaming ──────────────────────────────

    public function readerConfig(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $member = $context['member'];
        $access = $this->digital->checkAccess($member, $resource, $request->user());
        if (! $access['allowed']) {
            return $this->libraryError($access['reason'], 403, ['code' => $access['code']]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->readerPayload($member, $resource, $access),
        ]);
    }

    public function startReading(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $member = $context['member'];

        try {
            $result = $this->digital->startSession(
                $member,
                $resource,
                $request->user(),
                $request->ip(),
                $request->userAgent()
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $session = $result['session'];
        $borrowing = $result['borrowing'];
        $access = [
            'allowed' => true,
            'reason' => null,
            'code' => null,
            'borrowing' => $borrowing,
            'reservation' => null,
        ];

        return response()->json([
            'status' => 'success',
            'message' => 'Reading session started.',
            'data' => $this->readerPayload($member, $resource, $access, $session, $result['progress']),
        ], 201);
    }

    private function readerPayload(
        $member,
        LibraryDigitalResource $resource,
        array $access,
        ?LibraryReadingSession $session = null,
        ?LibraryReadingProgress $progress = null
    ): array {
        $settings = $this->digital->settings($resource->tenant_id);
        $progress ??= LibraryReadingProgress::where('member_id', $member->id)
            ->where('resource_id', $resource->id)
            ->first();
        $bookmarks = LibraryReadingBookmark::where('member_id', $member->id)
            ->where('resource_id', $resource->id)
            ->orderBy('page_number')
            ->orderBy('created_at')
            ->get();

        $borrowing = $access['borrowing'] ?? null;
        $reservation = $access['reservation'] ?? null;

        return [
            'resource' => [
                'id' => $resource->id,
                'title' => $resource->title,
                'title_bn' => $resource->title_bn,
                'author' => $resource->author,
                'subject' => $resource->subject,
                'file_type' => $resource->file_type,
                'mime_type' => $resource->mime_type,
                'total_pages' => $resource->total_pages,
                'external_url' => $resource->isExternalLink() ? $resource->external_url : null,
                'stream_url' => $resource->isExternalLink()
                    ? null
                    : url("/api/library/digital-resources/{$resource->id}/stream"),
            ],
            'session' => $session ? [
                'id' => $session->id,
                'token' => $session->token,
                'started_at' => $session->started_at?->toIso8601String(),
                'expires_at' => $session->expires_at?->toIso8601String(),
                'heartbeat_interval_seconds' => 30,
            ] : null,
            'access' => [
                'via' => $borrowing ? 'borrowing' : ($reservation ? 'reservation' : null),
                'borrowing_id' => $borrowing?->id,
                'borrowed_at' => $borrowing?->borrowed_at?->toIso8601String(),
                'due_at' => $borrowing?->due_at?->toIso8601String(),
                'reservation_id' => $reservation?->id,
                'reservation_expires_at' => $reservation?->expires_at?->toIso8601String(),
            ],
            'restrictions' => [
                'download_prevented' => (bool) $resource->download_prevented,
                'print_prevented' => (bool) $resource->print_prevented,
                'copy_prevented' => (bool) $resource->copy_prevented,
                'screen_recording_detect' => (bool) $resource->screen_recording_detect,
                'watermark_enabled' => (bool) $resource->watermark_enabled,
            ],
            'viewer' => [
                'pdf' => [
                    'zoom_in' => true,
                    'zoom_out' => true,
                    'page_navigation' => true,
                    'search_within_document' => true,
                    'bookmark_page' => true,
                    'full_screen' => true,
                    'dark_mode' => true,
                ],
                'epub' => [
                    'font_size_adjust' => true,
                    'background_color_change' => true,
                    'auto_save_progress' => true,
                    'mobile_friendly' => true,
                ],
            ],
            'watermark' => [
                'enabled' => (bool) $resource->watermark_enabled,
                'text' => $member->displayName().' ('.$member->member_id.')',
            ],
            'time_limit_minutes' => $resource->effectiveTimeLimitMinutes($settings),
            'progress' => $progress,
            'bookmarks' => $bookmarks,
        ];
    }

    public function streamResource(Request $request, LibraryDigitalResource $resource)
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $member = $context['member'];
        $access = $this->digital->checkAccess($member, $resource, $request->user());
        if (! $access['allowed']) {
            return $this->libraryError($access['reason'], 403, ['code' => $access['code']]);
        }

        // Time-limited access requires an active reading session token.
        $timeLimit = $resource->effectiveTimeLimitMinutes($this->digital->settings($resource->tenant_id));
        if ($timeLimit !== null) {
            $token = $request->query('session') ?: $request->header('X-Reading-Session');
            $session = $token ? LibraryReadingSession::where('token', $token)
                ->where('tenant_id', $resource->tenant_id)
                ->where('member_id', $member->id)
                ->where('resource_id', $resource->id)
                ->first() : null;

            if (! $session || ! $session->isActiveNow()) {
                return $this->libraryError('A valid reading session is required for time-limited access.', 403);
            }
        }

        if ($resource->isExternalLink()) {
            return response()->json([
                'status' => 'success',
                'data' => ['external_url' => $resource->external_url],
            ]);
        }

        if (! $resource->file_path) {
            return $this->libraryError('Resource file is not available.', 404);
        }

        $diskName = $resource->storage_disk ?: config('library.storage_disk', 'local');
        $disk = Storage::disk($diskName);
        if (! $disk->exists($resource->file_path)) {
            return $this->libraryError('Resource file not found on storage.', 404);
        }

        $stream = $disk->readStream($resource->file_path);
        if (! is_resource($stream)) {
            return $this->libraryError('Unable to stream resource file.', 500);
        }

        $filename = str_replace(['"', "\r", "\n"], '', $resource->file_name ?: basename($resource->file_path));
        $mime = $resource->mime_type ?: 'application/octet-stream';
        // Always served inline for the browser reader; never as an attachment.
        $disposition = 'inline';

        return response()->stream(function () use ($stream) {
            fpassthru($stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
        ]);
    }

    // ── Reading Progress / Bookmarks / Sessions ─────────────────

    public function showProgress(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $progress = LibraryReadingProgress::where('member_id', $context['member']->id)
            ->where('resource_id', $resource->id)
            ->first();

        return response()->json([
            'status' => 'success',
            'data' => $progress,
        ]);
    }

    public function saveReadingProgress(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $member = $context['member'];
        $access = $this->digital->checkAccess($member, $resource, $request->user());
        if (! $access['allowed']) {
            return $this->libraryError($access['reason'], 403, ['code' => $access['code']]);
        }

        $validated = $request->validate([
            'last_page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'total_pages' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'progress_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'last_position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'current_chapter' => ['sometimes', 'nullable', 'string', 'max:255'],
            'current_section' => ['sometimes', 'nullable', 'string', 'max:255'],
            'font_size' => ['sometimes', 'nullable', 'integer', 'min:8', 'max:72'],
            'background_color' => ['sometimes', 'nullable', 'string', 'max:30'],
            'reading_mode' => ['sometimes', 'nullable', Rule::in(['light', 'dark', 'sepia'])],
            'duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3600'],
        ]);

        $progress = $this->digital->saveProgress($member, $resource, $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Reading progress saved.',
            'data' => $progress,
        ]);
    }

    public function heartbeatSession(Request $request, LibraryReadingSession $session): JsonResponse
    {
        $this->ensureLibraryTenant($request, $session->tenant_id);
        $forbidden = $this->assertSessionAccess($request, $session);
        if ($forbidden) {
            return $forbidden;
        }

        $validated = $request->validate([
            'last_page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'total_pages' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'progress_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'last_position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'current_chapter' => ['sometimes', 'nullable', 'string', 'max:255'],
            'current_section' => ['sometimes', 'nullable', 'string', 'max:255'],
            'font_size' => ['sometimes', 'nullable', 'integer', 'min:8', 'max:72'],
            'background_color' => ['sometimes', 'nullable', 'string', 'max:30'],
            'reading_mode' => ['sometimes', 'nullable', Rule::in(['light', 'dark', 'sepia'])],
            'duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3600'],
        ]);

        try {
            $result = $this->digital->heartbeatSession($session, $validated);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => $result,
        ]);
    }

    public function endSession(Request $request, LibraryReadingSession $session): JsonResponse
    {
        $this->ensureLibraryTenant($request, $session->tenant_id);
        $forbidden = $this->assertSessionAccess($request, $session);
        if ($forbidden) {
            return $forbidden;
        }

        $validated = $request->validate([
            'last_page' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'total_pages' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'progress_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'last_position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'current_chapter' => ['sometimes', 'nullable', 'string', 'max:255'],
            'current_section' => ['sometimes', 'nullable', 'string', 'max:255'],
            'duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3600'],
        ]);

        $session = $this->digital->endSession($session, $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Reading session ended.',
            'data' => $session,
        ]);
    }

    private function assertSessionAccess(Request $request, LibraryReadingSession $session): ?JsonResponse
    {
        $user = $request->user();
        $member = $this->members->resolveMemberForUser($user);
        if ($member && $member->id === $session->member_id) {
            return null;
        }
        if ($this->members->canActOnBehalf($user)) {
            return null;
        }

        return $this->libraryError('Reading session not found.', 404);
    }

    public function indexBookmarks(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $bookmarks = LibraryReadingBookmark::where('member_id', $context['member']->id)
            ->where('resource_id', $resource->id)
            ->orderBy('page_number')
            ->orderBy('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $bookmarks,
        ]);
    }

    public function storeBookmark(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $member = $context['member'];
        $access = $this->digital->checkAccess($member, $resource, $request->user());
        if (! $access['allowed']) {
            return $this->libraryError($access['reason'], 403, ['code' => $access['code']]);
        }

        $validated = $request->validate([
            'page_number' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'chapter' => ['sometimes', 'nullable', 'string', 'max:255'],
            'label' => ['sometimes', 'nullable', 'string', 'max:200'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $bookmark = $this->digital->addBookmark($member, $resource, $validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Bookmark saved.',
            'data' => $bookmark,
        ], 201);
    }

    public function updateBookmark(Request $request, LibraryReadingBookmark $bookmark): JsonResponse
    {
        $this->ensureLibraryTenant($request, $bookmark->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }
        if ($bookmark->member_id !== $context['member']->id) {
            return $this->libraryError('Bookmark not found.', 404);
        }

        $validated = $request->validate([
            'page_number' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'position' => ['sometimes', 'nullable', 'string', 'max:255'],
            'chapter' => ['sometimes', 'nullable', 'string', 'max:255'],
            'label' => ['sometimes', 'nullable', 'string', 'max:200'],
            'note' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $bookmark->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Bookmark updated.',
            'data' => $bookmark->fresh(),
        ]);
    }

    public function deleteBookmark(Request $request, LibraryReadingBookmark $bookmark): JsonResponse
    {
        $this->ensureLibraryTenant($request, $bookmark->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }
        if ($bookmark->member_id !== $context['member']->id) {
            return $this->libraryError('Bookmark not found.', 404);
        }

        $bookmark->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Bookmark deleted.',
        ]);
    }

    // ── Reading Analytics ───────────────────────────────────────

    public function resourceAnalytics(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $this->digital->resourceAnalytics($resource),
        ]);
    }

    public function overviewAnalytics(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->digital->overviewAnalytics($tenant->id),
        ]);
    }
}
