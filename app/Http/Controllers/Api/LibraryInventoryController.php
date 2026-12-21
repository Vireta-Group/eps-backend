<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryBookCopy;
use App\Models\LibraryPurchaseRecommendation;
use App\Models\LibraryPurchaseRequest;
use App\Models\LibraryShelf;
use App\Models\LibraryStockVerification;
use App\Models\LibraryStockVerificationItem;
use App\Models\LibraryWeedingRecommendation;
use App\Models\LibraryWithdrawal;
use App\Services\Library\LibraryInventoryService;
use App\Services\Library\LibraryMemberService;
use App\Services\Library\SpreadsheetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 117)]
class LibraryInventoryController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryInventoryService $inventory,
        protected LibraryMemberService $members,
        protected SpreadsheetService $spreadsheets
    ) {}

    // ── Stock Verification ──────────────────────────────────────

    public function indexVerifications(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $query = LibraryStockVerification::where('tenant_id', $tenant->id)
            ->with(['shelf:id,section_name,row_name,shelf_name,position,location_code', 'conductor:id,name_bn,name_en'])
            ->withCount('items');

        if ($type = $request->query('verification_type')) {
            $query->where('verification_type', $type);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($request->query('scheduled_from')) {
            $query->whereDate('scheduled_date', '>=', $request->query('scheduled_from'));
        }
        if ($request->query('scheduled_to')) {
            $query->whereDate('scheduled_date', '<=', $request->query('scheduled_to'));
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('created_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function verificationSchedule(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $query = LibraryStockVerification::where('tenant_id', $tenant->id)
            ->where('status', LibraryStockVerification::STATUS_PLANNED)
            ->whereNotNull('scheduled_date')
            ->with(['shelf:id,section_name,row_name,shelf_name,position,location_code']);

        if ($year = $request->query('year')) {
            $query->whereYear('scheduled_date', (int) $year);
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderBy('scheduled_date')->get(),
        ]);
    }

    public function storeVerification(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'verification_type' => ['sometimes', Rule::in(LibraryStockVerification::TYPES)],
            'scope_type' => ['sometimes', Rule::in(LibraryStockVerification::SCOPE_TYPES)],
            'section_name' => ['required_if:scope_type,section', 'nullable', 'string', 'max:100'],
            'shelf_id' => [
                'required_if:scope_type,shelf',
                'nullable',
                'uuid',
                Rule::exists('library_shelves', 'id')->where('tenant_id', $tenant->id),
            ],
            'sample_size' => ['required_if:verification_type,random_sampling', 'nullable', 'integer', 'min:1', 'max:100000'],
            'scheduled_date' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        if (($validated['scope_type'] ?? 'all') === 'section' && ! empty($validated['section_name'])) {
            $exists = LibraryShelf::where('tenant_id', $tenant->id)
                ->where('section_name', $validated['section_name'])
                ->exists();
            if (! $exists) {
                return $this->libraryError('No shelves found for the selected section.', 422);
            }
        }

        $verification = $this->inventory->createVerification($tenant->id, $validated, $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Stock verification scheduled.',
            'data' => $verification,
        ], 201);
    }

    public function showVerification(Request $request, LibraryStockVerification $verification): JsonResponse
    {
        $this->ensureLibraryTenant($request, $verification->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $verification->load([
            'shelf:id,section_name,row_name,shelf_name,position,location_code',
            'conductor:id,name_bn,name_en',
        ]);

        $itemsQuery = LibraryStockVerificationItem::where('verification_id', $verification->id)
            ->with([
                'copy:id,accession_number,barcode,status,condition,shelf_id',
                'copy.shelf:id,section_name,row_name,shelf_name,position,location_code',
                'book:id,title_bn,title_en',
                'book.authors:id,book_id,name,name_bn,role,display_order',
            ]);

        if ($status = $request->query('verification_status')) {
            $itemsQuery->where('verification_status', $status);
        }
        if ($resolution = $request->query('resolution')) {
            $itemsQuery->where('resolution', $resolution);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 50)));
        $items = $itemsQuery->orderBy('verification_status')
            ->orderBy('accession_number')
            ->paginate($perPage);

        $data = [
            'verification' => $verification,
            'items' => $items,
        ];

        if (in_array($verification->status, [
            LibraryStockVerification::STATUS_COMPLETED,
            LibraryStockVerification::STATUS_ARCHIVED,
        ], true)) {
            $data['discrepancy_report'] = $this->inventory->discrepancyReport($verification);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function startVerification(Request $request, LibraryStockVerification $verification): JsonResponse
    {
        $this->ensureLibraryTenant($request, $verification->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        try {
            $verification = $this->inventory->startVerification($verification, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Stock verification started. Expected item list snapped.',
            'data' => $verification,
        ]);
    }

    public function scanVerification(Request $request, LibraryStockVerification $verification): JsonResponse
    {
        $this->ensureLibraryTenant($request, $verification->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'code' => ['required_without_all:barcode,accession_number,copy_id', 'nullable', 'string', 'max:4000'],
            'barcode' => ['required_without_all:code,accession_number,copy_id', 'nullable', 'string', 'max:120'],
            'accession_number' => ['required_without_all:code,barcode,copy_id', 'nullable', 'string', 'max:120'],
            'copy_id' => ['required_without_all:code,barcode,accession_number', 'nullable', 'uuid'],
        ]);

        try {
            $result = $this->inventory->scanVerificationItem($verification, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Item scanned.',
            'data' => $result,
        ]);
    }

    public function completeVerification(Request $request, LibraryStockVerification $verification): JsonResponse
    {
        $this->ensureLibraryTenant($request, $verification->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        try {
            $verification = $this->inventory->completeVerification($verification, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Stock verification completed and discrepancy report generated.',
            'data' => $verification,
        ]);
    }

    public function verificationDiscrepancyReport(Request $request, LibraryStockVerification $verification): JsonResponse
    {
        $this->ensureLibraryTenant($request, $verification->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->inventory->discrepancyReport($verification),
        ]);
    }

    public function resolveVerificationItem(
        Request $request,
        LibraryStockVerification $verification,
        LibraryStockVerificationItem $item
    ): JsonResponse {
        $this->ensureLibraryTenant($request, $verification->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'resolution' => ['required', Rule::in(LibraryStockVerificationItem::RESOLUTIONS)],
            'resolution_reason' => [
                'required_if:resolution,adjusted_lost,adjusted_withdrawn',
                'nullable',
                'string',
                'max:2000',
            ],
        ]);

        try {
            $item = $this->inventory->resolveVerificationItem($verification, $item, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Discrepancy item updated.',
            'data' => $item,
        ]);
    }

    public function archiveVerification(Request $request, LibraryStockVerification $verification): JsonResponse
    {
        $this->ensureLibraryTenant($request, $verification->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        try {
            $verification = $this->inventory->archiveVerification($verification, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Stock verification report archived.',
            'data' => $verification,
        ]);
    }

    // ── Weeding ─────────────────────────────────────────────────

    public function indexWeeding(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $query = LibraryWeedingRecommendation::where('tenant_id', $tenant->id)
            ->with([
                'book:id,title_bn,title_en,publication_year',
                'book.authors:id,book_id,name,name_bn,role,display_order',
                'copy:id,accession_number,barcode,status,condition,purchase_date,shelf_id',
                'copy.shelf:id,section_name,row_name,shelf_name,position,location_code',
                'reviewer:id,name_bn,name_en',
                'withdrawal:id,copy_id,disposal_method,disposal_date,disposal_income,income_recorded_at',
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($bookId = $request->query('book_id')) {
            $query->where('book_id', $bookId);
        }
        if ($request->query('condition')) {
            $query->where('copy_condition', $request->query('condition'));
        }
        if ($request->boolean('pending_only')) {
            $query->where('status', LibraryWeedingRecommendation::STATUS_PENDING);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('created_at')->paginate($perPage),
        ]);
    }

    public function generateWeeding(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $summary = $this->inventory->generateWeedingRecommendations($tenant->id, $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Weeding recommendations generated.',
            'data' => $summary,
        ]);
    }

    public function showWeeding(Request $request, LibraryWeedingRecommendation $recommendation): JsonResponse
    {
        $this->ensureLibraryTenant($request, $recommendation->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $recommendation->load([
            'book:id,title_bn,title_en,publication_year,edition',
            'book.authors:id,book_id,name,name_bn,role,display_order',
            'copy:id,accession_number,barcode,status,condition,purchase_date,shelf_id',
            'copy.shelf:id,section_name,row_name,shelf_name,position,location_code',
            'reviewer:id,name_bn,name_en',
            'withdrawal',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $recommendation,
        ]);
    }

    public function reviewWeeding(Request $request, LibraryWeedingRecommendation $recommendation): JsonResponse
    {
        $this->ensureLibraryTenant($request, $recommendation->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'dismiss'])],
            'review_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $recommendation = $this->inventory->reviewWeedingRecommendation(
                $recommendation,
                $validated,
                $request->user()->id
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => $validated['action'] === 'approve'
                ? 'Weeding recommendation approved. Proceed with withdrawal.'
                : 'Weeding recommendation dismissed.',
            'data' => $recommendation,
        ]);
    }

    // ── Withdrawal / Disposal ───────────────────────────────────

    public function indexWithdrawals(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $query = LibraryWithdrawal::where('tenant_id', $tenant->id)
            ->with([
                'copy:id,accession_number,barcode,status,condition,purchase_price',
                'book:id,title_bn,title_en',
                'book.authors:id,book_id,name,name_bn,role,display_order',
                'recommendation:id,copy_id,status,reason',
                'withdrawer:id,name_bn,name_en',
            ]);

        if ($method = $request->query('disposal_method')) {
            $query->where('disposal_method', $method);
        }
        if ($reason = $request->query('withdrawal_reason')) {
            $query->where('withdrawal_reason', $reason);
        }
        if ($from = $request->query('from_date')) {
            $query->whereDate('disposal_date', '>=', $from);
        }
        if ($to = $request->query('to_date')) {
            $query->whereDate('disposal_date', '<=', $to);
        }
        if ($bookId = $request->query('book_id')) {
            $query->where('book_id', $bookId);
        }
        if ($request->query('income_pending') !== null && $request->boolean('income_pending')) {
            $query->where('disposal_income', '>', 0)->whereNull('income_recorded_at');
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('disposal_date')->orderByDesc('created_at')->paginate($perPage),
        ]);
    }

    public function withdrawalArchive(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;

        $query = LibraryBookCopy::where('tenant_id', $tenant->id)
            ->where('status', LibraryBookCopy::STATUS_WITHDRAWN)
            ->with([
                'book:id,title_bn,title_en,publication_year',
                'book.authors:id,book_id,name,name_bn,role,display_order',
                'shelf:id,section_name,row_name,shelf_name,position,location_code',
            ]);

        if ($search = trim((string) $request->query('search', ''))) {
            $like = "%{$search}%";
            $query->where(function ($q) use ($like) {
                $q->where('accession_number', 'ilike', $like)
                    ->orWhere('barcode', 'ilike', $like)
                    ->orWhereHas('book', fn ($b) => $b->where('title_bn', 'ilike', $like)->orWhere('title_en', 'ilike', $like));
            });
        }

        $withdrawalQuery = LibraryWithdrawal::where('tenant_id', $tenant->id);
        if ($from = $request->query('from_date')) {
            $withdrawalQuery->whereDate('disposal_date', '>=', $from);
        }
        if ($to = $request->query('to_date')) {
            $withdrawalQuery->whereDate('disposal_date', '<=', $to);
        }
        if ($method = $request->query('disposal_method')) {
            $withdrawalQuery->where('disposal_method', $method);
        }
        if ($request->query('from_date') || $request->query('to_date') || $method) {
            $query->whereIn('id', $withdrawalQuery->pluck('copy_id')->all());
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('updated_at')->paginate($perPage);

        $copyIds = collect($paginator->items())->pluck('id')->all();
        $withdrawals = LibraryWithdrawal::where('tenant_id', $tenant->id)
            ->whereIn('copy_id', $copyIds)
            ->with('withdrawer:id,name_bn,name_en')
            ->get()
            ->keyBy('copy_id');

        $paginator->through(function (LibraryBookCopy $copy) use ($withdrawals) {
            $withdrawal = $withdrawals->get($copy->id);

            return [
                'copy_id' => $copy->id,
                'accession_number' => $copy->accession_number,
                'barcode' => $copy->barcode,
                'book_id' => $copy->book_id,
                'book_title' => $copy->book?->displayTitle(),
                'authors' => $copy->book?->authorsByRole('author') ?? [],
                'publication_year' => $copy->book?->publication_year,
                'shelf_location' => $copy->shelf?->locationLabel(),
                'purchase_price' => $copy->purchase_price !== null ? (float) $copy->purchase_price : null,
                'withdrawn_at' => $copy->updated_at?->toIso8601String(),
                'withdrawal_id' => $withdrawal?->id,
                'withdrawal_reason' => $withdrawal?->withdrawal_reason,
                'reason_notes' => $withdrawal?->reason_notes,
                'disposal_method' => $withdrawal?->disposal_method,
                'disposal_date' => $withdrawal?->disposal_date?->toDateString(),
                'disposal_notes' => $withdrawal?->disposal_notes,
                'buyer_or_recipient' => $withdrawal?->buyer_or_recipient,
                'disposal_income' => $withdrawal ? (float) $withdrawal->disposal_income : 0.0,
                'income_recorded_at' => $withdrawal?->income_recorded_at?->toIso8601String(),
                'income_reference' => $withdrawal?->income_reference,
                'withdrawn_by' => $withdrawal?->withdrawer?->name_bn ?: $withdrawal?->withdrawer?->name_en,
            ];
        });

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function storeWithdrawal(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $validated = $request->validate([
            'copy_id' => [
                'required',
                'uuid',
                Rule::exists('library_book_copies', 'id')->where('tenant_id', $tenant->id),
            ],
            'weeding_recommendation_id' => [
                'sometimes',
                'nullable',
                'uuid',
                Rule::exists('library_weeding_recommendations', 'id')->where('tenant_id', $tenant->id),
            ],
            'withdrawal_reason' => ['required', Rule::in(LibraryWithdrawal::REASONS)],
            'reason_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'disposal_method' => ['required', Rule::in(LibraryWithdrawal::DISPOSAL_METHODS)],
            'disposal_date' => ['sometimes', 'nullable', 'date'],
            'disposal_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'buyer_or_recipient' => ['sometimes', 'nullable', 'string', 'max:200'],
            'disposal_income' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);

        if ($validated['disposal_method'] === 'sell' && empty($validated['buyer_or_recipient'])) {
            return $this->libraryError('Buyer name is required for a sell disposal.', 422);
        }

        try {
            $withdrawal = $this->inventory->createWithdrawal($tenant->id, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Book copy withdrawn and disposal recorded.',
            'data' => $withdrawal,
        ], 201);
    }

    public function showWithdrawal(Request $request, LibraryWithdrawal $withdrawal): JsonResponse
    {
        $this->ensureLibraryTenant($request, $withdrawal->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $withdrawal->load([
            'copy:id,accession_number,barcode,status,condition,purchase_price,purchase_date,shelf_id',
            'copy.shelf:id,section_name,row_name,shelf_name,position,location_code',
            'book:id,title_bn,title_en',
            'book.authors:id,book_id,name,name_bn,role,display_order',
            'recommendation:id,copy_id,status,reason,criteria',
            'withdrawer:id,name_bn,name_en',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $withdrawal,
        ]);
    }

    public function recordDisposalIncome(Request $request, LibraryWithdrawal $withdrawal): JsonResponse
    {
        $this->ensureLibraryTenant($request, $withdrawal->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'income_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        try {
            $withdrawal = $this->inventory->markDisposalIncomeRecorded($withdrawal, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Disposal income marked as recorded. Accounts module posting reference saved.',
            'data' => $withdrawal,
        ]);
    }

    // ── Purchase Recommendations ────────────────────────────────

    public function indexPurchaseRecommendations(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $query = LibraryPurchaseRecommendation::where('tenant_id', $tenant->id)
            ->with([
                'book:id,title_bn,title_en',
                'book.authors:id,book_id,name,name_bn,role,display_order',
                'requester:id,name_bn,name_en',
                'purchaseRequest:id,recommendation_id,request_number,status',
            ]);

        foreach (['status', 'source', 'priority', 'demand_indicator'] as $filter) {
            if ($value = $request->query($filter)) {
                $query->where($filter, $value);
            }
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $like = "%{$search}%";
            $query->where(function ($q) use ($like) {
                $q->where('title', 'ilike', $like)
                    ->orWhere('author', 'ilike', $like)
                    ->orWhere('isbn', 'ilike', $like)
                    ->orWhere('subject', 'ilike', $like);
            });
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByRaw("CASE priority WHEN 'high' THEN 0 WHEN 'medium' THEN 1 ELSE 2 END")
            ->orderByDesc('demand_score')
            ->orderByDesc('created_at')
            ->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function generatePurchaseRecommendations(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $summary = $this->inventory->generatePurchaseRecommendations($tenant->id, $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase recommendations generated.',
            'data' => $summary,
        ]);
    }

    public function purchaseRecommendationReport(Request $request)
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $filters = $request->only(['status', 'source', 'priority', 'demand_indicator']);
        $report = $this->inventory->recommendationReport($tenant->id, $filters);

        if ($request->query('format') === 'csv') {
            $headers = [
                'Title', 'Author', 'ISBN', 'Subject', 'Class Level', 'Source',
                'Current Stock', 'Available Copies', 'Reservation Queue', 'Demand Indicator',
                'Recommended Quantity', 'Estimated Unit Cost', 'Estimated Total Cost',
                'Priority', 'Status', 'Reason',
            ];
            $rows = array_map(fn ($row) => [
                $row['title'],
                $row['author'],
                $row['isbn'],
                $row['subject'],
                $row['class_level'],
                $row['source'],
                $row['current_stock'],
                $row['available_copies'],
                $row['reservation_queue_count'],
                $row['demand_indicator'],
                $row['recommended_quantity'],
                $row['estimated_unit_cost'],
                $row['estimated_total_cost'],
                $row['priority'],
                $row['status'],
                $row['reason'],
            ], $report['rows']);

            $content = $this->spreadsheets->csvBytes($headers, $rows);
            $filename = 'library_purchase_recommendations_'.now()->format('Ymd_His').'.csv';

            return response($content, 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $report,
        ]);
    }

    public function storePurchaseRecommendation(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $validated = $request->validate([
            'book_id' => [
                'sometimes',
                'nullable',
                'uuid',
                Rule::exists('library_books', 'id')->where('tenant_id', $tenant->id),
            ],
            'title' => ['required_without:book_id', 'nullable', 'string', 'max:255'],
            'author' => ['sometimes', 'nullable', 'string', 'max:200'],
            'isbn' => ['sometimes', 'nullable', 'string', 'max:30'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:150'],
            'class_level' => ['sometimes', 'nullable', 'string', 'max:100'],
            'source' => ['required', Rule::in(LibraryPurchaseRecommendation::SOURCES)],
            'recommended_quantity' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'estimated_unit_cost' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'priority' => ['sometimes', Rule::in(LibraryPurchaseRecommendation::PRIORITIES)],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $recommendation = $this->inventory->createManualRecommendation($tenant->id, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase recommendation created.',
            'data' => $recommendation,
        ], 201);
    }

    public function showPurchaseRecommendation(Request $request, LibraryPurchaseRecommendation $recommendation): JsonResponse
    {
        $this->ensureLibraryTenant($request, $recommendation->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $recommendation->load([
            'book:id,title_bn,title_en,isbn10,isbn13,subject,class_level',
            'book.authors:id,book_id,name,name_bn,role,display_order',
            'requester:id,name_bn,name_en',
            'purchaseRequest.items',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $recommendation,
        ]);
    }

    public function dismissRecommendation(Request $request, LibraryPurchaseRecommendation $recommendation): JsonResponse
    {
        $this->ensureLibraryTenant($request, $recommendation->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        try {
            $recommendation = $this->inventory->dismissRecommendation($recommendation);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase recommendation dismissed.',
            'data' => $recommendation,
        ]);
    }

    // ── Purchase Requests ───────────────────────────────────────

    public function indexPurchaseRequests(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $query = LibraryPurchaseRequest::where('tenant_id', $tenant->id)
            ->with([
                'items',
                'recommendation:id,title,author,source,status',
                'requester:id,name_bn,name_en',
                'approver:id,name_bn,name_en',
                'receiver:id,name_bn,name_en',
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($priority = $request->query('priority')) {
            $query->where('priority', $priority);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('request_number', 'ilike', "%{$search}%")
                    ->orWhere('procurement_reference', 'ilike', "%{$search}%")
                    ->orWhereHas('items', fn ($i) => $i->where('title', 'ilike', "%{$search}%"));
            });
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));

        return response()->json([
            'status' => 'success',
            'data' => $query->orderByDesc('created_at')->paginate($perPage),
        ]);
    }

    public function storePurchaseRequest(Request $request): JsonResponse
    {
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $tenant = $request->user()->tenant;
        $validated = $request->validate([
            'recommendation_id' => [
                'required',
                'uuid',
                Rule::exists('library_purchase_recommendations', 'id')->where('tenant_id', $tenant->id),
            ],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $purchaseRequest = $this->inventory->createPurchaseRequest($tenant->id, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase request created from recommendation.',
            'data' => $purchaseRequest,
        ], 201);
    }

    public function showPurchaseRequest(Request $request, LibraryPurchaseRequest $purchaseRequest): JsonResponse
    {
        $this->ensureLibraryTenant($request, $purchaseRequest->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $purchaseRequest->load([
            'items.book:id,title_bn,title_en',
            'recommendation.book:id,title_bn,title_en',
            'requester:id,name_bn,name_en',
            'approver:id,name_bn,name_en',
            'receiver:id,name_bn,name_en',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $purchaseRequest,
        ]);
    }

    public function approvePurchaseRequest(Request $request, LibraryPurchaseRequest $purchaseRequest): JsonResponse
    {
        $this->ensureLibraryTenant($request, $purchaseRequest->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'procurement_reference' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        try {
            $purchaseRequest = $this->inventory->approvePurchaseRequest(
                $purchaseRequest,
                $validated,
                $request->user()->id
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase request approved and sent to procurement module.',
            'data' => $purchaseRequest,
        ]);
    }

    public function rejectPurchaseRequest(Request $request, LibraryPurchaseRequest $purchaseRequest): JsonResponse
    {
        $this->ensureLibraryTenant($request, $purchaseRequest->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $purchaseRequest = $this->inventory->rejectPurchaseRequest(
                $purchaseRequest,
                $validated,
                $request->user()->id
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchase request rejected.',
            'data' => $purchaseRequest,
        ]);
    }

    public function receivePurchaseRequest(Request $request, LibraryPurchaseRequest $purchaseRequest): JsonResponse
    {
        $this->ensureLibraryTenant($request, $purchaseRequest->tenant_id);
        if ($denied = $this->ensureStaff($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'purchase_date' => ['sometimes', 'nullable', 'date'],
            'vendor_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'actual_unit_cost' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'items' => ['sometimes', 'array'],
            'items.*.id' => [
                'required',
                'uuid',
                Rule::exists('library_purchase_request_items', 'id')
                    ->where('purchase_request_id', $purchaseRequest->id),
            ],
            'items.*.received_quantity' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'items.*.actual_unit_cost' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:9999999'],
            'items.*.vendor_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'items.*.notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $purchaseRequest = $this->inventory->receivePurchaseRequest(
                $purchaseRequest,
                $validated,
                $request->user()->id
            );
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Purchased copies received and stock updated.',
            'data' => $purchaseRequest,
        ]);
    }

    // ── Internal helpers ────────────────────────────────────────

    private function ensureStaff(Request $request): ?JsonResponse
    {
        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can manage inventory.', 403);
        }

        return null;
    }
}
