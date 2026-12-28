<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithAlumni;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Services\Alumni\AlumniDonationCampaignService;
use App\Services\Alumni\AlumniDonationFundService;
use App\Services\Alumni\AlumniDonationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

#[Group('Alumni Management', description: 'Module 19 Phase 3: Public Alumni Donations (no login required) - active campaigns, featured/recurring campaigns, campaign details/updates/shares/donors, online donation submission, published transparency reports and receipt/tax certificate verification.', weight: 151)]
class PublicAlumniDonationController extends Controller
{
    use InteractsWithAlumni;

    public function __construct(
        protected AlumniDonationCampaignService $campaigns,
        protected AlumniDonationService $donations,
        protected AlumniDonationFundService $funds
    ) {
    }

    public function meta(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) {
            return [
                'school' => [
                    'id' => $school->id,
                    'name' => $school->name_en ?: $school->name_bn,
                    'name_bn' => $school->name_bn,
                    'slug' => $school->slug,
                    'logo_url' => $school->logo_url,
                ],
                'campaigns' => $this->campaigns->meta(),
                'donations' => $this->donations->meta(),
                'funds' => $this->funds->meta(),
            ];
        });
    }

    // ===== Campaigns =====

    public function campaigns(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request) {
            $filters = $request->only(['campaign_type', 'is_recurring', 'featured', 'search']);

            return $this->campaigns->publicIndex(
                $school->id,
                $filters,
                $this->perPage($request)
            );
        });
    }

    public function featuredCampaigns(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->campaigns->featured(
            $school->id,
            max(1, min(20, (int) $request->input('limit', 6)))
        ));
    }

    public function recurringCampaigns(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->campaigns->recurringCampaigns(
            $school->id,
            max(1, min(50, (int) $request->input('limit', 20)))
        ));
    }

    public function campaignShow(Request $request, string $tenant, string $campaign): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->campaigns->publicShow($school->id, $campaign));
    }

    public function campaignUpdates(Request $request, string $tenant, string $campaign): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->campaigns->updates($school->id, $campaign, true));
    }

    public function campaignShareLinks(Request $request, string $tenant, string $campaign): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request, $campaign) {
            $campaignModel = $this->campaigns->findPublicCampaign($school->id, $campaign);

            return $this->campaigns->shareLinks($campaignModel, $request->input('message'));
        });
    }

    public function campaignShare(Request $request, string $tenant, string $campaign): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request, $campaign) {
            $campaignModel = $this->campaigns->findPublicCampaign($school->id, $campaign);

            return $this->campaigns->share($school->id, $campaignModel->id, $request->all());
        }, 'Campaign share recorded successfully.');
    }

    public function campaignDonors(Request $request, string $tenant, string $campaign): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request, $campaign) {
            $campaignModel = $this->campaigns->findPublicCampaign($school->id, $campaign);
            $filters = $request->only(['donation_type', 'is_anonymous', 'search']);

            return $this->donations->donors(
                $school->id,
                $campaignModel->id,
                $filters,
                $this->perPage($request),
                false
            );
        });
    }

    public function campaignFundReports(Request $request, string $tenant, string $campaign): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request, $campaign) {
            $campaignModel = $this->campaigns->findPublicCampaign($school->id, $campaign);
            $filters = $request->only(['report_type', 'year', 'search']);
            $filters['campaign_id'] = $campaignModel->id;

            return $this->funds->publicReports(
                $school->id,
                $filters,
                $this->perPage($request, 15)
            );
        });
    }

    public function campaignDonate(Request $request, string $tenant, string $campaign): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request, $campaign) {
            $campaignModel = $this->campaigns->findPublicCampaign($school->id, $campaign);
            $data = $request->all();
            $data['campaign_id'] = $campaignModel->id;

            return $this->donations->createDonation($school->id, $data, null, true);
        }, 'Donation submitted successfully.', 201);
    }

    // ===== Donations =====

    public function donate(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->donations->createDonation(
            $school->id,
            $request->all(),
            null,
            true
        ), 'Donation submitted successfully.', 201);
    }

    // ===== Published transparency fund reports =====

    public function fundReports(Request $request, string $tenant): JsonResponse
    {
        return $this->tenantAttempt($tenant, function (Tenant $school) use ($request) {
            $filters = $request->only(['campaign_id', 'report_type', 'year', 'search']);

            return $this->funds->publicReports(
                $school->id,
                $filters,
                $this->perPage($request, 15)
            );
        });
    }

    public function fundReportShow(Request $request, string $tenant, string $report): JsonResponse
    {
        return $this->tenantAttempt($tenant, fn (Tenant $school) => $this->funds->reportShow($school->id, $report, true));
    }

    // ===== Receipt / tax certificate verification =====

    public function verifyReceipt(string $code): JsonResponse
    {
        return $this->attempt(fn () => $this->donations->verifyCode($code));
    }

    protected function tenantAttempt(
        string $identifier,
        callable $callback,
        ?string $message = null,
        int $status = 200
    ): JsonResponse {
        $school = $this->resolvePublicTenant($identifier);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        try {
            $data = $callback($school);
        } catch (ValidationException $e) {
            return $this->alumniError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return $this->success($data, $message, $status);
    }

    protected function resolvePublicTenant(string $identifier): Tenant|JsonResponse
    {
        $tenant = Tenant::query()
            ->where(function ($query) use ($identifier) {
                $query->where('slug', $identifier);
                if (Str::isUuid($identifier)) {
                    $query->orWhere('id', $identifier);
                }
            })
            ->first();

        if (! $tenant) {
            return $this->alumniError('School not found.', 404);
        }

        return $tenant;
    }
}
