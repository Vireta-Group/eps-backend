<?php

namespace App\Services\Certificate;

use App\Models\CertificateIssuance;
use App\Models\CertificateIssueApproval;
use App\Models\CertificateRequest;
use App\Models\CertificateType;
use App\Models\CertificateVerificationLog;
use App\Services\Certificate\Concerns\CertificateAnalyticsHelpers;
use Carbon\Carbon;

class CertificateAnalyticsService
{
    use CertificateAnalyticsHelpers;

    protected const ISSUED_STATUSES = ['issued', 'revoked'];

    protected const PENDING_REQUEST_STATUSES = ['submitted', 'under_review', 'processing', 'approved', 'ready'];

    public function dashboard(string $tenantId): array
    {
        $now = now();
        $monthStart = $now->copy()->startOfMonth();
        $monthEnd = $now->copy()->endOfMonth();
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();

        $totalIssued = CertificateIssuance::where('tenant_id', $tenantId)
            ->whereIn('status', self::ISSUED_STATUSES)
            ->count();

        $thisMonthIssued = CertificateIssuance::where('tenant_id', $tenantId)
            ->whereIn('status', self::ISSUED_STATUSES)
            ->whereBetween('issue_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->count();

        $pendingRequests = CertificateRequest::where('tenant_id', $tenantId)
            ->whereIn('status', self::PENDING_REQUEST_STATUSES)
            ->count();

        $pendingApprovals = CertificateIssueApproval::where('tenant_id', $tenantId)
            ->where('status', 'pending')
            ->count();

        $pendingApprovalIssuances = CertificateIssuance::where('tenant_id', $tenantId)
            ->where('status', 'pending_approval')
            ->count();

        $recentIssued = CertificateIssuance::where('tenant_id', $tenantId)
            ->whereIn('status', self::ISSUED_STATUSES)
            ->with(['certificateType:id,name,code'])
            ->orderByDesc('issued_at')
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(function (CertificateIssuance $issuance) {
                return [
                    'id' => $issuance->id,
                    'certificate_number' => $issuance->certificate_number,
                    'certificate_type_id' => $issuance->certificate_type_id,
                    'certificate_type' => $issuance->certificateType ? [
                        'id' => $issuance->certificateType->id,
                        'name' => $issuance->certificateType->name,
                        'code' => $issuance->certificateType->code,
                    ] : null,
                    'recipient_type' => $issuance->recipient_type,
                    'recipient_type_label' => CertificateIssuance::RECIPIENT_TYPES[$issuance->recipient_type] ?? $issuance->recipient_type,
                    'recipient_name' => $issuance->recipient_name,
                    'recipient_code' => $issuance->recipient_code,
                    'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                    'status' => $issuance->status,
                    'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
                    'issued_by_name' => $issuance->issued_by_name,
                    'issued_at' => $issuance->issued_at?->toIso8601String(),
                    'verify_url' => $issuance->verify_url,
                ];
            })
            ->values()
            ->all();

        $verificationTodayCount = CertificateVerificationLog::where('tenant_id', $tenantId)
            ->whereBetween('verified_at', [$todayStart, $todayEnd])
            ->count();

        $revokedCount = CertificateIssuance::where('tenant_id', $tenantId)
            ->where('status', 'revoked')
            ->count();

        // Type distribution + top issued types
        $typeCounts = CertificateIssuance::where('tenant_id', $tenantId)
            ->whereIn('status', self::ISSUED_STATUSES)
            ->get(['certificate_type_id'])
            ->groupBy('certificate_type_id')
            ->map(fn ($rows) => $rows->count());
        $typeIds = $typeCounts->keys()->filter()->values()->all();
        $types = $typeIds === []
            ? collect()
            : CertificateType::where('tenant_id', $tenantId)->whereIn('id', $typeIds)->get(['id', 'name', 'code'])->keyBy('id');

        $typeDistribution = $typeCounts
            ->map(function ($count, $typeId) use ($types, $totalIssued) {
                $type = $typeId ? $types->get($typeId) : null;

                return [
                    'certificate_type_id' => $typeId ?: null,
                    'name' => $type?->name ?? 'Unspecified',
                    'code' => $type?->code,
                    'count' => (int) $count,
                    'percentage' => $this->analyticsPercent((int) $count, $totalIssued),
                ];
            })
            ->sortByDesc('count')
            ->values()
            ->all();
        $topIssuedTypes = array_slice($typeDistribution, 0, 5);

        // Monthly issue trend (last 12 months) aggregated in PHP for DB portability
        $trendStart = $now->copy()->startOfMonth()->subMonths(11);
        $trend = [];
        for ($i = 11; $i >= 0; $i--) {
            $month = $now->copy()->startOfMonth()->subMonths($i);
            $trend[$month->format('Y-m')] = [
                'month' => $month->format('Y-m'),
                'label' => $month->format('M Y'),
                'count' => 0,
            ];
        }
        $issuedRows = CertificateIssuance::where('tenant_id', $tenantId)
            ->whereIn('status', self::ISSUED_STATUSES)
            ->where('issue_date', '>=', $trendStart->toDateString())
            ->get(['issue_date', 'issued_at']);
        foreach ($issuedRows as $row) {
            $date = $row->issue_date ?: $row->issued_at;
            if (! $date) {
                continue;
            }
            try {
                $key = Carbon::parse($date)->format('Y-m');
            } catch (\Throwable) {
                continue;
            }
            if (isset($trend[$key])) {
                $trend[$key]['count']++;
            }
        }
        $monthlyTrend = array_values($trend);

        // Most requested types
        $requestRows = CertificateRequest::where('tenant_id', $tenantId)
            ->get(['certificate_type_id', 'status']);
        $requestGrouped = [];
        foreach ($requestRows as $row) {
            $key = (string) $row->certificate_type_id;
            if (! isset($requestGrouped[$key])) {
                $requestGrouped[$key] = [
                    'certificate_type_id' => $row->certificate_type_id,
                    'total_requests' => 0,
                    'pending_requests' => 0,
                    'delivered_requests' => 0,
                ];
            }
            $requestGrouped[$key]['total_requests']++;
            if (in_array($row->status, self::PENDING_REQUEST_STATUSES, true)) {
                $requestGrouped[$key]['pending_requests']++;
            }
            if ($row->status === 'delivered') {
                $requestGrouped[$key]['delivered_requests']++;
            }
        }
        $requestTypeIds = array_filter(array_keys($requestGrouped));
        $requestTypes = $requestTypeIds === []
            ? collect()
            : CertificateType::where('tenant_id', $tenantId)->whereIn('id', $requestTypeIds)->get(['id', 'name', 'code'])->keyBy('id');
        $mostRequestedTypes = collect($requestGrouped)
            ->map(function ($row) use ($requestTypes) {
                $type = $requestTypes->get($row['certificate_type_id']);

                return $row + [
                    'name' => $type?->name ?? 'Unspecified',
                    'code' => $type?->code,
                ];
            })
            ->sortByDesc('total_requests')
            ->values()
            ->slice(0, 5)
            ->all();

        $totalRequests = CertificateRequest::where('tenant_id', $tenantId)->count();
        $totalVerificationsToday = $verificationTodayCount;

        return [
            'generated_at' => $now->toIso8601String(),
            'overview' => [
                'total_certificates_issued' => $totalIssued,
                'this_month_issued' => $thisMonthIssued,
                'pending_requests' => $pendingRequests,
                'pending_approvals' => $pendingApprovals,
                'pending_approval_issuances' => $pendingApprovalIssuances,
                'verification_today_count' => $totalVerificationsToday,
                'revoked_certificates_count' => $revokedCount,
                'total_requests' => $totalRequests,
            ],
            'recently_issued' => $recentIssued,
            'certificate_type_distribution' => $typeDistribution,
            'monthly_issue_trend' => $monthlyTrend,
            'top_issued_types' => $topIssuedTypes,
            'most_requested_types' => $mostRequestedTypes,
        ];
    }
}
