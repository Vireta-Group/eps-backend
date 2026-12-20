<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryDigitalBorrowing;
use App\Models\LibraryDigitalReservation;
use App\Models\LibraryDigitalResource;
use App\Services\Library\LibraryDigitalService;
use App\Services\Library\LibraryMemberService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 112)]
class LibraryDigitalBorrowingController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryDigitalService $digital,
        protected LibraryMemberService $members
    ) {}

    public function indexBorrowings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryDigitalBorrowing::where('tenant_id', $tenant->id)
            ->with([
                'resource:id,title,title_bn,file_type,author',
                'member:id,member_id,member_type,name_bn,name_en,photo_path',
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($request->boolean('active_only')) {
            $query->where('status', 'active')->where('due_at', '>', now());
        }
        if ($resourceId = $request->query('resource_id')) {
            $query->where('resource_id', $resourceId);
        }
        if ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? $memberIdentifier);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('borrowed_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function borrowResource(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $member = $context['member'];

        try {
            $borrowing = $this->digital->borrow($member, $resource, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $borrowing->load(['resource:id,title,title_bn,file_type,author', 'member:id,member_id,member_type,name_bn,name_en']);

        return response()->json([
            'status' => 'success',
            'message' => 'Digital resource borrowed.',
            'data' => $borrowing,
        ], 201);
    }

    public function renewBorrowing(Request $request, LibraryDigitalBorrowing $borrowing): JsonResponse
    {
        $this->ensureLibraryTenant($request, $borrowing->tenant_id);
        $forbidden = $this->assertBorrowingOwnership($request, $borrowing->member_id);
        if ($forbidden) {
            return $forbidden;
        }

        try {
            $borrowing = $this->digital->renew($borrowing);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $borrowing->load(['resource:id,title,title_bn,file_type', 'member:id,member_id,member_type,name_bn,name_en']);

        return response()->json([
            'status' => 'success',
            'message' => 'Digital borrowing renewed.',
            'data' => $borrowing,
        ]);
    }

    public function returnBorrowing(Request $request, LibraryDigitalBorrowing $borrowing): JsonResponse
    {
        $this->ensureLibraryTenant($request, $borrowing->tenant_id);
        $forbidden = $this->assertBorrowingOwnership($request, $borrowing->member_id);
        if ($forbidden) {
            return $forbidden;
        }

        try {
            $borrowing = $this->digital->returnBorrowing($borrowing);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $borrowing->load(['resource:id,title,title_bn,file_type', 'member:id,member_id,member_type,name_bn,name_en']);

        return response()->json([
            'status' => 'success',
            'message' => 'Digital resource returned.',
            'data' => $borrowing,
        ]);
    }

    public function reserveResource(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $member = $context['member'];

        try {
            $reservation = $this->digital->reserve($member, $resource, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $reservation->load(['resource:id,title,title_bn,file_type', 'member:id,member_id,member_type,name_bn,name_en']);
        $wasAvailable = $reservation->status === LibraryDigitalReservation::STATUS_AVAILABLE;

        return response()->json([
            'status' => 'success',
            'message' => $wasAvailable
                ? 'Reservation confirmed. A seat is available for you.'
                : 'Reserved. You will be notified when a seat becomes available.',
            'data' => $reservation,
        ], 201);
    }

    public function indexReservations(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryDigitalReservation::where('tenant_id', $tenant->id)
            ->with([
                'resource:id,title,title_bn,file_type',
                'member:id,member_id,member_type,name_bn,name_en',
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($resourceId = $request->query('resource_id')) {
            $query->where('resource_id', $resourceId);
        }
        if ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? $memberIdentifier);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByRaw("CASE WHEN status = 'waiting' THEN queue_position ELSE 0 END")
            ->orderByDesc('requested_at')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function cancelReservation(Request $request, LibraryDigitalReservation $reservation): JsonResponse
    {
        $this->ensureLibraryTenant($request, $reservation->tenant_id);
        $forbidden = $this->assertBorrowingOwnership($request, $reservation->member_id);
        if ($forbidden) {
            return $forbidden;
        }

        try {
            $reservation = $this->digital->cancelReservation($reservation);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Reservation cancelled.',
            'data' => $reservation->fresh(),
        ]);
    }

    public function queueStatus(Request $request, LibraryDigitalResource $resource): JsonResponse
    {
        $this->ensureLibraryTenant($request, $resource->tenant_id);

        $settings = $this->digital->settings($resource->tenant_id);
        $maxAccess = $resource->effectiveMaxSimultaneousAccess($settings);
        $activeBorrowings = $this->digital->activeSeatCount($resource);
        $availableReservations = $this->digital->reservedSeatCount($resource);

        $waiting = LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('status', LibraryDigitalReservation::STATUS_WAITING)
            ->with('member:id,member_id,member_type,name_bn,name_en')
            ->orderBy('queue_position')
            ->orderBy('requested_at')
            ->get()
            ->map(fn ($reservation) => [
                'reservation_id' => $reservation->id,
                'queue_position' => $reservation->queue_position,
                'member_id' => $reservation->member?->member_id,
                'member_name' => $reservation->member?->displayName(),
                'member_type' => $reservation->member?->member_type,
                'requested_at' => $reservation->requested_at?->toIso8601String(),
            ])
            ->values();

        $available = LibraryDigitalReservation::where('tenant_id', $resource->tenant_id)
            ->where('resource_id', $resource->id)
            ->where('status', LibraryDigitalReservation::STATUS_AVAILABLE)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->count();

        return response()->json([
            'status' => 'success',
            'data' => [
                'resource_id' => $resource->id,
                'limit_type' => 'simultaneous_access',
                'source' => $resource->max_simultaneous_access !== null ? 'resource' : 'setting',
                'max_simultaneous_access' => $maxAccess,
                'active_borrowings' => $activeBorrowings,
                'available_reservations' => $availableReservations,
                'available' => $available,
                'available_seats' => max(0, $maxAccess - $activeBorrowings - $availableReservations),
                'waiting_count' => $waiting->count(),
                'queue' => $waiting,
            ],
        ]);
    }

    private function assertBorrowingOwnership(Request $request, string $memberId): ?JsonResponse
    {
        $user = $request->user();
        if ($this->members->canActOnBehalf($user)) {
            return null;
        }

        $member = $this->members->resolveMemberForUser($user);
        if (! $member || $member->id !== $memberId) {
            return $this->libraryError('Resource not found.', 404);
        }

        return null;
    }
}
