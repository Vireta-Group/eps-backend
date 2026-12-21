<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibraryDamageAssessment;
use App\Models\LibraryDamageDispute;
use App\Models\LibraryFine;
use App\Models\LibraryFinePayment;
use App\Models\LibraryFineWaiver;
use App\Models\LibraryMember;
use App\Services\Library\LibraryFineService;
use App\Services\Library\LibraryMemberService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 110)]
class LibraryFineController extends Controller
{
    use ResolvesLibraryMember;

    public function __construct(
        protected LibraryFineService $fines,
        protected LibraryMemberService $members
    ) {}

    // ── Dashboard ───────────────────────────────────────────────

    public function dashboard(Request $request): JsonResponse
    {
        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can view the fine dashboard.', 403);
        }

        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->fines->fineDashboard($tenant->id),
        ]);
    }

    // ── Fines / Statement ───────────────────────────────────────

    public function indexFines(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryFine::where('tenant_id', $tenant->id)
            ->with([
                'member:id,member_id,member_type,name_bn,name_en,class_id,phone',
                'book:id,title_bn,title_en',
                'copy:id,accession_number,barcode,purchase_price',
                'issue:id,issue_number,issue_date,due_date,return_date,status,overdue_days,fine_per_day',
            ])
            ->withCount(['payments', 'waivers', 'disputes']);

        if (! $this->members->canActOnBehalf($request->user())) {
            $own = $this->members->resolveMemberForUser($request->user());
            if (! $own) {
                return $this->libraryError('No library member profile is linked to this account.', 403);
            }
            $query->where('member_id', $own->id);
        } elseif ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? '00000000-0000-0000-0000-000000000000');
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($type = $request->query('type')) {
            $query->where('type', $type);
        }
        if ($issueId = $request->query('issue_id')) {
            $query->where('issue_id', $issueId);
        }
        if ($fromDate = $request->query('from_date')) {
            $query->whereDate('fine_date', '>=', $fromDate);
        }
        if ($toDate = $request->query('to_date')) {
            $query->whereDate('fine_date', '<=', $toDate);
        }
        if ($request->boolean('outstanding_only')) {
            $query->whereIn('status', [LibraryFine::STATUS_PENDING, LibraryFine::STATUS_PARTIAL]);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('created_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function showFine(Request $request, LibraryFine $fine): JsonResponse
    {
        $this->ensureLibraryTenant($request, $fine->tenant_id);

        if (! $this->canAccessMemberRecord($request, $fine->member_id)) {
            return $this->libraryError('Fine not found.', 404);
        }

        $fine->load([
            'member:id,member_id,member_type,name_bn,name_en,class_id,section_id,department,phone,email',
            'book:id,title_bn,title_en',
            'copy:id,accession_number,barcode,purchase_price,condition,status',
            'issue:id,issue_number,issue_date,issued_at,due_date,return_date,returned_at,status,overdue_days,renewal_count,condition_at_issue,condition_at_return',
            'payments.receiver:id,name_bn,name_en',
            'waivers.requester:id,name_bn,name_en',
            'waivers.approver:id,name_bn,name_en',
            'waivers.rejecter:id,name_bn,name_en',
            'disputes.reviewer:id,name_bn,name_en',
            'disputes.assessment',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $fine,
        ]);
    }

    public function memberStatement(Request $request, LibraryMember $member): JsonResponse
    {
        $this->ensureLibraryTenant($request, $member->tenant_id);

        if (! $this->canAccessMemberRecord($request, $member)) {
            return $this->libraryError('You are not allowed to view this member.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->fines->statementForMember($member),
        ]);
    }

    // ── Payments ────────────────────────────────────────────────

    public function recordPayment(Request $request, LibraryFine $fine): JsonResponse
    {
        $this->ensureLibraryTenant($request, $fine->tenant_id);

        $isStaff = $this->members->canActOnBehalf($request->user());
        if (! $isStaff && ! $this->canAccessMemberRecord($request, $fine->member_id)) {
            return $this->libraryError('Fine not found.', 404);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'payment_method' => ['sometimes', 'nullable', Rule::in(LibraryFine::PAYMENT_METHODS)],
            'reference_no' => ['sometimes', 'nullable', 'string', 'max:100'],
            'paid_at' => ['sometimes', 'nullable', 'date'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $method = $validated['payment_method'] ?? 'cash';

        if (! $isStaff) {
            if ($method !== 'wallet') {
                return $this->libraryError('Members can pay library fines via wallet only. Please use the counter for cash or online payment.', 403);
            }
            unset($validated['paid_at']);
        }

        $validated['payment_method'] = $method;

        try {
            $payment = $this->fines->recordPayment($fine, $validated, $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $payment->load(['fine:id,fine_number,type,total_amount,paid_amount,waived_amount,balance_amount,status', 'member:id,member_id,member_type,name_bn,name_en', 'receiver:id,name_bn,name_en']);

        return response()->json([
            'status' => 'success',
            'message' => 'Fine payment recorded.',
            'data' => [
                'payment' => $payment,
                'receipt' => $this->fines->receiptData($payment),
                'fine' => $fine->fresh(),
            ],
        ], 201);
    }

    public function indexPayments(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryFinePayment::where('tenant_id', $tenant->id)
            ->with([
                'member:id,member_id,member_type,name_bn,name_en',
                'fine:id,fine_number,type,total_amount,paid_amount,waived_amount,balance_amount,status',
                'receiver:id,name_bn,name_en',
            ]);

        if (! $this->members->canActOnBehalf($request->user())) {
            $own = $this->members->resolveMemberForUser($request->user());
            if (! $own) {
                return $this->libraryError('No library member profile is linked to this account.', 403);
            }
            $query->where('member_id', $own->id);
        } elseif ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? '00000000-0000-0000-0000-000000000000');
        }

        if ($fineId = $request->query('fine_id')) {
            $query->where('fine_id', $fineId);
        }
        if ($method = $request->query('payment_method')) {
            $query->where('payment_method', $method);
        }
        if ($fromDate = $request->query('from_date')) {
            $query->whereDate('paid_at', '>=', $fromDate);
        }
        if ($toDate = $request->query('to_date')) {
            $query->whereDate('paid_at', '<=', $toDate);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('paid_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function paymentReceipt(Request $request, LibraryFinePayment $payment): JsonResponse
    {
        $this->ensureLibraryTenant($request, $payment->tenant_id);

        if (! $this->canAccessMemberRecord($request, $payment->member_id)) {
            return $this->libraryError('Payment receipt not found.', 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->fines->receiptData($payment),
        ]);
    }

    // ── Waivers ─────────────────────────────────────────────────

    public function recordWaiver(Request $request, LibraryFine $fine): JsonResponse
    {
        $this->ensureLibraryTenant($request, $fine->tenant_id);

        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can waive fines.', 403);
        }

        $validated = $request->validate([
            'waiver_type' => ['required', Rule::in(LibraryFineWaiver::TYPES)],
            'waiver_value' => ['required_if:waiver_type,partial,percentage', 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'reason_category' => ['required', Rule::in(LibraryFineWaiver::REASON_CATEGORIES)],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $waiver = $this->fines->waiveFine($fine, $validated, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $needsApproval = $waiver->status === LibraryFineWaiver::STATUS_PENDING;

        return response()->json([
            'status' => 'success',
            'message' => $needsApproval
                ? 'Waiver request submitted for admin approval.'
                : 'Fine waiver approved and applied.',
            'data' => [
                'waiver' => $waiver->load([
                    'member:id,member_id,member_type,name_bn,name_en',
                    'requester:id,name_bn,name_en',
                    'approver:id,name_bn,name_en',
                ]),
                'fine' => $fine->fresh(),
            ],
        ], 201);
    }

    public function indexWaivers(Request $request): JsonResponse
    {
        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can view fine waivers.', 403);
        }

        $tenant = $request->user()->tenant;

        $query = LibraryFineWaiver::where('tenant_id', $tenant->id)
            ->with([
                'fine:id,fine_number,type,member_id,book_id,issue_id,overdue_days,total_amount,waived_amount,paid_amount,balance_amount,status',
                'fine.book:id,title_bn,title_en',
                'member:id,member_id,member_type,name_bn,name_en',
                'requester:id,name_bn,name_en',
                'approver:id,name_bn,name_en',
                'rejecter:id,name_bn,name_en',
            ]);

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($category = $request->query('reason_category')) {
            $query->where('reason_category', $category);
        }
        if ($fineId = $request->query('fine_id')) {
            $query->where('fine_id', $fineId);
        }
        if ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? '00000000-0000-0000-0000-000000000000');
        }
        if ($request->filled('month') && $request->filled('year')) {
            $start = Carbon::create((int) $request->query('year'), (int) $request->query('month'), 1)->startOfMonth();
            $query->whereBetween('created_at', [$start, $start->copy()->endOfMonth()]);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('created_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function approveWaiver(Request $request, LibraryFineWaiver $waiver): JsonResponse
    {
        $this->ensureLibraryTenant($request, $waiver->tenant_id);

        if (! $this->fines->userIsAdmin($request->user())) {
            return $this->libraryError('Only admin can approve fine waivers.', 403);
        }

        try {
            $waiver = $this->fines->approveWaiver($waiver, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $fine = $waiver->fine()->first();

        return response()->json([
            'status' => 'success',
            'message' => 'Waiver approved and applied.',
            'data' => [
                'waiver' => $waiver->load([
                    'member:id,member_id,member_type,name_bn,name_en',
                    'requester:id,name_bn,name_en',
                    'approver:id,name_bn,name_en',
                ]),
                'fine' => $fine?->fresh(),
            ],
        ]);
    }

    public function rejectWaiver(Request $request, LibraryFineWaiver $waiver): JsonResponse
    {
        $this->ensureLibraryTenant($request, $waiver->tenant_id);

        if (! $this->fines->userIsAdmin($request->user())) {
            return $this->libraryError('Only admin can reject fine waivers.', 403);
        }

        $validated = $request->validate([
            'rejection_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $reason = $validated['rejection_reason'] ?? $validated['reason'] ?? null;

        try {
            $waiver = $this->fines->rejectWaiver($waiver, $request->user(), $reason);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Waiver rejected.',
            'data' => $waiver->load([
                'member:id,member_id,member_type,name_bn,name_en',
                'requester:id,name_bn,name_en',
                'rejecter:id,name_bn,name_en',
            ]),
        ]);
    }

    public function monthlyWaiverReport(Request $request): JsonResponse
    {
        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can view waiver reports.', 403);
        }

        $validated = $request->validate([
            'month' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:12'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->fines->monthlyWaiveReport(
                $tenant->id,
                isset($validated['month']) ? (int) $validated['month'] : null,
                isset($validated['year']) ? (int) $validated['year'] : null
            ),
        ]);
    }

    // ── Damage Disputes ─────────────────────────────────────────

    public function createDispute(Request $request, LibraryFine $fine): JsonResponse
    {
        $this->ensureLibraryTenant($request, $fine->tenant_id);

        $context = $this->resolveMemberContext($request, $this->members);
        if (! $context['member']) {
            return $this->libraryError($context['error'], $context['status']);
        }

        $member = $context['member'];
        if ($fine->member_id !== $member->id) {
            return $this->libraryError('This fine does not belong to this member.', 403);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:4000'],
            'evidence_photo_paths' => ['sometimes', 'array'],
            'evidence_photo_paths.*' => ['string', 'max:500'],
            'evidence_photos' => ['sometimes', 'array', 'max:5'],
            'evidence_photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ]);

        $uploaded = $this->storeUploadedEvidence($request, 'evidence_photos', $fine->tenant_id);
        $validated['evidence_photo_paths'] = array_values(array_unique(array_merge(
            $validated['evidence_photo_paths'] ?? [],
            $uploaded
        )));
        unset($validated['evidence_photos']);

        try {
            $dispute = $this->fines->createDamageDispute($fine, $member, $validated);
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        $dispute->load([
            'assessment:id,issue_id,condition_category,before_condition,after_condition,description,photo_paths,repair_estimate,book_price,fine_amount,assessed_at',
            'fine:id,fine_number,type,total_amount,waived_amount,paid_amount,balance_amount,status',
            'member:id,member_id,member_type,name_bn,name_en',
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Damage fine dispute submitted. The decision will be final after review.',
            'data' => $dispute,
        ], 201);
    }

    public function indexDamageDisputes(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryDamageDispute::where('tenant_id', $tenant->id)
            ->with([
                'fine:id,fine_number,type,total_amount,waived_amount,paid_amount,balance_amount,status',
                'assessment:id,issue_id,condition_category,before_condition,after_condition,description,photo_paths,repair_estimate,book_price,fine_amount,assessed_at',
                'member:id,member_id,member_type,name_bn,name_en',
                'reviewer:id,name_bn,name_en',
            ]);

        if (! $this->members->canActOnBehalf($request->user())) {
            $own = $this->members->resolveMemberForUser($request->user());
            if (! $own) {
                return $this->libraryError('No library member profile is linked to this account.', 403);
            }
            $query->where('member_id', $own->id);
        } elseif ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? '00000000-0000-0000-0000-000000000000');
        }

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($fineId = $request->query('fine_id')) {
            $query->where('fine_id', $fineId);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('created_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function reviewDamageDispute(Request $request, LibraryDamageDispute $dispute): JsonResponse
    {
        $this->ensureLibraryTenant($request, $dispute->tenant_id);

        if (! $this->members->canActOnBehalf($request->user())) {
            return $this->libraryError('Only library staff can review damage disputes.', 403);
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(LibraryDamageDispute::DECISIONS)],
            'waived_amount' => ['required_if:decision,partially_waived', 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'decision_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $dispute = $this->fines->reviewDamageDispute($dispute, $validated, $request->user());
        } catch (InvalidArgumentException $e) {
            return $this->libraryError($e->getMessage(), 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Damage dispute reviewed. Decision is final.',
            'data' => [
                'dispute' => $dispute->load([
                    'fine:id,fine_number,type,total_amount,waived_amount,paid_amount,balance_amount,status',
                    'assessment:id,issue_id,condition_category,before_condition,after_condition,description,photo_paths,repair_estimate,book_price,fine_amount,assessed_at',
                    'member:id,member_id,member_type,name_bn,name_en',
                    'reviewer:id,name_bn,name_en',
                ]),
                'fine' => $dispute->fine?->fresh(),
            ],
        ]);
    }

    // ── Damage Assessments ──────────────────────────────────────

    public function indexDamageAssessments(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $query = LibraryDamageAssessment::where('tenant_id', $tenant->id)
            ->with([
                'issue:id,issue_number,issue_date,due_date,return_date,status,condition_at_issue,condition_at_return',
                'member:id,member_id,member_type,name_bn,name_en',
                'book:id,title_bn,title_en',
                'copy:id,accession_number,barcode,purchase_price,condition,status',
                'fine:id,fine_number,type,total_amount,waived_amount,paid_amount,balance_amount,status',
                'disputes:id,damage_assessment_id,fine_id,member_id,status,waived_amount,created_at',
            ]);

        if (! $this->members->canActOnBehalf($request->user())) {
            $own = $this->members->resolveMemberForUser($request->user());
            if (! $own) {
                return $this->libraryError('No library member profile is linked to this account.', 403);
            }
            $query->where('member_id', $own->id);
        } elseif ($memberIdentifier = $request->query('member_id')) {
            $member = $this->members->findByIdentifier($tenant->id, (string) $memberIdentifier);
            $query->where('member_id', $member?->id ?? '00000000-0000-0000-0000-000000000000');
        }

        if ($category = $request->query('condition_category')) {
            $query->where('condition_category', $category);
        }
        if ($issueId = $request->query('issue_id')) {
            $query->where('issue_id', $issueId);
        }
        if ($fromDate = $request->query('from_date')) {
            $query->whereDate('assessed_at', '>=', $fromDate);
        }
        if ($toDate = $request->query('to_date')) {
            $query->whereDate('assessed_at', '<=', $toDate);
        }

        $perPage = min(100, max(1, (int) $request->query('per_page', 20)));
        $paginator = $query->orderByDesc('assessed_at')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator,
        ]);
    }

    public function showDamageAssessment(Request $request, LibraryDamageAssessment $assessment): JsonResponse
    {
        $this->ensureLibraryTenant($request, $assessment->tenant_id);

        if (! $this->canAccessMemberRecord($request, $assessment->member_id)) {
            return $this->libraryError('Damage assessment not found.', 404);
        }

        $assessment->load([
            'issue:id,issue_number,issue_date,due_date,return_date,status,condition_at_issue,condition_at_return,return_condition_notes,notes',
            'member:id,member_id,member_type,name_bn,name_en,class_id,phone',
            'book:id,title_bn,title_en',
            'copy:id,accession_number,barcode,purchase_price,condition,status',
            'fine:id,fine_number,type,total_amount,waived_amount,paid_amount,balance_amount,status',
            'assessor:id,name_bn,name_en',
            'disputes.reviewer:id,name_bn,name_en',
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'assessment' => $assessment,
                'condition_comparison' => [
                    'before' => $assessment->before_condition ?: $assessment->issue?->condition_at_issue,
                    'after' => $assessment->after_condition ?: $assessment->issue?->condition_at_return,
                ],
            ],
        ]);
    }

    // ── Internal helpers ────────────────────────────────────────

    private function canAccessMemberRecord(Request $request, LibraryMember|string $member): bool
    {
        if ($this->members->canActOnBehalf($request->user())) {
            return true;
        }

        $memberId = $member instanceof LibraryMember ? $member->id : $member;
        $own = $this->members->resolveMemberForUser($request->user());

        return $own !== null && $own->id === $memberId;
    }

    /**
     * @return array<int, string>
     */
    private function storeUploadedEvidence(Request $request, string $field, string $tenantId): array
    {
        if (! $request->hasFile($field)) {
            return [];
        }

        $files = $request->file($field);
        $files = is_array($files) ? $files : [$files];
        $paths = [];

        foreach ($files as $file) {
            if (! $file || ! $file->isValid()) {
                continue;
            }
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $filename = 'evidence_'.Str::uuid()->toString().'.'.$ext;
            $paths[] = $file->storeAs("library/{$tenantId}/damage-dispute-evidence", $filename, 'public');
        }

        return $paths;
    }
}
