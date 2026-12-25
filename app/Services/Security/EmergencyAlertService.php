<?php

namespace App\Services\Security;

use App\Models\EmergencyAlert;
use App\Models\EmergencyAlertAcknowledgement;
use App\Models\EmergencyAlertUpdate;
use App\Models\EmergencyContactEntry;
use App\Models\EmergencyDrill;
use App\Models\EmergencyProtocol;
use App\Models\EmergencyType;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\EmergencyHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EmergencyAlertService
{
    use EmergencyHelpers;

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    public function meta(string $tenantId): array
    {
        $this->ensureDefaultEmergencyTypes($tenantId);
        $types = EmergencyType::where('tenant_id', $tenantId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (EmergencyType $type) => $this->emergencyTypePayload($type))
            ->all();
        $contactCount = EmergencyContactEntry::where('tenant_id', $tenantId)->where('is_active', true)->count();

        return [
            'types' => $types,
            'target_types' => EmergencyAlert::TARGET_TYPES,
            'channels' => EmergencyAlert::CHANNELS,
            'statuses' => EmergencyAlert::STATUSES,
            'ack_statuses' => EmergencyAlertAcknowledgement::STATUSES,
            'escalation_levels' => [1, 2, 3, 4, 5],
            'emergency_contact_count' => $contactCount,
            'default_channels' => ['app_push', 'sms', 'email'],
        ];
    }

    // ===== Emergency Types =====

    public function listTypes(string $tenantId, array $filters = []): array
    {
        $this->ensureDefaultEmergencyTypes($tenantId);
        $query = EmergencyType::where('tenant_id', $tenantId)->with('defaultProtocol');
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'like', '%'.$search.'%')
                    ->orWhere('name_bn', 'like', '%'.$search.'%')
                    ->orWhere('code', 'like', '%'.$search.'%');
            });
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null) {
            $query->where('is_active', (bool) $filters['is_active']);
        }
        $items = $query->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (EmergencyType $type) => $this->emergencyTypePayload($type))
            ->all();

        return ['items' => $items, 'total' => count($items)];
    }

    public function showType(string $tenantId, string $id): array
    {
        $this->ensureDefaultEmergencyTypes($tenantId);

        return $this->emergencyTypePayload($this->findEmergencyType($tenantId, $id), true);
    }

    public function createType(string $tenantId, array $data, User $actor): array
    {
        $this->ensureDefaultEmergencyTypes($tenantId);
        $name = trim((string) $data['name']);
        $code = ! empty($data['code']) ? Str::slug((string) $data['code'], '_') : Str::slug($name, '_');
        $code = Str::limit($code ?: 'custom_'.Str::lower(Str::random(4)), 50, '');
        if (EmergencyType::where('tenant_id', $tenantId)->where('code', $code)->exists()) {
            $this->fail('code', 'An emergency type with this code already exists.');
        }
        $protocolId = $this->validateProtocolReference($tenantId, $data['default_protocol_id'] ?? null);
        $payload = [
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => $name,
            'name_bn' => $data['name_bn'] ?? null,
            'icon' => $data['icon'] ?? '⚠️',
            'color_code' => $data['color_code'] ?? '#475569',
            'alert_sound' => $data['alert_sound'] ?? null,
            'default_protocol_id' => $protocolId,
            'notification_template' => $data['notification_template'] ?? null,
            'escalation_level' => (int) ($data['escalation_level'] ?? 1),
            'is_system' => false,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'sort_order' => (int) ($data['sort_order'] ?? 50),
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ];
        $type = EmergencyType::create($payload);

        return $this->emergencyTypePayload($type->fresh(), true);
    }

    protected function validateProtocolReference(string $tenantId, ?string $protocolId): ?string
    {
        if (! $protocolId) {
            return null;
        }
        if (! Str::isUuid($protocolId) || ! EmergencyProtocol::where('tenant_id', $tenantId)->where('id', $protocolId)->exists()) {
            $this->fail('default_protocol_id', 'The selected default protocol does not exist.');
        }

        return $protocolId;
    }

    public function updateType(string $tenantId, string $id, array $data, User $actor): array
    {
        $type = $this->findEmergencyType($tenantId, $id);
        if (array_key_exists('code', $data) && $data['code'] !== null && $data['code'] !== '') {
            $code = Str::slug((string) $data['code'], '_');
            if ($code !== $type->code) {
                if ($type->is_system) {
                    $this->fail('code', 'System emergency type code cannot be changed.');
                }
                if (EmergencyType::where('tenant_id', $tenantId)->where('code', $code)->where('id', '!=', $type->id)->exists()) {
                    $this->fail('code', 'An emergency type with this code already exists.');
                }
                $type->code = $code;
            }
        }
        foreach (['name', 'name_bn', 'icon', 'color_code', 'alert_sound', 'notification_template', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $type->{$field} = $data[$field];
            }
        }
        if (array_key_exists('default_protocol_id', $data)) {
            $type->default_protocol_id = $this->validateProtocolReference($tenantId, $data['default_protocol_id']);
        }
        if (array_key_exists('escalation_level', $data)) {
            $type->escalation_level = (int) $data['escalation_level'];
        }
        if (array_key_exists('sort_order', $data)) {
            $type->sort_order = (int) $data['sort_order'];
        }
        if (array_key_exists('is_active', $data)) {
            $type->is_active = (bool) $data['is_active'];
        }
        $type->updated_by = $actor->id;
        $type->save();

        return $this->emergencyTypePayload($type->fresh(), true);
    }

    public function deleteType(string $tenantId, string $id, User $actor): array
    {
        $type = $this->findEmergencyType($tenantId, $id);
        if ($type->is_system) {
            $this->fail('type', 'System emergency types cannot be deleted. Deactivate it instead.');
        }
        $usage = EmergencyAlert::where('tenant_id', $tenantId)->where('emergency_type_id', $type->id)->count()
            + EmergencyProtocol::where('tenant_id', $tenantId)->where('emergency_type_id', $type->id)->count();
        if ($usage > 0) {
            $this->fail('type', 'This emergency type is in use. Deactivate it instead of deleting.');
        }
        $type->delete();

        return ['deleted' => true];
    }

    // ===== Alert Dashboard =====

    public function dashboard(string $tenantId): array
    {
        $this->ensureDefaultEmergencyTypes($tenantId);
        $activeAlerts = EmergencyAlert::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderByDesc('issued_at')
            ->limit(10)
            ->get();
        $recentAlerts = EmergencyAlert::where('tenant_id', $tenantId)
            ->orderByDesc('issued_at')
            ->limit(10)
            ->get();
        $upcomingDrills = EmergencyDrill::where('tenant_id', $tenantId)
            ->where('status', 'scheduled')
            ->where('scheduled_at', '>=', now()->subHours(1))
            ->orderBy('scheduled_at')
            ->limit(5)
            ->get();
        $publishedProtocols = EmergencyProtocol::where('tenant_id', $tenantId)->where('status', 'published')->count();
        $topContacts = EmergencyContactEntry::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with(['speedDial', 'calls'])
            ->orderByDesc('sort_order')
            ->orderBy('name')
            ->limit(8)
            ->get();

        return [
            'generated_at' => now()->toIso8601String(),
            'active_alerts_count' => $activeAlerts->count(),
            'active_alerts' => $activeAlerts->map(fn (EmergencyAlert $alert) => $this->alertPayload($alert, false, true))->all(),
            'recent_alerts' => $recentAlerts->map(fn (EmergencyAlert $alert) => $this->alertPayload($alert))->all(),
            'published_protocols_count' => $publishedProtocols,
            'upcoming_drills' => $upcomingDrills->map(fn (EmergencyDrill $drill) => $this->drillPayload($drill))->all(),
            'top_contacts' => $topContacts->map(fn (EmergencyContactEntry $contact) => $this->contactPayload($contact))->all(),
            'types_count' => EmergencyType::where('tenant_id', $tenantId)->where('is_active', true)->count(),
        ];
    }

    // ===== Alerts =====

    public function listAlerts(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->ensureDefaultEmergencyTypes($tenantId);
        $query = EmergencyAlert::where('tenant_id', $tenantId)
            ->with(['emergencyType', 'protocol', 'issuer', 'canceller', 'allClearBy']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['emergency_type_code'])) {
            $query->where('emergency_type_code', $filters['emergency_type_code']);
        }
        if (! empty($filters['emergency_type_id'])) {
            $query->where('emergency_type_id', $filters['emergency_type_id']);
        }
        if (! empty($filters['target_type'])) {
            $query->where('target_type', $filters['target_type']);
        }
        if (! empty($filters['from'])) {
            $query->where('issued_at', '>=', Carbon::parse($filters['from'])->startOfDay());
        }
        if (! empty($filters['to'])) {
            $query->where('issued_at', '<=', Carbon::parse($filters['to'])->endOfDay());
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($inner) use ($search) {
                $inner->where('alert_code', 'like', '%'.$search.'%')
                    ->orWhere('title', 'like', '%'.$search.'%')
                    ->orWhere('location', 'like', '%'.$search.'%')
                    ->orWhere('emergency_type_name', 'like', '%'.$search.'%');
            });
        }
        $paginator = $query->orderByDesc('issued_at')->paginate($perPage);
        $withAck = ! empty($filters['with_ack']);
        $paginator->getCollection()->transform(fn (EmergencyAlert $alert) => $this->alertPayload($alert, false, $withAck));

        return $paginator;
    }

    public function showAlert(string $tenantId, string $id): array
    {
        $alert = $this->findEmergencyAlert($tenantId, $id);

        return $this->alertPayload($alert, true, true);
    }

    protected function resolveEmergencyTypeForAlert(string $tenantId, array $data): EmergencyType
    {
        $this->ensureDefaultEmergencyTypes($tenantId);
        if (! empty($data['emergency_type_id'])) {
            $type = $this->findEmergencyType($tenantId, $data['emergency_type_id']);
        } elseif (! empty($data['emergency_type_code'])) {
            $type = EmergencyType::where('tenant_id', $tenantId)->where('code', $data['emergency_type_code'])->first();
            if (! $type) {
                $this->fail('emergency_type_code', 'Invalid emergency type.');
            }
        } else {
            $this->fail('emergency_type_id', 'Please select an emergency type.');
        }
        if (! $type->is_active) {
            $this->fail('emergency_type_id', 'The selected emergency type is inactive.');
        }

        return $type;
    }

    protected function renderAlertTemplate(?string $template, array $variables): string
    {
        $rendered = (string) ($template ?: '{emergency_type} at {location}. {instructions}');
        foreach (['emergency_type', 'location', 'instructions', 'school_name', 'time', 'date', 'assembly_point', 'alert_code'] as $key) {
            $rendered = str_replace('{'.$key.'}', (string) ($variables[$key] ?? ''), $rendered);
        }

        return trim($rendered);
    }

    public function createAlert(string $tenantId, array $data, User $actor): array
    {
        $type = $this->resolveEmergencyTypeForAlert($tenantId, $data);
        $protocolId = $data['protocol_id'] ?? $type->default_protocol_id;
        if ($protocolId) {
            if (! Str::isUuid($protocolId) || ! EmergencyProtocol::where('tenant_id', $tenantId)->where('id', $protocolId)->exists()) {
                $this->fail('protocol_id', 'The selected protocol does not exist.');
            }
        }
        $protocol = $protocolId ? EmergencyProtocol::where('tenant_id', $tenantId)->find($protocolId) : null;
        $location = trim((string) ($data['location'] ?? ''));
        $instructions = trim((string) ($data['instructions'] ?? ''));
        if ($instructions === '' && $protocol) {
            $instructions = (string) ($protocol->immediate_actions ?: '');
        }
        if ($instructions === '') {
            $instructions = 'Follow the school emergency protocol and await further instructions.';
        }
        $targetType = $data['target_type'] ?? 'all';
        if (! array_key_exists($targetType, EmergencyAlert::TARGET_TYPES)) {
            $this->fail('target_type', 'Invalid targeted alert group.');
        }
        [$targetUserIds, $targetLabel] = $this->resolveEmergencyTargetUsers($tenantId, $targetType, [
            'building' => $data['target_building'] ?? null,
            'user_ids' => $data['target_user_ids'] ?? [],
        ]);
        if (! $targetUserIds) {
            $this->fail('target_type', 'No active recipients matched the selected target group.');
        }
        $channels = array_values(array_unique((array) ($data['channels'] ?? ['app_push', 'sms', 'email'])));
        foreach ($channels as $channel) {
            if (! array_key_exists($channel, EmergencyAlert::CHANNELS)) {
                $this->fail('channels', 'Invalid alert channel selected.');
            }
        }
        if (! $channels) {
            $channels = ['app_push'];
        }
        $contactNumbers = $data['emergency_contact_numbers'] ?? null;
        if ($contactNumbers === null) {
            $contactNumbers = EmergencyContactEntry::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->orderByDesc('sort_order')
                ->limit(8)
                ->get(['name', 'primary_phone'])
                ->map(fn (EmergencyContactEntry $contact) => ['name' => $contact->name, 'phone' => $contact->primary_phone])
                ->all();
            if (! $contactNumbers && $protocol) {
                foreach ((array) ($protocol->external_contacts ?? []) as $external) {
                    if (! empty($external['phone'])) {
                        $contactNumbers[] = [
                            'name' => $external['service'] ?? $external['contact_name'] ?? 'Emergency Service',
                            'phone' => (string) $external['phone'],
                        ];
                    }
                }
            }
        }
        $now = now();
        $schoolName = $this->emergencySchoolName($tenantId);
        $variables = [
            'emergency_type' => $type->name,
            'emergency_type_code' => $type->code,
            'location' => $location ?: 'School Campus',
            'instructions' => $instructions,
            'assembly_point' => $data['assembly_point'] ?? '',
            'school_name' => $schoolName,
            'time' => $now->format('h:i A'),
            'date' => $now->format('d M Y'),
            'alert_code' => '',
        ];
        $message = $this->renderAlertTemplate($type->notification_template, $variables);
        $updateLink = $data['update_link'] ?? null;
        $signageMessage = $data['digital_signage_message'] ?? null;
        if (! $signageMessage) {
            $signageMessage = strtoupper($type->name).' - '.($location ?: 'School Campus')."\n".$instructions;
        }

        $alert = EmergencyAlert::create([
            'tenant_id' => $tenantId,
            'alert_code' => $this->nextNumber(EmergencyAlert::class, $tenantId, 'alert_code', 'EMG-'.$now->format('Ymd').'-'),
            'emergency_type_id' => $type->id,
            'emergency_type_code' => $type->code,
            'emergency_type_name' => $type->name,
            'color_code' => $type->color_code,
            'alert_sound' => $type->alert_sound,
            'escalation_level' => $type->escalation_level,
            'protocol_id' => $protocolId,
            'title' => $data['title'] ?? $type->name,
            'location' => $location ?: null,
            'instructions' => $instructions,
            'emergency_contact_numbers' => $contactNumbers,
            'assembly_point' => $data['assembly_point'] ?? null,
            'update_link' => $updateLink,
            'channels' => $channels,
            'pa_system_enabled' => in_array('pa_system', $channels, true) || (bool) ($data['pa_system_enabled'] ?? false),
            'digital_signage_enabled' => in_array('digital_signage', $channels, true) || (bool) ($data['digital_signage_enabled'] ?? false),
            'digital_signage_message' => $signageMessage,
            'target_type' => $targetType,
            'target_label' => $targetLabel,
            'target_building' => $data['target_building'] ?? null,
            'target_user_ids' => $targetUserIds,
            'target_count' => count($targetUserIds),
            'status' => 'active',
            'issued_by' => $actor->id,
            'issued_at' => $now,
            'notes' => $data['notes'] ?? null,
        ]);
        if (! $alert->update_link) {
            $alert->update_link = '/security/emergency/alerts/'.$alert->id;
            $alert->save();
        }
        $variables['alert_code'] = $alert->alert_code;
        $variables['update_link'] = $alert->update_link;
        $contactText = collect($contactNumbers)
            ->map(fn ($row) => trim(((string) ($row['name'] ?? 'Emergency')).': '.((string) ($row['phone'] ?? ''))))
            ->implode(', ');
        $variables['emergency_contacts'] = $contactText;
        $variables['target_group'] = $targetLabel;
        $variables['channels'] = implode(', ', $channels);
        $variables['subject'] = 'EMERGENCY: '.$type->name;
        $variables['message'] = $message;

        $result = $this->notifyEmergency($tenantId, 'emergency.alert', $variables, $targetUserIds);
        $alert->notification_result = $result;
        $alert->notified_count = (int) ($result['queued'] ?? 0);
        $alert->save();

        return $this->alertPayload($alert->fresh(), true, true);
    }

    public function cancelAlert(string $tenantId, string $id, array $data, User $actor): array
    {
        $alert = $this->findEmergencyAlert($tenantId, $id);
        if ($alert->status === 'cancelled') {
            $this->fail('status', 'This alert is already cancelled.');
        }
        $reason = trim((string) ($data['reason'] ?? 'False alarm'));
        $now = now();
        $alert->status = 'cancelled';
        $alert->cancelled_by = $actor->id;
        $alert->cancelled_at = $now;
        $alert->cancel_reason = $reason;
        $alert->last_update_at = $now;
        $alert->save();

        $message = trim((string) ($data['message'] ?? 'False alarm. The emergency alert has been cancelled. '.$reason));
        $schoolName = $this->emergencySchoolName($tenantId);
        $variables = [
            'alert_code' => $alert->alert_code,
            'emergency_type' => $alert->emergency_type_name,
            'location' => $alert->location ?? 'School Campus',
            'reason' => $reason,
            'message' => $message,
            'subject' => 'Emergency Alert Cancelled - '.$alert->emergency_type_name,
            'school_name' => $schoolName,
            'time' => $now->format('h:i A'),
            'date' => $now->format('d M Y'),
        ];
        $targetIds = (array) ($alert->target_user_ids ?? []);
        $result = $this->notifyEmergency($tenantId, 'emergency.cancelled', $variables, $targetIds);
        EmergencyAlertUpdate::create([
            'tenant_id' => $tenantId,
            'alert_id' => $alert->id,
            'update_type' => 'cancelled',
            'message' => $message,
            'channels' => $alert->channels,
            'sent_by' => $actor->id,
        ]);

        $payload = $this->alertPayload($alert->fresh(), true, true);
        $payload['notification_result'] = $result;

        return $payload;
    }

    public function statusUpdate(string $tenantId, string $id, array $data, User $actor): array
    {
        $alert = $this->findEmergencyAlert($tenantId, $id);
        if ($alert->status === 'cancelled') {
            $this->fail('status', 'Cancelled alerts cannot receive status updates.');
        }
        $message = trim((string) $data['message']);
        $now = now();
        $channels = array_values(array_unique((array) ($data['channels'] ?? ($alert->channels ?? ['app_push']))));
        $schoolName = $this->emergencySchoolName($tenantId);
        $variables = [
            'alert_code' => $alert->alert_code,
            'emergency_type' => $alert->emergency_type_name,
            'location' => $alert->location ?? 'School Campus',
            'message' => $message,
            'status' => $alert->status,
            'instructions' => $alert->instructions,
            'update_link' => $alert->update_link,
            'subject' => 'Emergency Status Update - '.$alert->emergency_type_name,
            'school_name' => $schoolName,
            'time' => $now->format('h:i A'),
            'date' => $now->format('d M Y'),
        ];
        $result = $this->notifyEmergency($tenantId, 'emergency.status_update', $variables, (array) ($alert->target_user_ids ?? []));
        EmergencyAlertUpdate::create([
            'tenant_id' => $tenantId,
            'alert_id' => $alert->id,
            'update_type' => 'status_update',
            'message' => $message,
            'channels' => $channels,
            'sent_by' => $actor->id,
        ]);
        $alert->last_update_at = $now;
        $alert->save();

        $payload = $this->alertPayload($alert->fresh(), true, true);
        $payload['notification_result'] = $result;

        return $payload;
    }

    public function allClear(string $tenantId, string $id, array $data, User $actor): array
    {
        $alert = $this->findEmergencyAlert($tenantId, $id);
        if ($alert->status === 'cancelled') {
            $this->fail('status', 'Cancelled alerts cannot receive an all clear.');
        }
        if ($alert->status === 'all_clear') {
            $this->fail('status', 'All clear has already been sent for this alert.');
        }
        $message = trim((string) ($data['message'] ?? 'All clear. The situation is now safe.'));
        $now = now();
        $alert->status = 'all_clear';
        $alert->all_clear_by = $actor->id;
        $alert->all_clear_at = $now;
        $alert->all_clear_message = $message;
        $alert->last_update_at = $now;
        $alert->save();

        $schoolName = $this->emergencySchoolName($tenantId);
        $variables = [
            'alert_code' => $alert->alert_code,
            'emergency_type' => $alert->emergency_type_name,
            'location' => $alert->location ?? 'School Campus',
            'message' => $message,
            'all_clear_time' => $now->format('h:i A'),
            'subject' => 'ALL CLEAR - '.$alert->emergency_type_name,
            'school_name' => $schoolName,
            'time' => $now->format('h:i A'),
            'date' => $now->format('d M Y'),
        ];
        $result = $this->notifyEmergency($tenantId, 'emergency.all_clear', $variables, (array) ($alert->target_user_ids ?? []));
        EmergencyAlertUpdate::create([
            'tenant_id' => $tenantId,
            'alert_id' => $alert->id,
            'update_type' => 'all_clear',
            'message' => $message,
            'channels' => $alert->channels,
            'sent_by' => $actor->id,
        ]);

        $payload = $this->alertPayload($alert->fresh(), true, true);
        $payload['notification_result'] = $result;

        return $payload;
    }

    // ===== Acknowledgement =====

    public function acknowledgementDashboard(string $tenantId, string $id): array
    {
        $alert = $this->findEmergencyAlert($tenantId, $id);
        $payload = $this->alertPayload($alert, true, true);

        return [
            'alert' => $payload,
            'summary' => $payload['acknowledgement_summary'] ?? $this->emergencyAlertAckSummary($alert),
            'followup_reminder_sent_at' => $alert->followup_reminder_sent_at?->toIso8601String(),
        ];
    }

    public function acknowledge(string $tenantId, string $id, array $data, User $actor): array
    {
        if (in_array($actor->user_type, ['student', 'parent'], true)) {
            $this->fail('user', 'Permission denied: only staff members can acknowledge emergency alerts.');
        }
        $alert = $this->findEmergencyAlert($tenantId, $id);
        if ($alert->status === 'cancelled') {
            $this->fail('status', 'This emergency alert has been cancelled.');
        }
        $targetIds = (array) ($alert->target_user_ids ?? []);
        if ($targetIds && ! in_array($actor->id, $targetIds, true)) {
            $this->fail('user', 'Permission denied: you are not a recipient of this emergency alert.');
        }
        $status = $data['status'] ?? 'safe';
        if (! in_array($status, EmergencyAlertAcknowledgement::STATUSES, true)) {
            $this->fail('status', 'Invalid acknowledgement status.');
        }
        $ack = EmergencyAlertAcknowledgement::updateOrCreate(
            ['alert_id' => $alert->id, 'user_id' => $actor->id],
            [
                'tenant_id' => $tenantId,
                'status' => $status,
                'message' => $data['message'] ?? null,
                'location' => $data['location'] ?? null,
                'acknowledged_at' => now(),
            ]
        );
        $summary = $this->emergencyAlertAckSummary($alert->fresh());

        return [
            'acknowledgement' => [
                'id' => $ack->id,
                'alert_id' => $ack->alert_id,
                'user_id' => $ack->user_id,
                'user_name' => $this->emergencyDisplayName($actor),
                'status' => $ack->status,
                'message' => $ack->message,
                'location' => $ack->location,
                'acknowledged_at' => $ack->acknowledged_at?->toIso8601String(),
            ],
            'summary' => $summary,
        ];
    }

    public function sendFollowupReminder(string $tenantId, string $id, array $data, User $actor): array
    {
        $alert = $this->findEmergencyAlert($tenantId, $id);
        $summary = $this->emergencyAlertAckSummary($alert);
        if ($summary['not_acknowledged_count'] === 0) {
            $this->fail('alert', 'All targeted staff members have already acknowledged this alert.');
        }
        $missing = $summary['missing_persons'];
        $missingList = collect($missing)
            ->map(fn ($person) => $person['user_name'].($person['phone'] ? ' ('.$person['phone'].')' : ''))
            ->implode(', ');
        $now = now();
        $message = trim((string) ($data['message'] ?? 'Follow-up call reminder: '.$summary['not_acknowledged_count'].' staff member(s) have not acknowledged the emergency alert.'));
        $recipients = $this->emergencyManagementRecipients($tenantId);
        $schoolName = $this->emergencySchoolName($tenantId);
        $variables = [
            'alert_code' => $alert->alert_code,
            'emergency_type' => $alert->emergency_type_name,
            'location' => $alert->location ?? 'School Campus',
            'missing_count' => $summary['not_acknowledged_count'],
            'target_count' => $summary['expected_count'],
            'acknowledged_count' => $summary['acknowledged_count'],
            'missing_list' => $missingList,
            'message' => $message,
            'subject' => 'Emergency Acknowledgement Follow-up - '.$alert->emergency_type_name,
            'school_name' => $schoolName,
            'time' => $now->format('h:i A'),
            'date' => $now->format('d M Y'),
        ];
        $result = $this->notifyEmergency($tenantId, 'emergency.ack_followup', $variables, $recipients);
        EmergencyAlertUpdate::create([
            'tenant_id' => $tenantId,
            'alert_id' => $alert->id,
            'update_type' => 'ack_followup',
            'message' => $message,
            'channels' => ['app_push', 'sms', 'email'],
            'sent_by' => $actor->id,
        ]);
        $alert->followup_reminder_sent_at = $now;
        $alert->save();

        return [
            'summary' => $summary,
            'missing_persons' => $missing,
            'notification_result' => $result,
            'followup_reminder_sent_at' => $alert->followup_reminder_sent_at?->toIso8601String(),
        ];
    }

    public function ackStatsForDashboard(string $tenantId): array
    {
        $active = EmergencyAlert::where('tenant_id', $tenantId)->where('status', 'active')->get();
        $rows = [];
        foreach ($active as $alert) {
            $rows[] = [
                'alert_id' => $alert->id,
                'alert_code' => $alert->alert_code,
                'emergency_type_name' => $alert->emergency_type_name,
                'summary' => $this->emergencyAlertAckSummary($alert),
            ];
        }

        return $rows;
    }
}
