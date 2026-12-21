<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryAssetDepreciation;
use App\Services\Library\LibraryAssetService;
use App\Services\Library\LibraryMemberService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 118)]
class LibraryAssetController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryAssetService $assets,
        protected LibraryMemberService $members
    ) {}

    public function valuation(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'method' => ['sometimes', Rule::in(LibraryAssetDepreciation::METHODS)],
            'as_of' => ['sometimes', 'nullable', 'date'],
        ]);

        try {
            $report = $this->assets->valuationReport(
                $request->user()->tenant_id,
                $validated['method'] ?? LibraryAssetDepreciation::METHOD_PURCHASE_PRICE,
                ! empty($validated['as_of']) ? Carbon::parse($validated['as_of']) : null
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    public function depreciation(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'rate_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $year = (int) ($validated['year'] ?? now()->year);
        $rate = isset($validated['rate_percent']) ? (float) $validated['rate_percent'] : null;

        try {
            $report = $this->assets->annualReport(
                $request->user()->tenant_id,
                $year,
                LibraryAssetDepreciation::METHOD_DEPRECIATION,
                $rate
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    public function annualReport(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'method' => ['sometimes', Rule::in(LibraryAssetDepreciation::METHODS)],
            'rate_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $year = (int) ($validated['year'] ?? now()->year);
        $rate = isset($validated['rate_percent']) ? (float) $validated['rate_percent'] : null;

        try {
            $report = $this->assets->annualReport(
                $request->user()->tenant_id,
                $year,
                $validated['method'] ?? LibraryAssetDepreciation::METHOD_DEPRECIATION,
                $rate
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    public function indexAnnualRecords(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $query = LibraryAssetDepreciation::where('tenant_id', $tenant->id)
            ->with(['generator:id,name_bn,name_en']);

        if ($year = $request->query('year')) {
            $query->where('year', (int) $year);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('year')->paginate($perPage),
        ]);
    }

    public function generateAnnualRecord(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'method' => ['sometimes', Rule::in(LibraryAssetDepreciation::METHODS)],
            'rate_percent' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $record = $this->assets->generateAnnualRecord(
                $tenant->id,
                (int) $validated['year'],
                $validated['method'] ?? LibraryAssetDepreciation::METHOD_DEPRECIATION,
                $request->user()->id,
                isset($validated['rate_percent']) ? (float) $validated['rate_percent'] : null,
                $validated['notes'] ?? null
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Annual library asset report generated.',
            'data' => $record,
        ], 201);
    }

    public function showAnnualRecord(Request $request, LibraryAssetDepreciation $record): JsonResponse
    {
        $this->ensureLibraryTenant($request, $record->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $record->load(['generator:id,name_bn,name_en']);

        return response()->json([
            'status' => 'success',
            'data' => $record,
        ]);
    }

    public function markAnnualRecordRecorded(Request $request, LibraryAssetDepreciation $record): JsonResponse
    {
        $this->ensureLibraryTenant($request, $record->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'accounts_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        try {
            $record = $this->assets->markRecorded($record, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Asset value recorded locally. Accounting module posting reference saved.',
            'data' => $record,
        ]);
    }

    private function ensureStaff(Request $request): ?JsonResponse
    {
        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can view asset valuation and depreciation.', 403);
        }

        return null;
    }
}
