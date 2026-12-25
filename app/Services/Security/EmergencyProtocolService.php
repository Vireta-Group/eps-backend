<?php

namespace App\Services\Security;

use App\Models\EmergencyProtocol;
use App\Models\EmergencyProtocolAcknowledgement;
use App\Models\EmergencyProtocolVersion;
use App\Models\EmergencyType;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\EmergencyHelpers;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class EmergencyProtocolService
{
    use EmergencyHelpers;

    public const QUICK_REFERENCE_FORMATS = [
        'card' => 'Laminated Card',
        'poster' => 'Wall Poster',
        'guide' => 'Digital Quick Guide',
    ];

    public const LANGUAGES = ['bn' => 'বাংলা', 'en' => 'English'];

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    public function meta(string $tenantId): array
    {
        $this->ensureDefaultEmergencyTypes($tenantId);
        $types = EmergencyType::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (EmergencyType $type) => [
                'id' => $type->id,
                'code' => $type->code,
                'name' => $type->name,
                'icon' => $type->icon,
                'color_code' => $type->color_code,
            ])
            ->all();

        return [
            'emergency_types' => $types,
            'statuses' => EmergencyProtocol::STATUSES,
            'quick_reference_formats' => self::QUICK_REFERENCE_FORMATS,
            'languages' => self::LANGUAGES,
            'responsible_person_roles' => [
                'incident_commander' => 'Incident Commander',
                'floor_wardens' => 'Floor Wardens',
                'first_aid_team' => 'First Aid Team',
                'communication_team' => 'Communication Team',
                'security_team' => 'Security Team',
            ],
            'default_external_contacts' => [
                ['service' => 'Fire Service', 'phone' => '199'],
                ['service' => 'Police', 'phone' => '999'],
                ['service' => 'Ambulance', 'phone' => '199'],
            ],
            'default_steps' => [
                ['step' => 1, 'instruction' => 'Activate the alert system.'],
                ['step' => 2, 'instruction' => 'Inform the Principal.'],
                ['step' => 3, 'instruction' => 'Take students to the assembly point.'],
            ],
        ];
    }

    public function listProtocols(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->ensureDefaultEmergencyTypes($tenantId);
        $query = EmergencyProtocol::where('tenant_id', $tenantId)->with(['emergencyType', 'reviewer']);
        if (! empty($filters['emergency_type_id'])) {
            $query->where('emergency_type_id', $filters['emergency_type_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'like', '%'.$search.'%')
                    ->orWhere('protocol_code', 'like', '%'.$search.'%')
                    ->orWhere('trigger_conditions', 'like', '%'.$search.'%');
            });
        }
        if (! empty($filters['review_overdue'])) {
            $query->where(function ($inner) {
                $inner->whereNull('last_reviewed_date')
                    ->orWhere('last_reviewed_date', '<', now()->subMonths(6)->toDateString());
            });
        }
        $paginator = $query->orderByDesc('updated_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (EmergencyProtocol $protocol) => $this->protocolPayload($protocol));

        return $paginator;
    }

    public function showProtocol(string $tenantId, string $id): array
    {
        return $this->protocolPayload($this->findEmergencyProtocol($tenantId, $id), true);
    }

    protected function normalizeProtocolPayload(string $tenantId, array $data, ?string $existingId = null): array
    {
        $fields = [
            'name', 'trigger_conditions', 'immediate_actions', 'recovery_procedures', 'post_incident_reporting',
            'steps', 'responsible_persons', 'communication_chain', 'assembly_points', 'evacuation_routes',
            'resource_locations', 'external_contacts',
        ];
        $payload = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        if (array_key_exists('emergency_type_id', $data)) {
            if ($data['emergency_type_id'] === null) {
                $this->fail('emergency_type_id', 'The emergency type field is required.');
            }
            $type = $this->findEmergencyType($tenantId, (string) $data['emergency_type_id']);
            $payload['emergency_type_id'] = $type->id;
        }
        if (array_key_exists('status', $data)) {
            if (! in_array($data['status'], EmergencyProtocol::STATUSES, true)) {
                $this->fail('status', 'Invalid protocol status.');
            }
            $payload['status'] = $data['status'];
        }
        if (array_key_exists('last_reviewed_date', $data)) {
            $payload['last_reviewed_date'] = $data['last_reviewed_date'];
        }
        if (! empty($data['steps']) && is_array($data['steps'])) {
            $normalized = [];
            foreach (array_values($data['steps']) as $index => $step) {
                if (is_string($step)) {
                    $normalized[] = ['step' => $index + 1, 'instruction' => $step];
                } elseif (is_array($step)) {
                    $normalized[] = [
                        'step' => (int) ($step['step'] ?? $index + 1),
                        'instruction' => (string) ($step['instruction'] ?? $step['text'] ?? ''),
                    ];
                }
            }
            $payload['steps'] = $normalized;
        }

        return $payload;
    }

    protected function protocolSnapshot(EmergencyProtocol $protocol): array
    {
        return [
            'protocol_code' => $protocol->protocol_code,
            'name' => $protocol->name,
            'emergency_type_id' => $protocol->emergency_type_id,
            'version' => $protocol->version,
            'status' => $protocol->status,
            'trigger_conditions' => $protocol->trigger_conditions,
            'immediate_actions' => $protocol->immediate_actions,
            'steps' => $protocol->steps,
            'responsible_persons' => $protocol->responsible_persons,
            'communication_chain' => $protocol->communication_chain,
            'assembly_points' => $protocol->assembly_points,
            'evacuation_routes' => $protocol->evacuation_routes,
            'resource_locations' => $protocol->resource_locations,
            'external_contacts' => $protocol->external_contacts,
            'recovery_procedures' => $protocol->recovery_procedures,
            'post_incident_reporting' => $protocol->post_incident_reporting,
            'last_reviewed_date' => $protocol->last_reviewed_date?->toDateString(),
            'published_at' => $protocol->published_at?->toIso8601String(),
        ];
    }

    public function createProtocol(string $tenantId, array $data, User $actor): array
    {
        $this->ensureDefaultEmergencyTypes($tenantId);
        $payload = $this->normalizeProtocolPayload($tenantId, $data);
        $now = now();
        $payload['tenant_id'] = $tenantId;
        $payload['protocol_code'] = ! empty($data['protocol_code'])
            ? Str::upper(Str::limit(Str::slug((string) $data['protocol_code'], '-'), 40, ''))
            : $this->nextNumber(EmergencyProtocol::class, $tenantId, 'protocol_code', 'EPR-'.$now->format('Y').'-');
        if (EmergencyProtocol::where('tenant_id', $tenantId)->where('protocol_code', $payload['protocol_code'])->exists()) {
            $this->fail('protocol_code', 'A protocol with this code already exists.');
        }
        $payload['version'] = 1;
        $payload['status'] = $payload['status'] ?? 'draft';
        $payload['published_at'] = $payload['status'] === 'published' ? $now : null;
        if (! empty($data['last_reviewed_date'])) {
            $payload['reviewed_by'] = $actor->id;
        }
        $payload['created_by'] = $actor->id;
        $payload['updated_by'] = $actor->id;
        $protocol = EmergencyProtocol::create($payload);

        $type = $protocol->emergency_type_id ? EmergencyType::where('tenant_id', $tenantId)->find($protocol->emergency_type_id) : null;
        if ($type && ! $type->default_protocol_id) {
            $type->default_protocol_id = $protocol->id;
            $type->save();
        }

        return $this->protocolPayload($protocol->fresh(), true);
    }

    public function updateProtocol(string $tenantId, string $id, array $data, User $actor): array
    {
        $protocol = $this->findEmergencyProtocol($tenantId, $id);
        if ($protocol->status === 'archived') {
            $this->fail('status', 'Archived protocols cannot be updated.');
        }
        $payload = $this->normalizeProtocolPayload($tenantId, $data);
        $contentFields = [
            'name', 'emergency_type_id', 'trigger_conditions', 'immediate_actions', 'steps',
            'responsible_persons', 'communication_chain', 'assembly_points', 'evacuation_routes',
            'resource_locations', 'external_contacts', 'recovery_procedures', 'post_incident_reporting',
        ];
        $changed = false;
        foreach ($contentFields as $field) {
            if (array_key_exists($field, $payload)) {
                $old = $protocol->{$field};
                $new = $payload[$field];
                if (is_array($old) || is_array($new)) {
                    $different = json_encode($old) !== json_encode($new);
                } elseif ($old instanceof \DateTimeInterface) {
                    $different = $old->format('Y-m-d') !== (string) $new;
                } else {
                    $different = (string) $old !== (string) $new;
                }
                if ($different) {
                    $changed = true;
                    break;
                }
            }
        }
        $previousVersion = (int) $protocol->version;
        $result = null;
        if ($changed) {
            EmergencyProtocolVersion::updateOrCreate(
                ['protocol_id' => $protocol->id, 'version' => $protocol->version],
                [
                    'tenant_id' => $tenantId,
                    'snapshot' => $this->protocolSnapshot($protocol),
                    'change_summary' => $data['change_summary'] ?? 'Protocol updated',
                    'archived_by' => $actor->id,
                    'archived_at' => now(),
                ]
            );
        }
        foreach ($payload as $field => $value) {
            $protocol->{$field} = $value;
        }
        if ($changed) {
            $protocol->version = $previousVersion + 1;
        }
        if ($protocol->status === 'published' && ! $protocol->published_at) {
            $protocol->published_at = now();
        }
        if (array_key_exists('last_reviewed_date', $data)) {
            $protocol->reviewed_by = $actor->id;
        }
        $protocol->updated_by = $actor->id;
        $protocol->save();

        if ($changed) {
            $result = $this->notifyProtocolUpdated($protocol, $previousVersion, (string) ($data['change_summary'] ?? 'Protocol updated'));
        }

        $response = $this->protocolPayload($protocol->fresh(), true);
        if ($changed) {
            $response['notification_result'] = $result;
        }

        return $response;
    }

    public function publishProtocol(string $tenantId, string $id, User $actor): array
    {
        $protocol = $this->findEmergencyProtocol($tenantId, $id);
        if ($protocol->status === 'archived') {
            $this->fail('status', 'Archived protocols cannot be published.');
        }
        $wasPublished = $protocol->status === 'published';
        $protocol->status = 'published';
        if (! $protocol->published_at) {
            $protocol->published_at = now();
        }
        $protocol->updated_by = $actor->id;
        $protocol->save();
        $result = $this->notifyProtocolUpdated($protocol->fresh(), (int) $protocol->version, $wasPublished ? 'Protocol re-published' : 'Protocol published');
        $response = $this->protocolPayload($protocol->fresh(), true);
        $response['notification_result'] = $result;

        return $response;
    }

    protected function notifyProtocolUpdated(EmergencyProtocol $protocol, int $previousVersion, string $summary): array
    {
        $protocol->loadMissing('emergencyType');
        $now = now();
        $variables = [
            'protocol_name' => $protocol->name,
            'protocol_code' => $protocol->protocol_code,
            'emergency_type' => $protocol->emergencyType?->name ?? 'Emergency',
            'version' => (string) $protocol->version,
            'previous_version' => (string) $previousVersion,
            'changes_summary' => $summary,
            'last_reviewed_date' => $protocol->last_reviewed_date?->format('d M Y') ?? '-',
            'school_name' => $this->emergencySchoolName($protocol->tenant_id),
            'time' => $now->format('h:i A'),
            'date' => $now->format('d M Y'),
            'subject' => 'Emergency Protocol Updated - '.$protocol->name,
            'message' => 'Emergency protocol '.$protocol->name.' updated to version '.$protocol->version.'. '.$summary,
        ];

        return $this->notifyEmergency($protocol->tenant_id, 'emergency.protocol_updated', $variables, $this->emergencyStaffUserIds($protocol->tenant_id));
    }

    public function deleteProtocol(string $tenantId, string $id): array
    {
        $protocol = $this->findEmergencyProtocol($tenantId, $id);
        EmergencyType::where('tenant_id', $tenantId)->where('default_protocol_id', $protocol->id)->update(['default_protocol_id' => null]);
        $protocol->delete();

        return ['deleted' => true];
    }

    public function versions(string $tenantId, string $id): array
    {
        $protocol = $this->findEmergencyProtocol($tenantId, $id);
        $versions = EmergencyProtocolVersion::where('tenant_id', $tenantId)
            ->where('protocol_id', $protocol->id)
            ->with('archiver')
            ->orderByDesc('version')
            ->get();

        return [
            'protocol' => [
                'id' => $protocol->id,
                'protocol_code' => $protocol->protocol_code,
                'name' => $protocol->name,
                'current_version' => $protocol->version,
                'status' => $protocol->status,
            ],
            'versions' => $versions->map(fn (EmergencyProtocolVersion $version) => $this->protocolVersionPayload($version))->all(),
            'total' => $versions->count(),
        ];
    }

    public function reviewProtocol(string $tenantId, string $id, array $data, User $actor): array
    {
        $protocol = $this->findEmergencyProtocol($tenantId, $id);
        $protocol->last_reviewed_date = ! empty($data['last_reviewed_date']) ? $data['last_reviewed_date'] : now()->toDateString();
        $protocol->reviewed_by = $actor->id;
        $protocol->updated_by = $actor->id;
        $protocol->save();

        return $this->protocolPayload($protocol->fresh(), true);
    }

    public function acknowledgements(string $tenantId, string $id): array
    {
        $protocol = $this->findEmergencyProtocol($tenantId, $id);
        $acks = EmergencyProtocolAcknowledgement::where('tenant_id', $tenantId)
            ->where('protocol_id', $protocol->id)
            ->with('user')
            ->orderByDesc('acknowledged_at')
            ->get();
        $staffIds = $this->emergencyStaffUserIds($tenantId);
        $currentAckUserIds = $acks->where('protocol_version', $protocol->version)->pluck('user_id')->unique()->values()->all();
        $missingIds = array_values(array_diff($staffIds, $currentAckUserIds));
        $missing = User::where('tenant_id', $tenantId)
            ->whereIn('id', $missingIds)
            ->get(['id', 'name_en', 'name_bn', 'user_type', 'email'])
            ->map(fn (User $user) => [
                'user_id' => $user->id,
                'user_name' => $this->emergencyDisplayName($user),
                'user_type' => $user->user_type,
                'email' => $user->email,
            ])
            ->all();

        return [
            'protocol_id' => $protocol->id,
            'protocol_name' => $protocol->name,
            'protocol_code' => $protocol->protocol_code,
            'current_version' => $protocol->version,
            'staff_expected_count' => count($staffIds),
            'acknowledged_count' => count($currentAckUserIds),
            'pending_count' => count($missingIds),
            'acknowledgements' => $acks->map(fn (EmergencyProtocolAcknowledgement $ack) => [
                'id' => $ack->id,
                'protocol_version' => $ack->protocol_version,
                'user_id' => $ack->user_id,
                'user_name' => $this->emergencyDisplayName($ack->user),
                'user_type' => $ack->user?->user_type,
                'acknowledged_at' => $ack->acknowledged_at?->toIso8601String(),
                'ip_address' => $ack->ip_address,
            ])->all(),
            'pending_users' => $missing,
        ];
    }

    public function acknowledge(string $tenantId, string $id, User $actor): array
    {
        if (in_array($actor->user_type, ['student', 'parent'], true)) {
            $this->fail('user', 'Permission denied: only staff members can acknowledge protocols.');
        }
        $protocol = $this->findEmergencyProtocol($tenantId, $id);
        if ($protocol->status !== 'published') {
            $this->fail('status', 'Only published protocols can be acknowledged.');
        }
        $ip = app()->bound('request') ? request()->ip() : null;
        $ack = EmergencyProtocolAcknowledgement::updateOrCreate(
            [
                'protocol_id' => $protocol->id,
                'user_id' => $actor->id,
                'protocol_version' => $protocol->version,
            ],
            [
                'tenant_id' => $tenantId,
                'acknowledged_at' => now(),
                'ip_address' => $ip,
            ]
        );

        return [
            'acknowledgement' => [
                'id' => $ack->id,
                'protocol_id' => $ack->protocol_id,
                'protocol_version' => $ack->protocol_version,
                'user_id' => $ack->user_id,
                'user_name' => $this->emergencyDisplayName($actor),
                'acknowledged_at' => $ack->acknowledged_at?->toIso8601String(),
            ],
            'summary' => $this->acknowledgements($tenantId, $protocol->id),
        ];
    }

    public function quickReference(string $tenantId, string $id, string $format = 'card', string $language = 'en'): array
    {
        $protocol = $this->findEmergencyProtocol($tenantId, $id);
        if (! array_key_exists($format, self::QUICK_REFERENCE_FORMATS)) {
            $this->fail('format', 'Invalid quick reference format. Use card, poster or guide.');
        }
        if (! array_key_exists($language, self::LANGUAGES)) {
            $this->fail('language', 'Invalid language. Use bn or en.');
        }
        $protocol->loadMissing('emergencyType');
        $labels = $this->quickReferenceLabels($language);
        $typeName = $language === 'bn' && $protocol->emergencyType?->name_bn
            ? $protocol->emergencyType->name_bn
            : ($protocol->emergencyType?->name ?? 'Emergency');
        $sections = [
            'trigger_conditions' => $this->quickReferenceText($protocol->trigger_conditions, $labels),
            'immediate_actions' => $this->quickReferenceText($protocol->immediate_actions, $labels),
            'steps' => collect((array) ($protocol->steps ?? []))->map(fn ($step) => [
                'step' => (int) ($step['step'] ?? 0),
                'instruction' => (string) ($step['instruction'] ?? ''),
            ])->values()->all(),
            'responsible_persons' => (array) ($protocol->responsible_persons ?? []),
            'communication_chain' => (array) ($protocol->communication_chain ?? []),
            'assembly_points' => (array) ($protocol->assembly_points ?? []),
            'evacuation_routes' => (array) ($protocol->evacuation_routes ?? []),
            'resource_locations' => (array) ($protocol->resource_locations ?? []),
            'external_contacts' => (array) ($protocol->external_contacts ?? []),
            'recovery_procedures' => $protocol->recovery_procedures,
            'post_incident_reporting' => $protocol->post_incident_reporting,
        ];
        $html = $this->quickReferenceHtml($protocol, $typeName, $format, $labels, $sections);

        return [
            'protocol_id' => $protocol->id,
            'protocol_code' => $protocol->protocol_code,
            'protocol_name' => $protocol->name,
            'emergency_type_name' => $typeName,
            'emergency_type_color' => $protocol->emergencyType?->color_code,
            'emergency_type_icon' => $protocol->emergencyType?->icon,
            'version' => $protocol->version,
            'last_reviewed_date' => $protocol->last_reviewed_date?->toDateString(),
            'format' => $format,
            'format_label' => self::QUICK_REFERENCE_FORMATS[$format],
            'language' => $language,
            'language_label' => self::LANGUAGES[$language],
            'labels' => $labels,
            'sections' => $sections,
            'offline_ready' => $format === 'guide',
            'print_html' => $html,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    protected function quickReferenceLabels(string $language): array
    {
        if ($language === 'bn') {
            return [
                'title' => 'জরুরি প্রোটোকল',
                'type' => 'ধরন',
                'version' => 'সংস্করণ',
                'reviewed' => 'সর্বশেষ পর্যালোচনা',
                'trigger' => 'ট্রিগার শর্তাবলি',
                'immediate' => 'প্রথম ৫ মিনিটের করণীয়',
                'steps' => 'ধাপে ধাপে নির্দেশনা',
                'responsible' => 'দায়িত্বপ্রাপ্ত ব্যক্তিবর্গ',
                'chain' => 'যোগাযোগ চেইন',
                'assembly' => 'সমাবেশ স্থল',
                'evacuation' => 'সর্বোচ্চ স্থানান্তর পথ',
                'resources' => 'সরঞ্জামের অবস্থান',
                'external' => 'বাহ্যিক যোগাযোগ',
                'recovery' => 'পুনরুদ্ধার পদ্ধতি',
                'reporting' => 'পরবর্তী রিপোর্টিং',
                'step' => 'ধাপ',
                'generated' => 'তৈরি হয়েছে',
            ];
        }

        return [
            'title' => 'Emergency Protocol Quick Reference',
            'type' => 'Emergency Type',
            'version' => 'Version',
            'reviewed' => 'Last Reviewed',
            'trigger' => 'Trigger Conditions',
            'immediate' => 'Immediate Actions (First 5 Minutes)',
            'steps' => 'Step-by-Step Instructions',
            'responsible' => 'Responsible Persons',
            'chain' => 'Communication Chain',
            'assembly' => 'Assembly Points',
            'evacuation' => 'Evacuation Routes',
            'resources' => 'Resource Locations',
            'external' => 'External Contacts',
            'recovery' => 'Recovery Procedures',
            'reporting' => 'Post-Incident Reporting',
            'step' => 'Step',
            'generated' => 'Generated',
        ];
    }

    protected function quickReferenceText(?string $text, array $labels): string
    {
        return trim((string) $text);
    }

    protected function esc($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected function quickReferenceHtml(EmergencyProtocol $protocol, string $typeName, string $format, array $labels, array $sections): string
    {
        $e = fn ($value) => $this->esc($value);
        $title = $e($labels['title']);
        $type = $e($typeName);
        $name = $e($protocol->name);
        $color = $e($protocol->emergencyType?->color_code ?: '#DC2626');
        $version = $e($protocol->version);
        $reviewed = $e($protocol->last_reviewed_date?->toDateString() ?? '-');
        $style = $format === 'poster'
            ? 'body{font-family:Arial,sans-serif;margin:24px;color:#111}h1{color:'.$color.';margin:0 0 4px}h2{border-bottom:2px solid '.$color.';padding-bottom:3px;margin-top:18px;font-size:16px}.meta{background:#f3f4f6;padding:8px;border-radius:6px;font-size:13px}ol,ul{margin:6px 0 0 22px;line-height:1.5}.badge{display:inline-block;background:'.$color.';color:#fff;padding:3px 8px;border-radius:4px;font-size:12px;margin-right:6px}'
            : 'body{font-family:Arial,sans-serif;margin:10px;color:#111;font-size:11px}h1{font-size:16px;color:'.$color.';margin:0}h2{font-size:11px;text-transform:uppercase;border-bottom:1px solid '.$color.';margin:6px 0 3px}.meta{font-size:10px;margin:4px 0}ol,ul{margin:3px 0 0 16px;line-height:1.35}.badge{display:inline-block;background:'.$color.';color:#fff;padding:2px 6px;border-radius:3px;font-size:10px;margin-right:4px}';
        $html = '<!DOCTYPE html><html lang="'.($protocol->emergencyType?->name_bn && $labels['title'] !== 'Emergency Protocol Quick Reference' ? 'bn' : 'en').'"><head><meta charset="utf-8"><title>'.$title.' - '.$name.'</title><style>'.$style.'</style></head><body>';
        $html .= '<h1>'.$title.'</h1><div><span class="badge">'.$type.'</span><span class="badge">v'.$version.'</span></div>';
        $html .= '<p class="meta"><strong>'.$name.'</strong> ('.$e($protocol->protocol_code).')<br>'.$e($labels['reviewed']).': '.$reviewed.' | '.$e($labels['generated']).': '.$e(now()->format('d M Y H:i')).'</p>';
        if ($sections['trigger_conditions'] !== '') {
            $html .= '<h2>'.$e($labels['trigger']).'</h2><p>'.$e($sections['trigger_conditions']).'</p>';
        }
        if ($sections['immediate_actions'] !== '') {
            $html .= '<h2>'.$e($labels['immediate']).'</h2><p>'.$e($sections['immediate_actions']).'</p>';
        }
        if ($sections['steps']) {
            $html .= '<h2>'.$e($labels['steps']).'</h2><ol>';
            foreach ($sections['steps'] as $step) {
                $html .= '<li>'.$e($step['instruction']).'</li>';
            }
            $html .= '</ol>';
        }
        if ($sections['responsible_persons']) {
            $html .= '<h2>'.$e($labels['responsible']).'</h2><ul>';
            foreach ($sections['responsible_persons'] as $role => $value) {
                $label = ucwords(str_replace('_', ' ', (string) $role));
                if (is_array($value)) {
                    $parts = [];
                    foreach ($value as $entry) {
                        $parts[] = is_array($entry) ? ($entry['name'] ?? $entry['role'] ?? json_encode($entry)) : (string) $entry;
                    }
                    $value = implode(', ', $parts);
                }
                $html .= '<li><strong>'.$e($label).':</strong> '.$e($value).'</li>';
            }
            $html .= '</ul>';
        }
        if ($sections['communication_chain']) {
            $html .= '<h2>'.$e($labels['chain']).'</h2><ol>';
            foreach ($sections['communication_chain'] as $step) {
                $line = is_array($step) ? implode(' | ', array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $step)) : (string) $step;
                $html .= '<li>'.$e($line).'</li>';
            }
            $html .= '</ol>';
        }
        if ($sections['assembly_points']) {
            $html .= '<h2>'.$e($labels['assembly']).'</h2><ul>';
            foreach ($sections['assembly_points'] as $point) {
                if (is_array($point)) {
                    $line = ($point['name'] ?? '').' - '.($point['location'] ?? '').(isset($point['map_url']) ? ' ('.$point['map_url'].')' : '');
                    $html .= '<li>'.$e($line).'</li>';
                } else {
                    $html .= '<li>'.$e($point).'</li>';
                }
            }
            $html .= '</ul>';
        }
        if ($sections['evacuation_routes']) {
            $html .= '<h2>'.$e($labels['evacuation']).'</h2><ul>';
            foreach ($sections['evacuation_routes'] as $route) {
                if (is_array($route)) {
                    $line = ($route['name'] ?? '').' - '.($route['route'] ?? '').(isset($route['map_url']) ? ' ('.$route['map_url'].')' : '');
                    $html .= '<li>'.$e($line).'</li>';
                } else {
                    $html .= '<li>'.$e($route).'</li>';
                }
            }
            $html .= '</ul>';
        }
        if ($sections['resource_locations']) {
            $html .= '<h2>'.$e($labels['resources']).'</h2><ul>';
            foreach ($sections['resource_locations'] as $resource) {
                if (is_array($resource)) {
                    $line = ($resource['resource'] ?? '').' - '.($resource['location'] ?? '').(isset($resource['quantity']) ? ' (x'.$resource['quantity'].')' : '');
                    $html .= '<li>'.$e($line).'</li>';
                } else {
                    $html .= '<li>'.$e($resource).'</li>';
                }
            }
            $html .= '</ul>';
        }
        if ($sections['external_contacts']) {
            $html .= '<h2>'.$e($labels['external']).'</h2><ul>';
            foreach ($sections['external_contacts'] as $contact) {
                if (is_array($contact)) {
                    $line = ($contact['service'] ?? $contact['name'] ?? '').' - '.($contact['phone'] ?? '');
                    $html .= '<li>'.$e($line).'</li>';
                } else {
                    $html .= '<li>'.$e($contact).'</li>';
                }
            }
            $html .= '</ul>';
        }
        if ($sections['recovery_procedures']) {
            $html .= '<h2>'.$e($labels['recovery']).'</h2><p>'.$e($sections['recovery_procedures']).'</p>';
        }
        if ($sections['post_incident_reporting']) {
            $html .= '<h2>'.$e($labels['reporting']).'</h2><p>'.$e($sections['post_incident_reporting']).'</p>';
        }
        $html .= '</body></html>';

        return $html;
    }
}
