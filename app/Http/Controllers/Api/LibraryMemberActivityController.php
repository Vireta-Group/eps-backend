<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryAchievementBadge;
use App\Services\Library\LibraryMemberService;
use App\Services\Library\LibraryOpacService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 120)]
class LibraryMemberActivityController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryOpacService $opac,
        protected LibraryMemberService $members
    ) {}

    // ── Reading Statistics & Achievement Badges ─────────────────

    public function readingStats(Request $request): JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->readingStats($context['member']),
        ]);
    }

    public function badges(Request $request): JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->badges($context['member']),
        ]);
    }

    public function storeBadge(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'icon' => ['sometimes', 'nullable', 'string', 'max:50'],
            'threshold_books' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        try {
            $badge = $this->opac->createBadge(
                $request->user()->tenant_id,
                $validated,
                $request->user()->id
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Custom achievement badge created.',
            'data' => $badge,
        ], 201);
    }

    public function deleteBadge(Request $request, LibraryAchievementBadge $badge): JsonResponse
    {
        $this->ensureLibraryTenant($request, $badge->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        try {
            $this->opac->deleteBadge($badge);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Custom achievement badge deleted.',
        ]);
    }

    // ── Borrowing History ───────────────────────────────────────

    public function borrowingHistory(Request $request): JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $validated = $this->validateHistoryFilters($request);
        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));

        $paginator = $this->opac->borrowingHistory($context['member'], $validated, $perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function borrowingHistoryExport(Request $request): JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $validated = $this->validateHistoryFilters($request);

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->borrowingHistoryExport($context['member'], $validated),
        ]);
    }

    // ── Member Fine Dashboard ───────────────────────────────────

    public function fines(Request $request): JsonResponse
    {
        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->opac->memberFineDashboard($context['member']),
        ]);
    }

    // ── Internal helpers ────────────────────────────────────────

    private function validateHistoryFilters(Request $request): array
    {
        return $request->validate([
            'from_date' => ['sometimes', 'nullable', 'date'],
            'to_date' => ['sometimes', 'nullable', 'date'],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'return_status' => [
                'sometimes',
                'nullable',
                'string',
                Rule::in(['overdue', 'not_returned', 'active', 'issued', 'returned', 'lost']),
            ],
        ]);
    }

    private function ensureStaff(Request $request): ?JsonResponse
    {
        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can manage achievement badges.', 403);
        }

        return null;
    }
}
