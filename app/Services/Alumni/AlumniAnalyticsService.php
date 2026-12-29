<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniConnection;
use App\Models\AlumniDonation;
use App\Models\AlumniDonationCampaign;
use App\Models\AlumniDonationFundUsage;
use App\Models\AlumniEventInvitee;
use App\Models\AlumniLoginHistory;
use App\Models\AlumniMenteeApplication;
use App\Models\AlumniMentor;
use App\Models\AlumniMentorship;
use App\Models\AlumniMentorshipProgram;
use App\Models\AlumniMentorshipSession;
use App\Models\AlumniNewsletter;
use App\Models\AlumniNewsletterRecipient;
use App\Models\AlumniNewsletterShare;
use App\Models\AlumniProfessionalProfile;
use App\Models\AlumniSuccessStory;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class AlumniAnalyticsService
{
    use AlumniHelpers;

    public const PAID_DONATION_STATUSES = ['paid', 'confirmed', 'completed'];

    public const LOGIN_FREQUENCY_BUCKETS = [
        '0' => 'Never',
        '1-2' => '1-2 Logins',
        '3-5' => '3-5 Logins',
        '6-10' => '6-10 Logins',
        '11+' => '11+ Logins',
    ];

    public const SCHOLARSHIP_CAMPAIGN_TYPES = [
        AlumniDonationCampaign::TYPE_SCHOLARSHIP,
        AlumniDonationCampaign::TYPE_POOR_STUDENT,
    ];

    public function meta(string $tenantId): array
    {
        return [
            'feature' => 'Alumni Analytics & Reporting',
            'read_only' => true,
            'generated_at' => now()->toIso8601String(),
            'dashboard_metrics' => [
                'total_alumni_count',
                'active_alumni_count',
                'new_alumni_this_year',
                'profile_complete_percent',
                'location_distribution',
                'industry_distribution',
                'donation_summary',
                'portal_login_frequency',
                'newsletter_open_rate',
                'event_attendance_rate',
                'mentorship_participation',
                'story_submission_count',
            ],
            'reports' => [
                ['key' => 'directory', 'title' => 'Alumni Directory Report', 'endpoint' => 'reports/directory'],
                ['key' => 'donation', 'title' => 'Donation Report', 'endpoint' => 'reports/donation'],
                ['key' => 'engagement', 'title' => 'Engagement Report', 'endpoint' => 'reports/engagement'],
                ['key' => 'impact', 'title' => 'Impact Report', 'endpoint' => 'reports/impact'],
            ],
            'login_frequency_buckets' => $this->keyOptions(self::LOGIN_FREQUENCY_BUCKETS),
            'paid_donation_statuses' => self::PAID_DONATION_STATUSES,
            'donation_report_options' => [
                'include_anonymous' => [
                    'type' => 'boolean',
                    'default' => false,
                    'description' => 'Include anonymous donations in the top donors list with donor identity masked as Anonymous Donor.',
                ],
            ],
            'active_alumni_definition' => 'Alumni with an active portal account and at least one portal login.',
            'tenant_id' => $tenantId,
        ];
    }

    public function dashboard(string $tenantId): array
    {
        $total = Alumni::where('tenant_id', $tenantId)->count();
        $deceased = Alumni::where('tenant_id', $tenantId)
            ->where('status', Alumni::STATUS_DECEASED)
            ->count();
        $activeAlumni = Alumni::where('tenant_id', $tenantId)
            ->whereHas('account', function ($q) use ($tenantId) {
                $q->where('alumni_accounts.tenant_id', $tenantId)
                    ->where('alumni_accounts.account_status', AlumniAccount::STATUS_ACTIVE)
                    ->whereNotNull('alumni_accounts.last_login_at');
            })
            ->count();
        $newThisYear = Alumni::where('tenant_id', $tenantId)
            ->whereBetween('created_at', [now()->startOfYear(), now()->endOfYear()])
            ->count();
        $profileComplete = Alumni::where('tenant_id', $tenantId)
            ->where('is_profile_complete', true)
            ->count();

        return [
            'generated_at' => now()->toIso8601String(),
            'overview_metrics' => [
                'total_alumni_count' => $total,
                'deceased_alumni_count' => $deceased,
                'active_alumni_count' => $activeAlumni,
                'active_alumni_percent' => $this->percentage($activeAlumni, $total),
                'new_alumni_this_year' => $newThisYear,
                'profile_complete_count' => $profileComplete,
                'profile_complete_percent' => $this->percentage($profileComplete, $total),
                'location_distribution' => $this->locationDistribution($tenantId, $total),
                'industry_distribution' => $this->industryDistribution($tenantId, $total),
                'donation_summary' => $this->donationSummary($tenantId),
            ],
            'engagement_metrics' => [
                'portal_login_frequency' => $this->loginFrequencyBuckets($tenantId, $total),
                'newsletter_open_rate' => $this->newsletterEngagementMetrics($tenantId),
                'event_attendance_rate' => $this->eventAttendanceMetrics($tenantId),
                'mentorship_participation' => $this->mentorshipParticipation($tenantId, $total),
                'story_submission_count' => $this->storySubmissionMetrics($tenantId),
            ],
        ];
    }

    public function directoryReport(string $tenantId): array
    {
        $total = Alumni::where('tenant_id', $tenantId)->count();
        $contactAvailable = $this->contactAvailableCount($tenantId);
        $active = Alumni::where('tenant_id', $tenantId)
            ->where('status', Alumni::STATUS_ACTIVE)
            ->count();
        $inactive = max(0, $total - $active);

        return [
            'report' => 'alumni_directory',
            'generated_at' => now()->toIso8601String(),
            'total_alumni' => $total,
            'total_alumni_by_batch_year' => $this->batchYearDistribution($tenantId, $total),
            'location_distribution' => $this->locationDistribution($tenantId, $total),
            'career_distribution' => [
                'industry' => $this->industryDistribution($tenantId, $total),
                'employment_status' => $this->employmentDistribution($tenantId, $total),
            ],
            'contact_available' => [
                'available_count' => $contactAvailable,
                'unavailable_count' => max(0, $total - $contactAvailable),
                'contact_available_percent' => $this->percentage($contactAvailable, $total),
            ],
            'active_vs_inactive' => [
                'active_count' => $active,
                'inactive_count' => $inactive,
                'active_percent' => $this->percentage($active, $total),
                'inactive_percent' => $this->percentage($inactive, $total),
                'by_status' => $this->statusDistribution($tenantId, $total),
            ],
        ];
    }

    public function donationReport(string $tenantId, array $options = []): array
    {
        $includeAnonymous = filter_var($options['include_anonymous'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $paidQuery = AlumniDonation::where('tenant_id', $tenantId)
            ->whereIn('status', self::PAID_DONATION_STATUSES);
        $totalRaised = round((float) (clone $paidQuery)->sum('amount'), 2);
        $donationCount = (clone $paidQuery)->count();
        $averageDonation = $donationCount > 0 ? round($totalRaised / $donationCount, 2) : 0.0;
        $anonymousCount = (clone $paidQuery)->where('is_anonymous', true)->count();
        $anonymousTotal = round((float) (clone $paidQuery)->where('is_anonymous', true)->sum('amount'), 2);
        $donorCount = $this->distinctDonorCount($tenantId);

        $campaignStats = AlumniDonation::where('tenant_id', $tenantId)
            ->whereIn('status', self::PAID_DONATION_STATUSES)
            ->selectRaw("campaign_id, SUM(amount) as total_raised, COUNT(*) as donation_count, COUNT(DISTINCT COALESCE(NULLIF(CAST(alumni_id AS TEXT), ''), NULLIF(LOWER(donor_email), ''), NULLIF(donor_name, ''), CAST(id AS TEXT))) as donor_count")
            ->groupBy('campaign_id')
            ->get()
            ->keyBy('campaign_id');

        $campaigns = AlumniDonationCampaign::where('tenant_id', $tenantId)
            ->orderByDesc('created_at')
            ->get()
            ->map(function (AlumniDonationCampaign $campaign) use ($campaignStats) {
                $stat = $campaignStats->get($campaign->id);
                $raised = round((float) ($stat->total_raised ?? 0), 2);
                $target = round((float) $campaign->target_amount, 2);

                return [
                    'campaign_id' => $campaign->id,
                    'title' => $campaign->title,
                    'campaign_type' => $campaign->campaign_type,
                    'campaign_type_label' => AlumniDonationCampaign::TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
                    'status' => $campaign->status,
                    'target_amount' => $target,
                    'total_raised' => $raised,
                    'donation_count' => (int) ($stat->donation_count ?? 0),
                    'donor_count' => (int) ($stat->donor_count ?? 0),
                    'progress_percent' => $target > 0 ? round(min(100, ($raised / $target) * 100), 2) : 0.0,
                ];
            })
            ->values()
            ->all();

        return [
            'report' => 'donation',
            'generated_at' => now()->toIso8601String(),
            'include_anonymous' => $includeAnonymous,
            'total_raised_all_time' => $totalRaised,
            'donation_count' => $donationCount,
            'donor_count' => $donorCount,
            'average_donation' => $averageDonation,
            'anonymous_donations_count' => $anonymousCount,
            'anonymous_total_amount' => $anonymousTotal,
            'campaign_wise_summary' => $campaigns,
            'top_donors' => $this->topDonors($tenantId, $includeAnonymous),
            'fund_utilization' => $this->fundUtilization($tenantId, $totalRaised),
        ];
    }

    public function engagementReport(string $tenantId): array
    {
        return [
            'report' => 'engagement',
            'generated_at' => now()->toIso8601String(),
            'event_participation_by_batch' => $this->eventParticipationByBatch($tenantId),
            'event_participation_summary' => $this->eventAttendanceMetrics($tenantId),
            'newsletter_engagement' => $this->newsletterEngagementMetrics($tenantId),
            'mentorship_activity' => $this->mentorshipMetrics($tenantId),
            'success_stories_published' => $this->storyEngagementReport($tenantId),
        ];
    }

    public function impactReport(string $tenantId): array
    {
        $total = Alumni::where('tenant_id', $tenantId)->count();

        return [
            'report' => 'impact',
            'generated_at' => now()->toIso8601String(),
            'scholarship_beneficiaries' => $this->scholarshipBeneficiaries($tenantId),
            'notable_alumni_achievements' => $this->notableAchievements($tenantId),
            'career_distribution_diversity' => $this->careerDiversity($tenantId, $total),
            'geographic_reach' => $this->geographicReach($tenantId, $total),
            'network_size_growth' => $this->networkSizeGrowth($tenantId),
        ];
    }

    // ===== Shared metric helpers =====

    protected function percentage(int|float $part, int|float $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }

        return round(($part / $total) * 100, 2);
    }

    protected function locationDistribution(string $tenantId, int $totalAlumni): array
    {
        $countryRows = DB::table('alumni_locations as l')
            ->join('alumni as a', 'a.id', '=', 'l.alumni_id')
            ->where('l.tenant_id', $tenantId)
            ->where('a.tenant_id', $tenantId)
            ->whereNotNull('l.country')
            ->where('l.country', '!=', '')
            ->selectRaw('l.country as country, COUNT(DISTINCT l.alumni_id) as total')
            ->groupBy('l.country')
            ->orderByDesc('total')
            ->get();
        $byCountry = [];
        foreach ($countryRows as $row) {
            $count = (int) $row->total;
            $byCountry[] = [
                'country' => (string) $row->country,
                'count' => $count,
                'percentage' => $this->percentage($count, $totalAlumni),
            ];
        }

        $divisionRows = DB::table('alumni_locations as l')
            ->join('alumni as a', 'a.id', '=', 'l.alumni_id')
            ->where('l.tenant_id', $tenantId)
            ->where('a.tenant_id', $tenantId)
            ->whereNotNull('l.division_state')
            ->where('l.division_state', '!=', '')
            ->selectRaw('l.division_state as division_state, COUNT(DISTINCT l.alumni_id) as total')
            ->groupBy('l.division_state')
            ->orderByDesc('total')
            ->get();
        $byDivision = [];
        foreach ($divisionRows as $row) {
            $count = (int) $row->total;
            $byDivision[] = [
                'division_state' => (string) $row->division_state,
                'count' => $count,
                'percentage' => $this->percentage($count, $totalAlumni),
            ];
        }

        $cityRows = DB::table('alumni_locations as l')
            ->join('alumni as a', 'a.id', '=', 'l.alumni_id')
            ->where('l.tenant_id', $tenantId)
            ->where('a.tenant_id', $tenantId)
            ->whereNotNull('l.city_district')
            ->where('l.city_district', '!=', '')
            ->selectRaw('l.city_district as city_district, COUNT(DISTINCT l.alumni_id) as total')
            ->groupBy('l.city_district')
            ->orderByDesc('total')
            ->get();
        $byCity = [];
        foreach ($cityRows as $row) {
            $count = (int) $row->total;
            $byCity[] = [
                'city_district' => (string) $row->city_district,
                'count' => $count,
                'percentage' => $this->percentage($count, $totalAlumni),
            ];
        }

        $abroadRow = DB::table('alumni_locations as l')
            ->join('alumni as a', 'a.id', '=', 'l.alumni_id')
            ->where('l.tenant_id', $tenantId)
            ->where('a.tenant_id', $tenantId)
            ->where('l.is_abroad', true)
            ->selectRaw('COUNT(DISTINCT l.alumni_id) as total')
            ->first();
        $domesticRow = DB::table('alumni_locations as l')
            ->join('alumni as a', 'a.id', '=', 'l.alumni_id')
            ->where('l.tenant_id', $tenantId)
            ->where('a.tenant_id', $tenantId)
            ->where('l.is_abroad', false)
            ->selectRaw('COUNT(DISTINCT l.alumni_id) as total')
            ->first();
        $locatedRow = DB::table('alumni_locations as l')
            ->join('alumni as a', 'a.id', '=', 'l.alumni_id')
            ->where('l.tenant_id', $tenantId)
            ->where('a.tenant_id', $tenantId)
            ->selectRaw('COUNT(DISTINCT l.alumni_id) as total')
            ->first();

        return [
            'by_country' => $byCountry,
            'by_division' => $byDivision,
            'by_city' => $byCity,
            'abroad_alumni_count' => (int) ($abroadRow->total ?? 0),
            'domestic_alumni_count' => (int) ($domesticRow->total ?? 0),
            'total_alumni_with_location' => (int) ($locatedRow->total ?? 0),
        ];
    }

    protected function industryDistribution(string $tenantId, int $totalAlumni): array
    {
        $rows = AlumniProfessionalProfile::query()
            ->join('alumni', 'alumni.id', '=', 'alumni_professional_profiles.alumni_id')
            ->where('alumni.tenant_id', $tenantId)
            ->where('alumni_professional_profiles.tenant_id', $tenantId)
            ->whereNotNull('alumni_professional_profiles.industry')
            ->where('alumni_professional_profiles.industry', '!=', '')
            ->selectRaw('alumni_professional_profiles.industry as industry, COUNT(*) as total')
            ->groupBy('alumni_professional_profiles.industry')
            ->orderByDesc('total')
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $key = (string) $row->industry;
            $count = (int) $row->total;
            $result[] = [
                'industry' => $key,
                'industry_label' => AlumniProfessionalProfile::INDUSTRIES[$key] ?? $key,
                'count' => $count,
                'percentage' => $this->percentage($count, $totalAlumni),
            ];
        }

        return $result;
    }

    protected function employmentDistribution(string $tenantId, int $totalAlumni): array
    {
        $rows = AlumniProfessionalProfile::query()
            ->join('alumni', 'alumni.id', '=', 'alumni_professional_profiles.alumni_id')
            ->where('alumni.tenant_id', $tenantId)
            ->where('alumni_professional_profiles.tenant_id', $tenantId)
            ->whereNotNull('alumni_professional_profiles.employment_status')
            ->where('alumni_professional_profiles.employment_status', '!=', '')
            ->selectRaw('alumni_professional_profiles.employment_status as employment_status, COUNT(*) as total')
            ->groupBy('alumni_professional_profiles.employment_status')
            ->orderByDesc('total')
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $key = (string) $row->employment_status;
            $count = (int) $row->total;
            $result[] = [
                'employment_status' => $key,
                'label' => AlumniProfessionalProfile::EMPLOYMENT_STATUSES[$key] ?? $key,
                'count' => $count,
                'percentage' => $this->percentage($count, $totalAlumni),
            ];
        }

        return $result;
    }

    protected function batchYearDistribution(string $tenantId, int $totalAlumni): array
    {
        $rows = Alumni::where('tenant_id', $tenantId)
            ->whereNotNull('graduation_year')
            ->selectRaw('graduation_year, COUNT(*) as total')
            ->groupBy('graduation_year')
            ->orderByDesc('graduation_year')
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $count = (int) $row->total;
            $result[] = [
                'batch_year' => (int) $row->graduation_year,
                'count' => $count,
                'percentage' => $this->percentage($count, $totalAlumni),
            ];
        }

        return $result;
    }

    protected function contactAvailableCount(string $tenantId): int
    {
        return Alumni::where('tenant_id', $tenantId)
            ->whereHas('contact', function ($q) {
                $q->where(function ($inner) {
                    $inner->whereNotNull('mobile_primary')
                        ->orWhereNotNull('email_personal')
                        ->orWhereNotNull('email_professional');
                });
            })
            ->count();
    }

    protected function statusDistribution(string $tenantId, int $totalAlumni): array
    {
        $rows = Alumni::where('tenant_id', $tenantId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->orderByDesc('total')
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $key = (string) $row->status;
            $count = (int) $row->total;
            $result[] = [
                'status' => $key,
                'label' => Alumni::STATUSES[$key] ?? $key,
                'count' => $count,
                'percentage' => $this->percentage($count, $totalAlumni),
            ];
        }

        return $result;
    }

    protected function donationSummary(string $tenantId): array
    {
        $paidQuery = AlumniDonation::where('tenant_id', $tenantId)
            ->whereIn('status', self::PAID_DONATION_STATUSES);
        $totalRaised = round((float) (clone $paidQuery)->sum('amount'), 2);
        $donationCount = (clone $paidQuery)->count();

        return [
            'total_raised' => $totalRaised,
            'paid_donations_count' => $donationCount,
            'donor_count' => $this->distinctDonorCount($tenantId),
            'average_donation' => $donationCount > 0 ? round($totalRaised / $donationCount, 2) : 0.0,
            'campaigns_total' => AlumniDonationCampaign::where('tenant_id', $tenantId)->count(),
            'campaigns_active' => AlumniDonationCampaign::where('tenant_id', $tenantId)
                ->where('status', AlumniDonationCampaign::STATUS_ACTIVE)
                ->count(),
        ];
    }

    protected function distinctDonorCount(string $tenantId): int
    {
        $row = AlumniDonation::where('tenant_id', $tenantId)
            ->whereIn('status', self::PAID_DONATION_STATUSES)
            ->selectRaw("COUNT(DISTINCT COALESCE(NULLIF(CAST(alumni_id AS TEXT), ''), NULLIF(LOWER(donor_email), ''), NULLIF(donor_name, ''), CAST(id AS TEXT))) as total")
            ->first();

        return (int) ($row->total ?? 0);
    }

    protected function topDonors(string $tenantId, bool $includeAnonymous): array
    {
        $rows = AlumniDonation::where('tenant_id', $tenantId)
            ->whereIn('status', self::PAID_DONATION_STATUSES)
            ->where('is_anonymous', false)
            ->selectRaw("COALESCE(NULLIF(CAST(alumni_id AS TEXT), ''), NULLIF(LOWER(donor_email), ''), NULLIF(donor_name, ''), CAST(id AS TEXT)) as donor_key, MAX(donor_name) as donor_name, MAX(donor_email) as donor_email, MAX(donor_mobile) as donor_mobile, MIN(CAST(alumni_id AS TEXT)) as alumni_id, MAX(batch_year) as batch_year, SUM(amount) as total_amount, COUNT(*) as donation_count, MAX(paid_at) as last_donation_at")
            ->groupByRaw("COALESCE(NULLIF(CAST(alumni_id AS TEXT), ''), NULLIF(LOWER(donor_email), ''), NULLIF(donor_name, ''), CAST(id AS TEXT))")
            ->orderByDesc('total_amount')
            ->limit(11)
            ->get();

        $donors = [];
        foreach ($rows as $row) {
            $donors[] = [
                'donor_name' => $row->donor_name,
                'donor_email' => $row->donor_email,
                'donor_mobile' => $row->donor_mobile,
                'alumni_id' => $row->alumni_id,
                'batch_year' => $row->batch_year !== null ? (int) $row->batch_year : null,
                'is_anonymous' => false,
                'total_amount' => round((float) $row->total_amount, 2),
                'donation_count' => (int) $row->donation_count,
                'last_donation_at' => $row->last_donation_at ? Carbon::parse((string) $row->last_donation_at)->toIso8601String() : null,
            ];
        }

        if ($includeAnonymous) {
            $anonymous = AlumniDonation::where('tenant_id', $tenantId)
                ->whereIn('status', self::PAID_DONATION_STATUSES)
                ->where('is_anonymous', true)
                ->selectRaw('SUM(amount) as total_amount, COUNT(*) as donation_count, MAX(paid_at) as last_donation_at')
                ->first();
            if ($anonymous && (int) $anonymous->donation_count > 0) {
                $donors[] = [
                    'donor_name' => 'Anonymous Donor',
                    'donor_email' => null,
                    'donor_mobile' => null,
                    'alumni_id' => null,
                    'batch_year' => null,
                    'is_anonymous' => true,
                    'total_amount' => round((float) $anonymous->total_amount, 2),
                    'donation_count' => (int) $anonymous->donation_count,
                    'last_donation_at' => $anonymous->last_donation_at ? Carbon::parse((string) $anonymous->last_donation_at)->toIso8601String() : null,
                ];
            }
        }

        usort($donors, fn (array $a, array $b) => $b['total_amount'] <=> $a['total_amount']);
        $donors = array_slice($donors, 0, 10);
        foreach ($donors as $index => $donor) {
            $donors[$index] = ['rank' => $index + 1] + $donor;
        }

        return $donors;
    }

    protected function fundUtilization(string $tenantId, float $totalRaised): array
    {
        $totalUtilized = round((float) AlumniDonationFundUsage::where('tenant_id', $tenantId)->sum('amount'), 2);
        $rows = AlumniDonationFundUsage::where('tenant_id', $tenantId)
            ->selectRaw('expense_category, COUNT(*) as usage_count, SUM(amount) as total_amount')
            ->groupBy('expense_category')
            ->orderByDesc('total_amount')
            ->get();
        $breakdown = [];
        foreach ($rows as $row) {
            $key = (string) $row->expense_category;
            $amount = round((float) $row->total_amount, 2);
            $breakdown[] = [
                'expense_category' => $key,
                'expense_category_label' => AlumniDonationFundService::EXPENSE_CATEGORIES[$key] ?? $key,
                'usage_count' => (int) $row->usage_count,
                'total_amount' => $amount,
                'percentage' => $this->percentage($amount, $totalUtilized),
            ];
        }

        return [
            'total_utilized' => $totalUtilized,
            'utilization_rate_percent' => $totalRaised > 0 ? round(($totalUtilized / $totalRaised) * 100, 2) : 0.0,
            'expense_breakdown' => $breakdown,
        ];
    }

    protected function loginFrequencyBuckets(string $tenantId, int $totalAlumni): array
    {
        $rows = AlumniLoginHistory::where('tenant_id', $tenantId)
            ->where('status', AlumniLoginHistory::STATUS_SUCCESS)
            ->whereNotNull('alumni_id')
            ->selectRaw('alumni_id, COUNT(*) as total')
            ->groupBy('alumni_id')
            ->get();
        $counts = array_fill_keys(array_keys(self::LOGIN_FREQUENCY_BUCKETS), 0);
        $withLogin = 0;
        $totalLogins = 0;
        foreach ($rows as $row) {
            $logins = (int) $row->total;
            if ($logins <= 0) {
                continue;
            }
            $totalLogins += $logins;
            $withLogin++;
            if ($logins <= 2) {
                $counts['1-2']++;
            } elseif ($logins <= 5) {
                $counts['3-5']++;
            } elseif ($logins <= 10) {
                $counts['6-10']++;
            } else {
                $counts['11+']++;
            }
        }
        $counts['0'] = max(0, $totalAlumni - $withLogin);
        $buckets = [];
        foreach (self::LOGIN_FREQUENCY_BUCKETS as $key => $label) {
            $buckets[] = [
                'bucket' => $key,
                'label' => $label,
                'count' => $counts[$key],
                'percentage' => $this->percentage($counts[$key], $totalAlumni),
            ];
        }

        return [
            'buckets' => $buckets,
            'total_alumni' => $totalAlumni,
            'alumni_with_portal_login' => $withLogin,
            'total_successful_logins' => $totalLogins,
        ];
    }

    protected function newsletterEngagementMetrics(string $tenantId): array
    {
        $sent = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where('status', AlumniNewsletterRecipient::STATUS_SENT)
            ->count();
        $opened = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->whereNotNull('opened_at')
            ->count();
        $clicked = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where('click_count', '>', 0)
            ->count();
        $unsubscribed = AlumniNewsletterRecipient::where('tenant_id', $tenantId)
            ->where(function ($q) {
                $q->where('status', AlumniNewsletterRecipient::STATUS_UNSUBSCRIBED)
                    ->orWhereNotNull('unsubscribed_at');
            })
            ->count();
        $newslettersTotal = AlumniNewsletter::where('tenant_id', $tenantId)->count();
        $newslettersPublished = AlumniNewsletter::where('tenant_id', $tenantId)
            ->where('status', AlumniNewsletter::STATUS_PUBLISHED)
            ->count();
        $shares = AlumniNewsletterShare::where('tenant_id', $tenantId)->count();

        return [
            'newsletters_total' => $newslettersTotal,
            'newsletters_published' => $newslettersPublished,
            'sent_count' => $sent,
            'opened_count' => $opened,
            'clicked_count' => $clicked,
            'unsubscribed_count' => $unsubscribed,
            'open_rate_percent' => $this->percentage($opened, $sent),
            'click_rate_percent' => $this->percentage($clicked, $sent),
            'shares_count' => $shares,
        ];
    }

    protected function eventAttendanceMetrics(string $tenantId): array
    {
        $base = AlumniEventInvitee::where('tenant_id', $tenantId);
        $invited = (clone $base)->count();
        $attending = (clone $base)->where('rsvp_status', AlumniEventInvitee::RSVP_YES)->count();
        $maybe = (clone $base)->where('rsvp_status', AlumniEventInvitee::RSVP_MAYBE)->count();
        $declined = (clone $base)->where('rsvp_status', AlumniEventInvitee::RSVP_NO)->count();
        $pending = (clone $base)->where('rsvp_status', AlumniEventInvitee::RSVP_PENDING)->count();

        return [
            'invited_count' => $invited,
            'attending_count' => $attending,
            'maybe_count' => $maybe,
            'declined_count' => $declined,
            'pending_count' => $pending,
            'attendance_rate_percent' => $this->percentage($attending, $invited),
        ];
    }

    protected function eventParticipationByBatch(string $tenantId): array
    {
        $rows = DB::table('alumni_event_invitees as i')
            ->join('alumni as a', 'a.id', '=', 'i.alumni_id')
            ->where('i.tenant_id', $tenantId)
            ->where('a.tenant_id', $tenantId)
            ->whereNotNull('a.graduation_year')
            ->selectRaw(
                'a.graduation_year as batch_year, COUNT(*) as invited_count, '
                .'SUM(CASE WHEN i.rsvp_status = ? THEN 1 ELSE 0 END) as attending_count, '
                .'SUM(CASE WHEN i.rsvp_status = ? THEN 1 ELSE 0 END) as maybe_count, '
                .'SUM(CASE WHEN i.rsvp_status = ? THEN 1 ELSE 0 END) as declined_count, '
                .'SUM(CASE WHEN i.rsvp_status = ? THEN 1 ELSE 0 END) as pending_count',
                [AlumniEventInvitee::RSVP_YES, AlumniEventInvitee::RSVP_MAYBE, AlumniEventInvitee::RSVP_NO, AlumniEventInvitee::RSVP_PENDING]
            )
            ->groupBy('a.graduation_year')
            ->orderByDesc('a.graduation_year')
            ->get();
        $result = [];
        foreach ($rows as $row) {
            $invited = (int) $row->invited_count;
            $attending = (int) $row->attending_count;
            $result[] = [
                'batch_year' => (int) $row->batch_year,
                'invited_count' => $invited,
                'attending_count' => $attending,
                'maybe_count' => (int) $row->maybe_count,
                'declined_count' => (int) $row->declined_count,
                'pending_count' => (int) $row->pending_count,
                'attendance_rate_percent' => $this->percentage($attending, $invited),
            ];
        }

        return $result;
    }

    protected function mentorshipMetrics(string $tenantId): array
    {
        $mentorships = AlumniMentorship::where('tenant_id', $tenantId);
        $ratingAvg = AlumniMentorship::where('tenant_id', $tenantId)
            ->whereNotNull('rating')
            ->avg('rating');
        if ($ratingAvg === null) {
            $ratingAvg = AlumniMentorshipSession::where('tenant_id', $tenantId)
                ->whereNotNull('mentor_rating')
                ->avg('mentor_rating');
        }

        return [
            'total_programs' => AlumniMentorshipProgram::where('tenant_id', $tenantId)->count(),
            'active_programs' => AlumniMentorshipProgram::where('tenant_id', $tenantId)
                ->where('status', AlumniMentorshipProgram::STATUS_ACTIVE)
                ->count(),
            'total_mentors' => AlumniMentor::where('tenant_id', $tenantId)->count(),
            'approved_mentors' => AlumniMentor::where('tenant_id', $tenantId)
                ->where('status', AlumniMentor::STATUS_APPROVED)
                ->count(),
            'pending_mentor_applications' => AlumniMentor::where('tenant_id', $tenantId)
                ->where('status', AlumniMentor::STATUS_PENDING)
                ->count(),
            'total_applications' => AlumniMenteeApplication::where('tenant_id', $tenantId)->count(),
            'pending_applications' => AlumniMenteeApplication::where('tenant_id', $tenantId)
                ->where('status', AlumniMenteeApplication::STATUS_PENDING)
                ->count(),
            'total_mentorships' => (clone $mentorships)->count(),
            'active_mentorships' => (clone $mentorships)->where('status', AlumniMentorship::STATUS_ACTIVE)->count(),
            'pending_mentorships' => (clone $mentorships)->where('status', AlumniMentorship::STATUS_PENDING_MENTOR_APPROVAL)->count(),
            'completed_mentorships' => (clone $mentorships)->where('status', AlumniMentorship::STATUS_COMPLETED)->count(),
            'sessions_completed' => AlumniMentorshipSession::where('tenant_id', $tenantId)
                ->where('status', AlumniMentorshipSession::STATUS_COMPLETED)
                ->count(),
            'sessions_scheduled' => AlumniMentorshipSession::where('tenant_id', $tenantId)
                ->where('status', AlumniMentorshipSession::STATUS_SCHEDULED)
                ->count(),
            'mentor_rating_average' => $ratingAvg !== null ? round((float) $ratingAvg, 2) : 0.0,
        ];
    }

    protected function mentorshipParticipation(string $tenantId, int $totalAlumni): array
    {
        $mentorIds = AlumniMentor::where('tenant_id', $tenantId)
            ->where('status', AlumniMentor::STATUS_APPROVED)
            ->whereNotNull('alumni_id')
            ->distinct()
            ->pluck('alumni_id')
            ->all();
        $menteeApplicationIds = AlumniMenteeApplication::where('tenant_id', $tenantId)
            ->whereNotNull('alumni_id')
            ->distinct()
            ->pluck('alumni_id')
            ->all();
        $menteeIds = AlumniMentorship::where('tenant_id', $tenantId)
            ->whereNotNull('mentee_alumni_id')
            ->distinct()
            ->pluck('mentee_alumni_id')
            ->all();
        $mentorIds = array_values(array_unique(array_filter($mentorIds)));
        $menteeIds = array_values(array_unique(array_filter(array_merge($menteeApplicationIds, $menteeIds))));
        $participants = array_values(array_unique(array_merge($mentorIds, $menteeIds)));

        return [
            'participant_count' => count($participants),
            'mentor_count' => count($mentorIds),
            'mentee_count' => count($menteeIds),
            'participation_percent' => $this->percentage(count($participants), $totalAlumni),
        ];
    }

    protected function storySubmissionMetrics(string $tenantId): array
    {
        return [
            'total_submissions' => AlumniSuccessStory::where('tenant_id', $tenantId)->count(),
            'published_count' => AlumniSuccessStory::where('tenant_id', $tenantId)
                ->where('status', AlumniSuccessStory::STATUS_PUBLISHED)
                ->count(),
            'pending_review_count' => AlumniSuccessStory::where('tenant_id', $tenantId)
                ->where('status', AlumniSuccessStory::STATUS_PENDING_REVIEW)
                ->count(),
            'featured_count' => AlumniSuccessStory::where('tenant_id', $tenantId)
                ->where('is_featured', true)
                ->count(),
        ];
    }

    protected function storyEngagementReport(string $tenantId): array
    {
        $base = AlumniSuccessStory::where('tenant_id', $tenantId);
        $total = (clone $base)->count();
        $publishedQuery = AlumniSuccessStory::where('tenant_id', $tenantId)
            ->where('status', AlumniSuccessStory::STATUS_PUBLISHED);
        $published = (clone $publishedQuery)->count();
        $featured = AlumniSuccessStory::where('tenant_id', $tenantId)
            ->where('status', AlumniSuccessStory::STATUS_PUBLISHED)
            ->where('is_featured', true)
            ->count();
        $aggregate = (clone $base)
            ->selectRaw('COALESCE(SUM(view_count), 0) as total_views, COALESCE(SUM(like_count), 0) as total_likes, COALESCE(SUM(comment_count), 0) as total_comments, COALESCE(SUM(share_count), 0) as total_shares')
            ->first();
        $typeRows = (clone $publishedQuery)
            ->whereNotNull('achievement_type')
            ->where('achievement_type', '!=', '')
            ->selectRaw('achievement_type, COUNT(*) as total')
            ->groupBy('achievement_type')
            ->orderByDesc('total')
            ->get();
        $byType = [];
        foreach ($typeRows as $row) {
            $key = (string) $row->achievement_type;
            $byType[] = [
                'achievement_type' => $key,
                'label' => AlumniSuccessStory::ACHIEVEMENT_TYPES[$key] ?? $key,
                'count' => (int) $row->total,
            ];
        }
        $recent = (clone $publishedQuery)
            ->orderByDesc('published_at')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (AlumniSuccessStory $story) => $this->storySummaryPayload($story))
            ->values()
            ->all();

        return [
            'total_stories' => $total,
            'published_count' => $published,
            'pending_review_count' => AlumniSuccessStory::where('tenant_id', $tenantId)
                ->where('status', AlumniSuccessStory::STATUS_PENDING_REVIEW)
                ->count(),
            'rejected_count' => AlumniSuccessStory::where('tenant_id', $tenantId)
                ->where('status', AlumniSuccessStory::STATUS_REJECTED)
                ->count(),
            'revision_requested_count' => AlumniSuccessStory::where('tenant_id', $tenantId)
                ->where('status', AlumniSuccessStory::STATUS_REVISION_REQUESTED)
                ->count(),
            'featured_count' => $featured,
            'total_views' => (int) ($aggregate->total_views ?? 0),
            'total_likes' => (int) ($aggregate->total_likes ?? 0),
            'total_comments' => (int) ($aggregate->total_comments ?? 0),
            'total_shares' => (int) ($aggregate->total_shares ?? 0),
            'published_by_achievement_type' => $byType,
            'recent_published' => $recent,
        ];
    }

    protected function storySummaryPayload(AlumniSuccessStory $story): array
    {
        $achievementType = (string) ($story->achievement_type ?? '');
        $industry = (string) ($story->industry ?? '');

        return [
            'id' => $story->id,
            'title' => $story->title,
            'alumni_name' => $story->alumni_name,
            'batch_year' => $story->batch_year !== null ? (int) $story->batch_year : null,
            'achievement_type' => $story->achievement_type,
            'achievement_type_label' => AlumniSuccessStory::ACHIEVEMENT_TYPES[$achievementType] ?? ($achievementType !== '' ? $achievementType : null),
            'industry' => $story->industry,
            'industry_label' => AlumniSuccessStory::INDUSTRIES[$industry] ?? ($industry !== '' ? $industry : null),
            'country' => $story->country,
            'location_city' => $story->location_city,
            'is_featured' => (bool) $story->is_featured,
            'view_count' => (int) $story->view_count,
            'like_count' => (int) $story->like_count,
            'published_at' => $story->published_at?->toIso8601String(),
        ];
    }

    protected function scholarshipBeneficiaries(string $tenantId): array
    {
        $campaigns = AlumniDonationCampaign::where('tenant_id', $tenantId)
            ->whereIn('campaign_type', self::SCHOLARSHIP_CAMPAIGN_TYPES)
            ->orderBy('title')
            ->get(['id', 'title', 'campaign_type', 'status', 'target_amount', 'raised_amount']);
        $campaignIds = $campaigns->pluck('id')->all();
        $stats = empty($campaignIds)
            ? collect()
            : AlumniDonationFundUsage::where('tenant_id', $tenantId)
                ->whereIn('campaign_id', $campaignIds)
                ->selectRaw("campaign_id, COUNT(*) as total_usages, SUM(amount) as total_amount, SUM(CASE WHEN beneficiary_info IS NOT NULL AND TRIM(beneficiary_info) <> '' THEN 1 ELSE 0 END) as with_info_count")
                ->groupBy('campaign_id')
                ->get()
                ->keyBy('campaign_id');

        $beneficiaryCount = 0;
        $rows = [];
        foreach ($campaigns as $campaign) {
            $stat = $stats->get($campaign->id);
            $usages = (int) ($stat->total_usages ?? 0);
            $withInfo = (int) ($stat->with_info_count ?? 0);
            $count = $withInfo > 0 ? $withInfo : $usages;
            $beneficiaryCount += $count;
            $rows[] = [
                'campaign_id' => $campaign->id,
                'title' => $campaign->title,
                'campaign_type' => $campaign->campaign_type,
                'campaign_type_label' => AlumniDonationCampaign::TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
                'status' => $campaign->status,
                'beneficiary_count' => $count,
                'usage_count' => $usages,
                'total_disbursed' => round((float) ($stat->total_amount ?? 0), 2),
                'uses_beneficiary_info' => $withInfo > 0,
            ];
        }

        return [
            'beneficiary_count' => $beneficiaryCount,
            'scholarship_campaign_count' => $campaigns->count(),
            'total_disbursed_amount' => round(array_sum(array_column($rows, 'total_disbursed')), 2),
            'campaigns' => $rows,
        ];
    }

    protected function notableAchievements(string $tenantId): array
    {
        $publishedQuery = AlumniSuccessStory::where('tenant_id', $tenantId)
            ->where('status', AlumniSuccessStory::STATUS_PUBLISHED);
        $publishedCount = (clone $publishedQuery)->count();
        $featuredCount = (clone $publishedQuery)->where('is_featured', true)->count();
        $typeRows = (clone $publishedQuery)
            ->whereNotNull('achievement_type')
            ->where('achievement_type', '!=', '')
            ->selectRaw('achievement_type, COUNT(*) as total')
            ->groupBy('achievement_type')
            ->orderByDesc('total')
            ->get();
        $byType = [];
        foreach ($typeRows as $row) {
            $key = (string) $row->achievement_type;
            $byType[] = [
                'achievement_type' => $key,
                'label' => AlumniSuccessStory::ACHIEVEMENT_TYPES[$key] ?? $key,
                'count' => (int) $row->total,
            ];
        }
        $stories = (clone $publishedQuery)
            ->orderByDesc('is_featured')
            ->orderByDesc('published_at')
            ->limit(10)
            ->get()
            ->map(fn (AlumniSuccessStory $story) => $this->storySummaryPayload($story))
            ->values()
            ->all();

        $awardQuery = Alumni::where('tenant_id', $tenantId)
            ->whereNotNull('awards_achievements')
            ->where('awards_achievements', '!=', '')
            ->whereRaw("TRIM(awards_achievements) <> ''");
        $awardCount = (clone $awardQuery)->count();
        $awards = (clone $awardQuery)
            ->orderByDesc('graduation_year')
            ->limit(10)
            ->get(['id', 'alumni_id', 'full_name_en', 'graduation_year', 'awards_achievements'])
            ->map(fn (Alumni $alumni) => [
                'id' => $alumni->id,
                'alumni_id' => $alumni->alumni_id,
                'full_name_en' => $alumni->full_name_en,
                'graduation_year' => $alumni->graduation_year !== null ? (int) $alumni->graduation_year : null,
                'awards_achievements' => $alumni->awards_achievements,
            ])
            ->values()
            ->all();

        return [
            'published_success_stories_count' => $publishedCount,
            'featured_success_stories_count' => $featuredCount,
            'achievement_type_distribution' => $byType,
            'success_stories' => $stories,
            'alumni_awards_achievements_count' => $awardCount,
            'alumni_awards_achievements' => $awards,
        ];
    }

    protected function careerDiversity(string $tenantId, int $totalAlumni): array
    {
        $industryDistribution = $this->industryDistribution($tenantId, $totalAlumni);
        $employmentDistribution = $this->employmentDistribution($tenantId, $totalAlumni);
        $profiled = AlumniProfessionalProfile::where('tenant_id', $tenantId)
            ->where(function ($q) {
                $q->where(function ($inner) {
                    $inner->whereNotNull('industry')->where('industry', '!=', '');
                })->orWhere(function ($inner) {
                    $inner->whereNotNull('employment_status')->where('employment_status', '!=', '');
                });
            })
            ->count();
        $industryCount = AlumniProfessionalProfile::where('tenant_id', $tenantId)
            ->whereNotNull('industry')
            ->where('industry', '!=', '')
            ->selectRaw('COUNT(DISTINCT industry) as total')
            ->first();
        $employmentCount = AlumniProfessionalProfile::where('tenant_id', $tenantId)
            ->whereNotNull('employment_status')
            ->where('employment_status', '!=', '')
            ->selectRaw('COUNT(DISTINCT employment_status) as total')
            ->first();

        return [
            'profiled_alumni_count' => $profiled,
            'distinct_industries_count' => (int) ($industryCount->total ?? 0),
            'distinct_employment_statuses_count' => (int) ($employmentCount->total ?? 0),
            'industry_distribution' => $industryDistribution,
            'employment_status_distribution' => $employmentDistribution,
        ];
    }

    protected function geographicReach(string $tenantId, int $totalAlumni): array
    {
        $location = $this->locationDistribution($tenantId, $totalAlumni);

        return [
            'countries_count' => count($location['by_country']),
            'divisions_count' => count($location['by_division']),
            'cities_count' => count($location['by_city']),
            'abroad_alumni_count' => $location['abroad_alumni_count'],
            'domestic_alumni_count' => $location['domestic_alumni_count'],
            'international_percent' => $this->percentage($location['abroad_alumni_count'], $totalAlumni),
            'by_country' => $location['by_country'],
            'by_division' => $location['by_division'],
            'top_cities' => array_slice($location['by_city'], 0, 10),
        ];
    }

    protected function networkSizeGrowth(string $tenantId): array
    {
        $yearRows = Alumni::where('tenant_id', $tenantId)
            ->selectRaw('CAST(EXTRACT(YEAR FROM created_at) AS INTEGER) as year, COUNT(*) as new_alumni')
            ->groupByRaw('CAST(EXTRACT(YEAR FROM created_at) AS INTEGER)')
            ->orderByRaw('CAST(EXTRACT(YEAR FROM created_at) AS INTEGER)')
            ->get();
        $running = 0;
        $growth = [];
        foreach ($yearRows as $row) {
            $new = (int) $row->new_alumni;
            $running += $new;
            $growth[] = [
                'year' => (int) $row->year,
                'new_alumni' => $new,
                'cumulative_total' => $running,
            ];
        }

        $connectionBase = AlumniConnection::where('tenant_id', $tenantId);

        return [
            'yearly_growth' => $growth,
            'total_connections' => (clone $connectionBase)->count(),
            'accepted_connections' => (clone $connectionBase)->where('status', AlumniConnection::STATUS_ACCEPTED)->count(),
            'pending_connections' => (clone $connectionBase)->where('status', AlumniConnection::STATUS_PENDING)->count(),
            'active_portal_accounts' => AlumniAccount::where('tenant_id', $tenantId)
                ->where('account_status', AlumniAccount::STATUS_ACTIVE)
                ->count(),
        ];
    }
}
