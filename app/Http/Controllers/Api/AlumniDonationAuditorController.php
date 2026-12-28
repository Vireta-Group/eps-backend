<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Alumni\AlumniDonationAuditorService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Alumni Management', description: 'Module 19 Phase 3: External Auditor Donation Oversight (read-only) - active auditor access profile, donation campaigns, donations, receipts, transparency fund reports and donation audit trail with per-view activity logging.', weight: 161)]
class AlumniDonationAuditorController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniDonationAuditorService $auditors
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->meta());
    }

    public function access(Request $request): JsonResponse
    {
        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->accessInfo($user, $request));
    }

    public function campaigns(Request $request): JsonResponse
    {
        $filters = $request->only(['status', 'campaign_type', 'is_featured', 'is_recurring', 'search']);

        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->auditorCampaigns(
            $user,
            $request,
            $filters,
            $this->perPage($request)
        ));
    }

    public function campaignShow(Request $request, string $campaign): JsonResponse
    {
        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->auditorCampaignShow($user, $request, $campaign));
    }

    public function donations(Request $request): JsonResponse
    {
        $filters = $request->only([
            'campaign_id', 'status', 'payment_status', 'donation_type', 'payment_method',
            'is_anonymous', 'is_corporate', 'tax_exemption_applicable', 'accounting_sync_status',
            'date_from', 'date_to', 'search',
        ]);

        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->auditorDonations(
            $user,
            $request,
            $filters,
            $this->perPage($request)
        ));
    }

    public function donationShow(Request $request, string $donation): JsonResponse
    {
        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->auditorDonationShow($user, $request, $donation));
    }

    public function receipts(Request $request): JsonResponse
    {
        $filters = $request->only(['campaign_id', 'donation_id', 'is_duplicate', 'search']);

        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->auditorReceipts(
            $user,
            $request,
            $filters,
            $this->perPage($request)
        ));
    }

    public function receiptShow(Request $request, string $receipt): JsonResponse
    {
        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->auditorReceiptShow($user, $request, $receipt));
    }

    public function fundReports(Request $request): JsonResponse
    {
        $filters = $request->only(['campaign_id', 'report_type', 'year', 'is_published', 'search']);

        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->auditorFundReports(
            $user,
            $request,
            $filters,
            $this->perPage($request)
        ));
    }

    public function fundReportShow(Request $request, string $report): JsonResponse
    {
        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->auditorFundReportShow($user, $request, $report));
    }

    public function auditTrail(Request $request): JsonResponse
    {
        $filters = $request->only([
            'action', 'entity_type', 'actor_type', 'campaign_id', 'donation_id',
            'date_from', 'date_to', 'search',
        ]);

        return $this->auditorAttempt($request, fn (User $user) => $this->auditors->auditorAuditTrail(
            $user,
            $request,
            $filters,
            $this->perPage($request)
        ));
    }

    protected function auditorAttempt(Request $request, callable $callback, ?string $message = null, int $status = 200): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return $this->alumniError('Auditor access requires an authenticated user account.', 403);
        }

        try {
            $data = $callback($user);
        } catch (ValidationException $e) {
            if (array_key_exists('access', $e->errors())) {
                return $this->alumniError($e->getMessage(), 403, ['errors' => $e->errors()]);
            }

            return $this->validationFailure($e);
        }

        return $this->success($data, $message, $status);
    }
}
