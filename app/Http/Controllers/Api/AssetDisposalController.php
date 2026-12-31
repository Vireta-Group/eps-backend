<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAssets;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetDisposal;
use App\Models\AssetDisposalCommittee;
use App\Models\AssetDisposalCommitteeMember;
use App\Services\Asset\AssetDisposalCommitteeService;
use App\Services\Asset\AssetDisposalService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Asset Management', description: 'Module 20 Phase 4: Asset Disposal - sale/scrap/donation/exchange/transfer/theft-loss disposal record, auto gain/loss calculation, threshold approval workflow, committee meeting/minutes/report/official approval, pre-disposal checklist, accounting posting, financial impact and annual summary; asset marked Disposed with historical reference.', weight: 181)]
class AssetDisposalController extends Controller
{
    use InteractsWithAssets;

    public function __construct(
        protected AssetDisposalService $disposals,
        protected AssetDisposalCommitteeService $committees
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->disposals->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->filterRules() + ['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        return $this->attempt(fn () => $this->disposals->index(
            $request->user()->tenant_id,
            $request->only([
                'search', 'status', 'disposal_type', 'disposal_method', 'category_id',
                'date_from', 'date_to', 'year', 'asset_id',
            ]),
            $this->perPage($request)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->disposalRules(true));

        return $this->attempt(fn () => $this->disposals->create(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Asset disposal request created successfully.', 201);
    }

    public function show(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->disposals->show($request->user()->tenant_id, $disposal));
    }

    public function update(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->disposalRules(false));

        return $this->attempt(fn () => $this->disposals->update(
            $request->user()->tenant_id,
            $disposal,
            $validated,
            $request->user()
        ), 'Asset disposal request updated successfully.');
    }

    public function submit(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->disposals->submit(
            $request->user()->tenant_id,
            $disposal,
            $request->user()
        ), 'Asset disposal request submitted for approval.');
    }

    public function decide(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject', 'defer', 'alternative'])],
            'comments' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'rejection_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'review_date' => ['sometimes', 'nullable', 'date'],
            'alternative_action' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(fn () => $this->disposals->decide(
            $request->user()->tenant_id,
            $disposal,
            $validated,
            $request->user()
        ), 'Asset disposal decision recorded successfully.');
    }

    public function approvals(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->disposals->approvals($request->user()->tenant_id, $disposal));
    }

    public function updateChecklist(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $rules = [];
        foreach (array_keys(AssetDisposal::CHECKLIST_KEYS) as $key) {
            $rules[$key] = ['sometimes', 'boolean'];
        }
        $validated = $request->validate($rules);

        return $this->attempt(fn () => $this->disposals->updateChecklist(
            $request->user()->tenant_id,
            $disposal,
            $validated,
            $request->user()
        ), 'Pre-disposal checklist updated successfully.');
    }

    public function confirm(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $rules = [
            'disposal_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'scrap_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'exchange_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'auto_post' => ['sometimes', 'boolean'],
            'disposed_by' => ['sometimes', 'nullable', 'uuid'],
            'payment_method' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::PAYMENT_METHODS))],
            'payment_date' => ['sometimes', 'nullable', 'date'],
            'witness_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'witness_contact' => ['sometimes', 'nullable', 'string', 'max:100'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'related_documents' => ['sometimes', 'nullable', 'array', 'max:20'],
            'supporting_evidence' => ['sometimes', 'nullable', 'array', 'max:20'],
        ];
        foreach (array_keys(AssetDisposal::CHECKLIST_KEYS) as $key) {
            $rules[$key] = ['sometimes', 'boolean'];
        }
        $validated = $request->validate($rules);

        return $this->attempt(fn () => $this->disposals->confirm(
            $request->user()->tenant_id,
            $disposal,
            $validated,
            $request->user()
        ), 'Asset disposal confirmed successfully.');
    }

    public function postAccounting(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'voucher_date' => ['sometimes', 'nullable', 'date'],
            'narration' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->attempt(fn () => $this->disposals->postAccounting(
            $request->user()->tenant_id,
            $disposal,
            $validated,
            $request->user()
        ), 'Asset disposal posted to accounts successfully.');
    }

    public function financialImpact(Request $request, string $disposal): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->disposals->financialImpact($request->user()->tenant_id, $disposal));
    }

    public function summary(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date', 'after_or_equal:date_from'],
        ]);

        return $this->attempt(fn () => $this->disposals->summary(
            $request->user()->tenant_id,
            $request->only(['year', 'date_from', 'date_to'])
        ));
    }

    public function committeeMeta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->committees->meta($request->user()->tenant_id));
    }

    public function committeeIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposalCommittee::STATUSES))],
            'disposal_id' => ['sometimes', 'nullable', 'uuid'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ]);

        return $this->attempt(fn () => $this->committees->index(
            $request->user()->tenant_id,
            $request->only(['search', 'status', 'disposal_id', 'date_from', 'date_to']),
            $this->perPage($request)
        ));
    }

    public function committeeStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->committeeRules(true));

        return $this->attempt(fn () => $this->committees->create(
            $request->user()->tenant_id,
            $validated,
            $request->user()
        ), 'Asset disposal committee created successfully.', 201);
    }

    public function committeeShow(Request $request, string $committee): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->committees->show($request->user()->tenant_id, $committee));
    }

    public function committeeUpdate(Request $request, string $committee): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->committeeRules(false));

        return $this->attempt(fn () => $this->committees->update(
            $request->user()->tenant_id,
            $committee,
            $validated,
            $request->user()
        ), 'Asset disposal committee updated successfully.');
    }

    public function addMember(Request $request, string $committee): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->memberRules());

        return $this->attempt(fn () => $this->committees->addMember(
            $request->user()->tenant_id,
            $committee,
            $validated,
            $request->user()
        ), 'Committee member added successfully.', 201);
    }

    public function updateMember(Request $request, string $committee, string $member): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate($this->memberRules());

        return $this->attempt(fn () => $this->committees->updateMember(
            $request->user()->tenant_id,
            $committee,
            $member,
            $validated,
            $request->user()
        ), 'Committee member updated successfully.');
    }

    public function removeMember(Request $request, string $committee, string $member): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->committees->removeMember(
            $request->user()->tenant_id,
            $committee,
            $member,
            $request->user()
        ), 'Committee member removed successfully.');
    }

    public function scheduleMeeting(Request $request, string $committee): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'meeting_scheduled_at' => ['required', 'date'],
            'meeting_location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'meeting_agenda' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->committees->scheduleMeeting(
            $request->user()->tenant_id,
            $committee,
            $validated,
            $request->user()
        ), 'Committee meeting scheduled successfully.');
    }

    public function recordMinutes(Request $request, string $committee): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'minutes' => ['required', 'string', 'max:10000'],
            'meeting_held_at' => ['sometimes', 'nullable', 'date'],
            'meeting_attendance' => ['sometimes', 'nullable', 'array', 'max:50'],
            'meeting_attendance.*.member_id' => ['required', 'uuid'],
            'meeting_attendance.*.attendance_status' => ['required', Rule::in(array_keys(AssetDisposalCommitteeMember::ATTENDANCE_STATUSES))],
            'meeting_attendance.*.remarks' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        return $this->attempt(fn () => $this->committees->recordMinutes(
            $request->user()->tenant_id,
            $committee,
            $validated,
            $request->user()
        ), 'Committee meeting minutes recorded successfully.');
    }

    public function generateCommitteeReport(Request $request, string $committee): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->committees->generateReport(
            $request->user()->tenant_id,
            $committee,
            $request->user()
        ), 'Committee report generated successfully.');
    }

    public function generateOfficialApproval(Request $request, string $committee): JsonResponse
    {
        if ($denied = $this->denyUnlessAssetStaff($request)) {
            return $denied;
        }
        $validated = $request->validate([
            'official_approval_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'official_approval_document_path' => ['sometimes', 'nullable', 'string', 'max:500'],
            'decision' => ['sometimes', 'nullable', Rule::in(['approve', 'reject', 'defer', 'alternative'])],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        return $this->attempt(fn () => $this->committees->generateOfficialApproval(
            $request->user()->tenant_id,
            $committee,
            $validated,
            $request->user()
        ), 'Official approval document generated successfully.');
    }

    protected function filterRules(): array
    {
        return [
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposal::STATUSES))],
            'disposal_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposal::TYPES))],
            'disposal_method' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposal::METHODS))],
            'category_id' => ['sometimes', 'nullable', 'uuid'],
            'asset_id' => ['sometimes', 'nullable', 'uuid'],
            'year' => ['sometimes', 'nullable', 'integer', 'min:2000', 'max:2100'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
        ];
    }

    protected function disposalRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $rules = [
            'asset_id' => [$required, 'uuid'],
            'disposal_type' => [$required, Rule::in(array_keys(AssetDisposal::TYPES))],
            'disposal_method' => [$required, Rule::in(array_keys(AssetDisposal::METHODS))],
            'disposal_date' => [$required, 'date'],
            'reason' => [$required, Rule::in(array_keys(AssetDisposal::REASONS))],
            'custom_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'estimated_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'disposal_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'scrap_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'exchange_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999.99'],
            'buyer_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'buyer_contact' => ['sometimes', 'nullable', 'string', 'max:100'],
            'buyer_organization' => ['sometimes', 'nullable', 'string', 'max:200'],
            'buyer_address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'payment_method' => ['sometimes', 'nullable', Rule::in(array_keys(Asset::PAYMENT_METHODS))],
            'payment_date' => ['sometimes', 'nullable', 'date'],
            'donation_recipient_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'donation_recipient_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposal::DONATION_RECIPIENT_TYPES))],
            'donation_recipient_contact' => ['sometimes', 'nullable', 'string', 'max:120'],
            'scrap_dealer_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'scrap_dealer_contact' => ['sometimes', 'nullable', 'string', 'max:120'],
            'police_report_reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'insurance_claim_reference' => ['sometimes', 'nullable', 'string', 'max:120'],
            'transfer_destination_type' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposal::TRANSFER_DESTINATION_TYPES))],
            'transfer_destination_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'exchange_new_asset_description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'disposed_by' => ['sometimes', 'nullable', 'uuid'],
            'witness_user_id' => ['sometimes', 'nullable', 'uuid'],
            'witness_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'witness_contact' => ['sometimes', 'nullable', 'string', 'max:100'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'related_documents' => ['sometimes', 'nullable', 'array', 'max:20'],
            'supporting_evidence' => ['sometimes', 'nullable', 'array', 'max:20'],
            'auto_post' => ['sometimes', 'boolean'],
        ];
        foreach (array_keys(AssetDisposal::CHECKLIST_KEYS) as $key) {
            $rules[$key] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    protected function committeeRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $rules = [
            'disposal_id' => ['sometimes', 'nullable', 'uuid'],
            'name' => [$required, 'string', 'max:200'],
            'purpose' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'meeting_scheduled_at' => ['sometimes', 'nullable', 'date'],
            'meeting_held_at' => ['sometimes', 'nullable', 'date'],
            'meeting_location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'meeting_agenda' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposalCommittee::STATUSES))],
        ];
        if ($creating) {
            $rules['members'] = ['sometimes', 'nullable', 'array', 'max:50'];
            $rules['members.*.user_id'] = ['sometimes', 'nullable', 'uuid'];
            $rules['members.*.member_name'] = ['sometimes', 'nullable', 'string', 'max:200'];
            $rules['members.*.designation'] = ['sometimes', 'nullable', 'string', 'max:150'];
            $rules['members.*.role_in_committee'] = ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposalCommitteeMember::ROLES))];
            $rules['members.*.contact'] = ['sometimes', 'nullable', 'string', 'max:100'];
            $rules['members.*.email'] = ['sometimes', 'nullable', 'email', 'max:150'];
            $rules['members.*.is_voting'] = ['sometimes', 'boolean'];
            $rules['members.*.attendance_status'] = ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposalCommitteeMember::ATTENDANCE_STATUSES))];
            $rules['members.*.remarks'] = ['sometimes', 'nullable', 'string', 'max:500'];
        }

        return $rules;
    }

    protected function memberRules(): array
    {
        return [
            'user_id' => ['sometimes', 'nullable', 'uuid'],
            'member_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:150'],
            'role_in_committee' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposalCommitteeMember::ROLES))],
            'contact' => ['sometimes', 'nullable', 'string', 'max:100'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'is_voting' => ['sometimes', 'boolean'],
            'attendance_status' => ['sometimes', 'nullable', Rule::in(array_keys(AssetDisposalCommitteeMember::ATTENDANCE_STATUSES))],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
