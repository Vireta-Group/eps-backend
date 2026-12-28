<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniDonationCampaignService;
use App\Services\Alumni\AlumniDonationFundService;
use App\Services\Alumni\AlumniDonationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Alumni Management', description: 'Module 19 Phase 3: Alumni Portal Donations - campaign listing/details/shares, one-time/recurring/in-kind donation, donor dashboard, my donations, recurring cancellation, receipts and duplicate requests, tax certificates, and published transparency fund reports.', weight: 157)]
class AlumniPortalDonationController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniDonationCampaignService $campaigns,
        protected AlumniDonationService $donations,
        protected AlumniDonationFundService $funds
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => [
            'campaigns' => $this->campaigns->meta(),
            'donations' => $this->donations->meta(),
            'funds' => $this->funds->meta(),
        ]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->donations->portalDashboard($account));
    }

    // ===== Campaigns =====

    public function campaignsIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['campaign_type', 'is_recurring', 'featured', 'search']);

        return $this->attempt(fn () => $this->campaigns->publicIndex(
            $account->tenant_id,
            $filters,
            $this->perPage($request)
        ));
    }

    public function featuredCampaigns(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->campaigns->featured(
            $account->tenant_id,
            max(1, min(20, (int) $request->input('limit', 6)))
        ));
    }

    public function recurringCampaigns(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->campaigns->recurringCampaigns(
            $account->tenant_id,
            max(1, min(50, (int) $request->input('limit', 20)))
        ));
    }

    public function campaignShow(Request $request, string $campaign): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->campaigns->publicShow($account->tenant_id, $campaign));
    }

    public function campaignUpdates(Request $request, string $campaign): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->campaigns->updates($account->tenant_id, $campaign, true));
    }

    public function campaignShareLinks(Request $request, string $campaign): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(function () use ($account, $request, $campaign) {
            $campaignModel = $this->campaigns->findPublicCampaign($account->tenant_id, $campaign);

            return $this->campaigns->shareLinks($campaignModel, $request->input('message'));
        });
    }

    public function campaignShare(Request $request, string $campaign): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(function () use ($account, $request, $campaign) {
            $campaignModel = $this->campaigns->findPublicCampaign($account->tenant_id, $campaign);

            return $this->campaigns->share(
                $account->tenant_id,
                $campaignModel->id,
                $request->all(),
                $account,
                $account->alumni_id
            );
        }, 'Campaign share recorded successfully.');
    }

    public function campaignDonors(Request $request, string $campaign): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['donation_type', 'is_anonymous', 'search']);

        return $this->attempt(function () use ($account, $request, $campaign, $filters) {
            $campaignModel = $this->campaigns->findPublicCampaign($account->tenant_id, $campaign);

            return $this->donations->donors(
                $account->tenant_id,
                $campaignModel->id,
                $filters,
                $this->perPage($request),
                false
            );
        });
    }

    public function campaignDonate(Request $request, string $campaign): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(function () use ($account, $request, $campaign) {
            $campaignModel = $this->campaigns->findPublicCampaign($account->tenant_id, $campaign);
            $data = $request->all();
            $data['campaign_id'] = $campaignModel->id;

            return $this->donations->createDonation($account->tenant_id, $data, $account, true);
        }, 'Donation submitted successfully.', 201);
    }

    // ===== Donations =====

    public function donate(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->donations->createDonation($account->tenant_id, $request->all(), $account, true),
            'Donation submitted successfully.',
            201
        );
    }

    public function donationsIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['campaign_id', 'status', 'donation_type', 'search']);

        return $this->attempt(fn () => $this->donations->portalIndex(
            $account,
            $filters,
            $this->perPage($request)
        ));
    }

    public function donationsShow(Request $request, string $donation): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->donations->portalShow($account, $donation));
    }

    // ===== Recurring donations =====

    public function recurringIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['status']);

        return $this->attempt(fn () => $this->donations->portalRecurring(
            $account,
            $filters,
            $this->perPage($request)
        ));
    }

    public function recurringCancel(Request $request, string $recurring): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->donations->cancelRecurring($account->tenant_id, $recurring, $request->all(), $account, $account),
            'Recurring donation cancelled.'
        );
    }

    // ===== Receipts =====

    public function receiptsIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['campaign_id', 'donation_id', 'search']);

        return $this->attempt(fn () => $this->donations->portalReceipts(
            $account,
            $filters,
            $this->perPage($request)
        ));
    }

    public function receiptsDownloadAll(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->donations->portalDownloadAllReceipts($account));
    }

    public function receiptsShow(Request $request, string $receipt): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->donations->portalReceiptShow($account, $receipt));
    }

    public function receiptsPrint(Request $request, string $receipt): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->donations->portalReceiptPrint($account, $receipt));
    }

    public function receiptsRequestDuplicate(Request $request, string $receipt): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(
            fn () => $this->donations->requestDuplicateReceipt($account->tenant_id, $receipt, $request->all(), $account, $account),
            'Duplicate receipt request submitted.',
            201
        );
    }

    public function duplicateRequestsIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['status']);

        return $this->attempt(fn () => $this->donations->portalDuplicateRequests(
            $account,
            $filters,
            $this->perPage($request)
        ));
    }

    // ===== Tax certificates =====

    public function taxCertificatesIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['certificate_type', 'certificate_year']);

        return $this->attempt(fn () => $this->donations->portalTaxCertificates(
            $account,
            $filters,
            $this->perPage($request)
        ));
    }

    public function taxCertificatesShow(Request $request, string $certificate): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->donations->portalTaxCertificateShow($account, $certificate));
    }

    public function taxCertificatesPrint(Request $request, string $certificate): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->donations->portalTaxCertificatePrint($account, $certificate));
    }

    // ===== Published transparency fund reports =====

    public function fundReportsIndex(Request $request): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        $filters = $request->only(['campaign_id', 'report_type', 'year', 'search']);

        return $this->attempt(fn () => $this->funds->publicReports(
            $account->tenant_id,
            $filters,
            $this->perPage($request, 15)
        ));
    }

    public function fundReportsShow(Request $request, string $report): JsonResponse
    {
        if (($account = $this->portalAccount($request)) instanceof JsonResponse) {
            return $account;
        }

        return $this->attempt(fn () => $this->funds->reportShow($account->tenant_id, $report, true));
    }
}
