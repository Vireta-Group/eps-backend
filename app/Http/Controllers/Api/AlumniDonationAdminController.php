<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniDonationAuditorService;
use App\Services\Alumni\AlumniDonationCampaignService;
use App\Services\Alumni\AlumniDonationFundService;
use App\Services\Alumni\AlumniDonationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 3: Alumni Donation Administration - campaign CRUD/story updates/shares/milestones, donation recording/confirmation/cancellation/accounting sync, recurring management, receipts and duplicate requests, tax certificates, restricted fund usages and transparency reports, external auditor access and donation audit trail.', weight: 160)]
class AlumniDonationAdminController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniDonationCampaignService $campaigns,
        protected AlumniDonationService $donations,
        protected AlumniDonationFundService $funds,
        protected AlumniDonationAuditorService $auditors
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => [
            'campaigns' => $this->campaigns->meta(),
            'donations' => $this->donations->meta(),
            'funds' => $this->funds->meta(),
            'auditors' => $this->auditors->meta(),
        ]);
    }

    // ===== Campaigns =====

    public function campaignsMeta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->meta());
    }

    public function campaignsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'campaign_type', 'is_featured', 'is_recurring', 'search']);

        return $this->attempt(fn () => $this->campaigns->index(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function campaignsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->campaigns->store($request->user()->tenant_id, $request->all(), $request->user()),
            'Donation campaign created successfully.',
            201
        );
    }

    public function campaignsShow(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->show($request->user()->tenant_id, $campaign));
    }

    public function campaignsUpdate(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->campaigns->update($request->user()->tenant_id, $campaign, $request->all(), $request->user()),
            'Donation campaign updated successfully.'
        );
    }

    public function campaignUpdatesIndex(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->campaigns->updates($request->user()->tenant_id, $campaign));
    }

    public function campaignUpdatesStore(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->campaigns->storeUpdate($request->user()->tenant_id, $campaign, $request->all(), $request->user()),
            'Campaign update published successfully.',
            201
        );
    }

    public function campaignUpdatesDelete(Request $request, string $campaign, string $update): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->campaigns->deleteUpdate($request->user()->tenant_id, $campaign, $update, $request->user()),
            'Campaign update deleted successfully.'
        );
    }

    public function campaignShareLinks(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(function () use ($request, $campaign) {
            $campaignModel = $this->campaigns->findCampaign($request->user()->tenant_id, $campaign);

            return $this->campaigns->shareLinks($campaignModel, $request->input('message'));
        });
    }

    public function campaignShare(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->campaigns->share($request->user()->tenant_id, $campaign, $request->all(), $request->user()),
            'Campaign share recorded successfully.'
        );
    }

    public function campaignProgress(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(function () use ($request, $campaign) {
            $campaignModel = $this->campaigns->findCampaign($request->user()->tenant_id, $campaign);

            return $this->campaigns->progress($campaignModel);
        });
    }

    public function campaignMilestonesProcess(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(function () use ($request, $campaign) {
            $campaignModel = $this->campaigns->findCampaign($request->user()->tenant_id, $campaign);

            return $this->campaigns->processMilestones($campaignModel, $request->user());
        }, 'Campaign milestones processed.');
    }

    public function campaignDonors(Request $request, string $campaign): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['donation_type', 'is_anonymous', 'search']);

        return $this->attempt(fn () => $this->donations->donors(
            $request->user()->tenant_id,
            $campaign,
            $filters,
            $this->perPage($request),
            true
        ));
    }

    // ===== Donations =====

    public function donationsMeta(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->donations->meta());
    }

    public function donationsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only([
            'campaign_id', 'status', 'payment_status', 'donation_type', 'payment_method',
            'is_anonymous', 'is_corporate', 'tax_exemption_applicable', 'accounting_sync_status',
            'date_from', 'date_to', 'search',
        ]);

        return $this->attempt(fn () => $this->donations->index(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function donationsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->donations->createDonation($request->user()->tenant_id, $request->all(), $request->user()),
            'Donation recorded successfully.',
            201
        );
    }

    public function donationsShow(Request $request, string $donation): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->donations->show($request->user()->tenant_id, $donation));
    }

    public function donationsConfirm(Request $request, string $donation): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->donations->confirmDonation($request->user()->tenant_id, $donation, $request->all(), $request->user()),
            'Donation confirmed and receipt generated.'
        );
    }

    public function donationsCancel(Request $request, string $donation): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->donations->cancelDonation($request->user()->tenant_id, $donation, $request->all(), $request->user()),
            'Donation cancelled.'
        );
    }

    public function donationsRetryAccounting(Request $request, string $donation): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->donations->retryAccountingSync($request->user()->tenant_id, $donation, $request->user()),
            'Accounting sync retried.'
        );
    }

    public function donationsGenerateTaxCertificate(Request $request, string $donation): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->donations->generateTaxCertificate($request->user()->tenant_id, $donation, $request->all(), $request->user()),
            'Tax certificate generated successfully.',
            201
        );
    }

    // ===== Recurring donations =====

    public function recurringIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'campaign_id', 'frequency', 'search']);

        return $this->attempt(fn () => $this->donations->recurringIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function recurringCancel(Request $request, string $recurring): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->donations->cancelRecurring($request->user()->tenant_id, $recurring, $request->all(), $request->user()),
            'Recurring donation cancelled.'
        );
    }

    // ===== Receipts =====

    public function receiptsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['campaign_id', 'donation_id', 'is_duplicate', 'search']);

        return $this->attempt(fn () => $this->donations->receiptsIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function receiptsShow(Request $request, string $receipt): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->donations->receiptShow($request->user()->tenant_id, $receipt));
    }

    public function receiptsPrint(Request $request, string $receipt): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->donations->receiptPrint($request->user()->tenant_id, $receipt));
    }

    public function receiptsRequestDuplicate(Request $request, string $receipt): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->donations->requestDuplicateReceipt($request->user()->tenant_id, $receipt, $request->all(), $request->user()),
            'Duplicate receipt request submitted.',
            201
        );
    }

    public function duplicateRequestsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'donation_id', 'receipt_id', 'search']);

        return $this->attempt(fn () => $this->donations->duplicateRequests(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function duplicateRequestsProcess(Request $request, string $duplicateRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->donations->processDuplicateReceipt($request->user()->tenant_id, $duplicateRequest, $request->all(), $request->user()),
            'Duplicate receipt request processed.'
        );
    }

    // ===== Tax certificates =====

    public function taxCertificatesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['certificate_type', 'certificate_year', 'donation_id', 'search']);

        return $this->attempt(fn () => $this->donations->taxCertificatesIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function taxCertificatesAnnualStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->donations->generateAnnualTaxCertificate($request->user()->tenant_id, $request->all(), $request->user()),
            'Annual tax certificate generated successfully.',
            201
        );
    }

    public function taxCertificatesShow(Request $request, string $certificate): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->donations->taxCertificateShow($request->user()->tenant_id, $certificate));
    }

    public function taxCertificatesPrint(Request $request, string $certificate): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->donations->taxCertificatePrint($request->user()->tenant_id, $certificate));
    }

    // ===== Restricted fund usages & transparency reports =====

    public function fundUsagesIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['campaign_id', 'expense_category', 'date_from', 'date_to', 'search']);

        return $this->attempt(fn () => $this->funds->usagesIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function fundUsagesStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->funds->recordUsage($request->user()->tenant_id, $request->all(), $request->user()),
            'Fund usage recorded and posted to accounting.',
            201
        );
    }

    public function fundReportsIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['campaign_id', 'report_type', 'year', 'is_published', 'search']);

        return $this->attempt(fn () => $this->funds->reportsIndex(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function fundReportsStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $data = $request->all();
        $publish = filter_var($data['is_published'] ?? $data['publish'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $this->attempt(
            fn () => $this->funds->generateReport($request->user()->tenant_id, $data, $request->user(), $publish),
            'Fund report generated successfully.',
            201
        );
    }

    public function fundReportsPublish(Request $request, string $report): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $data = $request->all();
        if (array_key_exists('is_published', $data)) {
            $published = filter_var($data['is_published'], FILTER_VALIDATE_BOOLEAN);
        } elseif (array_key_exists('published', $data)) {
            $published = filter_var($data['published'], FILTER_VALIDATE_BOOLEAN);
        } else {
            $published = true;
        }

        return $this->attempt(
            fn () => $this->funds->publishReport($request->user()->tenant_id, $report, $request->user(), $published),
            $published ? 'Fund report published.' : 'Fund report unpublished.'
        );
    }

    public function fundReportsShow(Request $request, string $report): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->funds->reportShow($request->user()->tenant_id, $report));
    }

    public function fundReportsPrint(Request $request, string $report): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->funds->reportPrint($request->user()->tenant_id, $report));
    }

    // ===== External auditor access & donations audit trail =====

    public function auditorAccessIndex(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only(['status', 'search']);

        return $this->attempt(fn () => $this->auditors->accesses(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function auditorAccessStore(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->auditors->grantAccess($request->user()->tenant_id, $request->all(), $request->user()),
            'Auditor access granted successfully.',
            201
        );
    }

    public function auditorAccessShow(Request $request, string $access): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(fn () => $this->auditors->accessShow($request->user()->tenant_id, $access));
    }

    public function auditorAccessRevoke(Request $request, string $access): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        return $this->attempt(
            fn () => $this->auditors->revokeAccess($request->user()->tenant_id, $access, $request->all(), $request->user()),
            'Auditor access revoked.'
        );
    }

    public function auditTrail(Request $request): JsonResponse
    {
        if ($denied = $this->denyUnlessAlumniAdmin($request)) {
            return $denied;
        }

        $filters = $request->only([
            'action', 'entity_type', 'actor_type', 'campaign_id', 'donation_id',
            'date_from', 'date_to', 'search',
        ]);

        return $this->attempt(fn () => $this->auditors->auditTrail(
            $request->user()->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }
}
