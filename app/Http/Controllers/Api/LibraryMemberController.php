<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryCard;
use App\Models\LibraryDigitalBorrowing;
use App\Models\LibraryDigitalReservation;
use App\Models\LibraryFine;
use App\Models\LibraryIssue;
use App\Models\LibraryLimitOverride;
use App\Models\LibraryMember;
use App\Models\LibraryReservation;
use App\Models\SchoolClass;
use App\Models\SchoolSection;
use App\Models\User;
use App\Services\Library\LibraryCardService;
use App\Services\Library\LibraryDigitalService;
use App\Services\Library\LibraryMemberService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 113)]
class LibraryMemberController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryMemberService $members,
        protected LibraryDigitalService $digital,
        protected LibraryCardService $cards
    ) {}

    // ── Member CRUD ─────────────────────────────────────────────

    public function indexMembers(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryMember::where('tenant_id', $tenant->id)
            ->with([
                'schoolClass:id,class_name,class_name_bn,numeric_order',
                'section:id,section_name,section_name_bn',
                'activeCard:id,member_id,card_number,barcode,qr_code,issue_date,expiry_date,status',
            ])
            ->withCount([
                'digitalBorrowings as active_digital_borrowings_count' => fn ($q) => $q->where('status', 'active')->where('due_at', '>', now()),
                'digitalReservations as active_reservations_count' => fn ($q) => $q->whereIn('status', ['waiting', 'available']),
                'issues as active_physical_borrowings_count' => fn ($q) => $q->where('status', 'issued'),
                'reservations as active_physical_reservations_count' => fn ($q) => $q->whereIn('status', ['waiting', 'held']),
                'fines as outstanding_fines_count' => fn ($q) => $q->whereIn('status', ['pending', 'partial']),
            ]);

        foreach (['member_type', 'status', 'class_id', 'section_id', 'department'] as $filter) {
            if ($value = $request->query($filter)) {
                $query->where($filter, $value);
            }
        }

        if ($request->query('membership_expired') !== null) {
            $request->boolean('membership_expired')
                ? $query->whereNotNull('membership_expiry_date')->whereDate('membership_expiry_date', '<', now()->toDateString())
                : $query->where(function ($q) {
                    $q->whereNull('membership_expiry_date')->orWhereDate('membership_expiry_date', '>=', now()->toDateString());
                });
        }

        if ($search = $request->query('search')) {
            $like = "%{$search}%";
            $query->where(function ($q) use ($like) {
                $q->where('member_id', 'ilike', $like)
                    ->orWhere('name_bn', 'ilike', $like)
                    ->orWhere('name_en', 'ilike', $like)
                    ->orWhere('phone', 'ilike', $like)
                    ->orWhere('email', 'ilike', $like)
                    ->orWhere('roll_number', 'ilike', $like)
                    ->orWhere('department', 'ilike', $like);
            });
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $sort = (string) $request->query('sort', 'newest');
        if ($sort === 'name') {
            $query->orderBy('name_en')->orderBy('name_bn');
        } elseif ($sort === 'member_id') {
            $query->orderBy('member_id');
        } else {
            $query->orderByDesc('created_at');
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function storeMember(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate($this->memberRules(true));

        $error = $this->validateMemberReferences($tenant->id, $validated);
        if ($error) {
            return $error;
        }

        if (! empty($validated['membership_expiry_date'])) {
            $start = $validated['membership_start_date'] ?? now()->toDateString();
            if (Carbon::parse($validated['membership_expiry_date'])->startOfDay()->lt(Carbon::parse($start)->startOfDay())) {
                return $this->libraryError('Membership expiry date must be after or equal to start date.', 422);
            }
        }

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $photoPath = $this->storeMemberPhoto($request, $tenant->id);
        }

        $data = $validated;
        unset($data['photo']);
        if ($photoPath) {
            $data['photo_path'] = $photoPath;
        }
        $data['tenant_id'] = $tenant->id;

        try {
            $member = $this->members->createManual($data, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Library member created with auto-generated card.',
            'data' => $this->memberDetail($member),
        ], 201);
    }

    public function showMember(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        return response()->json([
            'status' => 'success',
            'data' => $this->memberDetail($member),
        ]);
    }

    public function updateMember(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);
        $validated = $request->validate($this->memberRules(false));

        $error = $this->validateMemberReferences($member->tenant_id, $validated + [
            'class_id' => $member->class_id,
            'section_id' => $member->section_id,
        ]);
        if ($error) {
            return $error;
        }

        $updates = $validated;
        unset($updates['photo']);

        if ($request->hasFile('photo')) {
            $newPath = $this->storeMemberPhoto($request, $member->tenant_id);
            $oldPath = $member->photo_path;
            $updates['photo_path'] = $newPath;
            if ($oldPath && Str::startsWith($oldPath, "library/{$member->tenant_id}/member-photos/")) {
                try {
                    Storage::disk('public')->delete($oldPath);
                } catch (\Throwable) {
                    // best-effort cleanup
                }
            }
        }

        if (array_key_exists('membership_start_date', $updates) || array_key_exists('membership_expiry_date', $updates)) {
            $start = $updates['membership_start_date'] ?? $member->membership_start_date?->toDateString();
            $expiry = array_key_exists('membership_expiry_date', $updates)
                ? $updates['membership_expiry_date']
                : $member->membership_expiry_date?->toDateString();
            if ($start && $expiry && Carbon::parse($expiry)->startOfDay()->lt(Carbon::parse($start)->startOfDay())) {
                return $this->libraryError('Membership expiry date must be after or equal to start date.', 422);
            }
        }

        $member->update($updates);

        return response()->json([
            'status' => 'success',
            'message' => 'Library member updated.',
            'data' => $this->memberDetail($member->fresh()),
        ]);
    }

    private function memberRules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';
        $startRule = $creating
            ? ['sometimes', 'nullable', 'date']
            : ['sometimes', 'nullable', 'date'];

        return [
            'member_type' => [$req, Rule::in(LibraryMember::TYPES)],
            'student_id' => ['sometimes', 'nullable', 'uuid'],
            'teacher_id' => ['sometimes', 'nullable', 'uuid'],
            'employee_id' => ['sometimes', 'nullable', 'uuid'],
            'user_id' => ['sometimes', 'nullable', 'uuid'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:200'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:200'],
            'photo' => ['sometimes', 'nullable', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'photo_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'class_id' => ['sometimes', 'nullable', 'uuid'],
            'section_id' => ['sometimes', 'nullable', 'uuid'],
            'roll_number' => ['sometimes', 'nullable', 'string', 'max:40'],
            'department' => ['sometimes', 'nullable', 'string', 'max:150'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:150'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'membership_start_date' => $startRule,
            'membership_expiry_date' => ['sometimes', 'nullable', 'date'],
            'is_demo' => ['sometimes', 'boolean'],
        ];
    }

    private function validateMemberReferences(string $tenantId, array $data): ?JsonResponse
    {
        if (! empty($data['class_id'])) {
            $exists = SchoolClass::where('tenant_id', $tenantId)->where('id', $data['class_id'])->exists();
            if (! $exists) {
                return $this->libraryError('Class not found for this tenant.', 422);
            }
        }

        if (! empty($data['section_id'])) {
            $section = SchoolSection::where('tenant_id', $tenantId)->find($data['section_id']);
            if (! $section) {
                return $this->libraryError('Section not found for this tenant.', 422);
            }
            if (! empty($data['class_id']) && $section->school_class_id !== $data['class_id']) {
                return $this->libraryError('Selected section does not belong to the selected class.', 422);
            }
        }

        if (! empty($data['user_id'])) {
            $userExists = User::where('tenant_id', $tenantId)->where('id', $data['user_id'])->exists();
            if (! $userExists) {
                return $this->libraryError('User not found for this tenant.', 422);
            }
        }

        return null;
    }

    private function storeMemberPhoto(Request $request, string $tenantId): string
    {
        $file = $request->file('photo');
        $ext = strtolower($file->getClientOriginalExtension());
        $filename = 'member_'.Str::uuid()->toString().'.'.$ext;

        return $file->storeAs("library/{$tenantId}/member-photos", $filename, 'public');
    }

    private function memberDetail(LibraryMember $member): array
    {
        $member->load([
            'schoolClass:id,class_name,class_name_bn,numeric_order',
            'section:id,section_name,section_name_bn',
            'activeCard:id,member_id,card_number,barcode,qr_code,issue_date,expiry_date,status,template_id',
            'activeOverride',
        ]);

        $data = $member->toArray();
        $data['limits_summary'] = $this->members->limitsSummary($member);
        $data['reading_statistics'] = $this->digital->memberReadingStats($member);
        $data['cards_count'] = $member->cards()->count();

        return $data;
    }

    // ── Member Identify (Card scan / Member ID / Roll / Name) ───

    public function identify(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $code = trim((string) ($request->query('card_code') ?? $request->query('code') ?? ''));

        if ($code !== '') {
            $card = $this->cards->findCardByCode($tenant->id, $code);
            if ($card) {
                $card->loadMissing('member');
                $member = $card->member;
                $valid = $card->isCurrentlyValid();
                $reason = null;
                if ($card->status !== LibraryCard::STATUS_ACTIVE) {
                    $reason = 'Card status is '.$card->status.'.';
                } elseif ($card->expiry_date && $card->expiry_date->copy()->endOfDay()->isPast()) {
                    $reason = 'Card expired on '.$card->expiry_date->toDateString().'.';
                }

                return response()->json([
                    'status' => 'success',
                    'data' => [
                        'matched_by' => 'card',
                        'valid' => $valid,
                        'reason' => $reason,
                        'card' => $card,
                        'card_data' => $this->cards->buildCardData($card),
                        'member' => $member ? $this->identifyMemberPayload($member, true) : null,
                    ],
                ]);
            }

            // Fallback: scanned/typed code may be a Library Member ID.
            $member = $this->members->findByIdentifier($tenant->id, $code);
            if ($member) {
                return response()->json([
                    'status' => 'success',
                    'data' => [
                        'matched_by' => 'member_id',
                        'valid' => $member->isActive(),
                        'reason' => $member->isActive() ? null : 'Member status is '.$member->status.'.',
                        'card' => $member->activeCard,
                        'member' => $this->identifyMemberPayload($member, true),
                    ],
                ]);
            }

            return $this->libraryError('No library card or member found for this code.', 404);
        }

        if ($memberId = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberId);
            if (! $member) {
                return $this->libraryError('Library member not found.', 404);
            }

            return response()->json([
                'status' => 'success',
                'data' => [
                    'matched_by' => 'member_id',
                    'valid' => $member->isActive(),
                    'reason' => $member->isActive() ? null : 'Member status is '.$member->status.'.',
                    'card' => $member->activeCard,
                    'member' => $this->identifyMemberPayload($member, true),
                ],
            ]);
        }

        $query = LibraryMember::where('tenant_id', $tenant->id)
            ->with([
                'schoolClass:id,class_name,class_name_bn,numeric_order',
                'section:id,section_name,section_name_bn',
                'activeCard:id,member_id,card_number,status',
            ]);

        $matchedBy = null;
        if ($roll = $request->query('roll_number')) {
            $query->where('roll_number', (string) $roll);
            $matchedBy = 'roll_number';
        } elseif ($name = $request->query('name') ?? $request->query('search')) {
            $like = "%{$name}%";
            $query->where(function ($q) use ($like) {
                $q->where('name_bn', 'ilike', $like)
                    ->orWhere('name_en', 'ilike', $like)
                    ->orWhere('member_id', 'ilike', $like);
            });
            $matchedBy = 'name';
        } else {
            return $this->libraryError('Provide card_code, member_id, roll_number or name for member identification.', 422);
        }

        if ($memberType = $request->query('member_type')) {
            $query->where('member_type', $memberType);
        }
        if ($classId = $request->query('class_id')) {
            $query->where('class_id', $classId);
        }

        $members = $query->orderBy('name_en')->orderBy('name_bn')
            ->limit(min(50, max(1, (int) $request->query('limit', 20))))
            ->get()
            ->map(fn ($member) => $this->identifyMemberPayload($member, false))
            ->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'matched_by' => $matchedBy,
                'count' => $members->count(),
                'members' => $members,
            ],
        ]);
    }

    private function identifyMemberPayload(LibraryMember $member, bool $withLimits): array
    {
        $member->loadMissing([
            'schoolClass:id,class_name,class_name_bn,numeric_order',
            'section:id,section_name,section_name_bn',
            'activeCard:id,member_id,card_number,barcode,qr_code,issue_date,expiry_date,status',
        ]);

        $payload = [
            'id' => $member->id,
            'member_id' => $member->member_id,
            'member_type' => $member->member_type,
            'name_bn' => $member->name_bn,
            'name_en' => $member->name_en,
            'photo_path' => $member->photo_path,
            'class_id' => $member->class_id,
            'class_name' => $member->schoolClass?->class_name,
            'section_id' => $member->section_id,
            'section_name' => $member->section?->section_name,
            'roll_number' => $member->roll_number,
            'department' => $member->department,
            'designation' => $member->designation,
            'phone' => $member->phone,
            'email' => $member->email,
            'status' => $member->status,
            'status_reason' => $member->status_reason,
            'membership_start_date' => $member->membership_start_date?->toDateString(),
            'membership_expiry_date' => $member->membership_expiry_date?->toDateString(),
            'active_card' => $member->activeCard,
        ];

        if ($withLimits) {
            $payload['limits'] = $this->members->limitsSummary($member);
        }

        return $payload;
    }

    // ── Member Status Management ────────────────────────────────

    public function updateStatus(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        $validated = $request->validate([
            'status' => ['required', Rule::in(LibraryMember::STATUSES)],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        try {
            $member = $this->members->changeStatus(
                $member,
                $validated['status'],
                $validated['reason'] ?? null,
                $request->user()->id
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $latestHistory = $member->statusHistories()->with('changer:id,name_bn,name_en')->first();

        return response()->json([
            'status' => 'success',
            'message' => 'Member status updated to '.$member->status.'.',
            'data' => [
                'member' => $member,
                'status_change' => $latestHistory,
            ],
        ]);
    }

    public function statusHistory(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $history = $member->statusHistories()
            ->with('changer:id,name_bn,name_en')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $history,
        ]);
    }

    // ── Member Dashboard / Limits / Overrides ───────────────────

    public function dashboard(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        $member->loadMissing(['schoolClass:id,class_name,class_name_bn,numeric_order', 'section:id,section_name,section_name_bn', 'activeCard']);

        $activeBorrowings = LibraryDigitalBorrowing::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', 'active')
            ->where('due_at', '>', now())
            ->with('resource:id,title,title_bn,file_type,author')
            ->orderBy('due_at')
            ->get();

        $activeReservations = LibraryDigitalReservation::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->whereIn('status', ['waiting', 'available'])
            ->with('resource:id,title,title_bn,file_type,author')
            ->orderByDesc('requested_at')
            ->get();

        $totalBorrowings = LibraryDigitalBorrowing::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->count();
        $returnedBorrowings = LibraryDigitalBorrowing::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', 'returned')
            ->count();
        $expiredBorrowings = LibraryDigitalBorrowing::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', 'expired')
            ->count();
        $totalReservations = LibraryDigitalReservation::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->count();

        $activePhysicalIssues = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', LibraryIssue::STATUS_ISSUED)
            ->with(['book:id,title_bn,title_en', 'copy:id,accession_number,barcode,condition,status,purchase_price'])
            ->orderBy('due_date')
            ->get();

        $physicalReservations = LibraryReservation::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->whereIn('status', LibraryReservation::ACTIVE_STATUSES)
            ->with(['book:id,title_bn,title_en', 'copy:id,accession_number,barcode'])
            ->orderByDesc('reserved_at')
            ->get();

        $totalPhysicalBorrowings = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->count();
        $returnedPhysicalBorrowings = LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', LibraryIssue::STATUS_RETURNED)
            ->count();

        $outstandingFine = round((float) LibraryFine::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->whereIn('status', [LibraryFine::STATUS_PENDING, LibraryFine::STATUS_PARTIAL])
            ->sum('balance_amount'), 2);
        $outstandingFinesCount = LibraryFine::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->whereIn('status', [LibraryFine::STATUS_PENDING, LibraryFine::STATUS_PARTIAL])
            ->count();

        $limits = $this->members->limitsSummary($member);

        return response()->json([
            'status' => 'success',
            'data' => [
                'member' => [
                    'id' => $member->id,
                    'member_id' => $member->member_id,
                    'member_type' => $member->member_type,
                    'name_bn' => $member->name_bn,
                    'name_en' => $member->name_en,
                    'photo_path' => $member->photo_path,
                    'status' => $member->status,
                    'status_reason' => $member->status_reason,
                    'borrowing_suspended' => $member->hasActiveBorrowingSuspension(),
                    'borrowing_suspended_at' => $member->borrowing_suspended_at?->toIso8601String(),
                    'borrowing_suspended_until' => $member->borrowing_suspended_until?->toIso8601String(),
                    'borrowing_suspend_reason' => $member->borrowing_suspend_reason,
                    'class_name' => $member->schoolClass?->class_name,
                    'section_name' => $member->section?->section_name,
                    'roll_number' => $member->roll_number,
                    'department' => $member->department,
                    'membership_start_date' => $member->membership_start_date?->toDateString(),
                    'membership_expiry_date' => $member->membership_expiry_date?->toDateString(),
                    'active_card' => $member->activeCard,
                ],
                'current_borrowed_books' => $activeBorrowings,
                'due_dates' => $activeBorrowings->map(fn ($b) => [
                    'borrowing_id' => $b->id,
                    'resource_id' => $b->resource_id,
                    'resource_title' => $b->resource?->displayTitle(),
                    'due_at' => $b->due_at?->toIso8601String(),
                    'days_remaining' => $b->due_at ? max(0, (int) now()->diffInDays($b->due_at, false)) : null,
                ])->values(),
                'current_borrowed_physical_books' => $activePhysicalIssues->map(fn (LibraryIssue $issue) => [
                    'issue_id' => $issue->id,
                    'issue_number' => $issue->issue_number,
                    'book_id' => $issue->book_id,
                    'copy_id' => $issue->copy_id,
                    'book_title' => $issue->book?->displayTitle(),
                    'accession_number' => $issue->copy?->accession_number,
                    'issue_date' => $issue->issue_date?->toDateString(),
                    'due_date' => $issue->due_date?->toDateString(),
                    'days_remaining' => $issue->due_date ? (int) now()->startOfDay()->diffInDays($issue->due_date->copy()->startOfDay(), false) : null,
                    'overdue_days' => max(0, (int) $issue->due_date?->copy()->startOfDay()->diffInDays(now()->startOfDay()) ?? 0),
                    'renewal_count' => $issue->renewal_count,
                    'max_renewals' => $issue->max_renewals,
                    'fine_per_day' => (float) $issue->fine_per_day,
                ])->values(),
                'reservations' => $activeReservations,
                'reservation_status' => [
                    'active_count' => $activeReservations->count(),
                    'waiting' => $activeReservations->where('status', 'waiting')->count(),
                    'available' => $activeReservations->where('status', 'available')->count(),
                ],
                'physical_reservations' => $physicalReservations,
                'outstanding_fine' => [
                    'amount' => $outstandingFine,
                    'fines_count' => $outstandingFinesCount,
                    'currency' => $request->user()->tenant->currency ?? 'BDT',
                ],
                'borrowing_history_summary' => [
                    'total_digital_borrowings' => $totalBorrowings,
                    'active' => $activeBorrowings->count(),
                    'returned' => $returnedBorrowings,
                    'expired' => $expiredBorrowings,
                    'total_reservations' => $totalReservations,
                    'total_physical_borrowings' => $totalPhysicalBorrowings,
                    'active_physical' => $activePhysicalIssues->count(),
                    'returned_physical' => $returnedPhysicalBorrowings,
                    'active_physical_reservations' => $physicalReservations->count(),
                ],
                'reading_statistics' => $this->digital->memberReadingStats($member),
                'limits' => $limits,
            ],
        ]);
    }

    public function limits(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        $overrides = $member->overrides()
            ->with('granter:id,name_bn,name_en')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => [
                'member' => $member->only(['id', 'member_id', 'member_type', 'class_id', 'status']),
                'limits' => $this->members->limitsSummary($member),
                'override_history' => $overrides,
            ],
        ]);
    }

    public function grantOverride(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        $validated = $request->validate([
            'max_books' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
            'max_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'max_renewals' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
            'max_reservations' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
            'max_digital_borrowings' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:999'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ]);

        if (! empty($validated['starts_at']) && ! empty($validated['expires_at'])
            && Carbon::parse($validated['expires_at'])->lt(Carbon::parse($validated['starts_at']))) {
            return $this->libraryError('expires_at must be after or equal to starts_at.', 422);
        }

        try {
            $override = $this->members->grantOverride($member, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Special limit override granted.',
            'data' => [
                'override' => $override,
                'limits' => $this->members->limitsSummary($member->fresh()),
            ],
        ], 201);
    }

    public function revokeOverride(Request $request, LibraryLimitOverride $override): JsonResponse
    {
        $this->ensureLibraryTenant($request, $override->tenant_id);

        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        $override = $this->members->revokeOverride($override, $validated['reason'] ?? null, $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Limit override revoked.',
            'data' => $override,
        ]);
    }
}
