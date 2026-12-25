<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\EmergencyContactEntry;
use App\Models\EmergencyProtocol;
use App\Models\SecurityGateLog;
use App\Models\SecurityGatePass;
use App\Models\SecurityIncident;
use App\Models\User;
use App\Models\VisitorVisit;
use App\Services\Security\SecurityAnalyticsService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Security analytics & reporting: real-time security overview dashboard (visitors inside, student entry/exit, staff gate attendance, late entries, camera status, active incidents, recent alerts), weekly security summary, monthly incident report, visitor traffic analysis, late entry trend, camera uptime %, daily entry/exit summary, late entry/early departure/unauthorized exit/gate pass usage/visitor traffic reports, incident reports (monthly summary, by type, by location, resolution time, open list, critical), compliance reports (drill completion, protocol review status, contact update status, CCTV coverage) and security audit checklist with pass/warning/fail scoring.', weight: 116)]
class SecurityAnalyticsController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected SecurityAnalyticsService $analytics
    ) {
    }

    protected function canAccessAnalytics(User $user): bool
    {
        if ($this->isSecurityAdmin($user)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'security_manager',
            'security_officer',
            'security_staff',
            'security_guard',
            'gate_staff',
            'school_admin',
            'principal',
            'vice_principal',
        ]);
    }

    protected function validationFailure(ValidationException $e): JsonResponse
    {
        $status = str_contains(strtolower($e->getMessage()), 'permission') ? 403 : 422;

        return $this->securityError($e->getMessage(), $status, ['errors' => $e->errors()]);
    }

    protected function periodRules(bool $withSearch = false, bool $withPerPage = false): array
    {
        $rules = [
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ];

        if ($withSearch) {
            $rules['search'] = ['nullable', 'string', 'max:150'];
        }

        if ($withPerPage) {
            $rules['per_page'] = ['nullable', 'integer', 'min:1', 'max:100'];
        }

        return $rules;
    }

    protected function gateLogFilterRules(): array
    {
        return [
            'person_type' => ['nullable', Rule::in(['student', 'staff'])],
            'gate_id' => ['nullable', 'uuid'],
            'school_class_id' => ['nullable', 'uuid'],
            'school_section_id' => ['nullable', 'uuid'],
        ];
    }

    protected function incidentFilterRules(): array
    {
        return [
            'severity' => ['nullable', Rule::in(SecurityIncident::SEVERITIES)],
            'status' => ['nullable', Rule::in(SecurityIncident::STATUSES)],
            'incident_type' => ['nullable', Rule::in(array_keys(SecurityIncident::TYPES))],
            'camera_id' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<int, string> */
    protected function flatPassTypes(): array
    {
        $keys = [];
        foreach (SecurityGatePass::TYPES as $types) {
            foreach (array_keys($types) as $key) {
                $keys[] = $key;
            }
        }

        return array_values(array_unique($keys));
    }

    // ===== Real-time Dashboard & Security Metrics =====

    public function dashboard(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->analytics->dashboard($request->user()->tenant_id),
        ]);
    }

    public function weeklySummary(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate($this->periodRules());

        try {
            $data = $this->analytics->weeklySummary($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function monthlyIncidentReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(), [
            'month' => ['nullable', 'string', 'max:20'],
        ]));

        try {
            $data = $this->analytics->monthlyIncidentReport($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function visitorTrafficAnalysis(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate($this->periodRules());

        try {
            $data = $this->analytics->visitorTrafficAnalysis($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function lateEntryTrend(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate($this->periodRules());

        try {
            $data = $this->analytics->lateEntryTrend($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function cameraUptime(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate($this->periodRules());

        try {
            $data = $this->analytics->cameraUptime($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Access Control Reports =====

    public function entryExitSummary(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(), [
            'date' => ['nullable', 'date'],
        ]));

        try {
            $data = $this->analytics->entryExitSummary($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function lateEntryReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(true, true), $this->gateLogFilterRules(), [
            'late_level' => ['nullable', Rule::in(SecurityGateLog::LATE_LEVELS)],
        ]));
        $perPage = (int) ($validated['per_page'] ?? 50);
        unset($validated['per_page']);

        try {
            $data = $this->analytics->lateEntryReport($request->user()->tenant_id, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function earlyDepartureReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(false, true), $this->gateLogFilterRules()));
        $perPage = (int) ($validated['per_page'] ?? 50);
        unset($validated['per_page']);

        try {
            $data = $this->analytics->earlyDepartureReport($request->user()->tenant_id, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function gatePassUsageReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(), [
            'status' => ['nullable', Rule::in(SecurityGatePass::STATUSES)],
            'pass_type' => ['nullable', Rule::in($this->flatPassTypes())],
            'holder_type' => ['nullable', Rule::in(SecurityGatePass::HOLDER_TYPES)],
        ]));

        try {
            $data = $this->analytics->gatePassUsageReport($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function unauthorizedExitReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(false, true), $this->gateLogFilterRules()));
        $perPage = (int) ($validated['per_page'] ?? 50);
        unset($validated['per_page']);

        try {
            $data = $this->analytics->unauthorizedExitReport($request->user()->tenant_id, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function visitorTrafficReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(true, true), [
            'purpose' => ['nullable', Rule::in(array_keys(VisitorVisit::PURPOSES))],
            'status' => ['nullable', Rule::in(VisitorVisit::STATUSES)],
            'host_type' => ['nullable', 'string', 'max:50'],
            'relation' => ['nullable', Rule::in(array_keys(VisitorVisit::RELATIONS))],
            'entry_gate_id' => ['nullable', 'uuid'],
        ]));
        $perPage = (int) ($validated['per_page'] ?? 50);
        unset($validated['per_page']);

        try {
            $data = $this->analytics->visitorTrafficReport($request->user()->tenant_id, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Incident Reports =====

    public function monthlyIncidentSummary(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(), [
            'month' => ['nullable', 'string', 'max:20'],
        ]));

        try {
            $data = $this->analytics->monthlyIncidentSummary($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function incidentsByType(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(), $this->incidentFilterRules()));

        try {
            $data = $this->analytics->incidentsByType($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function incidentsByLocation(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(), $this->incidentFilterRules()));

        try {
            $data = $this->analytics->incidentsByLocation($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function resolutionTimeReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate($this->periodRules());

        try {
            $data = $this->analytics->resolutionTimeReport($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function openIncidentsList(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(true, true), [
            'severity' => ['nullable', Rule::in(SecurityIncident::SEVERITIES)],
            'incident_type' => ['nullable', Rule::in(array_keys(SecurityIncident::TYPES))],
            'camera_id' => ['nullable', 'uuid'],
        ]));
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        try {
            $data = $this->analytics->openIncidentsList($request->user()->tenant_id, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function criticalIncidentsReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate(array_merge($this->periodRules(false, true), [
            'severity' => ['nullable', Rule::in(['critical', 'high'])],
            'status' => ['nullable', Rule::in(SecurityIncident::STATUSES)],
            'incident_type' => ['nullable', Rule::in(array_keys(SecurityIncident::TYPES))],
        ]));
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        try {
            $data = $this->analytics->criticalIncidentsReport($request->user()->tenant_id, $validated, $perPage);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Compliance Reports =====

    public function drillCompletionReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate([
            'year' => ['nullable', 'integer', 'min:2000', 'max:2100'],
        ]);

        try {
            $data = $this->analytics->drillCompletionReport($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function protocolReviewStatus(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EmergencyProtocol::STATUSES)],
        ]);

        try {
            $data = $this->analytics->protocolReviewStatus($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function contactUpdateStatus(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(array_keys(EmergencyContactEntry::CATEGORIES))],
        ]);

        try {
            $data = $this->analytics->contactUpdateStatus($request->user()->tenant_id, $validated);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function cctvCoverageReport(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        try {
            $data = $this->analytics->cctvCoverageReport($request->user()->tenant_id);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function securityAuditChecklist(Request $request): JsonResponse
    {
        if (! $this->canAccessAnalytics($request->user())) {
            return $this->securityError('You are not allowed to view security analytics.', 403);
        }

        try {
            $data = $this->analytics->securityAuditChecklist($request->user()->tenant_id);
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }
}
