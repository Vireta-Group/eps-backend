<?php

namespace App\Services\Security\Concerns;

use App\Models\EmergencyAlert;
use App\Models\EmergencyAlertAcknowledgement;
use App\Models\EmergencyAlertUpdate;
use App\Models\EmergencyContactEntry;
use App\Models\EmergencyDrill;
use App\Models\EmergencyDrillActionItem;
use App\Models\EmergencyDrillCertificate;
use App\Models\EmergencyDrillEvaluation;
use App\Models\EmergencyProtocol;
use App\Models\EmergencyProtocolAcknowledgement;
use App\Models\EmergencyProtocolVersion;
use App\Models\EmergencySpeedDial;
use App\Models\EmergencyType;
use App\Models\Tenant;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;

trait EmergencyHelpers
{
    use SecurityGateHelpers;

    protected function ensureDefaultEmergencyTypes(string $tenantId, ?User $actor = null): void
    {
        foreach (EmergencyType::DEFAULT_TYPES as $code => $definition) {
            EmergencyType::firstOrCreate(
                ['tenant_id' => $tenantId, 'code' => $code],
                [
                    'name' => $definition['name'],
                    'name_bn' => $definition['name_bn'],
                    'icon' => $definition['icon'],
                    'color_code' => $definition['color_code'],
                    'alert_sound' => $definition['alert_sound'],
                    'escalation_level' => $definition['escalation_level'],
                    'sort_order' => $definition['sort_order'],
                    'notification_template' => $definition['notification_template'],
                    'is_system' => true,
                    'is_active' => true,
                    'created_by' => $actor?->id,
                    'updated_by' => $actor?->id,
                ]
            );
        }
    }

    protected function findEmergencyType(string $tenantId, string $id): EmergencyType
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $type = EmergencyType::where('tenant_id', $tenantId)->find($id);
        if (! $type) {
            abort(404);
        }

        return $type;
    }

    protected function findEmergencyAlert(string $tenantId, string $id): EmergencyAlert
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $alert = EmergencyAlert::where('tenant_id', $tenantId)->find($id);
        if (! $alert) {
            abort(404);
        }

        return $alert;
    }

    protected function findEmergencyProtocol(string $tenantId, string $id): EmergencyProtocol
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $protocol = EmergencyProtocol::where('tenant_id', $tenantId)->find($id);
        if (! $protocol) {
            abort(404);
        }

        return $protocol;
    }

    protected function findEmergencyContact(string $tenantId, string $id): EmergencyContactEntry
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $contact = EmergencyContactEntry::where('tenant_id', $tenantId)->find($id);
        if (! $contact) {
            abort(404);
        }

        return $contact;
    }

    protected function findEmergencyDrill(string $tenantId, string $id): EmergencyDrill
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $drill = EmergencyDrill::where('tenant_id', $tenantId)->find($id);
        if (! $drill) {
            abort(404);
        }

        return $drill;
    }

    protected function emergencySchoolName(string $tenantId): string
    {
        $tenant = Tenant::find($tenantId);

        return (string) ($tenant?->name_en ?: $tenant?->name_bn ?: '');
    }

    protected function emergencyDisplayName(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        return $user->name_en ?: ($user->name_bn ?: $user->email);
    }

    protected function emergencyRoleSlugs(User $user): array
    {
        try {
            return $user->roles()->pluck('roles.slug')->filter()->values()->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    protected function emergencyStaffUserIds(string $tenantId): array
    {
        return User::where('tenant_id', $tenantId)
            ->where('user_status', 'active')
            ->whereNotIn('user_type', ['student', 'parent'])
            ->pluck('id')
            ->all();
    }

    protected function emergencySecurityTeamUserIds(string $tenantId): array
    {
        return $this->usersForRoles($tenantId, [
            'security_manager',
            'security_officer',
            'security_staff',
            'security_guard',
            'gate_staff',
            'school_nurse',
            'first_aid_officer',
        ], ['security_manager', 'security_officer', 'security_staff', 'security_guard', 'gate_staff']);
    }

    protected function emergencyFirstResponderUserIds(string $tenantId): array
    {
        return $this->usersForRoles($tenantId, [
            'security_manager',
            'security_officer',
            'security_staff',
            'security_guard',
            'gate_staff',
            'school_nurse',
            'nurse',
            'first_aid_officer',
            'medical_officer',
        ], ['security_manager', 'security_officer', 'security_staff', 'security_guard', 'gate_staff', 'nurse']);
    }

    protected function emergencyManagementRecipients(string $tenantId): array
    {
        return $this->usersForRoles($tenantId, [
            'school_admin',
            'principal',
            'vice_principal',
            'security_manager',
            'security_officer',
            'security_guard',
            'gate_staff',
        ]);
    }

    /**
     * Resolve targeted alert recipients. Building targeting uses active non-student
     * user metadata keys building / building_name (additive interpretation since no
     * dedicated building-user mapping exists in the schema).
     *
     * @return array{0: array<int, string>, 1: string} [user ids, target label]
     */
    protected function resolveEmergencyTargetUsers(string $tenantId, string $targetType, array $options = []): array
    {
        $all = User::where('tenant_id', $tenantId)
            ->where('user_status', 'active')
            ->pluck('id')
            ->all();

        if ($targetType === 'all') {
            return [array_values(array_unique($all)), 'All Users'];
        }
        if ($targetType === 'staff') {
            return [$this->emergencyStaffUserIds($tenantId), 'Staff Only'];
        }
        if ($targetType === 'security_team') {
            return [$this->emergencySecurityTeamUserIds($tenantId), 'Security Team Only'];
        }
        if ($targetType === 'first_responders') {
            return [$this->emergencyFirstResponderUserIds($tenantId), 'First Responders'];
        }
        if ($targetType === 'custom') {
            $ids = array_values(array_filter((array) ($options['user_ids'] ?? []), fn ($id) => is_string($id) && Str::isUuid($id)));
            $existing = User::where('tenant_id', $tenantId)->whereIn('id', $ids)->pluck('id')->all();

            return [array_values(array_unique($existing)), 'Custom Users'];
        }
        if ($targetType === 'building') {
            $building = trim((string) ($options['building'] ?? ''));
            if ($building === '') {
                return [[], 'Specific Building'];
            }
            $staff = User::where('tenant_id', $tenantId)
                ->where('user_status', 'active')
                ->whereNotIn('user_type', ['student', 'parent'])
                ->get(['id', 'metadata']);
            $ids = [];
            foreach ($staff as $user) {
                $metadata = (array) ($user->metadata ?? []);
                $userBuilding = $metadata['building'] ?? $metadata['building_name'] ?? null;
                if ($userBuilding && Str::lower((string) $userBuilding) === Str::lower($building)) {
                    $ids[] = $user->id;
                }
            }

            return [array_values(array_unique($ids)), 'Building: '.$building];
        }

        return [[], 'All Users'];
    }

    protected function notifyEmergency(string $tenantId, string $eventKey, array $variables, array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if (! $userIds) {
            return ['rules' => 0, 'recipients' => 0, 'queued' => 0];
        }
        try {
            return $this->engine->trigger($tenantId, $eventKey, $variables, ['user_ids' => $userIds]);
        } catch (\Throwable $e) {
            return ['rules' => 0, 'recipients' => 0, 'queued' => 0, 'error' => $e->getMessage()];
        }
    }

    protected function emergencyTypePayload(EmergencyType $type, bool $detail = false): array
    {
        $data = $type->toArray();
        $data['is_system'] = (bool) $type->is_system;
        $data['default_protocol_name'] = $type->defaultProtocol?->name;
        $data['default_protocol_code'] = $type->defaultProtocol?->protocol_code;
        $data['escalation_level_label'] = 'Level '.$type->escalation_level;
        $data['created_by_name'] = $this->emergencyDisplayName($type->creator);
        $data['updated_by_name'] = $this->emergencyDisplayName($type->updater);

        if ($detail) {
            $type->loadMissing(['defaultProtocol', 'protocols']);
            $data['protocols'] = $type->protocols
                ->sortByDesc('version')
                ->values()
                ->map(fn (EmergencyProtocol $protocol) => [
                    'id' => $protocol->id,
                    'protocol_code' => $protocol->protocol_code,
                    'name' => $protocol->name,
                    'version' => $protocol->version,
                    'status' => $protocol->status,
                ])
                ->all();
        }

        return $data;
    }

    protected function protocolPayload(EmergencyProtocol $protocol, bool $detail = false): array
    {
        $protocol->loadMissing(['emergencyType', 'reviewer', 'creator', 'updater']);
        $data = $protocol->toArray();
        $data['emergency_type_name'] = $protocol->emergencyType?->name;
        $data['emergency_type_code'] = $protocol->emergencyType?->code;
        $data['emergency_type_color'] = $protocol->emergencyType?->color_code;
        $data['emergency_type_icon'] = $protocol->emergencyType?->icon;
        $data['status_label'] = ucwords(str_replace('_', ' ', (string) $protocol->status));
        $data['reviewed_by_name'] = $this->emergencyDisplayName($protocol->reviewer);
        $data['created_by_name'] = $this->emergencyDisplayName($protocol->creator);
        $data['updated_by_name'] = $this->emergencyDisplayName($protocol->updater);
        $data['is_review_overdue'] = $protocol->last_reviewed_date !== null
            && $protocol->last_reviewed_date->lt(now()->subMonths(6));
        $data['steps_count'] = count((array) ($protocol->steps ?? []));
        $data['assembly_points_count'] = count((array) ($protocol->assembly_points ?? []));

        if ($detail) {
            $protocol->loadMissing(['versions.archiver', 'acknowledgements.user']);
            $data['versions'] = $protocol->versions
                ->sortByDesc('version')
                ->values()
                ->map(fn (EmergencyProtocolVersion $version) => $this->protocolVersionPayload($version))
                ->all();
            $data['acknowledgements'] = $protocol->acknowledgements
                ->sortByDesc('acknowledged_at')
                ->values()
                ->map(fn (EmergencyProtocolAcknowledgement $ack) => [
                    'id' => $ack->id,
                    'protocol_version' => $ack->protocol_version,
                    'user_id' => $ack->user_id,
                    'user_name' => $this->emergencyDisplayName($ack->user),
                    'acknowledged_at' => $ack->acknowledged_at?->toIso8601String(),
                    'ip_address' => $ack->ip_address,
                ])
                ->all();
            $data['acknowledged_count'] = $protocol->acknowledgements->count();
            $data['current_version_acknowledged_count'] = $protocol->acknowledgements
                ->where('protocol_version', $protocol->version)
                ->count();
        }

        return $data;
    }

    protected function protocolVersionPayload(EmergencyProtocolVersion $version): array
    {
        $data = $version->toArray();
        $data['archived_by_name'] = $this->emergencyDisplayName($version->archiver);

        return $data;
    }

    protected function contactPayload(EmergencyContactEntry $contact): array
    {
        $contact->loadMissing(['speedDial', 'calls']);
        $data = $contact->toArray();
        $data['category_label'] = EmergencyContactEntry::CATEGORIES[$contact->category] ?? $contact->category;
        $data['contact_type_label'] = EmergencyContactEntry::CONTACT_TYPES[$contact->contact_type] ?? $contact->contact_type;
        $data['availability_label'] = EmergencyContactEntry::AVAILABILITIES[$contact->availability] ?? $contact->availability;
        $data['dial_url'] = 'tel:'.preg_replace('/[^0-9+]/', '', (string) $contact->primary_phone);
        $data['secondary_dial_url'] = $contact->secondary_phone
            ? 'tel:'.preg_replace('/[^0-9+]/', '', (string) $contact->secondary_phone)
            : null;
        $data['backup_dial_url'] = $contact->backup_contact_phone
            ? 'tel:'.preg_replace('/[^0-9+]/', '', (string) $contact->backup_contact_phone)
            : null;
        $data['calls_count'] = $contact->calls->count();
        $data['last_called_at'] = $contact->calls->sortByDesc('called_at')->first()?->called_at?->toIso8601String();
        $data['in_speed_dial'] = $contact->speedDial !== null && (bool) $contact->speedDial->is_active;
        $data['speed_dial_label'] = $contact->speedDial?->label;
        $data['speed_dial_order'] = $contact->speedDial?->dial_order;
        $data['is_update_overdue'] = $contact->last_updated_date === null
            || $contact->last_updated_date->toDateString() < now()->subMonths(6)->toDateString();
        $data['created_by_name'] = $this->emergencyDisplayName($contact->creator);
        $data['updated_by_name'] = $this->emergencyDisplayName($contact->updater);

        return $data;
    }

    protected function alertPayload(EmergencyAlert $alert, bool $detail = false, bool $withAckStats = false): array
    {
        $alert->loadMissing(['emergencyType', 'protocol', 'issuer', 'canceller', 'allClearBy']);
        $data = $alert->toArray();
        $data['status_label'] = ucwords(str_replace('_', ' ', (string) $alert->status));
        $data['target_type_label'] = EmergencyAlert::TARGET_TYPES[$alert->target_type] ?? $alert->target_type;
        $channels = (array) ($alert->channels ?? []);
        $data['channels_list'] = array_values(array_filter($channels));
        $data['channel_labels'] = array_map(fn ($channel) => EmergencyAlert::CHANNELS[$channel] ?? $channel, $data['channels_list']);
        $data['protocol_name'] = $alert->protocol?->name;
        $data['issued_by_name'] = $this->emergencyDisplayName($alert->issuer);
        $data['cancelled_by_name'] = $this->emergencyDisplayName($alert->canceller);
        $data['all_clear_by_name'] = $this->emergencyDisplayName($alert->allClearBy);
        $data['is_active'] = $alert->status === 'active';
        $data['has_pa_system'] = (bool) $alert->pa_system_enabled;
        $data['has_digital_signage'] = (bool) $alert->digital_signage_enabled;

        if ($withAckStats || $detail) {
            $data['acknowledgement_summary'] = $this->emergencyAlertAckSummary($alert);
        }

        if ($detail) {
            $alert->loadMissing(['acknowledgements.user', 'updates.sender']);
            $data['acknowledgements'] = $alert->acknowledgements
                ->sortByDesc('acknowledged_at')
                ->values()
                ->map(fn (EmergencyAlertAcknowledgement $ack) => [
                    'id' => $ack->id,
                    'user_id' => $ack->user_id,
                    'user_name' => $this->emergencyDisplayName($ack->user),
                    'user_type' => $ack->user?->user_type,
                    'status' => $ack->status,
                    'message' => $ack->message,
                    'location' => $ack->location,
                    'acknowledged_at' => $ack->acknowledged_at?->toIso8601String(),
                ])
                ->all();
            $data['updates'] = $alert->updates
                ->sortByDesc('created_at')
                ->values()
                ->map(fn (EmergencyAlertUpdate $update) => [
                    'id' => $update->id,
                    'update_type' => $update->update_type,
                    'message' => $update->message,
                    'channels' => $update->channels,
                    'sent_by_name' => $this->emergencyDisplayName($update->sender),
                    'created_at' => $update->created_at?->toIso8601String(),
                ])
                ->all();
        }

        return $data;
    }

    protected function emergencyAlertAckSummary(EmergencyAlert $alert): array
    {
        $targetIds = array_values(array_filter((array) ($alert->target_user_ids ?? [])));
        $staffUsers = [];
        if ($targetIds) {
            $staffUsers = User::where('tenant_id', $alert->tenant_id)
                ->whereIn('id', $targetIds)
                ->where('user_status', 'active')
                ->whereNotIn('user_type', ['student', 'parent'])
                ->get(['id', 'name_en', 'name_bn', 'user_type', 'phone', 'email'])
                ->all();
        }
        $expectedIds = array_map(fn (User $user) => $user->id, $staffUsers);
        $acks = EmergencyAlertAcknowledgement::where('tenant_id', $alert->tenant_id)
            ->where('alert_id', $alert->id)
            ->get();
        $ackById = $acks->keyBy('user_id');
        $acknowledgedUsers = [];
        foreach ($staffUsers as $user) {
            $ack = $ackById->get($user->id);
            if ($ack) {
                $acknowledgedUsers[] = [
                    'user_id' => $user->id,
                    'user_name' => $this->emergencyDisplayName($user),
                    'status' => $ack->status,
                    'acknowledged_at' => $ack->acknowledged_at?->toIso8601String(),
                ];
            }
        }
        $missing = [];
        foreach ($staffUsers as $user) {
            if (! $ackById->has($user->id)) {
                $missing[] = [
                    'user_id' => $user->id,
                    'user_name' => $this->emergencyDisplayName($user),
                    'user_type' => $user->user_type,
                    'phone' => $user->phone,
                    'email' => $user->email,
                ];
            }
        }
        $needHelp = $acks->where('status', 'need_help')->count();

        return [
            'expected_count' => count($expectedIds),
            'acknowledged_count' => count($acknowledgedUsers),
            'not_acknowledged_count' => count($missing),
            'need_help_count' => $needHelp,
            'acknowledged_users' => $acknowledgedUsers,
            'missing_persons' => $missing,
        ];
    }

    protected function drillPayload(EmergencyDrill $drill, bool $detail = false): array
    {
        $drill->loadMissing(['coordinator', 'creator', 'updater', 'evaluation', 'actionItems']);
        $data = $drill->toArray();
        $data['drill_type_label'] = EmergencyDrill::TYPES[$drill->drill_type] ?? $drill->drill_type;
        $data['status_label'] = ucwords(str_replace('_', ' ', (string) $drill->status));
        $data['coordinator_display_name'] = $drill->coordinator_name ?: $this->emergencyDisplayName($drill->coordinator);
        $data['scheduled_date'] = $drill->scheduled_at?->format('Y-m-d');
        $data['scheduled_time'] = $drill->scheduled_at?->format('H:i');
        $data['is_announced_label'] = $drill->is_announced ? 'Announced' : 'Unannounced';
        $data['created_by_name'] = $this->emergencyDisplayName($drill->creator);
        $data['updated_by_name'] = $this->emergencyDisplayName($drill->updater);
        $data['has_evaluation'] = $drill->evaluation !== null;
        $data['action_items_count'] = $drill->actionItems->count();
        $data['pending_action_items_count'] = $drill->actionItems->where('status', '!=', 'completed')->count();
        $data['evaluation'] = $drill->evaluation ? $this->drillEvaluationPayload($drill->evaluation) : null;
        $data['action_items'] = $drill->actionItems
            ->sortBy('deadline')
            ->values()
            ->map(fn (EmergencyDrillActionItem $item) => $this->drillActionItemPayload($item))
            ->all();

        if ($detail) {
            $drill->loadMissing(['certificates.issuer']);
            $data['certificates'] = $drill->certificates
                ->sortByDesc('issued_at')
                ->values()
                ->map(fn (EmergencyDrillCertificate $cert) => $this->drillCertificatePayload($cert))
                ->all();
        }

        return $data;
    }

    protected function drillEvaluationPayload(EmergencyDrillEvaluation $evaluation): array
    {
        $evaluation->loadMissing('evaluator');
        $data = $evaluation->toArray();
        $data['issues_observed_labels'] = array_map(
            fn ($issue) => EmergencyDrill::ISSUES[$issue] ?? $issue,
            (array) ($evaluation->issues_observed ?? [])
        );
        $data['evaluated_by_name'] = $this->emergencyDisplayName($evaluation->evaluator);
        $data['performance_label'] = match (true) {
            $evaluation->overall_rating >= 5 => 'Excellent',
            $evaluation->overall_rating >= 4 => 'Good',
            $evaluation->overall_rating >= 3 => 'Satisfactory',
            $evaluation->overall_rating >= 2 => 'Needs Improvement',
            default => 'Poor',
        };

        return $data;
    }

    protected function drillActionItemPayload(EmergencyDrillActionItem $item): array
    {
        $item->loadMissing('responsibleUser');
        $data = $item->toArray();
        $data['status_label'] = ucwords(str_replace('_', ' ', (string) $item->status));
        $data['responsible_display_name'] = $item->responsible_person ?: $this->emergencyDisplayName($item->responsibleUser);
        $data['is_overdue'] = $item->deadline !== null
            && $item->status !== 'completed'
            && $item->deadline->lt(now()->startOfDay());

        return $data;
    }

    protected function drillCertificatePayload(EmergencyDrillCertificate $cert): array
    {
        $cert->loadMissing(['drill', 'issuer']);
        $data = $cert->toArray();
        $data['certificate_type_label'] = EmergencyDrillCertificate::TYPES[$cert->certificate_type] ?? $cert->certificate_type;
        $data['drill_code'] = $cert->drill?->drill_code;
        $data['drill_type'] = $cert->drill?->drill_type;
        $data['drill_type_label'] = $cert->drill ? (EmergencyDrill::TYPES[$cert->drill->drill_type] ?? $cert->drill->drill_type) : null;
        $data['issued_by_name'] = $this->emergencyDisplayName($cert->issuer);

        return $data;
    }

    protected function emergencyPeriodRange(array $data, int $defaultDays = 30): array
    {
        $to = ! empty($data['to']) ? Carbon::parse($data['to'])->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? Carbon::parse($data['from'])->startOfDay() : $to->copy()->subDays($defaultDays - 1)->startOfDay();

        if ($from->gt($to)) {
            $this->fail('from', 'The from date must be before or equal to the to date.');
        }

        return [$from, $to];
    }
}
