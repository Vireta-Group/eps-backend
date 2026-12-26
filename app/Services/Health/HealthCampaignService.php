<?php

namespace App\Services\Health;

use App\Models\Employee;
use App\Models\HealthCampaign;
use App\Models\HealthCampaignApproval;
use App\Models\HealthCampaignChecklistItem;
use App\Models\HealthCampaignConsent;
use App\Models\HealthCampaignParticipant;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Health\Concerns\HealthCampaignHelpers;
use App\Services\Notifications\NotificationDispatchService;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class HealthCampaignService
{
    use HealthCampaignHelpers;

    public function __construct(
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(string $tenantId): array
    {
        $checklist = [];
        $index = 1;
        foreach (HealthCampaign::CHECKLIST_TEMPLATE as $key => $label) {
            $checklist[] = ['item_key' => $key, 'label' => $label, 'sort_order' => $index++];
        }

        return [
            'campaign_types' => HealthCampaign::CAMPAIGN_TYPES,
            'organizer_types' => HealthCampaign::ORGANIZER_TYPES,
            'target_groups' => HealthCampaign::TARGET_GROUPS,
            'campaign_statuses' => HealthCampaign::STATUSES,
            'checklist_template' => $checklist,
            'participant_types' => HealthCampaignParticipant::TYPES,
            'consent_statuses' => HealthCampaignParticipant::CONSENT_STATUSES,
            'participation_statuses' => HealthCampaignParticipant::PARTICIPATION_STATUSES,
            'check_in_methods' => HealthCampaignParticipant::CHECK_IN_METHODS,
            'consent_methods' => HealthCampaignConsent::METHODS,
            'service_types' => \App\Models\HealthCampaignResult::SERVICE_TYPES,
            'findings_statuses' => \App\Models\HealthCampaignResult::FINDINGS_STATUSES,
            'action_required' => \App\Models\HealthCampaignResult::ACTION_REQUIRED,
            'followup_types' => \App\Models\HealthCampaignFollowup::FOLLOWUP_TYPES,
            'followup_priorities' => \App\Models\HealthCampaignFollowup::PRIORITIES,
            'followup_statuses' => \App\Models\HealthCampaignFollowup::STATUSES,
            'followup_trigger_reasons' => \App\Models\HealthCampaignFollowup::TRIGGER_REASONS,
            'parent_response_statuses' => \App\Models\HealthCampaignParentCommunication::RESPONSE_STATUSES,
        ];
    }

    // ===== Campaign Plans =====

    public function listCampaigns(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = HealthCampaign::where('tenant_id', $tenantId)
            ->withCount([
                'participants',
                'results',
                'followups',
                'participants as excluded_participants_count' => fn ($q) => $q->where('participation_status', 'excluded'),
                'checklistItems as completed_checklist_items_count' => fn ($q) => $q->where('is_completed', true),
            ]);
        foreach (['status', 'campaign_type', 'organizer_type', 'target_group'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('campaign_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('campaign_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['upcoming']) && filter_var($filters['upcoming'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereDate('campaign_date', '>=', now()->toDateString())
                ->whereIn('status', ['approved', 'ongoing']);
            $query->orderBy('campaign_date')->orderBy('start_time');
        } else {
            $query->orderByDesc('campaign_date')->orderByDesc('created_at');
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('name', 'ilike', '%'.$search.'%')
                    ->orWhere('campaign_code', 'ilike', '%'.$search.'%')
                    ->orWhere('venue', 'ilike', '%'.$search.'%')
                    ->orWhere('organizer_name', 'ilike', '%'.$search.'%')
                    ->orWhere('doctor_name', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(function (HealthCampaign $campaign) {
            $payload = $this->campaignPayload($campaign);
            $payload['participants_count'] = (int) ($campaign->participants_count ?? 0);
            $payload['excluded_participants_count'] = (int) ($campaign->excluded_participants_count ?? 0);
            $payload['results_count'] = (int) ($campaign->results_count ?? 0);
            $payload['followups_count'] = (int) ($campaign->followups_count ?? 0);
            $payload['checklist_total'] = count(HealthCampaign::CHECKLIST_TEMPLATE);
            $payload['checklist_completed'] = (int) ($campaign->completed_checklist_items_count ?? 0);

            return $payload;
        });

        return $paginator;
    }

    public function createCampaign(string $tenantId, array $data, User $actor): array
    {
        $type = $data['campaign_type'] ?? null;
        if (! array_key_exists((string) $type, HealthCampaign::CAMPAIGN_TYPES)) {
            $this->fail('campaign_type', 'Invalid campaign type selected.');
        }
        $organizer = $data['organizer_type'] ?? 'school';
        if (! array_key_exists((string) $organizer, HealthCampaign::ORGANIZER_TYPES)) {
            $this->fail('organizer_type', 'Invalid organizer type selected.');
        }
        $target = $data['target_group'] ?? 'all_students';
        if (! array_key_exists((string) $target, HealthCampaign::TARGET_GROUPS)) {
            $this->fail('target_group', 'Invalid target group selected.');
        }
        $this->assertCampaignGender($data['target_gender'] ?? null);

        $campaign = HealthCampaign::create([
            'tenant_id' => $tenantId,
            'campaign_code' => $this->nextNumber(HealthCampaign::class, $tenantId, 'campaign_code', 'HC-'),
            'name' => $data['name'],
            'campaign_type' => $type,
            'description' => $data['description'] ?? null,
            'organizer_type' => $organizer,
            'organizer_name' => $data['organizer_name'] ?? null,
            'campaign_date' => Carbon::parse($data['campaign_date'])->toDateString(),
            'start_time' => isset($data['start_time']) ? $this->normalizeHealthTime($data['start_time']) : null,
            'end_time' => isset($data['end_time']) ? $this->normalizeHealthTime($data['end_time']) : null,
            'venue' => $data['venue'] ?? null,
            'target_group' => $target,
            'target_class_ids' => array_values((array) ($data['target_class_ids'] ?? [])),
            'target_gender' => $data['target_gender'] ?? null,
            'target_criteria' => $data['target_criteria'] ?? null,
            'expected_participants' => $data['expected_participants'] ?? null,
            'doctor_name' => $data['doctor_name'] ?? null,
            'doctor_qualification' => $data['doctor_qualification'] ?? null,
            'health_worker_name' => $data['health_worker_name'] ?? null,
            'service_organization' => $data['service_organization'] ?? null,
            'required_equipment' => array_values((array) ($data['required_equipment'] ?? [])),
            'required_medicines' => array_values((array) ($data['required_medicines'] ?? [])),
            'consent_required' => (bool) ($data['consent_required'] ?? false),
            'budget_estimate' => $data['budget_estimate'] ?? null,
            'risks' => $data['risks'] ?? null,
            'benefits' => $data['benefits'] ?? null,
            'consent_description' => $data['consent_description'] ?? null,
            'status' => 'draft',
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->ensureChecklist($campaign);

        return $this->showCampaign($tenantId, $campaign->id);
    }

    public function showCampaign(string $tenantId, string $id): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        $items = $this->ensureChecklist($campaign);

        $approvalHistory = HealthCampaignApproval::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->orderBy('acted_at')
            ->get()
            ->map(fn (HealthCampaignApproval $approval) => $this->approvalPayload($approval))
            ->values()
            ->all();

        $payload = $this->campaignPayload($campaign);
        $payload['checklist_total'] = $items->count();
        $payload['checklist_completed'] = $items->where('is_completed', true)->count();
        $payload['checklist'] = $items->map(fn (HealthCampaignChecklistItem $item) => $this->checklistItemPayload($item))->values()->all();
        $payload['approval_history'] = $approvalHistory;
        $payload['stats'] = $this->campaignStats($campaign);

        return $payload;
    }

    public function updateCampaign(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        if (! in_array($campaign->status, ['draft', 'rejected'], true)) {
            $this->fail('status', 'Only draft or rejected campaigns can be edited.');
        }
        if (array_key_exists('campaign_type', $data)) {
            if (! array_key_exists((string) $data['campaign_type'], HealthCampaign::CAMPAIGN_TYPES)) {
                $this->fail('campaign_type', 'Invalid campaign type selected.');
            }
            $campaign->campaign_type = $data['campaign_type'];
        }
        if (array_key_exists('organizer_type', $data)) {
            if (! array_key_exists((string) $data['organizer_type'], HealthCampaign::ORGANIZER_TYPES)) {
                $this->fail('organizer_type', 'Invalid organizer type selected.');
            }
            $campaign->organizer_type = $data['organizer_type'];
        }
        if (array_key_exists('target_group', $data)) {
            if (! array_key_exists((string) $data['target_group'], HealthCampaign::TARGET_GROUPS)) {
                $this->fail('target_group', 'Invalid target group selected.');
            }
            $campaign->target_group = $data['target_group'];
        }
        if (array_key_exists('target_gender', $data)) {
            $this->assertCampaignGender($data['target_gender']);
            $campaign->target_gender = $data['target_gender'];
        }
        $fields = [
            'name', 'description', 'organizer_name', 'venue', 'target_criteria', 'expected_participants',
            'doctor_name', 'doctor_qualification', 'health_worker_name', 'service_organization',
            'budget_estimate', 'risks', 'benefits', 'consent_description', 'notes',
        ];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $campaign->{$field} = $data[$field];
            }
        }
        if (array_key_exists('campaign_date', $data) && $data['campaign_date']) {
            $campaign->campaign_date = Carbon::parse($data['campaign_date'])->toDateString();
        }
        if (array_key_exists('start_time', $data)) {
            $campaign->start_time = $this->normalizeHealthTime($data['start_time']);
        }
        if (array_key_exists('end_time', $data)) {
            $campaign->end_time = $this->normalizeHealthTime($data['end_time']);
        }
        if (array_key_exists('target_class_ids', $data)) {
            $campaign->target_class_ids = array_values((array) ($data['target_class_ids'] ?? []));
        }
        if (array_key_exists('required_equipment', $data)) {
            $campaign->required_equipment = array_values((array) ($data['required_equipment'] ?? []));
        }
        if (array_key_exists('required_medicines', $data)) {
            $campaign->required_medicines = array_values((array) ($data['required_medicines'] ?? []));
        }
        if (array_key_exists('consent_required', $data)) {
            $campaign->consent_required = (bool) $data['consent_required'];
        }
        if ($campaign->status === 'rejected') {
            $campaign->status = 'draft';
            $campaign->rejected_at = null;
            $campaign->rejected_by = null;
            $campaign->rejection_reason = null;
        }
        $campaign->updated_by = $actor->id;
        $campaign->save();

        return $this->showCampaign($tenantId, $campaign->id);
    }

    public function deleteCampaign(string $tenantId, string $id): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        if (! in_array($campaign->status, ['draft', 'pending_approval', 'rejected', 'cancelled'], true)) {
            $this->fail('status', 'Only draft, pending, rejected or cancelled campaigns can be deleted.');
        }
        $campaign->delete();

        return ['deleted' => true, 'id' => $id];
    }

    // ===== Approval Workflow =====

    public function submitCampaign(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        if (! in_array($campaign->status, ['draft', 'rejected'], true)) {
            $this->fail('status', 'Only draft or rejected campaigns can be submitted for approval.');
        }
        $campaign->status = 'pending_approval';
        $campaign->submitted_at = now();
        $campaign->submitted_by = $actor->id;
        $campaign->rejected_at = null;
        $campaign->rejected_by = null;
        $campaign->rejection_reason = null;
        $campaign->updated_by = $actor->id;
        $campaign->save();

        $this->recordApproval($campaign, 'submitted', $actor, $data['comments'] ?? 'Campaign proposal submitted for principal approval.');

        $approverIds = $this->usersForRoles($tenantId, ['principal', 'vice_principal', 'school_admin']);
        $variables = $this->campaignNotificationVariables($campaign, [
            'action' => 'Submitted',
            'message' => 'A health campaign proposal is awaiting principal approval.',
            'submitted_by' => $actor->name_en ?: ($actor->name_bn ?: $actor->email),
        ]);
        $notification = $this->notifyHealthUsers($tenantId, 'health.campaign.approval', $variables, $approverIds);

        $payload = $this->showCampaign($tenantId, $campaign->id);
        $payload['approval_notification'] = $notification;

        return $payload;
    }

    public function approveCampaign(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        if ($campaign->status !== 'pending_approval') {
            $this->fail('status', 'Only campaigns pending approval can be approved.');
        }
        $campaign->status = 'approved';
        $campaign->approved_at = now();
        $campaign->approved_by = $actor->id;
        $campaign->updated_by = $actor->id;
        $campaign->save();

        $this->recordApproval($campaign, 'approved', $actor, $data['comments'] ?? 'Campaign approved. Planning may start.');
        $notification = $this->notifyCampaignDecision($campaign, $actor, 'Approved', 'Health campaign approved. Planning can start.');

        $payload = $this->showCampaign($tenantId, $campaign->id);
        $payload['approval_notification'] = $notification;

        return $payload;
    }

    public function rejectCampaign(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        if ($campaign->status !== 'pending_approval') {
            $this->fail('status', 'Only campaigns pending approval can be rejected.');
        }
        $reason = trim((string) ($data['reason'] ?? $data['rejection_reason'] ?? ''));
        if ($reason === '') {
            $this->fail('reason', 'Rejection reason is required.');
        }
        $campaign->status = 'rejected';
        $campaign->rejected_at = now();
        $campaign->rejected_by = $actor->id;
        $campaign->rejection_reason = $reason;
        $campaign->updated_by = $actor->id;
        $campaign->save();

        $this->recordApproval($campaign, 'rejected', $actor, $reason);
        $notification = $this->notifyCampaignDecision($campaign, $actor, 'Rejected', 'Health campaign proposal was rejected: '.$reason);

        $payload = $this->showCampaign($tenantId, $campaign->id);
        $payload['approval_notification'] = $notification;

        return $payload;
    }

    public function approvalHistory(string $tenantId, string $id): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        $history = HealthCampaignApproval::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->orderBy('acted_at')
            ->get()
            ->map(fn (HealthCampaignApproval $approval) => $this->approvalPayload($approval))
            ->values()
            ->all();

        return [
            'campaign_id' => $campaign->id,
            'status' => $campaign->status,
            'status_label' => HealthCampaign::STATUSES[$campaign->status] ?? $campaign->status,
            'history' => $history,
        ];
    }

    // ===== Preparation Checklist =====

    public function checklistIndex(string $tenantId, string $id): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        $items = $this->ensureChecklist($campaign);
        $mapped = $items->map(fn (HealthCampaignChecklistItem $item) => $this->checklistItemPayload($item))->values()->all();

        return [
            'campaign_id' => $campaign->id,
            'campaign_name' => $campaign->name,
            'status' => $campaign->status,
            'total' => count($mapped),
            'completed' => $items->where('is_completed', true)->count(),
            'items' => $mapped,
        ];
    }

    public function checklistUpdate(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        if (! in_array($campaign->status, ['approved', 'ongoing'], true)) {
            $this->fail('status', 'Campaign must be approved before the preparation checklist can be updated.');
        }
        $this->ensureChecklist($campaign);
        foreach ((array) ($data['items'] ?? []) as $entry) {
            $key = $entry['item_key'] ?? null;
            if (! $key || ! array_key_exists($key, HealthCampaign::CHECKLIST_TEMPLATE)) {
                $this->fail('items', 'Invalid checklist item selected.');
            }
            $item = HealthCampaignChecklistItem::where('tenant_id', $tenantId)
                ->where('campaign_id', $campaign->id)
                ->where('item_key', $key)
                ->first();
            if (! $item) {
                $item = new HealthCampaignChecklistItem([
                    'tenant_id' => $tenantId,
                    'campaign_id' => $campaign->id,
                    'item_key' => $key,
                    'label' => HealthCampaign::CHECKLIST_TEMPLATE[$key],
                    'sort_order' => array_search($key, array_keys(HealthCampaign::CHECKLIST_TEMPLATE), true) + 1,
                ]);
            }
            if (array_key_exists('label', $entry) && $entry['label']) {
                $item->label = $entry['label'];
            }
            if (array_key_exists('notes', $entry)) {
                $item->notes = $entry['notes'];
            }
            if (array_key_exists('is_completed', $entry)) {
                $completed = (bool) $entry['is_completed'];
                $wasCompleted = (bool) $item->is_completed;
                $item->is_completed = $completed;
                if ($completed && ! $wasCompleted) {
                    $item->completed_by = $actor->id;
                    $item->completed_at = now();
                } elseif (! $completed) {
                    $item->completed_by = null;
                    $item->completed_at = null;
                }
            }
            $item->save();
        }

        return $this->checklistIndex($tenantId, $campaign->id);
    }

    // ===== Campaign Announcement & Reminders =====

    public function announceCampaign(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $id);
        if (! in_array($campaign->status, ['approved', 'ongoing'], true)) {
            $this->fail('status', 'Only approved or ongoing campaigns can be announced.');
        }
        $participants = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->where('participation_status', '!=', 'excluded')
            ->orderBy('participant_name')
            ->get();
        if ($participants->isEmpty()) {
            $this->fail('participants', 'Generate the participant list before announcing the campaign.');
        }

        $parentQueued = 0;
        $studentQueued = 0;
        $parentNoticed = 0;
        $studentInformed = 0;
        foreach ($participants as $participant) {
            $variables = $this->campaignParticipantVariables($participant, $campaign, [
                'message' => $campaign->consent_required
                    ? 'Please complete the parent consent form for this health campaign.'
                    : 'Your child is invited to participate in this school health campaign.',
                'campaign_description' => (string) ($campaign->description ?? ''),
                'consent_description' => (string) ($campaign->consent_description ?? ''),
                'risks' => (string) ($campaign->risks ?? ''),
                'benefits' => (string) ($campaign->benefits ?? ''),
            ]);
            $parentResult = $this->notifyCampaignParent($participant, $campaign, 'health.campaign.parent_notice', $variables, ['sms']);
            $parentQueued += (int) ($parentResult['queued'] ?? 0);
            if (((int) ($parentResult['queued'] ?? 0)) > 0) {
                $parentNoticed++;
                $participant->parent_notified_at = now();
                $participant->notification_result = $parentResult;
                $participant->save();
            }

            $studentResult = $this->notifyCampaignStudentUsers($participant, 'health.campaign.student_info', $variables + [
                'message' => 'You are invited to the school health campaign '.$campaign->name.' on '.($campaign->campaign_date?->format('d M Y') ?? '').' at '.($campaign->venue ?? 'school').'.',
            ]);
            $studentQueued += (int) ($studentResult['queued'] ?? 0);
            if (((int) ($studentResult['queued'] ?? 0)) > 0) {
                $studentInformed++;
            }
        }

        $staffResult = $this->notifyHealthUsers(
            $tenantId,
            'health.campaign.staff_assignment',
            $this->campaignNotificationVariables($campaign, [
                'message' => 'Staff assignment for the health campaign is now available. Please review roles and responsibilities.',
                'participants_count' => $participants->count(),
                'required_equipment' => implode(', ', (array) ($campaign->required_equipment ?? [])),
                'required_medicines' => implode(', ', (array) ($campaign->required_medicines ?? [])),
            ]),
            $this->campaignHealthRoleUserIds($tenantId)
        );

        $summary = [
            'participants_processed' => $participants->count(),
            'parents_notified' => $parentNoticed,
            'parent_notifications_queued' => $parentQueued,
            'students_informed' => $studentInformed,
            'student_notifications_queued' => $studentQueued,
            'staff_notifications_queued' => (int) ($staffResult['queued'] ?? 0),
            'staff_notification_result' => $staffResult,
            'announced_at' => now()->toIso8601String(),
            'announced_by' => $actor->name_en ?: ($actor->name_bn ?: $actor->email),
        ];
        $campaign->announcement_sent_at = now();
        $campaign->announcement_result = $summary;
        $campaign->updated_by = $actor->id;
        $campaign->save();

        $payload = $this->showCampaign($tenantId, $campaign->id);
        $payload['announcement'] = $summary;

        return $payload;
    }

    public function processReminders(?string $tenantId = null): array
    {
        $tenantIds = $tenantId ? [$tenantId] : Tenant::pluck('id')->all();
        $summary = [
            'tenants' => 0,
            'campaigns_checked' => 0,
            'reminders_7d' => 0,
            'reminders_1d' => 0,
            'reminders_morning' => 0,
            'consent_reminders' => 0,
            'auto_excluded' => 0,
            'absents_marked' => 0,
            'notifications_queued' => 0,
        ];
        $today = now()->startOfDay();

        foreach ($tenantIds as $tid) {
            $summary['tenants']++;
            $summary['auto_excluded'] += HealthCampaignParticipant::where('tenant_id', $tid)
                ->where('consent_status', 'not_consented')
                ->whereIn('participation_status', ['scheduled', 'deferred'])
                ->update([
                    'participation_status' => 'excluded',
                    'excluded_reason' => 'No parent consent provided.',
                    'updated_at' => now(),
                ]);

            $campaigns = HealthCampaign::where('tenant_id', $tid)
                ->whereIn('status', ['approved', 'ongoing'])
                ->orderBy('campaign_date')
                ->get();
            foreach ($campaigns as $campaign) {
                $summary['campaigns_checked']++;
                $campaignDate = $campaign->campaign_date->copy()->startOfDay();
                $daysUntil = (int) $today->diffInDays($campaignDate, false);

                if ($daysUntil < 0) {
                    $summary['absents_marked'] += HealthCampaignParticipant::where('tenant_id', $tid)
                        ->where('campaign_id', $campaign->id)
                        ->where('participation_status', 'scheduled')
                        ->whereNull('checked_in_at')
                        ->whereNull('completed_at')
                        ->update([
                            'participation_status' => 'absent',
                            'notes' => 'Marked absent after campaign date passed.',
                            'updated_at' => now(),
                        ]);
                }

                if ($daysUntil === 7 && ! $campaign->reminder_7d_sent_at) {
                    $result = $this->sendCampaignReminders($campaign, '7_day');
                    $summary['reminders_7d'] += $result['processed'];
                    $summary['notifications_queued'] += $result['queued'];
                    $campaign->reminder_7d_sent_at = now();
                    $campaign->reminder_log = $this->appendReminderLog($campaign, '7_day', $result);
                    $campaign->save();
                }
                if ($daysUntil === 1 && ! $campaign->reminder_1d_sent_at) {
                    $result = $this->sendCampaignReminders($campaign, '1_day');
                    $summary['reminders_1d'] += $result['processed'];
                    $summary['notifications_queued'] += $result['queued'];
                    $campaign->reminder_1d_sent_at = now();
                    $campaign->reminder_log = $this->appendReminderLog($campaign, '1_day', $result);
                    $campaign->save();
                }
                if ($daysUntil === 0 && ! $campaign->reminder_morning_sent_at) {
                    $result = $this->sendCampaignReminders($campaign, 'morning');
                    $summary['reminders_morning'] += $result['processed'];
                    $summary['notifications_queued'] += $result['queued'];
                    $campaign->reminder_morning_sent_at = now();
                    $campaign->reminder_log = $this->appendReminderLog($campaign, 'morning', $result);
                    $campaign->save();
                }

                if ($campaign->consent_required && $daysUntil >= 0) {
                    $consent = $this->processConsentReminders($campaign, null, true);
                    $summary['consent_reminders'] += $consent['processed'];
                    $summary['notifications_queued'] += $consent['queued'];
                }
            }
        }

        return $summary;
    }

    public function sendConsentReminders(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        if (! $campaign->consent_required) {
            $this->fail('consent_required', 'This campaign does not require parent consent.');
        }
        $participantIds = isset($data['participant_ids']) && is_array($data['participant_ids']) ? $data['participant_ids'] : null;

        return $this->processConsentReminders($campaign, $participantIds, false);
    }

    // ===== Participant List =====

    public function generateParticipants(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        if (! in_array($campaign->status, ['approved', 'ongoing'], true)) {
            $this->fail('status', 'Campaign must be approved before generating the participant list.');
        }
        $includeTarget = array_key_exists('include_target', $data) ? (bool) $data['include_target'] : true;
        $existing = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->get();
        $existingKeys = [];
        $usedCodes = [];
        foreach ($existing as $row) {
            $usedCodes[] = $row->participant_code;
            if ($row->participant_type !== 'custom' && $row->participant_id) {
                $existingKeys[$row->participant_type.'|'.$row->participant_id] = true;
            }
        }
        $created = 0;
        $skipped = 0;
        $byType = ['student' => 0, 'staff' => 0, 'custom' => 0];
        $create = function (string $type, ?string $participantId, string $baseCode, array $snapshot) use ($campaign, $actor, &$existingKeys, &$usedCodes, &$created, &$byType) {
            $key = $type.'|'.(string) $participantId;
            if ($type !== 'custom' && $participantId && isset($existingKeys[$key])) {
                return false;
            }
            $participant = $this->createParticipantFromSnapshot($campaign, $type, $participantId, $baseCode, $snapshot, $actor, $usedCodes);
            if ($participant) {
                $created++;
                $byType[$type]++;
                if ($type !== 'custom') {
                    $existingKeys[$key] = true;
                }
                return true;
            }

            return false;
        };

        $targetCriteria = (array) ($campaign->target_criteria ?? []);
        $explicitStudentIds = array_values((array) ($data['student_ids'] ?? []));
        $explicitStaffIds = array_values((array) ($data['staff_ids'] ?? []));
        $customParticipants = array_values((array) ($data['custom_participants'] ?? []));

        if ($includeTarget && in_array($campaign->target_group, ['all_students', 'class_range', 'gender'], true)) {
            $query = Student::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->with(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
            $classIds = array_values((array) ($campaign->target_class_ids ?? []));
            if (! empty($classIds)) {
                $query->whereHas('currentAcademic', fn ($academic) => $academic->whereIn('school_class_id', $classIds));
            }
            if ($campaign->target_gender) {
                $query->where('gender', $campaign->target_gender);
            }
            if (! empty($targetCriteria['student_ids']) && is_array($targetCriteria['student_ids'])) {
                $query->whereIn('id', $targetCriteria['student_ids']);
            }
            foreach ($query->orderBy('name_en')->get() as $student) {
                if (! $create('student', $student->id, (string) $student->student_id, $this->studentCampaignSnapshot($student))) {
                    $skipped++;
                }
            }
        }

        if ($includeTarget && $campaign->target_group === 'all_staff') {
            $employees = Employee::where('tenant_id', $tenantId)->with(['user', 'department'])->get();
            foreach ($employees as $employee) {
                $snapshot = [
                    'participant_type' => 'staff',
                    'participant_id' => $employee->id,
                    'participant_code' => (string) ($employee->employee_id ?: $employee->id),
                    'participant_name' => $employee->user?->name_en ?: ($employee->user?->name_bn ?: ($employee->employee_id ?: $employee->id)),
                    'class_name' => null,
                    'section_name' => null,
                    'roll_number' => null,
                    'gender' => null,
                    'department' => $employee->department?->name_en ?: ($employee->department?->name_bn ?: $employee->work_location),
                    'designation' => $employee->designation,
                    'mobile' => $employee->user?->phone,
                    'guardian_name' => null,
                    'guardian_mobile' => null,
                ];
                if (! $create('staff', $employee->id, (string) ($employee->employee_id ?: $employee->id), $snapshot)) {
                    $skipped++;
                }
            }
            $teachers = Teacher::where('tenant_id', $tenantId)->with('user')->get();
            foreach ($teachers as $teacher) {
                $snapshot = [
                    'participant_type' => 'staff',
                    'participant_id' => $teacher->id,
                    'participant_code' => (string) ($teacher->employee_id ?: $teacher->id),
                    'participant_name' => $teacher->user?->name_en ?: ($teacher->user?->name_bn ?: ($teacher->employee_id ?: $teacher->id)),
                    'class_name' => null,
                    'section_name' => null,
                    'roll_number' => null,
                    'gender' => null,
                    'department' => $teacher->department,
                    'designation' => $teacher->designation,
                    'mobile' => $teacher->user?->phone,
                    'guardian_name' => null,
                    'guardian_mobile' => null,
                ];
                if (! $create('staff', $teacher->id, (string) ($teacher->employee_id ?: $teacher->id), $snapshot)) {
                    $skipped++;
                }
            }
        }

        if ($includeTarget && $campaign->target_group === 'custom') {
            foreach ((array) ($targetCriteria['student_ids'] ?? []) as $identifier) {
                $explicitStudentIds[] = $identifier;
            }
            foreach ((array) ($targetCriteria['staff_ids'] ?? []) as $identifier) {
                $explicitStaffIds[] = $identifier;
            }
            foreach ((array) ($targetCriteria['custom_participants'] ?? []) as $custom) {
                $customParticipants[] = $custom;
            }
        }

        foreach (array_unique($explicitStudentIds) as $identifier) {
            $student = $this->resolveHealthStudent($tenantId, $identifier);
            if (! $create('student', $student->id, (string) $student->student_id, $this->studentCampaignSnapshot($student))) {
                $skipped++;
            }
        }

        foreach ($explicitStaffIds as $entry) {
            $staffData = is_array($entry) ? $entry : ['staff_id' => $entry];
            $staff = $this->resolveStaff($tenantId, $staffData);
            $snapshot = $this->staffCampaignSnapshot($staff);
            if (! $create('staff', $staff['staff_id'], (string) ($staff['staff_code'] ?: $staff['staff_id']), $snapshot)) {
                $skipped++;
            }
        }

        foreach ($customParticipants as $custom) {
            $name = trim((string) ($custom['participant_name'] ?? $custom['name'] ?? ''));
            if ($name === '') {
                $skipped++;
                continue;
            }
            $snapshot = [
                'participant_type' => 'custom',
                'participant_id' => null,
                'participant_code' => 'CUSTOM',
                'participant_name' => $name,
                'class_name' => $custom['class_name'] ?? null,
                'section_name' => $custom['section_name'] ?? null,
                'roll_number' => $custom['roll_number'] ?? null,
                'gender' => $custom['gender'] ?? null,
                'department' => $custom['department'] ?? null,
                'designation' => $custom['designation'] ?? null,
                'mobile' => $custom['mobile'] ?? null,
                'guardian_name' => $custom['guardian_name'] ?? null,
                'guardian_mobile' => $custom['guardian_mobile'] ?? null,
            ];
            $base = 'CUST-'.str_pad((string) (HealthCampaignParticipant::where('campaign_id', $campaign->id)->where('participant_type', 'custom')->count() + 1), 4, '0', STR_PAD_LEFT);
            $create('custom', null, $base, $snapshot);
        }

        $total = HealthCampaignParticipant::where('tenant_id', $tenantId)->where('campaign_id', $campaign->id)->count();

        return [
            'campaign_id' => $campaign->id,
            'campaign_name' => $campaign->name,
            'created' => $created,
            'skipped' => $skipped,
            'created_by_type' => $byType,
            'total_participants' => $total,
        ];
    }

    public function listParticipants(string $tenantId, string $campaignId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $query = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->with(['consent', 'result']);
        foreach (['participant_type', 'consent_status', 'participation_status', 'batch_group', 'class_name', 'gender'] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }
        if (! empty($filters['has_token']) && filter_var($filters['has_token'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNotNull('token_number');
        }
        if (! empty($filters['checked_in']) && filter_var($filters['checked_in'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereNotNull('checked_in_at');
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('participant_name', 'ilike', '%'.$search.'%')
                    ->orWhere('participant_code', 'ilike', '%'.$search.'%')
                    ->orWhere('class_name', 'ilike', '%'.$search.'%')
                    ->orWhere('guardian_name', 'ilike', '%'.$search.'%')
                    ->orWhere('token_code', 'ilike', '%'.$search.'%');
            });
        }
        $query->orderByRaw('token_number IS NULL')->orderBy('token_number')->orderBy('participant_name');
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(function (HealthCampaignParticipant $participant) {
            $payload = $this->campaignParticipantPayload($participant);
            $payload['consent'] = $participant->consent ? $this->campaignConsentPayload($participant->consent) : null;
            $payload['has_result'] = $participant->result !== null;

            return $payload;
        });

        return $paginator;
    }

    public function addParticipant(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        if (! in_array($campaign->status, ['approved', 'ongoing'], true)) {
            $this->fail('status', 'Campaign must be approved before adding participants.');
        }
        $type = $data['participant_type'] ?? 'student';
        if (! array_key_exists($type, HealthCampaignParticipant::TYPES)) {
            $this->fail('participant_type', 'Invalid participant type selected.');
        }
        $participantId = null;
        if ($type === 'student') {
            $student = $this->resolveHealthStudent($tenantId, $data['student_identifier'] ?? $data['student_id'] ?? null);
            $participantId = $student->id;
            $snapshot = $this->studentCampaignSnapshot($student);
            $baseCode = (string) $student->student_id;
        } elseif ($type === 'staff') {
            $staff = $this->resolveStaff($tenantId, [
                'staff_type' => $data['staff_type'] ?? null,
                'staff_id' => $data['staff_id'] ?? $data['employee_id'] ?? $data['user_id'] ?? null,
            ]);
            $participantId = $staff['staff_id'];
            $snapshot = $this->staffCampaignSnapshot($staff);
            $baseCode = (string) ($staff['staff_code'] ?: $staff['staff_id']);
        } else {
            $name = trim((string) ($data['participant_name'] ?? $data['name'] ?? ''));
            if ($name === '') {
                $this->fail('participant_name', 'Participant name is required for a custom participant.');
            }
            $snapshot = [
                'participant_type' => 'custom',
                'participant_id' => null,
                'participant_code' => 'CUSTOM',
                'participant_name' => $name,
                'class_name' => $data['class_name'] ?? null,
                'section_name' => $data['section_name'] ?? null,
                'roll_number' => $data['roll_number'] ?? null,
                'gender' => $data['gender'] ?? null,
                'department' => $data['department'] ?? null,
                'designation' => $data['designation'] ?? null,
                'mobile' => $data['mobile'] ?? null,
                'guardian_name' => $data['guardian_name'] ?? null,
                'guardian_mobile' => $data['guardian_mobile'] ?? null,
            ];
            $baseCode = 'CUST-'.str_pad((string) (HealthCampaignParticipant::where('campaign_id', $campaign->id)->where('participant_type', 'custom')->count() + 1), 4, '0', STR_PAD_LEFT);
        }

        if ($type !== 'custom' && $participantId) {
            $duplicate = HealthCampaignParticipant::where('tenant_id', $tenantId)
                ->where('campaign_id', $campaign->id)
                ->where('participant_type', $type)
                ->where('participant_id', $participantId)
                ->exists();
            if ($duplicate) {
                $this->fail('participant', 'This person is already in the campaign participant list.');
            }
        }

        $usedCodes = HealthCampaignParticipant::where('campaign_id', $campaign->id)->pluck('participant_code')->all();
        $participant = $this->createParticipantFromSnapshot($campaign, $type, $participantId, $baseCode, $snapshot, $actor, $usedCodes);
        $participant->load(['consent', 'result']);

        return $this->campaignParticipantPayload($participant);
    }

    public function updateParticipant(string $tenantId, string $campaignId, string $participantId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, $participantId);
        $fields = ['batch_group', 'notes', 'guardian_name', 'guardian_mobile', 'mobile'];
        if ($participant->participant_type === 'custom') {
            $fields = array_merge($fields, ['participant_name', 'class_name', 'section_name', 'roll_number', 'gender', 'department', 'designation']);
        }
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $participant->{$field} = $data[$field];
            }
        }
        if (array_key_exists('scheduled_time', $data)) {
            $participant->scheduled_time = $this->normalizeHealthTime($data['scheduled_time']);
        }
        $participant->updated_by = $actor->id;
        $participant->save();

        return $this->campaignParticipantPayload($participant->fresh(['consent', 'result']));
    }

    public function deleteParticipant(string $tenantId, string $campaignId, string $participantId): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, $participantId);
        if ($participant->result()->exists() || $participant->certificate()->exists()) {
            $this->fail('participant', 'Cannot remove a participant who already has a recorded result or certificate.');
        }
        $participant->delete();

        return ['deleted' => true, 'id' => $participantId];
    }

    public function scheduleParticipants(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $query = HealthCampaignParticipant::where('tenant_id', $tenantId)->where('campaign_id', $campaign->id);
        if (! empty($data['participant_ids']) && is_array($data['participant_ids'])) {
            $query->whereIn('id', $data['participant_ids']);
        } else {
            $query->whereIn('participation_status', ['scheduled', 'deferred']);
        }
        $participants = $query->get();
        $scheduledTime = array_key_exists('scheduled_time', $data) ? $this->normalizeHealthTime($data['scheduled_time']) : null;
        foreach ($participants as $participant) {
            if (array_key_exists('batch_group', $data)) {
                $participant->batch_group = $data['batch_group'];
            }
            if (array_key_exists('scheduled_time', $data)) {
                $participant->scheduled_time = $scheduledTime;
            }
            $participant->updated_by = $actor->id;
            $participant->save();
        }

        return [
            'campaign_id' => $campaign->id,
            'updated' => $participants->count(),
            'batch_group' => $data['batch_group'] ?? null,
            'scheduled_time' => $scheduledTime,
        ];
    }

    public function assignTokens(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $query = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->whereNull('token_number')
            ->where('participation_status', '!=', 'excluded');
        if (! empty($data['participant_ids']) && is_array($data['participant_ids'])) {
            $query->whereIn('id', $data['participant_ids']);
        }
        if (! empty($data['only_consented']) && filter_var($data['only_consented'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereIn('consent_status', ['consented', 'not_required']);
        }
        $participants = $query->orderBy('participant_name')->get();
        $next = (int) HealthCampaignParticipant::where('campaign_id', $campaign->id)->max('token_number') + 1;
        $tokens = [];
        foreach ($participants as $participant) {
            $this->assignTokenToParticipant($campaign, $participant, $next);
            $tokens[] = [
                'participant_id' => $participant->id,
                'participant_code' => $participant->participant_code,
                'participant_name' => $participant->participant_name,
                'token_number' => $participant->token_number,
                'token_code' => $participant->token_code,
            ];
            $next++;
        }

        return [
            'campaign_id' => $campaign->id,
            'assigned' => $participants->count(),
            'tokens' => $tokens,
            'total_with_tokens' => HealthCampaignParticipant::where('campaign_id', $campaign->id)->whereNotNull('token_number')->count(),
        ];
    }

    public function updateParticipationStatus(string $tenantId, string $campaignId, string $participantId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, $participantId);
        $status = $data['participation_status'] ?? null;
        if ($status === 'present') {
            $this->fail('participation_status', 'Use campaign check-in to mark a participant present.');
        }
        if (! in_array((string) $status, ['scheduled', 'absent', 'excluded', 'deferred'], true)) {
            $this->fail('participation_status', 'Invalid participation status selected.');
        }
        if ($participant->result()->exists()) {
            $this->fail('participant', 'Participation status cannot be changed after a result is recorded.');
        }
        if ($participant->participation_status === 'present' && $participant->checked_in_at) {
            $this->fail('participant', 'A checked-in participant is managed through result recording.');
        }
        if ($status === 'excluded') {
            $reason = trim((string) ($data['excluded_reason'] ?? $data['reason'] ?? ''));
            if ($reason === '') {
                $this->fail('excluded_reason', 'Exclusion reason is required.');
            }
            $participant->excluded_reason = $reason;
        } elseif ($status === 'scheduled') {
            $participant->excluded_reason = null;
        }
        $participant->participation_status = $status;
        if (array_key_exists('notes', $data)) {
            $participant->notes = $data['notes'];
        }
        $participant->updated_by = $actor->id;
        $participant->save();

        return $this->campaignParticipantPayload($participant->fresh(['consent', 'result']));
    }

    // ===== Consent Management =====

    public function consentsIndex(string $tenantId, string $campaignId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $query = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->with('consent');
        if (! empty($filters['consent_status'])) {
            $query->where('consent_status', $filters['consent_status']);
        }
        if (! empty($filters['participation_status'])) {
            $query->where('participation_status', $filters['participation_status']);
        }
        if (! empty($filters['participant_type'])) {
            $query->where('participant_type', $filters['participant_type']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($where) use ($search) {
                $where->where('participant_name', 'ilike', '%'.$search.'%')
                    ->orWhere('participant_code', 'ilike', '%'.$search.'%')
                    ->orWhere('guardian_name', 'ilike', '%'.$search.'%');
            });
        }
        $paginator = $query->orderBy('participant_name')->paginate($perPage);
        $paginator->getCollection()->transform(function (HealthCampaignParticipant $participant) {
            $payload = $this->campaignParticipantPayload($participant);
            $payload['consent'] = $participant->consent ? $this->campaignConsentPayload($participant->consent) : null;

            return $payload;
        });

        return $paginator;
    }

    public function recordConsent(string $tenantId, string $campaignId, string $participantId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $participant = $this->findHealthCampaignParticipant($tenantId, $campaign->id, $participantId);
        $status = $data['consent_status'] ?? null;
        if (! array_key_exists((string) $status, HealthCampaignConsent::CONSENT_STATUSES)) {
            $this->fail('consent_status', 'Invalid consent status selected.');
        }
        $method = $data['consent_method'] ?? null;
        if ($method !== null && ! array_key_exists((string) $method, HealthCampaignConsent::METHODS)) {
            $this->fail('consent_method', 'Invalid consent method selected.');
        }
        if ($method === 'physical_form' && $status === 'consented' && empty($data['form_file_url'])) {
            $this->fail('form_file_url', 'Scanned consent form file is required for physical form consent.');
        }

        $consent = HealthCampaignConsent::firstOrNew([
            'campaign_id' => $campaign->id,
            'participant_id' => $participant->id,
        ]);
        $consent->tenant_id = $tenantId;
        $consent->consent_status = $status;
        if ($method !== null) {
            $consent->consent_method = $method;
        }
        foreach (['parent_name', 'parent_signature', 'form_file_url', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $consent->{$field} = $data[$field];
            }
        }
        if (array_key_exists('consent_date', $data) && $data['consent_date']) {
            $consent->consent_date = Carbon::parse($data['consent_date'])->toDateString();
        }
        $consent->response_channel = $data['response_channel'] ?? ($method === 'digital' ? 'app' : ($method === 'physical_form' ? 'paper_form' : 'staff_entry'));
        if (in_array($status, ['consented', 'not_consented'], true)) {
            $consent->responded_at = ! empty($data['responded_at']) ? Carbon::parse($data['responded_at']) : now();
            $consent->responded_by = $actor->id;
            if (! $consent->consent_date) {
                $consent->consent_date = now()->toDateString();
            }
        } else {
            $consent->responded_at = null;
            $consent->responded_by = null;
        }
        $consent->save();

        $autoExcluded = false;
        $participant->consent_status = $status;
        if ($status === 'not_consented' && in_array($participant->participation_status, ['scheduled', 'deferred'], true)) {
            $participant->participation_status = 'excluded';
            $participant->excluded_reason = 'No parent consent provided.';
            $autoExcluded = true;
        } elseif (in_array($status, ['consented', 'pending'], true)
            && $participant->participation_status === 'excluded'
            && $participant->excluded_reason === 'No parent consent provided.') {
            $participant->participation_status = 'scheduled';
            $participant->excluded_reason = null;
        }
        $participant->updated_by = $actor->id;
        $participant->save();

        return [
            'participant' => $this->campaignParticipantPayload($participant->fresh()),
            'consent' => $this->campaignConsentPayload($consent->fresh()),
            'auto_excluded' => $autoExcluded,
        ];
    }

    public function autoExcludeNonConsented(string $tenantId, string $campaignId): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $excluded = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->where('consent_status', 'not_consented')
            ->whereIn('participation_status', ['scheduled', 'deferred'])
            ->update([
                'participation_status' => 'excluded',
                'excluded_reason' => 'No parent consent provided.',
                'updated_at' => now(),
            ]);

        return ['campaign_id' => $campaign->id, 'excluded' => $excluded];
    }

    // ===== Day of Campaign: Check-in & Live Tracking =====

    public function checkIn(string $tenantId, string $campaignId, array $data, User $actor): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        if (! in_array($campaign->status, ['approved', 'ongoing'], true)) {
            $this->fail('status', 'Check-in is available only for approved or ongoing campaigns.');
        }
        if ($campaign->campaign_date->copy()->startOfDay()->gt(now()->startOfDay())) {
            $this->fail('campaign_date', 'Check-in is available only on or after the campaign date.');
        }
        $participant = null;
        if (! empty($data['participant_id'])) {
            if (! Str::isUuid($data['participant_id'])) {
                $this->fail('participant_id', 'Invalid participant reference.');
            }
            $participant = HealthCampaignParticipant::where('tenant_id', $tenantId)
                ->where('campaign_id', $campaign->id)
                ->find($data['participant_id']);
        } else {
            $identifier = trim((string) ($data['token_code'] ?? $data['participant_code'] ?? $data['identifier'] ?? ''));
            if ($identifier !== '') {
                $participant = HealthCampaignParticipant::where('tenant_id', $tenantId)
                    ->where('campaign_id', $campaign->id)
                    ->where(function ($where) use ($identifier) {
                        $where->where('token_code', $identifier)->orWhere('participant_code', $identifier);
                        if (ctype_digit($identifier)) {
                            $where->orWhere('token_number', (int) $identifier);
                        }
                    })
                    ->first();
            }
        }
        if (! $participant) {
            $this->fail('participant', 'Participant not found for check-in.');
        }
        if ($participant->participation_status === 'excluded') {
            $this->fail('participant', 'Excluded participants cannot check in.');
        }
        if ($campaign->consent_required && in_array($participant->consent_status, ['pending', 'not_consented'], true)) {
            $this->fail('consent', 'Parent consent is required before check-in.');
        }
        $method = $data['method'] ?? 'manual';
        if (! array_key_exists((string) $method, HealthCampaignParticipant::CHECK_IN_METHODS)) {
            $this->fail('method', 'Invalid check-in method selected.');
        }
        $already = $participant->checked_in_at !== null && $participant->participation_status === 'present';
        if (! $already) {
            if ($participant->token_number === null) {
                $next = (int) HealthCampaignParticipant::where('campaign_id', $campaign->id)->max('token_number') + 1;
                $this->assignTokenToParticipant($campaign, $participant, $next);
            }
            $participant->checked_in_at = ! empty($data['checked_in_at']) ? Carbon::parse($data['checked_in_at']) : now();
            $participant->check_in_method = $method;
            $participant->participation_status = 'present';
            $participant->updated_by = $actor->id;
            $participant->save();
        }

        $participant->refresh();
        $payload = $this->campaignParticipantPayload($participant);
        $payload['campaign_name'] = $campaign->name;

        return [
            'participant' => $payload,
            'already_checked_in' => $already,
            'token_number' => $participant->token_number,
            'token_code' => $participant->token_code,
            'live' => $this->liveTracking($tenantId, $campaign->id)['counts'],
        ];
    }

    public function liveTracking(string $tenantId, string $campaignId, array $filters = []): array
    {
        $campaign = $this->findHealthCampaign($tenantId, $campaignId);
        $base = fn () => HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->when(! empty($filters['batch_group']), fn ($q) => $q->where('batch_group', $filters['batch_group']));

        $counts = [
            'total_registered' => $base()->count(),
            'total_scheduled' => $base()->where('participation_status', '!=', 'excluded')->count(),
            'scheduled' => $base()->where('participation_status', 'scheduled')->count(),
            'checked_in' => $base()->whereNotNull('checked_in_at')->count(),
            'present' => $base()->where('participation_status', 'present')->count(),
            'done' => $base()->where(function ($where) {
                $where->whereNotNull('completed_at')->orWhereHas('result');
            })->count(),
            'waiting' => $base()->whereNotNull('checked_in_at')
                ->whereNull('completed_at')
                ->whereDoesntHave('result')
                ->count(),
            'absent' => $base()->where('participation_status', 'absent')->count(),
            'excluded' => $base()->where('participation_status', 'excluded')->count(),
            'deferred' => $base()->where('participation_status', 'deferred')->count(),
            'consent_pending' => $base()->where('consent_status', 'pending')->count(),
            'not_consented' => $base()->where('consent_status', 'not_consented')->count(),
        ];

        $queue = $base()->whereNotNull('checked_in_at')
            ->whereNull('completed_at')
            ->whereDoesntHave('result')
            ->orderByRaw('token_number IS NULL')
            ->orderBy('token_number')
            ->limit(50)
            ->get()
            ->map(fn (HealthCampaignParticipant $participant) => $this->campaignParticipantPayload($participant))
            ->values()
            ->all();

        $recent = $base()->whereNotNull('checked_in_at')
            ->orderByDesc('checked_in_at')
            ->limit(10)
            ->get()
            ->map(fn (HealthCampaignParticipant $participant) => $this->campaignParticipantPayload($participant))
            ->values()
            ->all();

        return [
            'campaign_id' => $campaign->id,
            'campaign_name' => $campaign->name,
            'campaign_date' => $campaign->campaign_date?->format('Y-m-d'),
            'status' => $campaign->status,
            'generated_at' => now()->toIso8601String(),
            'counts' => $counts,
            'queue' => $queue,
            'recent_check_ins' => $recent,
        ];
    }

    public function campaignDashboard(string $tenantId): array
    {
        $today = now()->toDateString();
        $statusCounts = HealthCampaign::where('tenant_id', $tenantId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
        $base = fn () => HealthCampaign::where('tenant_id', $tenantId)->withCount('participants');

        $upcoming = $base()->whereDate('campaign_date', '>=', $today)
            ->whereIn('status', ['approved', 'ongoing'])
            ->orderBy('campaign_date')
            ->limit(10)
            ->get()
            ->map(function (HealthCampaign $campaign) {
                $payload = $this->campaignPayload($campaign);
                $payload['participants_count'] = (int) ($campaign->participants_count ?? 0);

                return $payload;
            })->values()->all();

        $pending = HealthCampaign::where('tenant_id', $tenantId)
            ->where('status', 'pending_approval')
            ->orderBy('submitted_at')
            ->limit(10)
            ->get()
            ->map(fn (HealthCampaign $campaign) => $this->campaignPayload($campaign))
            ->values()
            ->all();

        $completed = $base()->where('status', 'completed')
            ->orderByDesc('campaign_date')
            ->limit(5)
            ->get()
            ->map(function (HealthCampaign $campaign) {
                $payload = $this->campaignPayload($campaign);
                $payload['participants_count'] = (int) ($campaign->participants_count ?? 0);

                return $payload;
            })->values()->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'total_campaigns' => HealthCampaign::where('tenant_id', $tenantId)->count(),
                'draft' => (int) ($statusCounts['draft'] ?? 0),
                'pending_approval' => (int) ($statusCounts['pending_approval'] ?? 0),
                'approved' => (int) ($statusCounts['approved'] ?? 0),
                'rejected' => (int) ($statusCounts['rejected'] ?? 0),
                'ongoing' => (int) ($statusCounts['ongoing'] ?? 0),
                'completed' => (int) ($statusCounts['completed'] ?? 0),
                'cancelled' => (int) ($statusCounts['cancelled'] ?? 0),
                'upcoming' => HealthCampaign::where('tenant_id', $tenantId)
                    ->whereDate('campaign_date', '>=', $today)
                    ->whereIn('status', ['approved', 'ongoing'])
                    ->count(),
                'today' => HealthCampaign::where('tenant_id', $tenantId)
                    ->whereDate('campaign_date', $today)
                    ->whereIn('status', ['approved', 'ongoing'])
                    ->count(),
            ],
            'upcoming_campaigns' => $upcoming,
            'pending_approvals' => $pending,
            'recently_completed' => $completed,
        ];
    }

    // ===== Internals =====

    protected function assertCampaignGender($gender): void
    {
        if ($gender !== null && $gender !== '' && ! in_array((string) $gender, ['male', 'female', 'other'], true)) {
            $this->fail('target_gender', 'Invalid target gender selected.');
        }
    }

    protected function ensureChecklist(HealthCampaign $campaign)
    {
        $sort = 1;
        foreach (HealthCampaign::CHECKLIST_TEMPLATE as $key => $label) {
            $item = HealthCampaignChecklistItem::firstOrCreate(
                ['campaign_id' => $campaign->id, 'item_key' => $key],
                [
                    'tenant_id' => $campaign->tenant_id,
                    'label' => $label,
                    'is_completed' => false,
                    'sort_order' => $sort,
                ]
            );
            if ((int) $item->sort_order !== $sort || $item->label !== $label) {
                $item->sort_order = $sort;
                $item->label = $label;
                $item->save();
            }
            $sort++;
        }

        return HealthCampaignChecklistItem::where('campaign_id', $campaign->id)
            ->orderBy('sort_order')
            ->get();
    }

    protected function checklistItemPayload(HealthCampaignChecklistItem $item): array
    {
        $data = $item->toArray();
        $data['status_label'] = $item->is_completed ? 'Completed' : 'Pending';

        return $data;
    }

    protected function approvalPayload(HealthCampaignApproval $approval): array
    {
        $data = $approval->toArray();
        $data['action_label'] = HealthCampaignApproval::ACTIONS[$approval->action] ?? $approval->action;

        return $data;
    }

    protected function recordApproval(HealthCampaign $campaign, string $action, User $actor, ?string $comments = null): HealthCampaignApproval
    {
        return HealthCampaignApproval::create([
            'tenant_id' => $campaign->tenant_id,
            'campaign_id' => $campaign->id,
            'action' => $action,
            'actor_id' => $actor->id,
            'actor_name' => $actor->name_en ?: ($actor->name_bn ?: $actor->email),
            'comments' => $comments,
            'acted_at' => now(),
        ]);
    }

    protected function notifyCampaignDecision(HealthCampaign $campaign, User $actor, string $action, string $message): array
    {
        $recipientIds = array_values(array_unique(array_filter([$campaign->submitted_by, $campaign->created_by])));
        $variables = $this->campaignNotificationVariables($campaign, [
            'action' => $action,
            'message' => $message,
            'acted_by' => $actor->name_en ?: ($actor->name_bn ?: $actor->email),
        ]);

        return $this->notifyHealthUsers($campaign->tenant_id, 'health.campaign.approval', $variables, $recipientIds);
    }

    protected function campaignStats(HealthCampaign $campaign): array
    {
        $participants = HealthCampaignParticipant::where('campaign_id', $campaign->id)->get();
        $results = \App\Models\HealthCampaignResult::where('campaign_id', $campaign->id)->get();

        return [
            'participants_total' => $participants->count(),
            'consent_pending' => $participants->where('consent_status', 'pending')->count(),
            'consented' => $participants->where('consent_status', 'consented')->count(),
            'not_consented' => $participants->where('consent_status', 'not_consented')->count(),
            'not_required' => $participants->where('consent_status', 'not_required')->count(),
            'scheduled' => $participants->where('participation_status', 'scheduled')->count(),
            'present' => $participants->where('participation_status', 'present')->count(),
            'absent' => $participants->where('participation_status', 'absent')->count(),
            'excluded' => $participants->where('participation_status', 'excluded')->count(),
            'deferred' => $participants->where('participation_status', 'deferred')->count(),
            'checked_in' => $participants->filter(fn ($p) => $p->checked_in_at !== null)->count(),
            'done' => $participants->filter(fn ($p) => $p->completed_at !== null)->count(),
            'results_normal' => $results->where('findings_status', 'normal')->count(),
            'results_abnormal' => $results->where('findings_status', 'abnormal')->count(),
            'results_requires_followup' => $results->where('findings_status', 'requires_followup')->count(),
            'followups_pending' => \App\Models\HealthCampaignFollowup::where('campaign_id', $campaign->id)->whereIn('status', ['pending', 'in_progress'])->count(),
        ];
    }

    protected function sendCampaignReminders(HealthCampaign $campaign, string $type): array
    {
        $messages = [
            '7_day' => 'The health campaign is scheduled in 7 days. Please complete any pending parent consent.',
            '1_day' => 'The health campaign is tomorrow. Please arrive at '.($campaign->venue ?? 'school').' on time.',
            'morning' => 'The health campaign is today. Please arrive at '.($campaign->venue ?? 'school').' by '.($campaign->start_time ?? 'the scheduled time').'.',
        ];
        $participants = HealthCampaignParticipant::where('tenant_id', $campaign->tenant_id)
            ->where('campaign_id', $campaign->id)
            ->whereIn('participation_status', ['scheduled', 'present', 'deferred'])
            ->where('consent_status', '!=', 'not_consented')
            ->get();
        $processed = 0;
        $notified = 0;
        $queued = 0;
        foreach ($participants as $participant) {
            $processed++;
            $variables = $this->campaignParticipantVariables($participant, $campaign, [
                'message' => $messages[$type] ?? 'Health campaign reminder.',
                'reminder_type' => $type,
            ]);
            $result = $this->notifyCampaignParent($participant, $campaign, 'health.campaign.reminder', $variables, ['sms']);
            $count = (int) ($result['queued'] ?? 0);
            $queued += $count;
            if ($count > 0) {
                $notified++;
                $participant->parent_notified_at = now();
                $participant->notification_result = $result;
                $participant->save();
            }
        }

        return [
            'type' => $type,
            'processed' => $processed,
            'notified' => $notified,
            'queued' => $queued,
            'sent_at' => now()->toIso8601String(),
        ];
    }

    protected function appendReminderLog(HealthCampaign $campaign, string $type, array $result): array
    {
        $log = (array) ($campaign->reminder_log ?? []);
        $log[] = $result;

        return $log;
    }

    protected function processConsentReminders(HealthCampaign $campaign, ?array $participantIds = null, bool $oncePerDay = false): array
    {
        $query = HealthCampaignParticipant::where('tenant_id', $campaign->tenant_id)
            ->where('campaign_id', $campaign->id)
            ->where('consent_status', 'pending')
            ->where('participation_status', '!=', 'excluded');
        if ($participantIds !== null) {
            $query->whereIn('id', $participantIds);
        }
        $participants = $query->get();
        $processed = 0;
        $sent = 0;
        $queued = 0;
        $skipped = 0;
        foreach ($participants as $participant) {
            $consent = HealthCampaignConsent::firstOrNew([
                'campaign_id' => $campaign->id,
                'participant_id' => $participant->id,
            ]);
            if (! $consent->exists) {
                $consent->tenant_id = $campaign->tenant_id;
                $consent->consent_status = 'pending';
                $consent->save();
            }
            if ($oncePerDay && $consent->last_reminder_sent_at !== null
                && $consent->last_reminder_sent_at->copy()->isSameDay(now())) {
                $skipped++;
                continue;
            }
            $processed++;
            $variables = $this->campaignParticipantVariables($participant, $campaign, [
                'message' => 'Please submit the parent consent form for this health campaign.',
                'consent_description' => (string) ($campaign->consent_description ?? ''),
                'risks' => (string) ($campaign->risks ?? ''),
                'benefits' => (string) ($campaign->benefits ?? ''),
            ]);
            $result = $this->notifyCampaignParent($participant, $campaign, 'health.campaign.consent_reminder', $variables, ['sms']);
            $count = (int) ($result['queued'] ?? 0);
            $queued += $count;
            if ($count > 0) {
                $sent++;
            }
            $consent->reminder_count = (int) $consent->reminder_count + 1;
            $consent->last_reminder_sent_at = now();
            $consent->reminder_result = $result;
            $consent->save();
            $participant->parent_notified_at = now();
            $participant->notification_result = $result;
            $participant->save();
        }

        return [
            'campaign_id' => $campaign->id,
            'pending_checked' => $participants->count(),
            'processed' => $processed,
            'sent' => $sent,
            'queued' => $queued,
            'skipped' => $skipped,
        ];
    }

    protected function createParticipantFromSnapshot(
        HealthCampaign $campaign,
        string $type,
        ?string $participantId,
        string $baseCode,
        array $snapshot,
        ?User $actor,
        array &$usedCodes = []
    ): HealthCampaignParticipant {
        if (empty($snapshot['participant_name'])) {
            return null;
        }
        $code = $this->uniqueParticipantCode($campaign->id, $baseCode, $usedCodes);
        $usedCodes[] = $code;

        return HealthCampaignParticipant::create([
            'tenant_id' => $campaign->tenant_id,
            'campaign_id' => $campaign->id,
            'participant_type' => $type,
            'participant_id' => $participantId,
            'participant_code' => $code,
            'participant_name' => $snapshot['participant_name'],
            'class_name' => $snapshot['class_name'] ?? null,
            'section_name' => $snapshot['section_name'] ?? null,
            'roll_number' => $snapshot['roll_number'] ?? null,
            'gender' => $snapshot['gender'] ?? null,
            'department' => $snapshot['department'] ?? null,
            'designation' => $snapshot['designation'] ?? null,
            'mobile' => $snapshot['mobile'] ?? null,
            'guardian_name' => $snapshot['guardian_name'] ?? null,
            'guardian_mobile' => $snapshot['guardian_mobile'] ?? null,
            'consent_status' => $campaign->consent_required ? 'pending' : 'not_required',
            'participation_status' => 'scheduled',
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ]);
    }

    protected function uniqueParticipantCode(string $campaignId, string $baseCode, array $usedCodes = []): string
    {
        $base = trim($baseCode) !== '' ? trim($baseCode) : 'PART';
        $base = Str::limit($base, 50, '');
        $candidate = $base;
        $suffix = 2;
        $existing = HealthCampaignParticipant::where('campaign_id', $campaignId)->pluck('participant_code')->all();
        $taken = array_merge($existing, $usedCodes);
        while (in_array($candidate, $taken, true)) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    protected function assignTokenToParticipant(HealthCampaign $campaign, HealthCampaignParticipant $participant, int $number): void
    {
        $participant->token_number = $number;
        $candidate = $campaign->campaign_code.'-T'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
        $suffix = 2;
        while (HealthCampaignParticipant::where('campaign_id', $campaign->id)
            ->where('token_code', $candidate)
            ->where('id', '!=', $participant->id)
            ->exists()) {
            $candidate = $campaign->campaign_code.'-T'.str_pad((string) $number, 3, '0', STR_PAD_LEFT).'-'.$suffix;
            $suffix++;
        }
        $participant->token_code = $candidate;
        $participant->save();
    }
}
