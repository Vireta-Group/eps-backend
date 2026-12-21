<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Services\Library\LibraryMemberService;
use App\Services\Library\LibraryReportService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 121)]
class LibraryReportController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryReportService $reports,
        protected LibraryMemberService $members
    ) {}

    public function circulation(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'from_date' => ['sometimes', 'nullable', 'date'],
            'to_date' => ['sometimes', 'nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->circulationReport($request->user()->tenant_id, $validated),
        ]);
    }

    public function collection(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->collectionAnalysis($request->user()->tenant_id),
        ]);
    }

    public function members(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->memberReport($request->user()->tenant_id),
        ]);
    }

    public function financial(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $year = isset($validated['year']) ? (int) $validated['year'] : null;

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->financialReport($request->user()->tenant_id, $year),
        ]);
    }

    public function usage(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $year = isset($validated['year']) ? (int) $validated['year'] : null;

        return response()->json([
            'status' => 'success',
            'data' => $this->reports->usageAnalytics($request->user()->tenant_id, $year),
        ]);
    }

    private function ensureStaff(Request $request): ?JsonResponse
    {
        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can view library reports and analytics.', 403);
        }

        return null;
    }
}
