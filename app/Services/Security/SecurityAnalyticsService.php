<?php

namespace App\Services\Security;

use App\Models\CctvBlindSpot;
use App\Models\CctvCamera;
use App\Models\CctvFloorMap;
use App\Models\CctvHealthCheck;
use App\Models\EmergencyAlert;
use App\Models\EmergencyContactEntry;
use App\Models\EmergencyDrill;
use App\Models\EmergencyDrillCertificate;
use App\Models\EmergencyProtocol;
use App\Models\EmergencyType;
use App\Models\SecurityGate;
use App\Models\SecurityGateLog;
use App\Models\SecurityGatePass;
use App\Models\SecurityGateSetting;
use App\Models\SecurityIncident;
use App\Models\SecurityStaffLocationAssignment;
use App\Models\VisitorSetting;
use App\Models\VisitorVisit;
use App\Services\Security\Concerns\EmergencyHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;

class SecurityAnalyticsService
{
    use EmergencyHelpers;

    public function __construct()
    {
    }

    // ===== Period & Formatting Helpers =====

    public function period(array $data, int $defaultDays = 30): array
    {
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from'])
            ? Carbon::parse($data['from'])->startOfDay()
            : $to->copy()->subDays($defaultDays - 1)->startOfDay();

        if ($from->gt($to)) {
            $this->fail('from', 'The from date must be before or equal to the to date.');
        }

        return [$from, $to];
    }

    protected function gateLogRow(SecurityGateLog $log): array
    {
        $log->loadMissing('gate');

        return [
            'id' => $log->id,
            'person_type' => $log->person_type,
            'person_id' => $log->person_id,
            'person_code' => $log->person_code,
            'person_name' => $log->person_name,
            'class_name' => $log->class_name,
            'section_name' => $log->section_name,
            'department' => $log->department,
            'designation' => $log->designation,
            'gate_id' => $log->gate_id,
            'gate_name' => $log->gate?->name,
            'gate_code' => $log->gate?->code,
            'log_type' => $log->log_type,
            'method' => $log->method,
            'occurred_at' => $log->occurred_at?->toIso8601String(),
            'log_date' => $log->log_date?->toDateString(),
            'status' => $log->status,
            'late_level' => $log->late_level,
            'exit_type' => $log->exit_type,
            'gate_pass_id' => $log->gate_pass_id,
            'parent_notified_at' => $log->parent_notified_at?->toIso8601String(),
            'alert_sent_at' => $log->alert_sent_at?->toIso8601String(),
            'reason' => $log->reason,
            'notes' => $log->notes,
        ];
    }

    protected function incidentRow(SecurityIncident $incident): array
    {
        $incident->loadMissing(['camera', 'reporter', 'investigator']);
        $resolvedAt = $incident->resolved_at ?? $incident->closed_at;
        $resolutionHours = $resolvedAt
            ? round($incident->occurred_at->diffInMinutes($resolvedAt) / 60, 2)
            : null;

        return [
            'id' => $incident->id,
            'incident_code' => $incident->incident_code,
            'occurred_at' => $incident->occurred_at?->toIso8601String(),
            'camera_id' => $incident->camera_id,
            'camera_name' => $incident->camera?->name,
            'camera_code' => $incident->camera?->camera_code,
            'location' => $incident->location,
            'incident_type' => $incident->incident_type,
            'incident_type_label' => SecurityIncident::TYPES[$incident->incident_type] ?? $incident->incident_type,
            'custom_type' => $incident->custom_type,
            'severity' => $incident->severity,
            'status' => $incident->status,
            'description' => $incident->description,
            'involved_person' => $incident->involved_person,
            'reported_by_name' => $this->emergencyDisplayName($incident->reporter),
            'investigator_id' => $incident->investigator_id,
            'investigator_name' => $this->emergencyDisplayName($incident->investigator),
            'resolved_at' => $incident->resolved_at?->toIso8601String(),
            'closed_at' => $incident->closed_at?->toIso8601String(),
            'resolution_hours' => $resolutionHours,
            'resolution_days' => $resolutionHours !== null ? round($resolutionHours / 24, 2) : null,
            'final_report_generated' => $incident->final_report_generated_at !== null,
        ];
    }

    protected function visitRow(VisitorVisit $visit): array
    {
        $visit->loadMissing(['meetingRoom', 'gate']);

        return [
            'id' => $visit->id,
            'token_number' => $visit->token_number,
            'visitor_name' => $visit->visitor_name,
            'visitor_mobile' => $visit->visitor_mobile,
            'organization' => $visit->organization,
            'host_type' => $visit->host_type,
            'host_name' => $visit->host_name,
            'purpose' => $visit->purpose,
            'purpose_label' => VisitorVisit::PURPOSES[$visit->purpose] ?? $visit->purpose,
            'relation' => $visit->relation,
            'status' => $visit->status,
            'entry_time' => $visit->entry_time?->toIso8601String(),
            'exit_time' => $visit->exit_time?->toIso8601String(),
            'expected_visit_at' => $visit->expected_visit_at?->toIso8601String(),
            'duration_minutes' => $visit->duration_minutes,
            'meeting_room_name' => $visit->meetingRoom?->name,
            'gate_name' => $visit->gate?->name,
            'is_overstay' => $visit->status === 'overstay' || $visit->overstay_exceeded_at !== null,
            'badge_returned' => (bool) $visit->badge_returned,
            'created_at' => $visit->created_at?->toIso8601String(),
        ];
    }

    // ===== Real-time Security Dashboard =====

    public function dashboard(string $tenantId): array
    {
        $now = now();
        $today = $now->toDateString();

        $visitorInsideQuery = VisitorVisit::where('tenant_id', $tenantId)
            ->whereIn('status', ['active', 'overstay'])
            ->whereNotNull('entry_time')
            ->whereNull('exit_time');
        $visitorInsideCount = (clone $visitorInsideQuery)->count();
        $visitorOverstayCount = VisitorVisit::where('tenant_id', $tenantId)
            ->where('status', 'overstay')
            ->whereNull('exit_time')
            ->count();
        $visitorWaitingCount = VisitorVisit::where('tenant_id', $tenantId)
            ->whereIn('status', ['waiting', 'approved'])
            ->whereNull('entry_time')
            ->count();
        $visitorInside = (clone $visitorInsideQuery)
            ->with(['meetingRoom', 'gate'])
            ->orderBy('entry_time')
            ->limit(10)
            ->get()
            ->map(fn (VisitorVisit $visit) => $this->visitRow($visit))
            ->all();

        $studentEntriesToday = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where('person_type', 'student')
            ->where('log_type', 'entry')
            ->count();
        $studentExitsToday = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where('person_type', 'student')
            ->where('log_type', 'exit')
            ->count();
        $reentriesToday = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where('person_type', 'student')
            ->where('log_type', 'entry')
            ->where('status', 'reentry')
            ->count();

        $staffEntriesToday = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where('person_type', 'staff')
            ->where('log_type', 'entry')
            ->distinct()
            ->count('person_id');
        $staffExitsToday = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where('person_type', 'staff')
            ->where('log_type', 'exit')
            ->distinct()
            ->count('person_id');
        $staffEntryIds = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where('person_type', 'staff')
            ->where('log_type', 'entry')
            ->pluck('person_id')
            ->unique()
            ->values()
            ->all();
        $staffExitIds = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where('person_type', 'staff')
            ->where('log_type', 'exit')
            ->pluck('person_id')
            ->unique()
            ->values()
            ->all();
        $staffCurrentlyInside = count(array_diff($staffEntryIds, $staffExitIds));

        $lateToday = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where('log_type', 'entry')
            ->where(function ($inner) {
                $inner->whereIn('status', SecurityGateLog::LATE_LEVELS)
                    ->orWhereIn('late_level', SecurityGateLog::LATE_LEVELS);
            })
            ->count();
        $studentLateToday = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where('log_type', 'entry')
            ->where('person_type', 'student')
            ->where(function ($inner) {
                $inner->whereIn('status', SecurityGateLog::LATE_LEVELS)
                    ->orWhereIn('late_level', SecurityGateLog::LATE_LEVELS);
            })
            ->count();
        $staffLateToday = $lateToday - $studentLateToday;
        $unauthorizedToday = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_date', $today)
            ->where(function ($inner) {
                $inner->where('status', 'unauthorized_exit')->orWhere('exit_type', 'unauthorized');
            })
            ->count();

        $cameras = CctvCamera::where('tenant_id', $tenantId)->get(['id', 'status', 'is_active']);
        $cameraCounts = ['online' => 0, 'offline' => 0, 'maintenance' => 0, 'faulty' => 0];
        foreach ($cameras as $camera) {
            $cameraCounts[$camera->status] = ($cameraCounts[$camera->status] ?? 0) + 1;
        }
        $totalCameras = $cameras->count();
        $onlineCameras = $cameraCounts['online'];
        $cameraUptimePercent = $totalCameras > 0 ? round(($onlineCameras / $totalCameras) * 100, 2) : 100.0;

        $activeIncidentQuery = SecurityIncident::where('tenant_id', $tenantId)
            ->whereIn('status', ['open', 'under_investigation']);
        $activeIncidentCount = (clone $activeIncidentQuery)->count();
        $criticalActiveIncidentCount = (clone $activeIncidentQuery)->whereIn('severity', ['critical', 'high'])->count();
        $recentIncidents = SecurityIncident::where('tenant_id', $tenantId)
            ->with(['camera', 'reporter', 'investigator'])
            ->orderByDesc('occurred_at')
            ->limit(5)
            ->get()
            ->map(fn (SecurityIncident $incident) => $this->incidentRow($incident))
            ->all();

        $activeEmergencyAlerts = EmergencyAlert::where('tenant_id', $tenantId)->where('status', 'active')->count();
        $recentAlerts = EmergencyAlert::where('tenant_id', $tenantId)
            ->orderByDesc('issued_at')
            ->limit(5)
            ->get()
            ->map(fn (EmergencyAlert $alert) => [
                'id' => $alert->id,
                'alert_code' => $alert->alert_code,
                'emergency_type_name' => $alert->emergency_type_name,
                'title' => $alert->title,
                'location' => $alert->location,
                'status' => $alert->status,
                'color_code' => $alert->color_code,
                'issued_at' => $alert->issued_at?->toIso8601String(),
            ])
            ->all();
        $upcomingDrills = EmergencyDrill::where('tenant_id', $tenantId)
            ->where('status', 'scheduled')
            ->where('scheduled_at', '>=', $now)
            ->count();
        $publishedProtocols = EmergencyProtocol::where('tenant_id', $tenantId)->where('status', 'published')->count();
        $activeGatePasses = SecurityGatePass::where('tenant_id', $tenantId)
            ->whereIn('status', [SecurityGatePass::STATUS_ISSUED, SecurityGatePass::STATUS_APPROVED])
            ->count();

        $summary = [
            'current_visitors_inside' => $visitorInsideCount,
            'visitor_overstay_count' => $visitorOverstayCount,
            'visitor_waiting_count' => $visitorWaitingCount,
            'student_entries_today' => $studentEntriesToday,
            'student_exits_today' => $studentExitsToday,
            'student_reentries_today' => $reentriesToday,
            'staff_entries_today' => $staffEntriesToday,
            'staff_exits_today' => $staffExitsToday,
            'staff_currently_inside' => $staffCurrentlyInside,
            'late_entries_today' => $lateToday,
            'student_late_entries_today' => $studentLateToday,
            'staff_late_entries_today' => $staffLateToday,
            'unauthorized_exits_today' => $unauthorizedToday,
            'cameras_total' => $totalCameras,
            'cameras_online' => $onlineCameras,
            'cameras_offline' => $cameraCounts['offline'],
            'cameras_under_maintenance' => $cameraCounts['maintenance'],
            'cameras_faulty' => $cameraCounts['faulty'],
            'camera_uptime_percent' => $cameraUptimePercent,
            'active_incidents' => $activeIncidentCount,
            'critical_active_incidents' => $criticalActiveIncidentCount,
            'active_emergency_alerts' => $activeEmergencyAlerts,
            'upcoming_drills' => $upcomingDrills,
            'published_protocols' => $publishedProtocols,
            'active_gate_passes' => $activeGatePasses,
        ];

        return [
            'generated_at' => $now->toIso8601String(),
            'date' => $today,
            'summary' => $summary,
            'overview' => $summary,
            'current_visitors' => [
                'inside' => $visitorInside,
                'inside_count' => $visitorInsideCount,
                'overstay_count' => $visitorOverstayCount,
                'waiting_count' => $visitorWaitingCount,
            ],
            'students' => [
                'date' => $today,
                'entries' => $studentEntriesToday,
                'exits' => $studentExitsToday,
                'reentries' => $reentriesToday,
                'late_entries' => $studentLateToday,
            ],
            'staff' => [
                'date' => $today,
                'entries' => $staffEntriesToday,
                'exits' => $staffExitsToday,
                'currently_inside' => $staffCurrentlyInside,
                'late_entries' => $staffLateToday,
            ],
            'cameras' => [
                'total' => $totalCameras,
                'online' => $onlineCameras,
                'offline' => $cameraCounts['offline'],
                'maintenance' => $cameraCounts['maintenance'],
                'faulty' => $cameraCounts['faulty'],
                'status_counts' => $cameraCounts,
                'uptime_percent' => $cameraUptimePercent,
            ],
            'incidents' => [
                'active_count' => $activeIncidentCount,
                'critical_active_count' => $criticalActiveIncidentCount,
                'recent' => $recentIncidents,
            ],
            'alerts' => [
                'active_count' => $activeEmergencyAlerts,
                'recent' => $recentAlerts,
            ],
            'readiness' => [
                'published_protocols' => $publishedProtocols,
                'upcoming_drills' => $upcomingDrills,
                'active_emergency_types' => EmergencyType::where('tenant_id', $tenantId)->where('is_active', true)->count(),
                'active_emergency_contacts' => EmergencyContactEntry::where('tenant_id', $tenantId)->where('is_active', true)->count(),
            ],
        ];
    }

    // ===== Security Metrics =====

    public function weeklySummary(string $tenantId, array $data = []): array
    {
        [$from, $to] = $this->period($data, 7);
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $logs = SecurityGateLog::where('tenant_id', $tenantId)
            ->whereBetween('log_date', [$fromDate, $toDate])
            ->get();
        $daily = [];
        $cursor = $from->copy()->startOfDay();
        while ($cursor->lte($to)) {
            $date = $cursor->toDateString();
            $dayLogs = $logs->filter(fn (SecurityGateLog $log) => $log->log_date?->toDateString() === $date);
            $daily[] = [
                'date' => $date,
                'entries' => $dayLogs->where('log_type', 'entry')->count(),
                'exits' => $dayLogs->where('log_type', 'exit')->count(),
                'student_entries' => $dayLogs->where('person_type', 'student')->where('log_type', 'entry')->count(),
                'student_exits' => $dayLogs->where('person_type', 'student')->where('log_type', 'exit')->count(),
                'staff_entries' => $dayLogs->where('person_type', 'staff')->where('log_type', 'entry')->count(),
                'late_entries' => $dayLogs->where('log_type', 'entry')->filter(fn (SecurityGateLog $log) => in_array($log->status, SecurityGateLog::LATE_LEVELS, true) || in_array($log->late_level, SecurityGateLog::LATE_LEVELS, true))->count(),
                'early_departures' => $dayLogs->where('log_type', 'exit')->filter(fn (SecurityGateLog $log) => $log->status === 'early_departure' || $log->exit_type === 'early_departure')->count(),
                'unauthorized_exits' => $dayLogs->filter(fn (SecurityGateLog $log) => $log->status === 'unauthorized_exit' || $log->exit_type === 'unauthorized')->count(),
            ];
            $cursor->addDay();
        }

        $incidents = SecurityIncident::where('tenant_id', $tenantId)
            ->whereBetween('occurred_at', [$from, $to])
            ->get();
        $resolvedIncidents = $incidents->filter(fn (SecurityIncident $incident) => ($incident->resolved_at ?? $incident->closed_at) !== null);
        $resolutionHours = $resolvedIncidents->map(fn (SecurityIncident $incident) => $incident->occurred_at->diffInMinutes($incident->resolved_at ?? $incident->closed_at) / 60);

        $visits = VisitorVisit::where('tenant_id', $tenantId)
            ->whereRaw('COALESCE(entry_time, expected_visit_at, created_at) BETWEEN ? AND ?', [$from, $to])
            ->get();
        $alerts = EmergencyAlert::where('tenant_id', $tenantId)->whereBetween('issued_at', [$from, $to])->get();
        $uptime = $this->cameraUptime($tenantId, ['from' => $from->toDateString(), 'to' => $toDate]);

        $totalEntries = array_sum(array_column($daily, 'entries'));
        $totalExits = array_sum(array_column($daily, 'exits'));
        $lateTotal = array_sum(array_column($daily, 'late_entries'));

        return [
            'from' => $fromDate,
            'to' => $toDate,
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_entries' => $totalEntries,
                'total_exits' => $totalExits,
                'student_entries' => array_sum(array_column($daily, 'student_entries')),
                'student_exits' => array_sum(array_column($daily, 'student_exits')),
                'staff_entries' => array_sum(array_column($daily, 'staff_entries')),
                'late_entries' => $lateTotal,
                'early_departures' => array_sum(array_column($daily, 'early_departures')),
                'unauthorized_exits' => array_sum(array_column($daily, 'unauthorized_exits')),
                'incidents_total' => $incidents->count(),
                'incidents_open' => $incidents->whereIn('status', ['open', 'under_investigation'])->count(),
                'incidents_resolved' => $incidents->whereIn('status', ['resolved', 'closed'])->count(),
                'incidents_critical' => $incidents->whereIn('severity', ['critical', 'high'])->count(),
                'average_incident_resolution_hours' => $resolutionHours->count() ? round((float) $resolutionHours->avg(), 2) : null,
                'visitors_total' => $visits->count(),
                'visitors_completed' => $visits->where('status', 'completed')->count(),
                'visitors_overstay' => $visits->filter(fn (VisitorVisit $visit) => $visit->status === 'overstay' || $visit->overstay_exceeded_at !== null)->count(),
                'emergency_alerts_total' => $alerts->count(),
                'emergency_alerts_active' => $alerts->where('status', 'active')->count(),
                'camera_uptime_percent' => $uptime['overall_uptime_percent'],
            ],
            'daily' => $daily,
            'incidents' => [
                'total' => $incidents->count(),
                'by_severity' => $this->countBy($incidents, 'severity'),
                'by_status' => $this->countBy($incidents, 'status'),
            ],
            'visitors' => [
                'total' => $visits->count(),
                'by_purpose' => $this->countBy($visits, 'purpose'),
                'by_status' => $this->countBy($visits, 'status'),
            ],
            'emergency_alerts' => [
                'total' => $alerts->count(),
                'by_status' => $this->countBy($alerts, 'status'),
                'by_type' => $this->countBy($alerts, 'emergency_type_name'),
            ],
            'camera_uptime_percent' => $uptime['overall_uptime_percent'],
        ];
    }

    protected function countBy($collection, string $field): array
    {
        return $collection->groupBy(fn ($row) => $row->{$field} ?? 'unknown')
            ->map(fn ($group) => $group->count())
            ->all();
    }

    protected function monthRange(array $data): array
    {
        if (! empty($data['month'])) {
            try {
                if (preg_match('/^\d{4}-\d{2}$/', (string) $data['month'])) {
                    $start = Carbon::createFromFormat('Y-m', $data['month'])->startOfMonth();
                } else {
                    $start = Carbon::parse($data['month'])->startOfMonth();
                }
            } catch (\Throwable $e) {
                $this->fail('month', 'Invalid month format. Use YYYY-MM.');
            }

            return [$start, $start->copy()->endOfMonth()];
        }
        if (! empty($data['from']) || ! empty($data['to'])) {
            return $this->period($data, 30);
        }
        $start = now()->startOfMonth();

        return [$start, now()->endOfMonth()];
    }

    public function monthlyIncidentReport(string $tenantId, array $data = []): array
    {
        [$from, $to] = $this->monthRange($data);
        $incidents = SecurityIncident::where('tenant_id', $tenantId)
            ->whereBetween('occurred_at', [$from, $to])
            ->with(['camera', 'reporter', 'investigator'])
            ->orderByDesc('occurred_at')
            ->get();
        $resolved = $incidents->filter(fn (SecurityIncident $incident) => ($incident->resolved_at ?? $incident->closed_at) !== null);
        $hours = $resolved->map(fn (SecurityIncident $incident) => $incident->occurred_at->diffInMinutes($incident->resolved_at ?? $incident->closed_at) / 60);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'month' => $from->format('Y-m'),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_incidents' => $incidents->count(),
                'open' => $incidents->where('status', 'open')->count(),
                'under_investigation' => $incidents->where('status', 'under_investigation')->count(),
                'resolved' => $incidents->where('status', 'resolved')->count(),
                'closed' => $incidents->where('status', 'closed')->count(),
                'critical' => $incidents->where('severity', 'critical')->count(),
                'high' => $incidents->where('severity', 'high')->count(),
                'resolved_total' => $resolved->count(),
                'avg_resolution_hours' => $hours->count() ? round((float) $hours->avg(), 2) : null,
                'avg_resolution_days' => $hours->count() ? round((float) $hours->avg() / 24, 2) : null,
            ],
            'by_type' => $this->incidentTypeBreakdown($incidents),
            'by_severity' => $this->incidentSeverityBreakdown($incidents),
            'by_status' => collect(SecurityIncident::STATUSES)->mapWithKeys(fn ($status) => [$status => $incidents->where('status', $status)->count()])->all(),
            'by_location' => $this->incidentLocationBreakdown($incidents),
            'by_date' => $incidents->groupBy(fn (SecurityIncident $incident) => $incident->occurred_at?->format('Y-m-d') ?? 'unknown')
                ->map(fn ($group) => $group->count())
                ->sortKeys()
                ->all(),
            'incidents' => $incidents->map(fn (SecurityIncident $incident) => $this->incidentRow($incident))->all(),
        ];
    }

    protected function incidentTypeBreakdown($incidents): array
    {
        $total = max(1, $incidents->count());
        $rows = [];
        foreach (array_keys(SecurityIncident::TYPES) as $type) {
            $count = $incidents->where('incident_type', $type)->count();
            if ($count === 0 && $incidents->where('incident_type', $type)->isEmpty()) {
                continue;
            }
            $rows[] = [
                'incident_type' => $type,
                'label' => SecurityIncident::TYPES[$type] ?? $type,
                'count' => $count,
                'percentage' => round(($count / $total) * 100, 2),
            ];
        }
        $other = $incidents->whereNotIn('incident_type', array_keys(SecurityIncident::TYPES));
        if ($other->count() > 0) {
            $rows[] = [
                'incident_type' => 'other',
                'label' => 'Other',
                'count' => $other->count(),
                'percentage' => round(($other->count() / $total) * 100, 2),
            ];
        }
        usort($rows, fn ($a, $b) => $b['count'] <=> $a['count']);

        return $rows;
    }

    protected function incidentSeverityBreakdown($incidents): array
    {
        $total = max(1, $incidents->count());
        $rows = [];
        foreach (SecurityIncident::SEVERITIES as $severity) {
            $count = $incidents->where('severity', $severity)->count();
            $rows[] = [
                'severity' => $severity,
                'count' => $count,
                'percentage' => round(($count / $total) * 100, 2),
            ];
        }

        return $rows;
    }

    protected function incidentLocationBreakdown($incidents): array
    {
        $total = max(1, $incidents->count());

        return $incidents->groupBy(fn (SecurityIncident $incident) => trim((string) ($incident->location ?: 'Unspecified')))
            ->map(fn ($group, $location) => [
                'location' => $location,
                'count' => $group->count(),
                'critical_count' => $group->whereIn('severity', ['critical', 'high'])->count(),
                'open_count' => $group->whereIn('status', ['open', 'under_investigation'])->count(),
                'percentage' => round(($group->count() / $total) * 100, 2),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    // ===== Visitor Traffic Analysis =====

    protected function visitDateQuery(string $tenantId, Carbon $from, Carbon $to)
    {
        return VisitorVisit::where('tenant_id', $tenantId)
            ->whereRaw('COALESCE(entry_time, expected_visit_at, created_at) BETWEEN ? AND ?', [$from, $to]);
    }

    public function visitorTrafficAnalysis(string $tenantId, array $data = []): array
    {
        [$from, $to] = $this->period($data, 30);
        $visits = $this->visitDateQuery($tenantId, $from, $to)->get();
        $completed = $visits->where('status', 'completed');
        $durations = $completed->pluck('duration_minutes')->filter(fn ($duration) => $duration !== null);
        $byDate = $visits->groupBy(fn (VisitorVisit $visit) => ($visit->entry_time ?? $visit->expected_visit_at ?? $visit->created_at)?->format('Y-m-d') ?? 'unknown')
            ->map(fn ($group) => $group->count())
            ->sortKeys()
            ->all();
        $peakHours = $visits->filter(fn (VisitorVisit $visit) => $visit->entry_time !== null)
            ->groupBy(fn (VisitorVisit $visit) => $visit->entry_time->format('H:00'))
            ->map(fn ($group) => $group->count())
            ->sortKeys()
            ->all();
        $topHosts = $visits->groupBy(fn (VisitorVisit $visit) => ($visit->host_user_id ?: $visit->host_id ?: 'unknown').'|'.$visit->host_name)
            ->map(function ($group) {
                $first = $group->first();

                return [
                    'host_type' => $first->host_type,
                    'host_id' => $first->host_user_id ?: $first->host_id,
                    'host_name' => $first->host_name,
                    'visit_count' => $group->count(),
                ];
            })
            ->sortByDesc('visit_count')
            ->values()
            ->take(10)
            ->all();
        $topVisitors = $visits->groupBy(fn (VisitorVisit $visit) => $visit->visitor_id ?: ('name:'.strtolower((string) $visit->visitor_name)))
            ->map(function ($group) {
                $first = $group->first();

                return [
                    'visitor_id' => $first->visitor_id,
                    'visitor_name' => $first->visitor_name,
                    'visitor_mobile' => $first->visitor_mobile,
                    'visit_count' => $group->count(),
                    'last_visit_at' => ($group->sortByDesc(fn (VisitorVisit $visit) => ($visit->entry_time ?? $visit->expected_visit_at ?? $visit->created_at)?->getTimestamp())->first()?->entry_time
                        ?? $first->expected_visit_at
                        ?? $first->created_at)?->toIso8601String(),
                ];
            })
            ->sortByDesc('visit_count')
            ->values()
            ->take(10)
            ->all();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_visits' => $visits->count(),
                'completed_visits' => $completed->count(),
                'active_visits' => $visits->whereIn('status', ['active', 'overstay'])->count(),
                'overstay_count' => $visits->filter(fn (VisitorVisit $visit) => $visit->status === 'overstay' || $visit->overstay_exceeded_at !== null)->count(),
                'expected_visits' => $visits->where('is_preregistered', true)->count(),
                'walk_in_visits' => $visits->where('is_preregistered', false)->count(),
                'average_duration_minutes' => $durations->count() ? round((float) $durations->avg(), 2) : 0,
                'unique_visitors' => $visits->pluck('visitor_id')->filter()->unique()->count(),
                'unique_hosts' => $visits->pluck('host_name')->filter()->unique()->count(),
            ],
            'by_date' => $byDate,
            'by_purpose' => collect($this->countBy($visits, 'purpose'))->map(fn ($count, $purpose) => [
                'purpose' => $purpose,
                'label' => VisitorVisit::PURPOSES[$purpose] ?? $purpose,
                'count' => $count,
            ])->sortByDesc('count')->values()->all(),
            'by_relation' => collect($this->countBy($visits, 'relation'))->map(fn ($count, $relation) => [
                'relation' => $relation,
                'label' => VisitorVisit::RELATIONS[$relation] ?? $relation,
                'count' => $count,
            ])->values()->all(),
            'by_status' => $this->countBy($visits, 'status'),
            'by_host_type' => $this->countBy($visits, 'host_type'),
            'peak_hours' => collect($peakHours)->map(fn ($count, $hour) => ['hour' => $hour, 'count' => $count])->values()->all(),
            'top_hosts' => $topHosts,
            'top_visitors' => $topVisitors,
        ];
    }

    // ===== Late Entry Trend =====

    public function lateEntryTrend(string $tenantId, array $data = []): array
    {
        [$from, $to] = $this->period($data, 30);
        $fromDate = $from->toDateString();
        $toDate = $to->toDateString();
        $logs = SecurityGateLog::where('tenant_id', $tenantId)
            ->where('log_type', 'entry')
            ->whereBetween('log_date', [$fromDate, $toDate])
            ->where(function ($inner) {
                $inner->whereIn('status', SecurityGateLog::LATE_LEVELS)
                    ->orWhereIn('late_level', SecurityGateLog::LATE_LEVELS);
            })
            ->get();
        $daily = [];
        $cursor = $from->copy()->startOfDay();
        while ($cursor->lte($to)) {
            $date = $cursor->toDateString();
            $dayLogs = $logs->filter(fn (SecurityGateLog $log) => $log->log_date?->toDateString() === $date);
            $daily[] = [
                'date' => $date,
                'late_count' => $dayLogs->count(),
                'student_late_count' => $dayLogs->where('person_type', 'student')->count(),
                'staff_late_count' => $dayLogs->where('person_type', 'staff')->count(),
                'late' => $dayLogs->where('late_level', 'late')->count(),
                'very_late' => $dayLogs->where('late_level', 'very_late')->count(),
                'extremely_late' => $dayLogs->where('late_level', 'extremely_late')->count(),
            ];
            $cursor->addDay();
        }
        $half = (int) ceil(count($daily) / 2);
        $firstHalf = array_sum(array_column(array_slice($daily, 0, $half), 'late_count'));
        $secondHalf = array_sum(array_column(array_slice($daily, $half), 'late_count'));
        $direction = $secondHalf === $firstHalf ? 'stable' : ($secondHalf > $firstHalf ? 'increasing' : 'decreasing');

        return [
            'from' => $fromDate,
            'to' => $toDate,
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_late_entries' => $logs->count(),
                'student_late_entries' => $logs->where('person_type', 'student')->count(),
                'staff_late_entries' => $logs->where('person_type', 'staff')->count(),
                'late' => $logs->where('late_level', 'late')->count(),
                'very_late' => $logs->where('late_level', 'very_late')->count(),
                'extremely_late' => $logs->where('late_level', 'extremely_late')->count(),
                'first_half_count' => $firstHalf,
                'second_half_count' => $secondHalf,
                'change' => $secondHalf - $firstHalf,
                'trend' => $direction,
            ],
            'by_date' => $daily,
        ];
    }

    // ===== Camera Uptime =====

    public function cameraUptime(string $tenantId, array $data = []): array
    {
        [$from, $to] = $this->period($data, 30);
        $cameras = CctvCamera::where('tenant_id', $tenantId)->orderBy('name')->get();
        $checks = CctvHealthCheck::where('tenant_id', $tenantId)
            ->whereBetween('checked_at', [$from, $to])
            ->get()
            ->groupBy('camera_id');
        $rows = [];
        $totalChecks = 0;
        $onlineChecks = 0;
        foreach ($cameras as $camera) {
            $cameraChecks = $checks->get($camera->id, collect());
            $cameraTotal = $cameraChecks->count();
            $cameraOnline = $cameraChecks->where('status', 'online')->count();
            $totalChecks += $cameraTotal;
            $onlineChecks += $cameraOnline;
            if ($cameraTotal > 0) {
                $uptime = round(($cameraOnline / $cameraTotal) * 100, 2);
                $source = 'health_checks';
            } else {
                $uptime = $camera->status === 'online' ? 100.0 : 0.0;
                $source = 'current_status';
            }
            $rows[] = [
                'camera_id' => $camera->id,
                'camera_code' => $camera->camera_code,
                'name' => $camera->name,
                'location_type' => $camera->location_type,
                'current_status' => $camera->status,
                'total_checks' => $cameraTotal,
                'online_checks' => $cameraOnline,
                'offline_checks' => $cameraTotal - $cameraOnline,
                'uptime_percent' => $uptime,
                'source' => $source,
                'last_checked_at' => $cameraChecks->sortByDesc('checked_at')->first()?->checked_at?->toIso8601String(),
            ];
        }
        $totalCameras = $cameras->count();
        $currentlyOnline = $cameras->where('status', 'online')->count();
        if ($totalChecks > 0) {
            $overall = round(($onlineChecks / $totalChecks) * 100, 2);
        } else {
            $overall = $totalCameras > 0 ? round(($currentlyOnline / $totalCameras) * 100, 2) : 100.0;
        }
        usort($rows, fn ($a, $b) => $a['uptime_percent'] <=> $b['uptime_percent']);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_cameras' => $totalCameras,
                'currently_online' => $currentlyOnline,
                'currently_offline' => $cameras->where('status', 'offline')->count(),
                'total_health_checks' => $totalChecks,
                'online_health_checks' => $onlineChecks,
                'offline_health_checks' => $totalChecks - $onlineChecks,
                'overall_uptime_percent' => $overall,
                'cameras_below_90_percent' => collect($rows)->where('uptime_percent', '<', 90)->count(),
            ],
            'overall_uptime_percent' => $overall,
            'cameras' => $rows,
        ];
    }

    // ===== Access Control Reports =====

    public function entryExitSummary(string $tenantId, array $data = []): array
    {
        $date = ! empty($data['date']) ? Carbon::parse($data['date'])->toDateString() : now()->toDateString();
        if (! empty($data['from']) || ! empty($data['to'])) {
            [$from, $to] = $this->period($data, 1);
        } else {
            $from = Carbon::parse($date)->startOfDay();
            $to = Carbon::parse($date)->endOfDay();
        }
        $logs = SecurityGateLog::with('gate')
            ->where('tenant_id', $tenantId)
            ->whereBetween('log_date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('occurred_at')
            ->get();
        $studentLogs = $logs->where('person_type', 'student');
        $staffLogs = $logs->where('person_type', 'staff');
        $latestByPerson = $logs->groupBy(fn (SecurityGateLog $log) => $log->person_type.'|'.$log->person_id)
            ->map(fn ($items) => $items->sortByDesc(fn (SecurityGateLog $log) => $log->occurred_at->getTimestamp())->first());
        $isLate = fn (SecurityGateLog $log) => in_array($log->status, SecurityGateLog::LATE_LEVELS, true) || in_array($log->late_level, SecurityGateLog::LATE_LEVELS, true);
        $isEarly = fn (SecurityGateLog $log) => $log->status === 'early_departure' || $log->exit_type === 'early_departure';
        $isUnauthorized = fn (SecurityGateLog $log) => $log->status === 'unauthorized_exit' || $log->exit_type === 'unauthorized';
        $byGate = $logs->groupBy(fn (SecurityGateLog $log) => $log->gate_id ?: 'none')
            ->map(function ($items, $gateId) {
                $first = $items->first();

                return [
                    'gate_id' => $gateId === 'none' ? null : $gateId,
                    'gate_name' => $first->gate?->name,
                    'gate_code' => $first->gate?->code,
                    'entries' => $items->where('log_type', 'entry')->count(),
                    'exits' => $items->where('log_type', 'exit')->count(),
                    'late_count' => $items->where('log_type', 'entry')->filter(fn (SecurityGateLog $log) => in_array($log->status, SecurityGateLog::LATE_LEVELS, true) || in_array($log->late_level, SecurityGateLog::LATE_LEVELS, true))->count(),
                    'early_departures' => $items->where('log_type', 'exit')->filter(fn (SecurityGateLog $log) => $log->status === 'early_departure' || $log->exit_type === 'early_departure')->count(),
                    'unauthorized_exits' => $items->filter(fn (SecurityGateLog $log) => $log->status === 'unauthorized_exit' || $log->exit_type === 'unauthorized')->count(),
                ];
            })->values()->all();

        return [
            'date' => $from->toDateString() === $to->toDateString() ? $from->toDateString() : null,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_entries' => $logs->where('log_type', 'entry')->count(),
                'total_exits' => $logs->where('log_type', 'exit')->count(),
                'student_entries' => $studentLogs->where('log_type', 'entry')->count(),
                'student_exits' => $studentLogs->where('log_type', 'exit')->count(),
                'staff_entries' => $staffLogs->where('log_type', 'entry')->count(),
                'staff_exits' => $staffLogs->where('log_type', 'exit')->count(),
                'student_currently_inside' => $latestByPerson->filter(fn ($log) => $log->person_type === 'student' && $log->log_type === 'entry')->count(),
                'staff_currently_inside' => $latestByPerson->filter(fn ($log) => $log->person_type === 'staff' && $log->log_type === 'entry')->count(),
                'late_entries' => $logs->where('log_type', 'entry')->filter($isLate)->count(),
                'student_late_entries' => $studentLogs->where('log_type', 'entry')->filter($isLate)->count(),
                'staff_late_entries' => $staffLogs->where('log_type', 'entry')->filter($isLate)->count(),
                'early_departures' => $logs->where('log_type', 'exit')->filter($isEarly)->count(),
                'unauthorized_exits' => $logs->filter($isUnauthorized)->count(),
                'after_hours_exits' => $logs->where('status', 'after_hours_exit')->count(),
                'reentries' => $logs->where('status', 'reentry')->count(),
            ],
            'by_person_type' => [
                'student' => [
                    'entries' => $studentLogs->where('log_type', 'entry')->count(),
                    'exits' => $studentLogs->where('log_type', 'exit')->count(),
                    'late_entries' => $studentLogs->where('log_type', 'entry')->filter($isLate)->count(),
                    'early_departures' => $studentLogs->where('log_type', 'exit')->filter($isEarly)->count(),
                    'unauthorized_exits' => $studentLogs->filter($isUnauthorized)->count(),
                ],
                'staff' => [
                    'entries' => $staffLogs->where('log_type', 'entry')->count(),
                    'exits' => $staffLogs->where('log_type', 'exit')->count(),
                    'late_entries' => $staffLogs->where('log_type', 'entry')->filter($isLate)->count(),
                    'early_departures' => $staffLogs->where('log_type', 'exit')->filter($isEarly)->count(),
                    'unauthorized_exits' => $staffLogs->filter($isUnauthorized)->count(),
                ],
            ],
            'by_gate' => $byGate,
            'by_method' => collect($this->countBy($logs, 'method'))->map(fn ($count, $method) => ['method' => $method, 'count' => $count])->values()->all(),
            'by_date' => $logs->groupBy(fn (SecurityGateLog $log) => $log->log_date?->toDateString() ?? 'unknown')
                ->map(fn ($group) => [
                    'entries' => $group->where('log_type', 'entry')->count(),
                    'exits' => $group->where('log_type', 'exit')->count(),
                    'late_entries' => $group->where('log_type', 'entry')->filter($isLate)->count(),
                    'early_departures' => $group->where('log_type', 'exit')->filter($isEarly)->count(),
                    'unauthorized_exits' => $group->filter($isUnauthorized)->count(),
                ])
                ->sortKeys()
                ->all(),
        ];
    }

    public function dailyEntryExitSummary(string $tenantId, array $data = []): array
    {
        return $this->entryExitSummary($tenantId, $data);
    }

    public function lateEntryReport(string $tenantId, array $data = [], int $perPage = 50): array
    {
        [$from, $to] = $this->period($data, 30);
        $query = SecurityGateLog::with('gate')
            ->where('tenant_id', $tenantId)
            ->where('log_type', 'entry')
            ->whereBetween('log_date', [$from->toDateString(), $to->toDateString()])
            ->where(function ($inner) {
                $inner->whereIn('status', SecurityGateLog::LATE_LEVELS)
                    ->orWhereIn('late_level', SecurityGateLog::LATE_LEVELS);
            });
        foreach (['person_type', 'late_level', 'gate_id', 'school_class_id', 'school_section_id'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        if (! empty($data['search'])) {
            $search = $data['search'];
            $query->where(function ($inner) use ($search) {
                $inner->where('person_name', 'like', '%'.$search.'%')
                    ->orWhere('person_code', 'like', '%'.$search.'%')
                    ->orWhere('class_name', 'like', '%'.$search.'%')
                    ->orWhere('department', 'like', '%'.$search.'%');
            });
        }
        $all = (clone $query)->get();
        $paginator = $query->orderByDesc('occurred_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (SecurityGateLog $log) => $this->gateLogRow($log));

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_late_entries' => $all->count(),
                'student_late_entries' => $all->where('person_type', 'student')->count(),
                'staff_late_entries' => $all->where('person_type', 'staff')->count(),
                'late' => $all->where('late_level', 'late')->count(),
                'very_late' => $all->where('late_level', 'very_late')->count(),
                'extremely_late' => $all->where('late_level', 'extremely_late')->count(),
                'by_late_level' => $this->countBy($all, 'late_level'),
            ],
            'items' => $paginator,
            'late_entries' => $paginator->items(),
        ];
    }

    public function earlyDepartureReport(string $tenantId, array $data = [], int $perPage = 50): array
    {
        [$from, $to] = $this->period($data, 30);
        $query = SecurityGateLog::with('gate')
            ->where('tenant_id', $tenantId)
            ->whereBetween('log_date', [$from->toDateString(), $to->toDateString()])
            ->where(function ($inner) {
                $inner->where('status', 'early_departure')->orWhere('exit_type', 'early_departure');
            });
        foreach (['person_type', 'gate_id', 'school_class_id', 'school_section_id'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        $all = (clone $query)->get();
        $paginator = $query->orderByDesc('occurred_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (SecurityGateLog $log) => $this->gateLogRow($log));

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_early_departures' => $all->count(),
                'student_early_departures' => $all->where('person_type', 'student')->count(),
                'staff_early_departures' => $all->where('person_type', 'staff')->count(),
                'authorized_with_gate_pass' => $all->whereNotNull('gate_pass_id')->count(),
                'by_person_type' => $this->countBy($all, 'person_type'),
            ],
            'items' => $paginator,
            'early_departures' => $paginator->items(),
        ];
    }

    public function gatePassUsageReport(string $tenantId, array $data = []): array
    {
        [$from, $to] = $this->period($data, 30);
        $query = SecurityGatePass::where('tenant_id', $tenantId)
            ->whereBetween('created_at', [$from, $to]);
        foreach (['status', 'pass_type', 'holder_type'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        $passes = $query->orderByDesc('created_at')->get();
        $issued = $passes->whereIn('status', [SecurityGatePass::STATUS_ISSUED, SecurityGatePass::STATUS_USED, SecurityGatePass::STATUS_EXPIRED])->count();
        $used = $passes->where('status', SecurityGatePass::STATUS_USED)->count();
        $byStatus = collect(SecurityGatePass::STATUSES)->mapWithKeys(fn ($status) => [$status => $passes->where('status', $status)->count()])->all();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_passes' => $passes->count(),
                'issued_or_used' => $issued,
                'used' => $used,
                'usage_rate_percent' => $issued > 0 ? round(($used / $issued) * 100, 2) : 0.0,
                'pending' => $passes->where('status', SecurityGatePass::STATUS_PENDING)->count(),
                'approved' => $passes->where('status', SecurityGatePass::STATUS_APPROVED)->count(),
                'issued' => $passes->where('status', SecurityGatePass::STATUS_ISSUED)->count(),
                'expired' => $passes->where('status', SecurityGatePass::STATUS_EXPIRED)->count(),
                'cancelled' => $passes->where('status', SecurityGatePass::STATUS_CANCELLED)->count(),
                'rejected' => $passes->where('status', SecurityGatePass::STATUS_REJECTED)->count(),
                'expiring_soon' => $passes->whereIn('status', [SecurityGatePass::STATUS_ISSUED, SecurityGatePass::STATUS_APPROVED])
                    ->filter(fn (SecurityGatePass $pass) => $pass->expires_at !== null && $pass->expires_at->lte(now()->addHours(24)))
                    ->count(),
            ],
            'by_status' => $byStatus,
            'by_pass_type' => $this->countBy($passes, 'pass_type'),
            'by_holder_type' => $this->countBy($passes, 'holder_type'),
            'by_date' => $passes->groupBy(fn (SecurityGatePass $pass) => $pass->created_at?->format('Y-m-d') ?? 'unknown')
                ->map(fn ($group) => $group->count())
                ->sortKeys()
                ->all(),
            'passes' => $passes->take(200)->map(fn (SecurityGatePass $pass) => [
                'id' => $pass->id,
                'pass_number' => $pass->pass_number,
                'holder_type' => $pass->holder_type,
                'holder_name' => $pass->holder_name,
                'pass_type' => $pass->pass_type,
                'status' => $pass->status,
                'issued_at' => $pass->issued_at?->toIso8601String(),
                'expires_at' => $pass->expires_at?->toIso8601String(),
                'used_at' => $pass->used_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function unauthorizedExitReport(string $tenantId, array $data = [], int $perPage = 50): array
    {
        [$from, $to] = $this->period($data, 30);
        $query = SecurityGateLog::with('gate')
            ->where('tenant_id', $tenantId)
            ->whereBetween('log_date', [$from->toDateString(), $to->toDateString()])
            ->where(function ($inner) {
                $inner->where('status', 'unauthorized_exit')->orWhere('exit_type', 'unauthorized');
            });
        foreach (['person_type', 'gate_id', 'school_class_id', 'school_section_id'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        $all = (clone $query)->get();
        $paginator = $query->orderByDesc('occurred_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (SecurityGateLog $log) => $this->gateLogRow($log));

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_unauthorized_exits' => $all->count(),
                'students' => $all->where('person_type', 'student')->count(),
                'staff' => $all->where('person_type', 'staff')->count(),
                'alerts_sent' => $all->whereNotNull('alert_sent_at')->count(),
                'parents_notified' => $all->whereNotNull('parent_notified_at')->count(),
                'without_gate_pass' => $all->whereNull('gate_pass_id')->count(),
            ],
            'items' => $paginator,
            'unauthorized_exits' => $paginator->items(),
        ];
    }

    public function visitorTrafficReport(string $tenantId, array $data = [], int $perPage = 50): array
    {
        [$from, $to] = $this->period($data, 30);
        $query = $this->visitDateQuery($tenantId, $from, $to)->with(['meetingRoom', 'gate']);
        foreach (['purpose', 'status', 'host_type', 'relation', 'entry_gate_id'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        if (! empty($data['search'])) {
            $search = $data['search'];
            $query->where(function ($inner) use ($search) {
                $inner->where('visitor_name', 'like', '%'.$search.'%')
                    ->orWhere('visitor_mobile', 'like', '%'.$search.'%')
                    ->orWhere('host_name', 'like', '%'.$search.'%')
                    ->orWhere('token_number', 'like', '%'.$search.'%')
                    ->orWhere('organization', 'like', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (VisitorVisit $visit) => $this->visitRow($visit));
        $analysis = $this->visitorTrafficAnalysis($tenantId, ['from' => $from->toDateString(), 'to' => $to->toDateString()]);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => $analysis['summary'],
            'by_date' => $analysis['by_date'],
            'by_purpose' => $analysis['by_purpose'],
            'by_relation' => $analysis['by_relation'],
            'by_status' => $analysis['by_status'],
            'peak_hours' => $analysis['peak_hours'],
            'top_hosts' => $analysis['top_hosts'],
            'items' => $paginator,
            'visits' => $paginator->items(),
        ];
    }

    // ===== Incident Reports =====

    public function monthlyIncidentSummary(string $tenantId, array $data = []): array
    {
        return $this->monthlyIncidentReport($tenantId, $data);
    }

    public function incidentsByType(string $tenantId, array $data = []): array
    {
        [$from, $to] = $this->period($data, 30);
        $query = SecurityIncident::where('tenant_id', $tenantId)->whereBetween('occurred_at', [$from, $to]);
        foreach (['severity', 'status', 'camera_id'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        $incidents = $query->get();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'total' => $incidents->count(),
            'by_type' => $this->incidentTypeBreakdown($incidents),
            'items' => $this->incidentTypeBreakdown($incidents),
        ];
    }

    public function incidentsByLocation(string $tenantId, array $data = []): array
    {
        [$from, $to] = $this->period($data, 30);
        $query = SecurityIncident::where('tenant_id', $tenantId)->whereBetween('occurred_at', [$from, $to]);
        foreach (['severity', 'status', 'incident_type', 'camera_id'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        $incidents = $query->get();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'total' => $incidents->count(),
            'by_location' => $this->incidentLocationBreakdown($incidents),
            'items' => $this->incidentLocationBreakdown($incidents),
        ];
    }

    public function resolutionTimeReport(string $tenantId, array $data = []): array
    {
        [$from, $to] = $this->period($data, 30);
        $query = SecurityIncident::where('tenant_id', $tenantId)
            ->whereBetween('occurred_at', [$from, $to])
            ->where(function ($inner) {
                $inner->whereNotNull('resolved_at')->orWhereNotNull('closed_at');
            });
        foreach (['severity', 'incident_type', 'camera_id'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        $incidents = $query->with(['camera', 'reporter', 'investigator'])->get();
        $hoursByIncident = $incidents->map(fn (SecurityIncident $incident) => [
            'incident' => $incident,
            'hours' => $incident->occurred_at->diffInMinutes($incident->resolved_at ?? $incident->closed_at) / 60,
        ]);
        $hours = $hoursByIncident->pluck('hours');
        $sorted = $hours->sort()->values();
        $median = $sorted->count() > 0
            ? round((float) ($sorted->count() % 2 === 1 ? $sorted->get(intdiv($sorted->count(), 2)) : (($sorted->get(intdiv($sorted->count(), 2) - 1) + $sorted->get(intdiv($sorted->count(), 2))) / 2)), 2)
            : null;
        $bySeverity = $hoursByIncident->groupBy(fn ($row) => $row['incident']->severity)
            ->map(fn ($group, $severity) => [
                'severity' => $severity,
                'resolved_count' => $group->count(),
                'avg_hours' => round((float) $group->avg('hours'), 2),
                'avg_days' => round((float) $group->avg('hours') / 24, 2),
            ])->values()->all();
        $byType = $hoursByIncident->groupBy(fn ($row) => $row['incident']->incident_type)
            ->map(fn ($group, $type) => [
                'incident_type' => $type,
                'label' => SecurityIncident::TYPES[$type] ?? $type,
                'resolved_count' => $group->count(),
                'avg_hours' => round((float) $group->avg('hours'), 2),
                'avg_days' => round((float) $group->avg('hours') / 24, 2),
            ])->values()->all();

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'resolved_incidents' => $incidents->count(),
                'avg_resolution_hours' => $hours->count() ? round((float) $hours->avg(), 2) : null,
                'avg_resolution_days' => $hours->count() ? round((float) $hours->avg() / 24, 2) : null,
                'median_resolution_hours' => $median,
                'min_resolution_hours' => $hours->count() ? round((float) $hours->min(), 2) : null,
                'max_resolution_hours' => $hours->count() ? round((float) $hours->max(), 2) : null,
                'within_24_hours' => $hours->filter(fn ($h) => $h <= 24)->count(),
                'over_72_hours' => $hours->filter(fn ($h) => $h > 72)->count(),
            ],
            'by_severity' => $bySeverity,
            'by_type' => $byType,
            'incidents' => $incidents->map(fn (SecurityIncident $incident) => $this->incidentRow($incident))->all(),
        ];
    }

    public function openIncidentsList(string $tenantId, array $data = [], int $perPage = 25): array
    {
        [$from, $to] = $this->period($data, 90);
        $query = SecurityIncident::with(['camera', 'reporter', 'investigator'])
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['open', 'under_investigation'])
            ->whereBetween('occurred_at', [$from, $to]);
        foreach (['severity', 'incident_type', 'camera_id'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        if (! empty($data['search'])) {
            $search = $data['search'];
            $query->where(function ($inner) use ($search) {
                $inner->where('incident_code', 'like', '%'.$search.'%')
                    ->orWhere('location', 'like', '%'.$search.'%')
                    ->orWhere('description', 'like', '%'.$search.'%')
                    ->orWhere('involved_person', 'like', '%'.$search.'%');
            });
        }
        $all = (clone $query)->get();
        $paginator = $query->orderByDesc('occurred_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (SecurityIncident $incident) => $this->incidentRow($incident));

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'open_total' => $all->count(),
                'open' => $all->where('status', 'open')->count(),
                'under_investigation' => $all->where('status', 'under_investigation')->count(),
                'critical' => $all->where('severity', 'critical')->count(),
                'high' => $all->where('severity', 'high')->count(),
                'unassigned_investigator' => $all->whereNull('investigator_id')->count(),
            ],
            'items' => $paginator,
            'incidents' => $paginator->items(),
        ];
    }

    public function criticalIncidentsReport(string $tenantId, array $data = [], int $perPage = 25): array
    {
        [$from, $to] = $this->period($data, 90);
        $query = SecurityIncident::with(['camera', 'reporter', 'investigator'])
            ->where('tenant_id', $tenantId)
            ->whereIn('severity', ['critical', 'high'])
            ->whereBetween('occurred_at', [$from, $to]);
        if (! empty($data['severity'])) {
            $query->where('severity', $data['severity']);
        }
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }
        if (! empty($data['incident_type'])) {
            $query->where('incident_type', $data['incident_type']);
        }
        $all = (clone $query)->get();
        $resolved = $all->filter(fn (SecurityIncident $incident) => ($incident->resolved_at ?? $incident->closed_at) !== null);
        $hours = $resolved->map(fn (SecurityIncident $incident) => $incident->occurred_at->diffInMinutes($incident->resolved_at ?? $incident->closed_at) / 60);
        $paginator = $query->orderByRaw("CASE WHEN severity = 'critical' THEN 0 ELSE 1 END")->orderByDesc('occurred_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (SecurityIncident $incident) => $this->incidentRow($incident));

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_critical_incidents' => $all->count(),
                'critical' => $all->where('severity', 'critical')->count(),
                'high' => $all->where('severity', 'high')->count(),
                'open' => $all->whereIn('status', ['open', 'under_investigation'])->count(),
                'resolved' => $all->whereIn('status', ['resolved', 'closed'])->count(),
                'avg_resolution_hours' => $hours->count() ? round((float) $hours->avg(), 2) : null,
                'by_type' => $this->incidentTypeBreakdown($all),
                'by_location' => $this->incidentLocationBreakdown($all),
            ],
            'items' => $paginator,
            'incidents' => $paginator->items(),
        ];
    }

    // ===== Compliance Reports =====

    public function drillCompletionReport(string $tenantId, array $data = []): array
    {
        $year = ! empty($data['year']) ? (int) $data['year'] : (int) now()->year;
        $start = Carbon::create($year, 1, 1)->startOfDay();
        $end = Carbon::create($year, 12, 31)->endOfDay();
        $completed = EmergencyDrill::where('tenant_id', $tenantId)
            ->where('status', 'completed')
            ->where(function ($inner) use ($start, $end) {
                $inner->whereBetween('ended_at', [$start, $end])
                    ->orWhere(function ($fallback) use ($start, $end) {
                        $fallback->whereNull('ended_at')->whereBetween('scheduled_at', [$start, $end]);
                    });
            })
            ->with('evaluation')
            ->orderByDesc('ended_at')
            ->orderByDesc('scheduled_at')
            ->get();
        $counts = [];
        foreach (array_keys(EmergencyDrill::TYPES) as $type) {
            $counts[$type] = $completed->where('drill_type', $type)->count();
        }
        $completedCount = $completed->count();
        $missing = [];
        if ($completedCount < EmergencyDrillService::ANNUAL_REQUIRED_DRILLS) {
            $missing[] = (EmergencyDrillService::ANNUAL_REQUIRED_DRILLS - $completedCount).' more completed drill(s) required';
        }
        if ($counts['fire'] < 1) {
            $missing[] = 'At least one fire drill required';
        }
        if ($counts['evacuation'] < 1) {
            $missing[] = 'At least one evacuation drill required';
        }
        $requirementsMet = $completedCount >= EmergencyDrillService::ANNUAL_REQUIRED_DRILLS && $counts['fire'] >= 1 && $counts['evacuation'] >= 1;
        $certificates = EmergencyDrillCertificate::where('tenant_id', $tenantId)->where('year', $year)->get();

        return [
            'year' => $year,
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'required_completed_drills' => EmergencyDrillService::ANNUAL_REQUIRED_DRILLS,
                'completed_drills' => $completedCount,
                'fire_drills_completed' => $counts['fire'],
                'evacuation_drills_completed' => $counts['evacuation'],
                'has_fire_drill' => $counts['fire'] >= 1,
                'has_evacuation_drill' => $counts['evacuation'] >= 1,
                'requirements_met' => $requirementsMet,
                'compliance_status' => $requirementsMet ? 'compliant' : 'non_compliant',
                'missing_requirements' => $missing,
                'certificates_issued' => $certificates->count(),
                'annual_compliance_certificate_issued' => $certificates->where('certificate_type', 'annual_compliance')->count() > 0,
            ],
            'counts_by_type' => collect(EmergencyDrill::TYPES)->map(fn ($label, $type) => [
                'drill_type' => $type,
                'label' => $label,
                'completed' => $counts[$type],
            ])->values()->all(),
            'completed_drills' => $completed->map(fn (EmergencyDrill $drill) => [
                'id' => $drill->id,
                'drill_code' => $drill->drill_code,
                'drill_type' => $drill->drill_type,
                'drill_type_label' => EmergencyDrill::TYPES[$drill->drill_type] ?? $drill->drill_type,
                'title' => $drill->title,
                'scheduled_at' => $drill->scheduled_at?->toIso8601String(),
                'completed_at' => $drill->ended_at?->toIso8601String(),
                'evacuation_time_seconds' => $drill->evacuation_time_seconds,
                'headcount_accuracy_percent' => $drill->headcount_accuracy_percent,
                'overall_rating' => $drill->evaluation?->overall_rating,
                'protocol_compliance_percent' => $drill->evaluation?->protocol_compliance_percent,
            ])->all(),
        ];
    }

    public function protocolReviewStatus(string $tenantId, array $data = []): array
    {
        $cutoff = now()->subMonths(6)->toDateString();
        $protocols = EmergencyProtocol::where('tenant_id', $tenantId)
            ->with(['emergencyType', 'reviewer'])
            ->get();
        if (! empty($data['status'])) {
            $protocols = $protocols->where('status', $data['status'])->values();
        }
        $rows = $protocols->map(function (EmergencyProtocol $protocol) use ($cutoff) {
            $lastReviewed = $protocol->last_reviewed_date?->toDateString();
            $isOverdue = $lastReviewed === null || $lastReviewed < $cutoff;
            $daysSince = $protocol->last_reviewed_date ? (int) $protocol->last_reviewed_date->diffInDays(now()) : null;

            return [
                'id' => $protocol->id,
                'protocol_code' => $protocol->protocol_code,
                'name' => $protocol->name,
                'emergency_type_name' => $protocol->emergencyType?->name,
                'status' => $protocol->status,
                'version' => $protocol->version,
                'last_reviewed_date' => $lastReviewed,
                'reviewed_by_name' => $this->emergencyDisplayName($protocol->reviewer),
                'days_since_review' => $daysSince,
                'is_overdue' => $isOverdue,
                'never_reviewed' => $lastReviewed === null,
                'review_status' => $lastReviewed === null ? 'never_reviewed' : ($isOverdue ? 'overdue' : 'up_to_date'),
                'published_at' => $protocol->published_at?->toIso8601String(),
            ];
        })->sortByDesc(fn ($row) => $row['is_overdue'] ? 1 : 0)->values();
        $total = $rows->count();
        $upToDate = $rows->where('is_overdue', false)->count();
        $overdue = $rows->where('is_overdue', true)->count();

        return [
            'generated_at' => now()->toIso8601String(),
            'review_interval_months' => 6,
            'cutoff_date' => $cutoff,
            'summary' => [
                'total_protocols' => $total,
                'reviewed_within_6_months' => $upToDate,
                'overdue' => $overdue,
                'never_reviewed' => $rows->where('never_reviewed', true)->count(),
                'published' => $rows->where('status', 'published')->count(),
                'draft' => $rows->where('status', 'draft')->count(),
                'archived' => $rows->where('status', 'archived')->count(),
                'compliance_percent' => $total > 0 ? round(($upToDate / $total) * 100, 2) : 100.0,
            ],
            'protocols' => $rows->all(),
            'items' => $rows->all(),
        ];
    }

    public function contactUpdateStatus(string $tenantId, array $data = []): array
    {
        $cutoff = now()->subMonths(6)->toDateString();
        $contacts = EmergencyContactEntry::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get();
        if (! empty($data['category'])) {
            $contacts = $contacts->where('category', $data['category'])->values();
        }
        $rows = $contacts->map(function (EmergencyContactEntry $contact) use ($cutoff) {
            $lastUpdated = $contact->last_updated_date?->toDateString();
            $isOverdue = $lastUpdated === null || $lastUpdated < $cutoff;
            $daysSince = $contact->last_updated_date ? (int) $contact->last_updated_date->diffInDays(now()) : null;

            return [
                'id' => $contact->id,
                'category' => $contact->category,
                'category_label' => EmergencyContactEntry::CATEGORIES[$contact->category] ?? $contact->category,
                'contact_type' => $contact->contact_type,
                'contact_type_label' => EmergencyContactEntry::CONTACT_TYPES[$contact->contact_type] ?? $contact->contact_type,
                'name' => $contact->name,
                'primary_phone' => $contact->primary_phone,
                'last_updated_date' => $lastUpdated,
                'days_since_update' => $daysSince,
                'is_overdue' => $isOverdue,
                'never_updated' => $lastUpdated === null,
                'update_status' => $lastUpdated === null ? 'never_updated' : ($isOverdue ? 'overdue' : 'up_to_date'),
                'last_reminder_sent_at' => $contact->last_reminder_sent_at?->toIso8601String(),
            ];
        })->sortByDesc(fn ($row) => $row['is_overdue'] ? 1 : 0)->values();
        $total = $rows->count();
        $upToDate = $rows->where('is_overdue', false)->count();
        $overdue = $rows->where('is_overdue', true)->count();
        $lastReminder = $contacts->filter(fn (EmergencyContactEntry $contact) => $contact->last_reminder_sent_at !== null)
            ->sortByDesc('last_reminder_sent_at')
            ->first()?->last_reminder_sent_at;

        return [
            'generated_at' => now()->toIso8601String(),
            'reminder_interval_months' => 6,
            'cutoff_date' => $cutoff,
            'summary' => [
                'total_active_contacts' => $total,
                'up_to_date' => $upToDate,
                'overdue' => $overdue,
                'never_updated' => $rows->where('never_updated', true)->count(),
                'compliance_percent' => $total > 0 ? round(($upToDate / $total) * 100, 2) : 100.0,
                'last_reminder_sent_at' => $lastReminder?->toIso8601String(),
            ],
            'contacts' => $rows->all(),
            'overdue_contacts' => $rows->where('is_overdue', true)->values()->all(),
        ];
    }

    public function cctvCoverageReport(string $tenantId, array $data = []): array
    {
        $cameras = CctvCamera::with(['floorMap'])->where('tenant_id', $tenantId)->orderBy('name')->get();
        $blindSpots = CctvBlindSpot::where('tenant_id', $tenantId)->get();
        $floorMaps = CctvFloorMap::where('tenant_id', $tenantId)->get();
        $covered = $cameras->filter(fn (CctvCamera $camera) => trim((string) $camera->coverage_area) !== '');
        $mapped = $cameras->whereNotNull('floor_map_id');
        $withCoordinates = $cameras->filter(fn (CctvCamera $camera) => $camera->map_x !== null && $camera->map_y !== null);
        $byLocation = collect(CctvCamera::LOCATION_TYPES)->map(fn ($label, $type) => [
            'location_type' => $type,
            'label' => $label,
            'camera_count' => $cameras->where('location_type', $type)->count(),
            'online_count' => $cameras->where('location_type', $type)->where('status', 'online')->count(),
            'covered_count' => $covered->where('location_type', $type)->count(),
        ])->values()->all();
        $total = $cameras->count();

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_cameras' => $total,
                'active_cameras' => $cameras->where('is_active', true)->count(),
                'online_cameras' => $cameras->where('status', 'online')->count(),
                'offline_cameras' => $cameras->where('status', 'offline')->count(),
                'cameras_with_coverage_area' => $covered->count(),
                'cameras_with_floor_map' => $mapped->count(),
                'cameras_with_coordinates' => $withCoordinates->count(),
                'cameras_with_class_section' => $cameras->filter(fn (CctvCamera $camera) => $camera->school_class_id || $camera->school_section_id)->count(),
                'wireless_cameras' => $cameras->where('is_wireless', true)->count(),
                'coverage_percent' => $total > 0 ? round(($covered->count() / $total) * 100, 2) : 0.0,
                'mapping_percent' => $total > 0 ? round(($mapped->count() / $total) * 100, 2) : 0.0,
                'floor_maps_total' => $floorMaps->count(),
                'blind_spots_total' => $blindSpots->count(),
                'blind_spots_open' => $blindSpots->where('status', 'open')->count(),
                'blind_spots_monitored' => $blindSpots->where('status', 'monitored')->count(),
                'blind_spots_resolved' => $blindSpots->where('status', 'resolved')->count(),
            ],
            'by_location_type' => $byLocation,
            'cameras' => $cameras->map(fn (CctvCamera $camera) => [
                'id' => $camera->id,
                'camera_code' => $camera->camera_code,
                'name' => $camera->name,
                'location_type' => $camera->location_type,
                'location_type_label' => CctvCamera::LOCATION_TYPES[$camera->location_type] ?? $camera->location_type,
                'location_details' => $camera->location_details,
                'coverage_area' => $camera->coverage_area,
                'has_coverage_area' => trim((string) $camera->coverage_area) !== '',
                'floor_map_id' => $camera->floor_map_id,
                'floor_map_name' => $camera->floorMap?->name,
                'has_coordinates' => $camera->map_x !== null && $camera->map_y !== null,
                'status' => $camera->status,
                'is_active' => (bool) $camera->is_active,
            ])->all(),
            'open_blind_spots' => $blindSpots->where('status', 'open')->values()->map(fn (CctvBlindSpot $spot) => [
                'id' => $spot->id,
                'label' => $spot->label,
                'description' => $spot->description,
                'floor_map_id' => $spot->floor_map_id,
                'camera_id' => $spot->camera_id,
                'created_at' => $spot->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    public function securityAuditChecklist(string $tenantId): array
    {
        $checks = [];
        $add = function (string $category, string $key, string $label, string $status, string $details) use (&$checks) {
            $checks[] = [
                'category' => $category,
                'key' => $key,
                'label' => $label,
                'status' => $status,
                'details' => $details,
            ];
        };

        // Access Control
        $gateSettings = SecurityGateSetting::where('tenant_id', $tenantId)->exists();
        $add('access_control', 'gate_settings_configured', 'Gate security settings configured', $gateSettings ? 'pass' : 'fail', $gateSettings ? 'Security gate settings row exists.' : 'No security gate settings have been saved yet.');
        $gates = SecurityGate::where('tenant_id', $tenantId)->get();
        $activeGates = $gates->where('status', 'active')->count();
        $add('access_control', 'active_gates', 'At least one active security gate configured', $activeGates > 0 ? 'pass' : 'fail', $activeGates.' active of '.$gates->count().' gate(s).');
        $staffLocations = SecurityStaffLocationAssignment::where('tenant_id', $tenantId)->where('is_active', true)->count();
        $add('access_control', 'staff_location_assignments', 'Staff location assignments configured', $staffLocations > 0 ? 'pass' : 'warning', $staffLocations.' active staff location assignment(s).');
        $pendingGatePasses = SecurityGatePass::where('tenant_id', $tenantId)->where('status', SecurityGatePass::STATUS_PENDING)->count();
        $add('access_control', 'pending_gate_passes', 'No excessive pending gate pass approvals', $pendingGatePasses === 0 ? 'pass' : ($pendingGatePasses <= 5 ? 'warning' : 'fail'), $pendingGatePasses.' pending gate pass request(s).');
        $openUnauthorized = SecurityGateLog::where('tenant_id', $tenantId)
            ->where(function ($inner) {
                $inner->where('status', 'unauthorized_exit')->orWhere('exit_type', 'unauthorized');
            })
            ->where('log_date', '>=', now()->subDays(30)->toDateString())
            ->count();
        $add('access_control', 'unauthorized_exits', 'No unauthorized exits in the last 30 days', $openUnauthorized === 0 ? 'pass' : 'warning', $openUnauthorized.' unauthorized exit(s) recorded in the last 30 days.');

        // Visitor Management
        $visitorSettings = VisitorSetting::where('tenant_id', $tenantId)->exists();
        $add('visitor_management', 'visitor_settings_configured', 'Visitor management settings configured', $visitorSettings ? 'pass' : 'warning', $visitorSettings ? 'Visitor settings row exists.' : 'Visitor settings not yet initialized.');
        $activeBlacklists = \App\Models\VisitorBlacklist::where('tenant_id', $tenantId)->where('status', 'active')->count();
        $add('visitor_management', 'visitor_blacklist_monitoring', 'Visitor blacklist monitoring in place', $activeBlacklists > 0 ? 'pass' : 'warning', $activeBlacklists.' active blacklist entry(ies).');
        $overstayVisitors = VisitorVisit::where('tenant_id', $tenantId)->where('status', 'overstay')->whereNull('exit_time')->count();
        $add('visitor_management', 'visitor_overstays', 'No unresolved visitor overstays', $overstayVisitors === 0 ? 'pass' : 'warning', $overstayVisitors.' visitor(s) currently in overstay status.');

        // CCTV
        $cameras = CctvCamera::where('tenant_id', $tenantId)->get();
        $cameraTotal = $cameras->count();
        $cameraOnline = $cameras->where('status', 'online')->count();
        $onlinePercent = $cameraTotal > 0 ? round(($cameraOnline / $cameraTotal) * 100, 2) : 0;
        $cameraStatus = $cameraTotal === 0 ? 'fail' : ($onlinePercent >= 80 ? 'pass' : 'warning');
        $add('cctv', 'cameras_online', 'CCTV camera availability', $cameraStatus, $cameraOnline.' online of '.$cameraTotal.' camera(s) ('.$onlinePercent.'%).');
        $floorMaps = CctvFloorMap::where('tenant_id', $tenantId)->count();
        $add('cctv', 'floor_maps', 'CCTV floor maps available', $floorMaps > 0 ? 'pass' : 'warning', $floorMaps.' floor map(s) configured.');
        $openBlindSpots = CctvBlindSpot::where('tenant_id', $tenantId)->where('status', 'open')->count();
        $add('cctv', 'blind_spots', 'No open CCTV blind spots', $openBlindSpots === 0 ? 'pass' : 'warning', $openBlindSpots.' open blind spot(s).');
        $recentHealthChecks = CctvHealthCheck::where('tenant_id', $tenantId)->where('checked_at', '>=', now()->subDays(7))->count();
        $add('cctv', 'health_checks', 'Camera health checks performed in last 7 days', $recentHealthChecks > 0 ? 'pass' : ($cameraTotal > 0 ? 'warning' : 'fail'), $recentHealthChecks.' health check(s) in the last 7 days.');

        // Incident Management
        $openIncidents = SecurityIncident::where('tenant_id', $tenantId)->whereIn('status', ['open', 'under_investigation'])->get();
        $criticalOpen = $openIncidents->whereIn('severity', ['critical', 'high'])->count();
        $add('incident_management', 'critical_open_incidents', 'No critical or high severity incidents left open', $criticalOpen === 0 ? 'pass' : ($criticalOpen <= 2 ? 'warning' : 'fail'), $criticalOpen.' critical/high incident(s) open or under investigation.');
        $unassigned = $openIncidents->whereNull('investigator_id')->count();
        $add('incident_management', 'investigators_assigned', 'All open incidents have an assigned investigator', $unassigned === 0 ? 'pass' : 'warning', $unassigned.' open incident(s) without an investigator.');
        $resolvedNoReport = SecurityIncident::where('tenant_id', $tenantId)->whereNotNull('resolved_at')->whereNull('final_report_generated_at')->count();
        $add('incident_management', 'final_reports', 'Final reports generated for resolved incidents', $resolvedNoReport === 0 ? 'pass' : 'warning', $resolvedNoReport.' resolved incident(s) without a final report.');

        // Emergency Preparedness
        $emergencyTypes = EmergencyType::where('tenant_id', $tenantId)->where('is_active', true)->count();
        $add('emergency_preparedness', 'emergency_types', 'Active emergency types configured', $emergencyTypes > 0 ? 'pass' : 'fail', $emergencyTypes.' active emergency type(s).');
        $publishedProtocols = EmergencyProtocol::where('tenant_id', $tenantId)->where('status', 'published')->count();
        $add('emergency_preparedness', 'published_protocols', 'Published emergency protocols available', $publishedProtocols > 0 ? 'pass' : 'fail', $publishedProtocols.' published protocol(s).');
        $review = $this->protocolReviewStatus($tenantId);
        $overdueProtocols = $review['summary']['overdue'];
        $add('emergency_preparedness', 'protocol_reviews', 'Emergency protocols reviewed within 6 months', $publishedProtocols === 0 ? 'fail' : ($overdueProtocols === 0 ? 'pass' : 'warning'), $overdueProtocols.' protocol(s) overdue for review.');
        $contactReport = $this->contactUpdateStatus($tenantId);
        $contactTotal = $contactReport['summary']['total_active_contacts'];
        $overdueContacts = $contactReport['summary']['overdue'];
        $add('emergency_preparedness', 'contact_updates', 'Emergency contacts updated within 6 months', $contactTotal === 0 ? 'fail' : ($overdueContacts === 0 ? 'pass' : 'warning'), $overdueContacts.' of '.$contactTotal.' active contact(s) overdue for update.');
        $drillReport = $this->drillCompletionReport($tenantId);
        $drillMet = $drillReport['summary']['requirements_met'];
        $add('emergency_preparedness', 'annual_drills', 'Annual drill requirement fulfilled', $drillMet ? 'pass' : 'warning', $drillReport['summary']['completed_drills'].' of '.EmergencyDrillService::ANNUAL_REQUIRED_DRILLS.' required completed drill(s) in '.$drillReport['year'].'.');
        $activeAlerts = EmergencyAlert::where('tenant_id', $tenantId)->where('status', 'active')->count();
        $add('emergency_preparedness', 'active_alerts', 'No active emergency alerts pending all-clear', $activeAlerts === 0 ? 'pass' : 'warning', $activeAlerts.' active emergency alert(s).');

        $total = count($checks);
        $passed = count(array_filter($checks, fn ($check) => $check['status'] === 'pass'));
        $warning = count(array_filter($checks, fn ($check) => $check['status'] === 'warning'));
        $failed = count(array_filter($checks, fn ($check) => $check['status'] === 'fail'));
        $score = $total > 0 ? round((($passed + ($warning * 0.5)) / $total) * 100, 2) : 100.0;
        $categories = [];
        foreach ($checks as $check) {
            $category = $check['category'];
            if (! isset($categories[$category])) {
                $categories[$category] = ['category' => $category, 'total' => 0, 'passed' => 0, 'warning' => 0, 'failed' => 0];
            }
            $categories[$category]['total']++;
            $categories[$category][$check['status'] === 'pass' ? 'passed' : ($check['status'] === 'warning' ? 'warning' : 'failed')]++;
        }

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_checks' => $total,
                'passed' => $passed,
                'warnings' => $warning,
                'failed' => $failed,
                'overall_score' => $score,
                'rating' => $score >= 90 ? 'excellent' : ($score >= 75 ? 'good' : ($score >= 50 ? 'needs_attention' : 'critical')),
            ],
            'categories' => array_values($categories),
            'checklist' => $checks,
            'items' => $checks,
        ];
    }
}
