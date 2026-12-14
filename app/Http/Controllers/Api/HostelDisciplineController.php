<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostelAllocation;
use App\Models\HostelDisciplinaryAction;
use App\Models\HostelRule;
use App\Models\HostelViolation;
use App\Models\HostelWarning;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

#[Group('Hostel Management', description: 'Hostel buildings, rooms, beds, admission, attendance, visitors, discipline, maintenance, and finance.', weight: 90)]
class HostelDisciplineController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    // ── Rules Setup ───────────────────────────────────────────────

    public function indexRules(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $rules = HostelRule::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderBy('rule_name')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $rules,
        ]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'rule_name' => ['required', 'string', 'max:150'],
            'category' => ['required', Rule::in(HostelRule::CATEGORIES)],
            'custom_category' => ['required_if:category,custom', 'nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'default_severity' => ['nullable', Rule::in(HostelRule::SEVERITIES)],
        ]);

        $rule = HostelRule::create($validated + [
            'tenant_id' => $tenant->id,
            'default_severity' => $validated['default_severity'] ?? 'minor',
            'status' => HostelRule::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Hostel rule created.',
            'data' => $rule,
        ], 201);
    }

    public function updateRule(Request $request, HostelRule $rule): JsonResponse
    {
        if ($rule->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'rule_name' => ['sometimes', 'required', 'string', 'max:150'],
            'category' => ['sometimes', 'required', Rule::in(HostelRule::CATEGORIES)],
            'custom_category' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'default_severity' => ['nullable', Rule::in(HostelRule::SEVERITIES)],
            'status' => ['nullable', Rule::in([HostelRule::STATUS_ACTIVE, HostelRule::STATUS_INACTIVE])],
        ]);

        $rule->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Hostel rule updated.',
            'data' => $rule->fresh(),
        ]);
    }

    // ── Violations ────────────────────────────────────────────────

    /**
     * Violation record — admin কে notification,
     * serious/critical হলে parent কেও সাথে সাথে notification।
     */
    public function storeViolation(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'rule_id' => ['nullable', 'uuid'],
            'violation_date' => ['required', 'date'],
            'violation_time' => ['nullable', 'date_format:H:i'],
            'location' => ['nullable', 'string', 'max:150'],
            'description' => ['required', 'string'],
            'witness' => ['nullable', 'string', 'max:150'],
            'evidence_path' => ['nullable', 'string', 'max:255'],
            'severity' => ['nullable', Rule::in(HostelViolation::SEVERITIES)],
        ]);

        $student = \App\Models\Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        $rule = null;

        if ($validated['rule_id'] ?? null) {
            $rule = HostelRule::where('tenant_id', $tenant->id)->where('id', $validated['rule_id'])->firstOrFail();
        }

        $violation = HostelViolation::create($validated + [
            'tenant_id' => $tenant->id,
            'severity' => $validated['severity'] ?? $rule?->default_severity ?? 'minor',
            'recorded_by' => $request->user()->id,
            'student_informed' => true,
            'created_by' => $request->user()->id,
        ]);

        $studentName = $student->name_bn ?? $student->name_en;
        $ruleLabel = $rule ? ($rule->custom_category ?? $rule->rule_name) : $validated['description'];

        // Admin কে Notification (Violation Report হলে)
        $adminIds = User::where('tenant_id', $tenant->id)
            ->where('user_status', 'active')
            ->where(function ($q) {
                $q->where('user_type', 'tenant_admin')
                    ->orWhereHas('roles', fn ($r) => $r->where('slug', 'warden'));
            })
            ->pluck('id')
            ->all();

        if ($adminIds !== []) {
            $this->notifications->trigger($tenant->id, 'hostel.violation.recorded', [
                'student_name' => $studentName,
                'rule' => $ruleLabel,
                'severity' => $violation->severity,
                'date' => $validated['violation_date'],
            ], ['user_ids' => $adminIds]);
        }

        // Serious বা Critical Violation এ সাথে সাথে Parent কে
        if (in_array($violation->severity, ['serious', 'critical'], true)) {
            $this->notifications->trigger($tenant->id, 'hostel.violation.recorded', [
                'student_name' => $studentName,
                'rule' => $ruleLabel,
                'severity' => $violation->severity,
                'date' => $validated['violation_date'],
            ], ['student_ids' => [$student->id]]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Violation recorded. Admin notified.' . (in_array($violation->severity, ['serious', 'critical'], true) ? ' Parent notified (serious/critical).' : ''),
            'data' => $violation->load('rule:id,rule_name,category'),
        ], 201);
    }

    public function indexViolations(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $violations = HostelViolation::where('tenant_id', $tenant->id)
            ->when($request->query('student_id'), fn ($q, $id) => $q->where('student_id', $id))
            ->when($request->query('severity'), fn ($q, $s) => $q->where('severity', $s))
            ->when($request->query('from') && $request->query('to'), fn ($q) => $q->whereBetween('violation_date', [$request->query('from'), $request->query('to')]))
            ->with(['student:id,student_id,name_bn,name_en', 'rule:id,rule_name,category,severity'])
            ->orderByDesc('violation_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $violations,
        ]);
    }

    // ── Warnings (auto escalation) ────────────────────────────────

    /**
     * Warning issue — escalation auto compute:
     * ৩য় Warning → Parent Meeting, ৪র্থ → Suspension, ৫ম → Expulsion।
     */
    public function issueWarning(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'violation_id' => ['nullable', 'uuid'],
            'warning_type' => ['required', Rule::in([HostelWarning::TYPE_VERBAL, HostelWarning::TYPE_WRITTEN, HostelWarning::TYPE_FORMAL, HostelWarning::TYPE_FINAL])],
            'notes' => ['nullable', 'string'],
        ]);

        $student = \App\Models\Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        $warningCount = HostelWarning::where('student_id', $student->id)->count();
        $newCount = $warningCount + 1;

        // Auto escalation
        $escalation = match (true) {
            $newCount >= 5 => 'expulsion',
            $newCount === 4 => 'suspension',
            $newCount === 3 => 'parent_meeting',
            default => null,
        };

        // Warning type auto upgrade (৩য়+ হলে formal, ৫ম final)
        $warningType = $validated['warning_type'];

        if ($newCount >= 5 && $warningType !== HostelWarning::TYPE_FINAL) {
            $warningType = HostelWarning::TYPE_FINAL;
        } elseif ($newCount >= 3 && $newCount < 5 && in_array($warningType, [HostelWarning::TYPE_VERBAL, HostelWarning::TYPE_WRITTEN])) {
            $warningType = HostelWarning::TYPE_FORMAL;
        }

        $warning = HostelWarning::create($validated + [
            'tenant_id' => $tenant->id,
            'warning_type' => $warningType,
            'issued_by' => $request->user()->id,
            'escalation_action' => $escalation,
            'created_by' => $request->user()->id,
        ]);

        // Written+ Warning এ Parent কে Notification
        if (in_array($warningType, [HostelWarning::TYPE_WRITTEN, HostelWarning::TYPE_FORMAL, HostelWarning::TYPE_FINAL])) {
            $this->notifications->trigger($tenant->id, 'hostel.warning.issued', [
                'student_name' => $student->name_bn ?? $student->name_en,
                'warning_type' => $warningType,
                'warning_count' => (string) $newCount,
                'escalation' => $escalation ? match ($escalation) {
                    'parent_meeting' => 'Parent meeting required.',
                    'suspension' => 'Suspension from hostel.',
                    'expulsion' => 'Expulsion from hostel.',
                } : null,
            ], ['student_ids' => [$student->id]]);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Warning issued ({$warningType}). Total warnings: {$newCount}.",
            'escalation' => $escalation,
            'parent_notified' => in_array($warningType, [HostelWarning::TYPE_WRITTEN, HostelWarning::TYPE_FORMAL, HostelWarning::TYPE_FINAL]),
            'data' => $warning,
        ], 201);
    }

    public function indexWarnings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $warnings = HostelWarning::where('tenant_id', $tenant->id)
            ->when($request->query('student_id'), fn ($q, $id) => $q->where('student_id', $id))
            ->with(['student:id,student_id,name_bn,name_en', 'violation:id,rule_id,severity,description'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $warnings,
        ]);
    }

    /** Student acknowledge (digital signature)। */
    public function acknowledgeWarning(Request $request, HostelWarning $warning): JsonResponse
    {
        if ($warning->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($warning->acknowledged) {
            return response()->json([
                'status' => 'error',
                'message' => 'Warning already acknowledged.',
            ], 422);
        }

        $warning->update([
            'acknowledged' => true,
            'acknowledged_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Warning acknowledged by student.',
            'data' => $warning->fresh(),
        ]);
    }

    // ── Disciplinary Actions ──────────────────────────────────────

    /**
     * Action create — privilege restrict / community service /
     * suspension / expulsion। Expulsion হলে allocation end + vacate deadline।
     */
    public function storeAction(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'violation_id' => ['nullable', 'uuid'],
            'action_type' => ['required', Rule::in(HostelDisciplinaryAction::ACTION_TYPES)],
            'restrictions' => ['required_if:action_type,privilege_restrict', 'nullable', 'array'],
            'restrictions.out_pass' => ['nullable', 'boolean'],
            'restrictions.visitor' => ['nullable', 'boolean'],
            'restrictions.common_room' => ['nullable', 'boolean'],
            'days' => ['nullable', 'integer', 'min:1'],
            'reason' => ['required', 'string'],
            'start_date' => ['required', 'date'],
            'end_date' => ['nullable', 'date', 'after:start_date'],
            'committee_notes' => ['nullable', 'string'],
            'vacate_deadline' => ['required_if:action_type,expulsion', 'nullable', 'date', 'after:start_date'],
        ]);

        $student = \App\Models\Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        $action = HostelDisciplinaryAction::create($validated + [
            'tenant_id' => $tenant->id,
            'action_by' => $request->user()->id,
            'status' => HostelDisciplinaryAction::STATUS_ACTIVE,
            'created_by' => $request->user()->id,
        ]);

        // Expulsion হলে allocation end + deposit note
        if ($validated['action_type'] === 'expulsion') {
            $allocation = HostelAllocation::where('student_id', $student->id)
                ->where('status', HostelAllocation::STATUS_ACTIVE)
                ->first();

            if ($allocation) {
                $allocation->update([
                    'status' => HostelAllocation::STATUS_ENDED,
                    'end_date' => $validated['vacate_deadline'],
                    'end_reason' => 'expulsion',
                    'end_note' => 'Hostel expulsion — security deposit partial/no refund per rules.',
                ]);

                // Bed/room free
                $allocation->bed?->update(['status' => \App\Models\HostelBed::STATUS_AVAILABLE, 'assigned_student_id' => null]);

                $room = $allocation->room;

                if ($room) {
                    $occupancy = max((int) $room->current_occupancy - 1, 0);
                    $room->update([
                        'current_occupancy' => $occupancy,
                        'status' => $occupancy === 0 ? \App\Models\HostelRoom::STATUS_AVAILABLE : \App\Models\HostelRoom::STATUS_PARTIALLY_OCCUPIED,
                    ]);
                }
            }
        }

        // Parent কে Notification (serious action)
        if (in_array($validated['action_type'], ['suspension', 'expulsion'])) {
            $this->notifications->trigger($tenant->id, 'hostel.warning.issued', [
                'student_name' => $student->name_bn ?? $student->name_en,
                'warning_type' => $validated['action_type'],
                'warning_count' => '-',
                'escalation' => $validated['action_type'] === 'expulsion'
                    ? 'Hostel থেকে বহিষ্কার — vacate deadline: ' . ($validated['vacate_deadline'] ?? '')
                    : 'Hostel suspension — ' . ($validated['days'] ?? 0) . ' দিন।',
            ], ['student_ids' => [$student->id]]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Disciplinary action recorded.',
            'data' => $action,
        ], 201);
    }

    public function indexActions(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $actions = HostelDisciplinaryAction::where('tenant_id', $tenant->id)
            ->when($request->query('student_id'), fn ($q, $id) => $q->where('student_id', $id))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->with(['student:id,student_id,name_bn,name_en', 'violation:id,severity,description'])
            ->orderByDesc('start_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $actions,
        ]);
    }

    /** Student discipline profile — warning count dashboard। */
    public function studentDisciplineProfile(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
        ]);

        $student = \App\Models\Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        $violations = HostelViolation::where('student_id', $student->id)->orderByDesc('violation_date')->get();
        $warnings = HostelWarning::where('student_id', $student->id)->orderByDesc('created_at')->get();
        $actions = HostelDisciplinaryAction::where('student_id', $student->id)->orderByDesc('start_date')->get();

        // Severity aggregation: ৩ minor = ১ moderate, ২ moderate = ১ serious
        $minorCount = $violations->where('severity', 'minor')->count();
        $moderateCount = $violations->where('severity', 'moderate')->count() + intdiv($minorCount, 3);
        $seriousCount = $violations->whereIn('severity', ['serious', 'critical'])->count() + intdiv($moderateCount, 2);

        return response()->json([
            'status' => 'success',
            'data' => [
                'student' => $student->only(['id', 'student_id', 'name_bn', 'name_en']),
                'warning_count' => $warnings->count(),
                'repeat_offender' => $violations->count() >= 3,
                'severity_counts' => [
                    'raw' => [
                        'minor' => $violations->where('severity', 'minor')->count(),
                        'moderate' => $violations->where('severity', 'moderate')->count(),
                        'serious' => $violations->where('severity', 'serious')->count(),
                        'critical' => $violations->where('severity', 'critical')->count(),
                    ],
                    'escalated' => [
                        'moderate_equivalent' => $moderateCount,
                        'serious_equivalent' => $seriousCount,
                    ],
                ],
                'active_restrictions' => $actions->where('status', 'active')->values(),
                'violations' => $violations,
                'warnings' => $warnings,
                'actions' => $actions,
            ],
        ]);
    }
}
