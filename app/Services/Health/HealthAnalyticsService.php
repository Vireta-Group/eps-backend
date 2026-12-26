<?php

namespace App\Services\Health;

use App\Models\HealthCampaign;
use App\Models\HealthCampaignFollowup;
use App\Models\HealthCheckup;
use App\Models\HealthDiagnosis;
use App\Models\HealthDispensing;
use App\Models\HealthGrowthAlert;
use App\Models\HealthLowStockAlert;
use App\Models\HealthMedicineBatch;
use App\Models\HealthReferral;
use App\Models\HealthReferralFollowup;
use App\Models\HealthRestRecord;
use App\Models\HealthVisit;
use App\Models\Student;
use App\Models\StudentHealthProfile;
use App\Models\User;
use App\Models\VaccinationRecord;
use App\Services\Health\Concerns\HealthProfileHelpers;
use Carbon\Carbon;

class HealthAnalyticsService
{
    use HealthProfileHelpers;

    public function __construct(
        protected HealthInventoryReportService $inventoryReports,
        protected HealthInventoryService $inventory
    ) {
    }

    public function meta(): array
    {
        return [
            'report_types' => [
                'morbidity' => 'Morbidity Report',
                'medicine' => 'Medicine Report',
                'campaign' => 'Campaign Report',
                'annual' => 'Annual Health Report',
            ],
            'morbidity_period_types' => ['month' => 'Monthly', 'range' => 'Date Range'],
            'age_groups' => ['0-5', '6-10', '11-14', '15-18', '19+', 'unknown'],
            'outbreak_detection' => [
                'window_days' => 7,
                'baseline_weeks' => 4,
                'multiplier' => 2,
                'min_cases' => 3,
            ],
            'vaccination_due_window_days' => 7,
            'authority_submission_defaults' => [
                'prepared_by' => null,
                'designation' => 'School Health Coordinator',
                'signature_line' => 'Authorized Signature & School Seal',
            ],
        ];
    }

    // ===== Real-time Health Dashboard =====

    public function dashboard(string $tenantId): array
    {
        $today = now()->toDateString();

        $todayVisitsQuery = fn () => HealthVisit::where('tenant_id', $tenantId)->whereDate('visit_date', $today);
        $todayVisitCount = $todayVisitsQuery()->count();
        $todayVisits = $todayVisitsQuery()
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (HealthVisit $visit) => [
                'id' => $visit->id,
                'visit_code' => $visit->visit_code,
                'visit_date' => $visit->visit_date?->format('Y-m-d'),
                'visit_time' => $visit->visit_time,
                'patient_type' => $visit->patient_type,
                'patient_name' => $visit->patient_name,
                'class_name' => $visit->class_name,
                'status' => $visit->status,
                'completed_at' => $visit->completed_at?->toIso8601String(),
            ])->values()->all();

        $currentPatientsQuery = fn () => HealthRestRecord::where('tenant_id', $tenantId)->where('status', 'resting');
        $currentPatientCount = $currentPatientsQuery()->count();
        $currentPatients = $currentPatientsQuery()
            ->with('bed')
            ->orderByDesc('started_at')
            ->limit(20)
            ->get()
            ->map(fn (HealthRestRecord $record) => [
                'id' => $record->id,
                'patient_type' => $record->patient_type,
                'patient_name' => $record->patient_name,
                'class_name' => $record->class_name,
                'section_name' => $record->section_name,
                'bed_number' => $record->bed_number ?: $record->bed?->bed_number,
                'started_at' => $record->started_at?->toIso8601String(),
                'expected_duration_minutes' => $record->expected_duration_minutes,
                'elapsed_minutes' => $record->started_at ? max(0, (int) $record->started_at->diffInMinutes(now())) : null,
            ])->values()->all();

        $lowStock = $this->inventory->lowStockDashboard($tenantId);
        $activeLowStockAlerts = HealthLowStockAlert::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->selectRaw('alert_level, COUNT(*) as total')
            ->groupBy('alert_level')
            ->pluck('total', 'alert_level')
            ->all();

        $upcomingCampaignQuery = fn () => HealthCampaign::where('tenant_id', $tenantId)
            ->whereIn('status', ['approved', 'ongoing'])
            ->whereDate('campaign_date', '>=', $today);
        $upcomingCampaignCount = $upcomingCampaignQuery()->count();
        $upcomingCampaigns = $upcomingCampaignQuery()
            ->withCount('participants')
            ->orderBy('campaign_date')
            ->limit(5)
            ->get()
            ->map(fn (HealthCampaign $campaign) => [
                'id' => $campaign->id,
                'campaign_code' => $campaign->campaign_code,
                'name' => $campaign->name,
                'campaign_type' => $campaign->campaign_type,
                'campaign_type_label' => HealthCampaign::CAMPAIGN_TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
                'campaign_date' => $campaign->campaign_date?->format('Y-m-d'),
                'venue' => $campaign->venue,
                'status' => $campaign->status,
                'participants_count' => (int) ($campaign->participants_count ?? 0),
            ])->values()->all();

        $pendingFollowupQuery = fn () => HealthCampaignFollowup::where('tenant_id', $tenantId)
            ->whereIn('status', ['pending', 'in_progress']);
        $pendingFollowupCount = $pendingFollowupQuery()->count();
        $overdueFollowupCount = HealthCampaignFollowup::where('tenant_id', $tenantId)
            ->whereIn('status', ['pending', 'in_progress'])
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', $today)
            ->count();
        $pendingFollowups = $pendingFollowupQuery()
            ->with('campaign')
            ->orderBy('due_date')
            ->limit(10)
            ->get()
            ->map(fn (HealthCampaignFollowup $followup) => [
                'id' => $followup->id,
                'campaign_id' => $followup->campaign_id,
                'campaign_name' => $followup->campaign?->name,
                'student_name' => $followup->student_name,
                'class_name' => $followup->class_name,
                'followup_type' => $followup->followup_type,
                'priority' => $followup->priority,
                'due_date' => $followup->due_date?->format('Y-m-d'),
                'status' => $followup->status,
                'is_overdue' => $followup->due_date !== null && $followup->due_date->copy()->startOfDay()->lt(now()->startOfDay()),
            ])->values()->all();
        $referralFollowupsDue = HealthReferralFollowup::where('tenant_id', $tenantId)
            ->whereNotNull('next_appointment_date')
            ->whereDate('next_appointment_date', '<=', $today)
            ->count();

        $weekEnd = now()->addDays(7)->toDateString();
        $dueVaccinationQuery = fn () => VaccinationRecord::where('tenant_id', $tenantId)
            ->whereNotNull('next_due_date')
            ->whereBetween('next_due_date', [$today, $weekEnd]);
        $vaccinationDueCount = $dueVaccinationQuery()->count();
        $vaccinationDue = $dueVaccinationQuery()
            ->with('student')
            ->orderBy('next_due_date')
            ->limit(20)
            ->get()
            ->map(fn (VaccinationRecord $record) => [
                'id' => $record->id,
                'student_id' => $record->student_id,
                'student_name' => $record->student?->name_en ?: ($record->student?->name_bn ?: $record->student?->student_id),
                'student_code' => $record->student?->student_id,
                'vaccine_name' => $record->vaccine_name,
                'dose_number' => $record->dose_number,
                'next_due_date' => $record->next_due_date?->format('Y-m-d'),
            ])->values()->all();

        $openGrowthAlerts = HealthGrowthAlert::where('tenant_id', $tenantId)->where('status', 'open')->count();

        return [
            'generated_at' => now()->toIso8601String(),
            'today_medical_room_visits' => [
                'count' => $todayVisitCount,
                'visits' => $todayVisits,
            ],
            'current_patients' => [
                'count' => $currentPatientCount,
                'patients' => $currentPatients,
            ],
            'medicine_low_stock_alert' => [
                'summary' => $lowStock['summary'] ?? [],
                'active_alert_counts' => [
                    'yellow' => (int) ($activeLowStockAlerts['yellow'] ?? 0),
                    'orange' => (int) ($activeLowStockAlerts['orange'] ?? 0),
                    'red' => (int) ($activeLowStockAlerts['red'] ?? 0),
                ],
                'medicines' => array_slice($lowStock['medicines'] ?? [], 0, 10),
            ],
            'upcoming_campaigns' => [
                'count' => $upcomingCampaignCount,
                'campaigns' => $upcomingCampaigns,
            ],
            'pending_followups' => [
                'count' => $pendingFollowupCount + $referralFollowupsDue,
                'campaign_followups' => $pendingFollowupCount,
                'overdue_campaign_followups' => $overdueFollowupCount,
                'referral_followups_due' => $referralFollowupsDue,
                'followups' => $pendingFollowups,
            ],
            'vaccination_due_this_week' => [
                'window_from' => $today,
                'window_to' => $weekEnd,
                'count' => $vaccinationDueCount,
                'records' => $vaccinationDue,
            ],
            'open_growth_alerts' => $openGrowthAlerts,
        ];
    }

    // ===== Monthly Summary =====

    public function monthlySummary(string $tenantId, array $filters = []): array
    {
        $range = $this->monthRange($filters['month'] ?? now()->format('Y-m'));
        $start = $range['start'];
        $end = $range['end'];
        $from = $start->toDateString();
        $to = $end->toDateString();

        $totalVisits = HealthVisit::where('tenant_id', $tenantId)
            ->whereBetween('visit_date', [$from, $to])
            ->count();

        $commonDiagnoses = HealthDiagnosis::where('tenant_id', $tenantId)
            ->whereHas('visit', fn ($visit) => $visit->whereBetween('visit_date', [$from, $to]))
            ->selectRaw('primary_diagnosis, COUNT(*) as total')
            ->groupBy('primary_diagnosis')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'diagnosis' => $row->primary_diagnosis,
                'count' => (int) $row->total,
            ])->values()->all();

        $dispensingQuery = fn () => HealthDispensing::where('tenant_id', $tenantId)
            ->whereBetween('dispensed_at', [$start->copy()->startOfDay(), $end->copy()->endOfDay()]);
        $totalDispensed = (float) $dispensingQuery()->sum('quantity_dispensed');
        $medicineUsage = $dispensingQuery()
            ->selectRaw('medicine_name, SUM(quantity_dispensed) as total_quantity, COUNT(*) as dispensing_count')
            ->groupBy('medicine_name')
            ->orderByDesc('total_quantity')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'medicine_name' => $row->medicine_name,
                'total_quantity' => round((float) $row->total_quantity, 2),
                'dispensing_count' => (int) $row->dispensing_count,
            ])->values()->all();

        $referralQuery = fn () => HealthReferral::where('tenant_id', $tenantId)
            ->whereBetween('referral_date', [$from, $to]);
        $referralsMade = $referralQuery()->count();
        $referralsByStatus = $referralQuery()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total)
            ->all();

        $campaigns = HealthCampaign::where('tenant_id', $tenantId)
            ->whereBetween('campaign_date', [$from, $to])
            ->withCount([
                'participants',
                'participants as excluded_participants_count' => fn ($query) => $query->where('participation_status', 'excluded'),
                'results',
            ])
            ->orderBy('campaign_date')
            ->get();
        $campaignParticipants = (int) $campaigns->sum('participants_count');
        $campaignExcluded = (int) $campaigns->sum('excluded_participants_count');
        $campaignResults = (int) $campaigns->sum('results_count');
        $coverageBase = max(0, $campaignParticipants - $campaignExcluded);
        $campaignCoverageRate = $coverageBase > 0 ? round(($campaignResults / $coverageBase) * 100, 2) : 0.0;

        return [
            'month' => $range['month'],
            'month_label' => $range['label'],
            'from' => $from,
            'to' => $to,
            'generated_at' => now()->toIso8601String(),
            'total_patient_visits' => $totalVisits,
            'common_diagnoses' => $commonDiagnoses,
            'medicine_usage' => [
                'total_quantity_dispensed' => round($totalDispensed, 2),
                'total_dispensing_records' => $dispensingQuery()->count(),
                'medicines' => $medicineUsage,
            ],
            'referrals_made' => [
                'total' => $referralsMade,
                'by_status' => $referralsByStatus,
            ],
            'campaign_coverage' => [
                'campaigns_count' => $campaigns->count(),
                'participants_count' => $campaignParticipants,
                'excluded_count' => $campaignExcluded,
                'results_count' => $campaignResults,
                'coverage_rate' => $campaignCoverageRate,
                'campaigns' => $campaigns->map(function (HealthCampaign $campaign) {
                    $participants = (int) ($campaign->participants_count ?? 0);
                    $excluded = (int) ($campaign->excluded_participants_count ?? 0);
                    $results = (int) ($campaign->results_count ?? 0);
                    $base = max(0, $participants - $excluded);

                    return [
                        'id' => $campaign->id,
                        'campaign_code' => $campaign->campaign_code,
                        'name' => $campaign->name,
                        'campaign_type_label' => HealthCampaign::CAMPAIGN_TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
                        'campaign_date' => $campaign->campaign_date?->format('Y-m-d'),
                        'status' => $campaign->status,
                        'participants_count' => $participants,
                        'excluded_count' => $excluded,
                        'results_count' => $results,
                        'coverage_rate' => $base > 0 ? round(($results / $base) * 100, 2) : 0.0,
                    ];
                })->values()->all(),
            ],
        ];
    }

    protected function monthRange(string $month): array
    {
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $this->fail('month', 'Month must be in YYYY-MM format.');
        }
        try {
            $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth();
        } catch (\Throwable $e) {
            $this->fail('month', 'Month must be in YYYY-MM format.');
        }

        return [
            'month' => $start->format('Y-m'),
            'label' => $start->format('F Y'),
            'start' => $start->copy()->startOfDay(),
            'end' => $start->copy()->endOfMonth()->endOfDay(),
        ];
    }

    // ===== Morbidity Report =====

    public function morbidityReport(string $tenantId, array $filters = []): array
    {
        [$start, $end] = $this->morbidityRange($filters);
        $from = $start->toDateString();
        $to = $end->toDateString();

        $visits = $this->filteredVisitQuery($tenantId, $from, $to, $filters)
            ->get(['id', 'visit_date', 'patient_dob', 'class_name', 'patient_gender', 'patient_type']);
        $totalVisits = $visits->count();
        $visitIds = $visits->pluck('id')->all();

        $commonDiagnoses = $visitIds === [] ? [] : HealthDiagnosis::where('tenant_id', $tenantId)
            ->whereIn('visit_id', $visitIds)
            ->selectRaw('primary_diagnosis, COUNT(*) as total')
            ->groupBy('primary_diagnosis')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'diagnosis' => $row->primary_diagnosis,
                'count' => (int) $row->total,
                'percentage' => $totalVisits > 0 ? round(((int) $row->total / $totalVisits) * 100, 2) : 0.0,
            ])->values()->all();

        $ageGroups = ['0-5' => 0, '6-10' => 0, '11-14' => 0, '15-18' => 0, '19+' => 0, 'unknown' => 0];
        $classCounts = [];
        $genderCounts = [];
        $patientTypeCounts = [];
        foreach ($visits as $visit) {
            if ($visit->patient_dob) {
                $years = max(0, (int) $visit->patient_dob->diffInYears($visit->visit_date ?: now()));
                if ($years <= 5) {
                    $ageGroups['0-5']++;
                } elseif ($years <= 10) {
                    $ageGroups['6-10']++;
                } elseif ($years <= 14) {
                    $ageGroups['11-14']++;
                } elseif ($years <= 18) {
                    $ageGroups['15-18']++;
                } else {
                    $ageGroups['19+']++;
                }
            } else {
                $ageGroups['unknown']++;
            }
            $className = trim((string) ($visit->class_name ?? '')) ?: 'Unspecified';
            $classCounts[$className] = ($classCounts[$className] ?? 0) + 1;
            $gender = trim((string) ($visit->patient_gender ?? '')) ?: 'unspecified';
            $genderCounts[$gender] = ($genderCounts[$gender] ?? 0) + 1;
            $patientType = trim((string) ($visit->patient_type ?? '')) ?: 'unspecified';
            $patientTypeCounts[$patientType] = ($patientTypeCounts[$patientType] ?? 0) + 1;
        }
        $agePattern = [];
        foreach ($ageGroups as $group => $count) {
            $agePattern[] = ['age_group' => $group, 'count' => $count];
        }
        $classPattern = [];
        foreach ($classCounts as $className => $count) {
            $classPattern[] = ['class_name' => $className, 'count' => $count];
        }
        usort($classPattern, fn ($a, $b) => $b['count'] <=> $a['count']);
        $genderPattern = [];
        foreach ($genderCounts as $gender => $count) {
            $genderPattern[] = ['gender' => $gender, 'count' => $count];
        }
        $patientTypePattern = [];
        foreach ($patientTypeCounts as $type => $count) {
            $patientTypePattern[] = ['patient_type' => $type, 'count' => $count];
        }

        $pattern = $this->visitPattern($visits, $start, $end);
        $seasonalVariation = $this->seasonalVariation($tenantId, $end);
        $outbreak = $this->outbreakDetection($tenantId, $start, $end, $filters);

        return [
            'from' => $from,
            'to' => $to,
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_visits' => $totalVisits,
                'total_diagnoses' => count($commonDiagnoses),
                'period_days' => $start->diffInDays($end) + 1,
                'has_outbreak_alert' => $outbreak['has_outbreak_alert'],
                'outbreak_alert_count' => $outbreak['alert_count'],
            ],
            'monthly_illness_pattern' => [
                'granularity' => $pattern['granularity'],
                'rows' => $pattern['rows'],
            ],
            'most_common_diagnoses' => $commonDiagnoses,
            'age_pattern' => $agePattern,
            'class_pattern' => $classPattern,
            'gender_pattern' => $genderPattern,
            'patient_type_pattern' => $patientTypePattern,
            'seasonal_variation' => $seasonalVariation,
            'outbreak_alerts' => $outbreak['alerts'],
            'has_outbreak_alert' => $outbreak['has_outbreak_alert'],
        ];
    }

    protected function morbidityRange(array $filters): array
    {
        if (! empty($filters['month'])) {
            $range = $this->monthRange($filters['month']);
            $start = $range['start'];
            $end = $range['end'];
        } else {
            $end = ! empty($filters['date_to']) ? Carbon::parse($filters['date_to'])->endOfDay() : now()->endOfDay();
            $start = ! empty($filters['date_from']) ? Carbon::parse($filters['date_from'])->startOfDay() : now()->startOfMonth()->startOfDay();
        }
        if ($start->gt($end)) {
            $this->fail('date_from', 'Start date must be before or equal to end date.');
        }

        return [$start, $end];
    }

    protected function filteredVisitQuery(string $tenantId, string $from, string $to, array $filters)
    {
        $classId = $filters['class_id'] ?? $filters['school_class_id'] ?? null;
        $sectionId = $filters['section_id'] ?? $filters['school_section_id'] ?? null;
        $gender = $filters['gender'] ?? $filters['patient_gender'] ?? null;
        $patientType = $filters['patient_type'] ?? null;

        return HealthVisit::where('tenant_id', $tenantId)
            ->whereBetween('visit_date', [$from, $to])
            ->when(! empty($classId), fn ($query) => $query->where('school_class_id', $classId))
            ->when(! empty($sectionId), fn ($query) => $query->where('school_section_id', $sectionId))
            ->when(! empty($gender), fn ($query) => $query->where('patient_gender', $gender))
            ->when(! empty($patientType), fn ($query) => $query->where('patient_type', $patientType));
    }

    protected function visitPattern($visits, Carbon $start, Carbon $end): array
    {
        $counts = [];
        foreach ($visits as $visit) {
            $date = $visit->visit_date instanceof Carbon ? $visit->visit_date->copy() : Carbon::parse($visit->visit_date);
            $key = $date->format('Y-m-d');
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $days = (int) $start->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;

        if ($days <= 62) {
            $rows = [];
            $cursor = $start->copy()->startOfDay();
            while ($cursor->lte($end)) {
                $key = $cursor->format('Y-m-d');
                $rows[] = ['period' => $key, 'label' => $cursor->format('d M'), 'count' => (int) ($counts[$key] ?? 0)];
                $cursor->addDay();
            }

            return ['granularity' => 'daily', 'rows' => $rows];
        }

        if ($days <= 370) {
            $rows = [];
            $cursor = $start->copy()->startOfWeek(Carbon::MONDAY);
            while ($cursor->lte($end)) {
                $weekEnd = $cursor->copy()->endOfWeek(Carbon::SUNDAY);
                $weekCount = 0;
                foreach ($counts as $date => $count) {
                    if ($date >= $cursor->format('Y-m-d') && $date <= $weekEnd->format('Y-m-d')) {
                        $weekCount += $count;
                    }
                }
                $rows[] = [
                    'period' => $cursor->format('Y-m-d'),
                    'label' => $cursor->format('d M').' - '.$weekEnd->format('d M'),
                    'count' => $weekCount,
                ];
                $cursor->addWeek();
            }

            return ['granularity' => 'weekly', 'rows' => $rows];
        }

        $rows = [];
        $cursor = $start->copy()->startOfMonth();
        while ($cursor->lte($end)) {
            $monthKey = $cursor->format('Y-m');
            $monthCount = 0;
            foreach ($counts as $date => $count) {
                if (str_starts_with((string) $date, $monthKey)) {
                    $monthCount += $count;
                }
            }
            $rows[] = ['period' => $monthKey, 'label' => $cursor->format('M Y'), 'count' => $monthCount];
            $cursor->addMonth();
        }

        return ['granularity' => 'monthly', 'rows' => $rows];
    }

    protected function seasonalVariation(string $tenantId, Carbon $end): array
    {
        $seasonEnd = $end->copy()->endOfDay();
        if ($seasonEnd->gt(now())) {
            $seasonEnd = now()->copy()->endOfDay();
        }
        $seasonStart = $seasonEnd->copy()->startOfMonth()->subMonths(11)->startOfDay();
        $visits = HealthVisit::where('tenant_id', $tenantId)
            ->whereBetween('visit_date', [$seasonStart->toDateString(), $seasonEnd->toDateString()])
            ->get(['visit_date']);
        $counts = [];
        foreach ($visits as $visit) {
            $date = $visit->visit_date instanceof Carbon ? $visit->visit_date->copy() : Carbon::parse($visit->visit_date);
            $key = $date->format('Y-m');
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        $rows = [];
        $cursor = $seasonStart->copy()->startOfMonth();
        $last = $seasonEnd->copy()->startOfMonth();
        while ($cursor->lte($last)) {
            $key = $cursor->format('Y-m');
            $rows[] = [
                'month' => $key,
                'label' => $cursor->format('M Y'),
                'count' => (int) ($counts[$key] ?? 0),
            ];
            $cursor->addMonth();
        }
        $peak = collect($rows)->sortByDesc('count')->first();

        return [
            'range_from' => $seasonStart->toDateString(),
            'range_to' => $seasonEnd->toDateString(),
            'peak_month' => $peak['month'] ?? null,
            'peak_month_count' => $peak['count'] ?? 0,
            'months' => $rows,
        ];
    }

    protected function outbreakDetection(string $tenantId, Carbon $start, Carbon $end, array $filters): array
    {
        $anchor = $end->copy()->startOfDay();
        if ($anchor->gt(now()->startOfDay())) {
            $anchor = now()->copy()->startOfDay();
        }
        if ($anchor->lt($start->copy()->startOfDay())) {
            $anchor = $start->copy()->startOfDay();
        }
        $currentStart = $anchor->copy()->subDays(6);
        $baselineStart = $anchor->copy()->subDays(34);
        $baselineEnd = $anchor->copy()->subDays(7);

        $currentVisits = $this->filteredVisitQuery($tenantId, $currentStart->toDateString(), $anchor->toDateString(), $filters)->count();
        $baselineVisits = $this->filteredVisitQuery($tenantId, $baselineStart->toDateString(), $baselineEnd->toDateString(), $filters)->count();
        $baselineWeeklyAverage = round($baselineVisits / 4, 2);
        $weeklyThreshold = round(max(3, $baselineWeeklyAverage * 2), 2);
        $alerts = [];
        if ($currentVisits >= $weeklyThreshold && $currentVisits >= 3) {
            $alerts[] = [
                'type' => 'weekly_visit_spike',
                'label' => 'Weekly Visit Spike',
                'current_cases' => $currentVisits,
                'baseline_weekly_average' => $baselineWeeklyAverage,
                'threshold' => $weeklyThreshold,
                'window_from' => $currentStart->toDateString(),
                'window_to' => $anchor->toDateString(),
                'message' => 'Patient visits in the last 7 days ('.$currentVisits.') are above the outbreak threshold ('.$weeklyThreshold.').',
            ];
        }

        $currentVisitIds = $this->filteredVisitQuery($tenantId, $currentStart->toDateString(), $anchor->toDateString(), $filters)->pluck('id')->all();
        $baselineVisitIds = $this->filteredVisitQuery($tenantId, $baselineStart->toDateString(), $baselineEnd->toDateString(), $filters)->pluck('id')->all();
        $currentDiagnoses = $currentVisitIds === [] ? collect() : HealthDiagnosis::where('tenant_id', $tenantId)
            ->whereIn('visit_id', $currentVisitIds)
            ->selectRaw('primary_diagnosis, COUNT(*) as total')
            ->groupBy('primary_diagnosis')
            ->pluck('total', 'primary_diagnosis');
        $baselineDiagnoses = $baselineVisitIds === [] ? collect() : HealthDiagnosis::where('tenant_id', $tenantId)
            ->whereIn('visit_id', $baselineVisitIds)
            ->selectRaw('primary_diagnosis, COUNT(*) as total')
            ->groupBy('primary_diagnosis')
            ->pluck('total', 'primary_diagnosis');
        foreach ($currentDiagnoses as $diagnosis => $count) {
            $count = (int) $count;
            $baselineAvg = round(((int) ($baselineDiagnoses[$diagnosis] ?? 0)) / 4, 2);
            $threshold = round(max(3, $baselineAvg * 2), 2);
            if ($count >= $threshold && $count >= 3) {
                $alerts[] = [
                    'type' => 'diagnosis_cluster',
                    'label' => 'Diagnosis Cluster: '.$diagnosis,
                    'diagnosis' => (string) $diagnosis,
                    'current_cases' => $count,
                    'baseline_weekly_average' => $baselineAvg,
                    'threshold' => $threshold,
                    'window_from' => $currentStart->toDateString(),
                    'window_to' => $anchor->toDateString(),
                    'message' => $count.' cases of '.$diagnosis.' in the last 7 days exceed the outbreak threshold ('.$threshold.').',
                ];
            }
        }

        return [
            'has_outbreak_alert' => $alerts !== [],
            'alert_count' => count($alerts),
            'alerts' => $alerts,
            'window_from' => $currentStart->toDateString(),
            'window_to' => $anchor->toDateString(),
            'weekly_visit_count' => $currentVisits,
            'baseline_weekly_average' => $baselineWeeklyAverage,
            'weekly_threshold' => $weeklyThreshold,
        ];
    }

    // ===== Medicine Report =====

    public function medicineReport(string $tenantId, array $filters = []): array
    {
        $monthly = $this->inventoryReports->monthlyStatement($tenantId, $filters);
        $consumption = $this->inventoryReports->consumptionRate($tenantId, $filters);
        $from = $monthly['from'];
        $to = $monthly['to'];
        $today = now()->startOfDay();

        $expiredBatches = HealthMedicineBatch::where('tenant_id', $tenantId)
            ->where('current_quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', $today->toDateString())
            ->with('medicine')
            ->orderBy('expiry_date')
            ->get();
        $expiredRows = $expiredBatches->map(function (HealthMedicineBatch $batch) use ($today) {
            $expiry = $batch->expiry_date;

            return [
                'batch_id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'medicine_id' => $batch->medicine_id,
                'medicine_name' => $batch->medicine?->name,
                'medicine_code' => $batch->medicine?->medicine_code,
                'expiry_date' => $expiry?->format('Y-m-d'),
                'days_expired' => $expiry ? max(0, (int) $expiry->copy()->startOfDay()->diffInDays($today)) : 0,
                'quantity' => round((float) $batch->current_quantity, 2),
                'unit' => $batch->medicine?->unit,
                'unit_price' => $batch->unit_price !== null ? round((float) $batch->unit_price, 2) : null,
                'value' => round((float) $batch->current_quantity * (float) ($batch->unit_price ?? 0), 2),
                'supplier_name' => $batch->supplier_name,
            ];
        })->values()->all();

        $nearExpiryBatches = HealthMedicineBatch::where('tenant_id', $tenantId)
            ->where('current_quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '>=', $today->toDateString())
            ->whereDate('expiry_date', '<=', $today->copy()->addDays(30)->toDateString())
            ->with('medicine')
            ->orderBy('expiry_date')
            ->get()
            ->map(fn (HealthMedicineBatch $batch) => [
                'batch_id' => $batch->id,
                'batch_number' => $batch->batch_number,
                'medicine_name' => $batch->medicine?->name,
                'expiry_date' => $batch->expiry_date?->format('Y-m-d'),
                'days_until_expiry' => $batch->expiry_date ? max(0, (int) $today->diffInDays($batch->expiry_date->copy()->startOfDay())) : 0,
                'quantity' => round((float) $batch->current_quantity, 2),
                'value' => round((float) $batch->current_quantity * (float) ($batch->unit_price ?? 0), 2),
            ])->values()->all();

        $purchaseBatches = HealthMedicineBatch::where('tenant_id', $tenantId)
            ->whereBetween('purchase_date', [$from, $to])
            ->get(['received_quantity', 'unit_price', 'total_cost']);
        $purchaseCost = round((float) $purchaseBatches->sum(
            fn (HealthMedicineBatch $batch) => $batch->total_cost !== null
                ? (float) $batch->total_cost
                : (float) $batch->received_quantity * (float) ($batch->unit_price ?? 0)
        ), 2);

        $categoryCosts = [];
        $dispensedCost = 0.0;
        $openingValue = 0.0;
        $wastedValue = 0.0;
        foreach ($monthly['rows'] as $row) {
            $unitCost = (float) ($row['unit_cost'] ?? 0);
            $rowOpening = round((float) $row['opening_stock'] * $unitCost, 2);
            $rowDispensed = round((float) $row['dispensed'] * $unitCost, 2);
            $rowWasted = round((float) $row['expired_wasted'] * $unitCost, 2);
            $openingValue += $rowOpening;
            $dispensedCost += $rowDispensed;
            $wastedValue += $rowWasted;
            $category = (string) ($row['category_label'] ?? 'Uncategorized');
            if (! isset($categoryCosts[$category])) {
                $categoryCosts[$category] = [
                    'category' => $category,
                    'opening_value' => 0.0,
                    'dispensed_value' => 0.0,
                    'expired_wasted_value' => 0.0,
                    'closing_value' => 0.0,
                ];
            }
            $categoryCosts[$category]['opening_value'] += $rowOpening;
            $categoryCosts[$category]['dispensed_value'] += $rowDispensed;
            $categoryCosts[$category]['expired_wasted_value'] += $rowWasted;
            $categoryCosts[$category]['closing_value'] += (float) ($row['closing_value'] ?? 0);
        }
        $byCategory = array_values(array_map(function (array $group) {
            foreach (['opening_value', 'dispensed_value', 'expired_wasted_value', 'closing_value'] as $key) {
                $group[$key] = round($group[$key], 2);
            }

            return $group;
        }, $categoryCosts));
        usort($byCategory, fn ($a, $b) => $b['closing_value'] <=> $a['closing_value']);

        $expiredValue = round((float) array_sum(array_column($expiredRows, 'value')), 2);
        $nearExpiryValue = round((float) array_sum(array_column($nearExpiryBatches, 'value')), 2);
        $expiredRows = collect($expiredRows)->sortByDesc('value')->values()->all();

        $headers = ['Code', 'Medicine', 'Category', 'Unit', 'Opening Stock', 'Purchases', 'Dispensed', 'Expired / Wasted', 'Closing Stock', 'Unit Cost', 'Closing Value'];
        $exportRows = array_map(fn ($row) => [
            $row['medicine_code'],
            $row['medicine_name'],
            $row['category_label'],
            $row['unit'],
            $row['opening_stock'],
            $row['purchases'],
            $row['dispensed'],
            $row['expired_wasted'],
            $row['closing_stock'],
            $row['unit_cost'],
            $row['closing_value'],
        ], $monthly['rows']);

        return [
            'month' => $monthly['month'],
            'from' => $from,
            'to' => $to,
            'generated_at' => now()->toIso8601String(),
            'monthly_stock_statement' => $monthly,
            'consumption_report' => $consumption,
            'expired_medicine_report' => [
                'summary' => [
                    'expired_batches' => count($expiredRows),
                    'expired_quantity' => round((float) array_sum(array_column($expiredRows, 'quantity')), 2),
                    'expired_value' => $expiredValue,
                    'near_expiry_batches' => count($nearExpiryBatches),
                    'near_expiry_value' => $nearExpiryValue,
                ],
                'batches' => $expiredRows,
                'near_expiry_batches' => $nearExpiryBatches,
            ],
            'cost_analysis' => [
                'summary' => [
                    'opening_stock_value' => round($openingValue, 2),
                    'purchase_cost' => $purchaseCost,
                    'dispensed_cost' => round($dispensedCost, 2),
                    'expired_wasted_cost' => round($wastedValue, 2),
                    'expired_stock_value' => $expiredValue,
                    'near_expiry_stock_value' => $nearExpiryValue,
                    'closing_stock_value' => round((float) ($monthly['summary']['closing_value'] ?? 0), 2),
                ],
                'by_category' => $byCategory,
            ],
            'export' => [
                'headers' => $headers,
                'rows' => $exportRows,
                'csv' => $this->healthRowsToCsv($headers, $exportRows),
                'print_html' => $this->healthRowsToHtml('Medicine Report '.$monthly['month'], $this->healthSchoolName($tenantId), $headers, $exportRows),
                'filename' => 'medicine-report-'.$monthly['month'],
            ],
        ];
    }

    // ===== Campaign Report =====

    public function campaignReport(string $tenantId, array $filters = []): array
    {
        $today = now()->toDateString();
        $query = HealthCampaign::where('tenant_id', $tenantId)
            ->when(! empty($filters['campaign_id']), fn ($q) => $q->where('id', $filters['campaign_id']))
            ->when(! empty($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['campaign_type']), fn ($q) => $q->where('campaign_type', $filters['campaign_type']))
            ->when(! empty($filters['date_from']), fn ($q) => $q->whereDate('campaign_date', '>=', $filters['date_from']))
            ->when(! empty($filters['date_to']), fn ($q) => $q->whereDate('campaign_date', '<=', $filters['date_to']))
            ->withCount([
                'participants',
                'participants as excluded_participants_count' => fn ($q) => $q->where('participation_status', 'excluded'),
                'participants as present_participants_count' => fn ($q) => $q->where('participation_status', 'present'),
                'participants as absent_participants_count' => fn ($q) => $q->where('participation_status', 'absent'),
                'participants as deferred_participants_count' => fn ($q) => $q->where('participation_status', 'deferred'),
                'results',
                'results as normal_results_count' => fn ($q) => $q->where('findings_status', 'normal'),
                'results as abnormal_results_count' => fn ($q) => $q->where('findings_status', 'abnormal'),
                'results as requires_followup_results_count' => fn ($q) => $q->where('findings_status', 'requires_followup'),
                'results as referral_results_count' => fn ($q) => $q->where('action_required', 'referral'),
                'followups',
                'followups as pending_followups_count' => fn ($q) => $q->whereIn('status', ['pending', 'in_progress']),
                'followups as completed_followups_count' => fn ($q) => $q->where('status', 'completed'),
                'followups as not_possible_followups_count' => fn ($q) => $q->where('status', 'not_possible'),
                'followups as overdue_followups_count' => fn ($q) => $q->whereIn('status', ['pending', 'in_progress'])
                    ->whereNotNull('due_date')->whereDate('due_date', '<', $today),
                'certificates',
            ])
            ->orderByDesc('campaign_date');

        $campaigns = $query->get();
        $totals = [
            'total_campaigns' => $campaigns->count(),
            'total_participants' => 0,
            'total_excluded' => 0,
            'total_present' => 0,
            'total_absent' => 0,
            'total_deferred' => 0,
            'total_results' => 0,
            'total_normal' => 0,
            'total_abnormal' => 0,
            'total_requires_followup' => 0,
            'total_referrals' => 0,
            'total_followups' => 0,
            'pending_followups' => 0,
            'completed_followups' => 0,
            'not_possible_followups' => 0,
            'overdue_followups' => 0,
            'total_certificates' => 0,
        ];
        $rows = [];
        foreach ($campaigns as $campaign) {
            $participants = (int) ($campaign->participants_count ?? 0);
            $excluded = (int) ($campaign->excluded_participants_count ?? 0);
            $resultsCount = (int) ($campaign->results_count ?? 0);
            $base = max(0, $participants - $excluded);
            $coverageRate = $base > 0 ? round(($resultsCount / $base) * 100, 2) : 0.0;
            $totals['total_participants'] += $participants;
            $totals['total_excluded'] += $excluded;
            $totals['total_present'] += (int) ($campaign->present_participants_count ?? 0);
            $totals['total_absent'] += (int) ($campaign->absent_participants_count ?? 0);
            $totals['total_deferred'] += (int) ($campaign->deferred_participants_count ?? 0);
            $totals['total_results'] += $resultsCount;
            $totals['total_normal'] += (int) ($campaign->normal_results_count ?? 0);
            $totals['total_abnormal'] += (int) ($campaign->abnormal_results_count ?? 0);
            $totals['total_requires_followup'] += (int) ($campaign->requires_followup_results_count ?? 0);
            $totals['total_referrals'] += (int) ($campaign->referral_results_count ?? 0);
            $totals['total_followups'] += (int) ($campaign->followups_count ?? 0);
            $totals['pending_followups'] += (int) ($campaign->pending_followups_count ?? 0);
            $totals['completed_followups'] += (int) ($campaign->completed_followups_count ?? 0);
            $totals['not_possible_followups'] += (int) ($campaign->not_possible_followups_count ?? 0);
            $totals['overdue_followups'] += (int) ($campaign->overdue_followups_count ?? 0);
            $totals['total_certificates'] += (int) ($campaign->certificates_count ?? 0);

            $rows[] = [
                'campaign_id' => $campaign->id,
                'campaign_code' => $campaign->campaign_code,
                'name' => $campaign->name,
                'campaign_type' => $campaign->campaign_type,
                'campaign_type_label' => HealthCampaign::CAMPAIGN_TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
                'campaign_date' => $campaign->campaign_date?->format('Y-m-d'),
                'venue' => $campaign->venue,
                'status' => $campaign->status,
                'status_label' => HealthCampaign::STATUSES[$campaign->status] ?? $campaign->status,
                'planned' => (int) ($campaign->expected_participants ?: $base),
                'registered' => $participants,
                'excluded' => $excluded,
                'present' => (int) ($campaign->present_participants_count ?? 0),
                'absent' => (int) ($campaign->absent_participants_count ?? 0),
                'deferred' => (int) ($campaign->deferred_participants_count ?? 0),
                'results' => $resultsCount,
                'normal_results' => (int) ($campaign->normal_results_count ?? 0),
                'abnormal_results' => (int) ($campaign->abnormal_results_count ?? 0),
                'requires_followup_results' => (int) ($campaign->requires_followup_results_count ?? 0),
                'referral_results' => (int) ($campaign->referral_results_count ?? 0),
                'coverage_rate' => $coverageRate,
                'followups' => (int) ($campaign->followups_count ?? 0),
                'pending_followups' => (int) ($campaign->pending_followups_count ?? 0),
                'completed_followups' => (int) ($campaign->completed_followups_count ?? 0),
                'not_possible_followups' => (int) ($campaign->not_possible_followups_count ?? 0),
                'overdue_followups' => (int) ($campaign->overdue_followups_count ?? 0),
                'certificates' => (int) ($campaign->certificates_count ?? 0),
            ];
        }
        $coverageBase = max(0, $totals['total_participants'] - $totals['total_excluded']);
        $totals['overall_coverage_rate'] = $coverageBase > 0 ? round(($totals['total_results'] / $coverageBase) * 100, 2) : 0.0;
        $totals['referral_rate'] = $totals['total_results'] > 0 ? round(($totals['total_referrals'] / $totals['total_results']) * 100, 2) : 0.0;
        $totals['followup_completion_rate'] = $totals['total_followups'] > 0
            ? round((($totals['completed_followups'] + $totals['not_possible_followups']) / $totals['total_followups']) * 100, 2)
            : 0.0;

        $headers = ['Campaign Code', 'Campaign', 'Type', 'Date', 'Status', 'Registered', 'Excluded', 'Present', 'Results', 'Normal', 'Abnormal', 'Requires Followup', 'Referrals', 'Coverage %', 'Followups', 'Pending Followups', 'Completed Followups', 'Certificates'];
        $exportRows = array_map(fn ($row) => [
            $row['campaign_code'], $row['name'], $row['campaign_type_label'], $row['campaign_date'] ?? '', $row['status_label'],
            $row['registered'], $row['excluded'], $row['present'], $row['results'], $row['normal_results'],
            $row['abnormal_results'], $row['requires_followup_results'], $row['referral_results'], $row['coverage_rate'],
            $row['followups'], $row['pending_followups'], $row['completed_followups'], $row['certificates'],
        ], $rows);

        return [
            'from' => $filters['date_from'] ?? null,
            'to' => $filters['date_to'] ?? null,
            'generated_at' => now()->toIso8601String(),
            'summary' => $totals,
            'coverage_report' => array_map(fn ($row) => [
                'campaign_id' => $row['campaign_id'],
                'campaign_code' => $row['campaign_code'],
                'name' => $row['name'],
                'campaign_date' => $row['campaign_date'],
                'planned' => $row['planned'],
                'registered' => $row['registered'],
                'excluded' => $row['excluded'],
                'results' => $row['results'],
                'coverage_rate' => $row['coverage_rate'],
            ], $rows),
            'outcome_summary' => array_map(fn ($row) => [
                'campaign_id' => $row['campaign_id'],
                'campaign_code' => $row['campaign_code'],
                'name' => $row['name'],
                'results' => $row['results'],
                'normal_results' => $row['normal_results'],
                'abnormal_results' => $row['abnormal_results'],
                'requires_followup_results' => $row['requires_followup_results'],
                'referral_results' => $row['referral_results'],
                'certificates' => $row['certificates'],
            ], $rows),
            'followup_status' => array_map(fn ($row) => [
                'campaign_id' => $row['campaign_id'],
                'campaign_code' => $row['campaign_code'],
                'name' => $row['name'],
                'followups' => $row['followups'],
                'pending_followups' => $row['pending_followups'],
                'completed_followups' => $row['completed_followups'],
                'not_possible_followups' => $row['not_possible_followups'],
                'overdue_followups' => $row['overdue_followups'],
            ], $rows),
            'campaigns' => $rows,
            'export' => [
                'headers' => $headers,
                'rows' => $exportRows,
                'csv' => $this->healthRowsToCsv($headers, $exportRows),
                'print_html' => $this->healthRowsToHtml('Health Campaign Report', $this->healthSchoolName($tenantId), $headers, $exportRows),
                'filename' => 'health-campaign-report-'.now()->format('Y-m-d'),
            ],
        ];
    }

    // ===== Annual Health Report =====

    public function annualReport(string $tenantId, array $filters = [], ?User $preparedBy = null): array
    {
        $year = (int) ($filters['year'] ?? now()->year);
        if ($year < 2000 || $year > 2100) {
            $this->fail('year', 'Year must be between 2000 and 2100.');
        }
        $yearStart = Carbon::create($year, 1, 1)->startOfDay();
        $yearEnd = Carbon::create($year, 12, 31)->endOfDay();
        $from = $yearStart->toDateString();
        $to = $yearEnd->toDateString();

        $totalActiveStudents = Student::where('tenant_id', $tenantId)->where('is_active', true)->count();
        $profiles = StudentHealthProfile::where('tenant_id', $tenantId)
            ->whereHas('student', fn ($q) => $q->where('is_active', true))
            ->get(['student_id', 'general_health_status', 'bmi_status']);
        $profiledCount = $profiles->count();
        $healthStatus = [];
        foreach (array_keys(StudentHealthProfile::GENERAL_HEALTH_STATUSES) as $status) {
            $healthStatus[$status] = $profiles->where('general_health_status', $status)->count();
        }
        $bmiDistribution = [];
        foreach (array_keys(StudentHealthProfile::BMI_CATEGORIES) as $status) {
            $bmiDistribution[$status] = $profiles->where('bmi_status', $status)->count();
        }

        $vaccinations = VaccinationRecord::where('tenant_id', $tenantId)
            ->whereBetween('vaccination_date', [$from, $to])
            ->get(['student_id', 'vaccine_name', 'campaign_id']);
        $vaccinatedStudentIds = $vaccinations->pluck('student_id')->filter()->unique();
        $vaccinatedActiveStudents = $vaccinatedStudentIds->isEmpty() ? 0 : Student::where('tenant_id', $tenantId)
            ->where('is_active', true)->whereIn('id', $vaccinatedStudentIds->all())->count();
        $vaccineBreakdown = $vaccinations->groupBy('vaccine_name')
            ->map(fn ($group, $name) => ['vaccine_name' => $name, 'doses' => $group->count()])
            ->sortByDesc('doses')->values()->all();

        $growthAlerts = HealthGrowthAlert::where('tenant_id', $tenantId)
            ->whereBetween('measurement_date', [$from, $to])
            ->get(['alert_type', 'severity', 'status']);
        $growthByType = $growthAlerts->groupBy('alert_type')
            ->map(fn ($group, $type) => [
                'alert_type' => $type,
                'label' => HealthGrowthAlert::ALERT_TYPES[$type] ?? $type,
                'count' => $group->count(),
            ])->sortByDesc('count')->values()->all();
        $growthBySeverity = [];
        foreach (array_keys(HealthGrowthAlert::SEVERITIES) as $severity) {
            $growthBySeverity[$severity] = $growthAlerts->where('severity', $severity)->count();
        }
        $openGrowthAlerts = HealthGrowthAlert::where('tenant_id', $tenantId)->where('status', 'open')->count();

        $totalVisits = HealthVisit::where('tenant_id', $tenantId)->whereBetween('visit_date', [$from, $to])->count();
        $topDiagnoses = HealthDiagnosis::where('tenant_id', $tenantId)
            ->whereHas('visit', fn ($q) => $q->whereBetween('visit_date', [$from, $to]))
            ->selectRaw('primary_diagnosis, COUNT(*) as total')
            ->groupBy('primary_diagnosis')
            ->orderByDesc('total')
            ->limit(10)
            ->get()
            ->map(fn ($row) => [
                'diagnosis' => $row->primary_diagnosis,
                'count' => (int) $row->total,
                'percentage' => $totalVisits > 0 ? round(((int) $row->total / $totalVisits) * 100, 2) : 0.0,
            ])->values()->all();

        $checkups = HealthCheckup::where('tenant_id', $tenantId)
            ->whereBetween('checkup_date', [$from, $to])
            ->get(['findings_level', 'referral_required']);
        $checkupFindings = [];
        foreach (array_keys(HealthCheckupService::FINDINGS_LEVELS) as $level) {
            $checkupFindings[$level] = $checkups->where('findings_level', $level)->count();
        }
        $abnormalCheckups = $checkups->filter(fn (HealthCheckup $c) => $c->referral_required
            || in_array($c->findings_level, ['mild_concern', 'moderate_concern', 'requires_treatment'], true))->count();

        $referrals = HealthReferral::where('tenant_id', $tenantId)->whereBetween('referral_date', [$from, $to])->get(['status', 'urgency']);
        $referralsByStatus = [];
        foreach ($referrals as $referral) {
            $key = (string) ($referral->status ?? 'unknown');
            $referralsByStatus[$key] = ($referralsByStatus[$key] ?? 0) + 1;
        }
        $referralFollowupsPending = $referrals->isEmpty() ? 0 : HealthReferralFollowup::where('tenant_id', $tenantId)
            ->whereIn('referral_id', $referrals->pluck('id')->all())
            ->whereNotNull('next_appointment_date')->whereDate('next_appointment_date', '<=', now()->toDateString())->count();

        $campaigns = HealthCampaign::where('tenant_id', $tenantId)
            ->whereBetween('campaign_date', [$from, $to])
            ->withCount([
                'participants',
                'participants as excluded_participants_count' => fn ($q) => $q->where('participation_status', 'excluded'),
                'results',
                'results as abnormal_results_count' => fn ($q) => $q->whereIn('findings_status', ['abnormal', 'requires_followup']),
                'followups',
                'followups as pending_followups_count' => fn ($q) => $q->whereIn('status', ['pending', 'in_progress']),
                'followups as completed_followups_count' => fn ($q) => $q->where('status', 'completed'),
                'certificates',
            ])->get();
        $campaignParticipants = (int) $campaigns->sum('participants_count');
        $campaignExcluded = (int) $campaigns->sum('excluded_participants_count');
        $campaignResults = (int) $campaigns->sum('results_count');
        $campaignBase = max(0, $campaignParticipants - $campaignExcluded);

        $lowStock = $this->inventory->lowStockDashboard($tenantId);
        $lowStockActive = HealthLowStockAlert::where('tenant_id', $tenantId)->where('status', 'active')->count();
        $expiredBatchesCount = HealthMedicineBatch::where('tenant_id', $tenantId)
            ->where('current_quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', now()->toDateString())
            ->count();

        $overview = [
            'total_active_students' => $totalActiveStudents,
            'profiles_recorded' => $profiledCount,
            'profile_coverage_rate' => $totalActiveStudents > 0 ? round(($profiledCount / $totalActiveStudents) * 100, 2) : 0.0,
            'healthy_students' => $healthStatus['healthy'] ?? 0,
            'under_observation' => $healthStatus['under_observation'] ?? 0,
            'chronic_condition' => $healthStatus['chronic_condition'] ?? 0,
            'special_need' => $healthStatus['special_need'] ?? 0,
        ];
        $vaccinationCoverage = [
            'total_active_students' => $totalActiveStudents,
            'vaccinated_students' => $vaccinatedActiveStudents,
            'coverage_rate' => $totalActiveStudents > 0 ? round(($vaccinatedActiveStudents / $totalActiveStudents) * 100, 2) : 0.0,
            'doses_administered' => $vaccinations->count(),
            'campaign_linked_doses' => $vaccinations->whereNotNull('campaign_id')->count(),
            'by_vaccine' => $vaccineBreakdown,
        ];
        $growthNutrition = [
            'total_growth_alerts' => $growthAlerts->count(),
            'open_growth_alerts' => $openGrowthAlerts,
            'by_severity' => $growthBySeverity,
            'by_type' => $growthByType,
            'bmi_distribution' => $bmiDistribution,
            'underweight' => $bmiDistribution['underweight'] ?? 0,
            'normal' => $bmiDistribution['normal'] ?? 0,
            'overweight' => $bmiDistribution['overweight'] ?? 0,
            'obese' => $bmiDistribution['obese'] ?? 0,
        ];
        $commonHealthIssues = [
            'total_visits' => $totalVisits,
            'top_diagnoses' => $topDiagnoses,
            'total_checkups' => $checkups->count(),
            'checkup_findings' => $checkupFindings,
            'abnormal_checkups' => $abnormalCheckups,
            'total_referrals' => $referrals->count(),
            'referrals_by_status' => $referralsByStatus,
            'referral_followups_due' => $referralFollowupsPending,
        ];
        $campaignSummary = [
            'total_campaigns' => $campaigns->count(),
            'total_participants' => $campaignParticipants,
            'excluded_participants' => $campaignExcluded,
            'total_results' => $campaignResults,
            'coverage_rate' => $campaignBase > 0 ? round(($campaignResults / $campaignBase) * 100, 2) : 0.0,
            'abnormal_results' => (int) $campaigns->sum('abnormal_results_count'),
            'total_followups' => (int) $campaigns->sum('followups_count'),
            'completed_followups' => (int) $campaigns->sum('completed_followups_count'),
            'pending_followups' => (int) $campaigns->sum('pending_followups_count'),
            'total_certificates' => (int) $campaigns->sum('certificates_count'),
            'campaigns' => $campaigns->map(fn (HealthCampaign $campaign) => [
                'id' => $campaign->id,
                'campaign_code' => $campaign->campaign_code,
                'name' => $campaign->name,
                'campaign_type_label' => HealthCampaign::CAMPAIGN_TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
                'campaign_date' => $campaign->campaign_date?->format('Y-m-d'),
                'status' => $campaign->status,
                'participants' => (int) ($campaign->participants_count ?? 0),
                'results' => (int) ($campaign->results_count ?? 0),
                'abnormal_results' => (int) ($campaign->abnormal_results_count ?? 0),
                'certificates' => (int) ($campaign->certificates_count ?? 0),
            ])->values()->all(),
        ];

        $recommendations = [];
        if ($totalActiveStudents > 0 && $overview['profile_coverage_rate'] < 90) {
            $recommendations[] = [
                'area' => 'Health Profile Coverage',
                'priority' => 'high',
                'finding' => $overview['profile_coverage_rate'].'% of active students have a health profile.',
                'recommendation' => 'Complete student health profile registration and baseline measurements for the remaining students.',
            ];
        }
        if ($vaccinationCoverage['coverage_rate'] < 90) {
            $recommendations[] = [
                'area' => 'Vaccination Coverage',
                'priority' => 'high',
                'finding' => $vaccinationCoverage['coverage_rate'].'% of active students received a vaccination this year.',
                'recommendation' => 'Organize a catch-up vaccination campaign and send due-dose reminders to parents.',
            ];
        }
        if ($openGrowthAlerts > 0 || ($bmiDistribution['underweight'] ?? 0) > 0) {
            $recommendations[] = [
                'area' => 'Growth & Nutrition',
                'priority' => 'medium',
                'finding' => $openGrowthAlerts.' open growth alerts; '.($bmiDistribution['underweight'] ?? 0).' underweight students recorded.',
                'recommendation' => 'Review open growth alerts with guardians and provide nutrition counselling and follow-up measurements.',
            ];
        }
        if ($abnormalCheckups > 0 || ($campaignSummary['abnormal_results'] ?? 0) > 0) {
            $recommendations[] = [
                'area' => 'Medical Follow-up',
                'priority' => 'high',
                'finding' => $abnormalCheckups.' abnormal checkups and '.$campaignSummary['abnormal_results'].' abnormal campaign results recorded.',
                'recommendation' => 'Close pending follow-ups, confirm referral visits and maintain parent communication until resolution.',
            ];
        }
        if ($campaignSummary['pending_followups'] > 0) {
            $recommendations[] = [
                'area' => 'Campaign Follow-ups',
                'priority' => 'medium',
                'finding' => $campaignSummary['pending_followups'].' campaign follow-ups are still pending.',
                'recommendation' => 'Assign follow-up owners and set due dates in the health campaign follow-up tracker.',
            ];
        }
        if ($lowStockActive > 0 || $expiredBatchesCount > 0) {
            $recommendations[] = [
                'area' => 'Medical Room Inventory',
                'priority' => 'medium',
                'finding' => $lowStockActive.' active low-stock alerts and '.$expiredBatchesCount.' expired batches with stock.',
                'recommendation' => 'Raise purchase requests for low-stock medicines and dispose of expired batches as per policy.',
            ];
        }
        if ($recommendations === []) {
            $recommendations[] = [
                'area' => 'Overall Health Status',
                'priority' => 'low',
                'finding' => 'No major health gaps detected for the reporting year.',
                'recommendation' => 'Continue routine health screening, vaccination monitoring and health promotion activities.',
            ];
        }

        $schoolName = $this->healthSchoolName($tenantId);
        $authoritySubmission = [
            'report_title' => 'Annual School Health Report '.$year,
            'school_name' => $schoolName,
            'academic_year' => (string) ($filters['academic_year'] ?? $year.'-'.($year + 1)),
            'reporting_year' => $year,
            'reporting_period' => ['from' => $from, 'to' => $to],
            'prepared_by' => $this->healthDisplayName($preparedBy) ?: (string) ($filters['prepared_by'] ?? 'School Health Coordinator'),
            'designation' => (string) ($filters['designation'] ?? 'School Health Coordinator'),
            'generated_at' => now()->toIso8601String(),
            'sections' => [
                ['section' => 'School Health Status Overview', 'data' => $overview],
                ['section' => 'Vaccination Coverage', 'data' => $vaccinationCoverage],
                ['section' => 'Growth & Nutrition Status', 'data' => $growthNutrition],
                ['section' => 'Common Health Issues', 'data' => $commonHealthIssues],
                ['section' => 'Health Campaigns', 'data' => $campaignSummary],
            ],
            'recommendations' => $recommendations,
            'signature_line' => 'Authorized Signature & School Seal',
            'place' => (string) ($filters['place'] ?? ''),
            'date' => now()->format('Y-m-d'),
        ];

        return [
            'year' => $year,
            'from' => $from,
            'to' => $to,
            'generated_at' => now()->toIso8601String(),
            'school_name' => $schoolName,
            'school_health_overview' => $overview,
            'vaccination_coverage' => $vaccinationCoverage,
            'growth_nutrition' => $growthNutrition,
            'common_health_issues' => $commonHealthIssues,
            'campaign_summary' => $campaignSummary,
            'medicines' => [
                'low_stock_active_alerts' => $lowStockActive,
                'expired_batches_with_stock' => $expiredBatchesCount,
                'low_stock_summary' => $lowStock['summary'] ?? [],
            ],
            'recommendations' => $recommendations,
            'authority_submission' => $authoritySubmission,
        ];
    }

    public function exportAnnualReport(string $tenantId, array $filters = [], ?User $preparedBy = null): array
    {
        $report = $this->annualReport($tenantId, $filters, $preparedBy);
        $overview = $report['school_health_overview'];
        $vaccination = $report['vaccination_coverage'];
        $growth = $report['growth_nutrition'];
        $issues = $report['common_health_issues'];
        $campaigns = $report['campaign_summary'];

        $rows = [];
        $addSection = function (string $section, array $indicators) use (&$rows) {
            foreach ($indicators as $indicator => $value) {
                $rows[] = [
                    $section,
                    ucwords(str_replace('_', ' ', (string) $indicator)),
                    is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) $value,
                ];
            }
        };
        $addSection('School Health Status Overview', [
            'total_active_students' => $overview['total_active_students'],
            'profiles_recorded' => $overview['profiles_recorded'],
            'profile_coverage_rate' => $overview['profile_coverage_rate'].'%',
            'healthy_students' => $overview['healthy_students'],
            'under_observation' => $overview['under_observation'],
            'chronic_condition' => $overview['chronic_condition'],
            'special_need' => $overview['special_need'],
        ]);
        $addSection('Vaccination Coverage', [
            'vaccinated_students' => $vaccination['vaccinated_students'],
            'coverage_rate' => $vaccination['coverage_rate'].'%',
            'doses_administered' => $vaccination['doses_administered'],
            'campaign_linked_doses' => $vaccination['campaign_linked_doses'],
        ]);
        $addSection('Growth & Nutrition Status', [
            'total_growth_alerts' => $growth['total_growth_alerts'],
            'open_growth_alerts' => $growth['open_growth_alerts'],
            'underweight' => $growth['underweight'],
            'normal' => $growth['normal'],
            'overweight' => $growth['overweight'],
            'obese' => $growth['obese'],
        ]);
        $addSection('Common Health Issues', [
            'total_visits' => $issues['total_visits'],
            'total_checkups' => $issues['total_checkups'],
            'abnormal_checkups' => $issues['abnormal_checkups'],
            'total_referrals' => $issues['total_referrals'],
            'referral_followups_due' => $issues['referral_followups_due'],
        ]);
        $addSection('Health Campaigns', [
            'total_campaigns' => $campaigns['total_campaigns'],
            'total_participants' => $campaigns['total_participants'],
            'total_results' => $campaigns['total_results'],
            'coverage_rate' => $campaigns['coverage_rate'].'%',
            'abnormal_results' => $campaigns['abnormal_results'],
            'completed_followups' => $campaigns['completed_followups'],
            'pending_followups' => $campaigns['pending_followups'],
            'total_certificates' => $campaigns['total_certificates'],
        ]);
        foreach ($report['recommendations'] as $recommendation) {
            $rows[] = [
                'Recommendations',
                $recommendation['area'].' ('.strtoupper($recommendation['priority']).')',
                $recommendation['recommendation'],
            ];
        }

        $headers = ['Section', 'Indicator', 'Value'];
        $title = 'Annual Health Report '.$report['year'].' - '.$report['school_name'];

        return $report + [
            'headers' => $headers,
            'export_rows' => $rows,
            'csv' => $this->healthRowsToCsv($headers, $rows),
            'print_html' => $this->healthRowsToHtml($title, $report['school_name'], $headers, $rows),
            'filename' => 'annual-health-report-'.$report['year'],
        ];
    }
}
