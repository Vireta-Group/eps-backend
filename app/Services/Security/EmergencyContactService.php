<?php

namespace App\Services\Security;

use App\Models\EmergencyContactCall;
use App\Models\EmergencyContactEntry;
use App\Models\EmergencySpeedDial;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use App\Services\Security\Concerns\EmergencyHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;

class EmergencyContactService
{
    use EmergencyHelpers;

    public const REMINDER_INTERVAL_MONTHS = 6;

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    public function meta(): array
    {
        $grouped = [];
        foreach (EmergencyContactEntry::CATEGORIES as $category => $label) {
            $grouped[$category] = ['label' => $label, 'types' => []];
        }
        foreach (EmergencyContactEntry::CONTACT_TYPES as $type => $label) {
            $category = match ($type) {
                'fire_service', 'police_station', 'hospital_clinic', 'ambulance_service', 'gas_authority',
                'electricity_authority', 'water_authority', 'civil_defense' => 'external',
                'school_owner_chairman', 'managing_committee_member', 'legal_advisor' => 'management',
                default => 'internal',
            };
            $grouped[$category]['types'][] = ['value' => $type, 'label' => $label];
        }

        return [
            'categories' => EmergencyContactEntry::CATEGORIES,
            'contact_types' => EmergencyContactEntry::CONTACT_TYPES,
            'contact_types_by_category' => $grouped,
            'availabilities' => EmergencyContactEntry::AVAILABILITIES,
            'reminder_interval_months' => self::REMINDER_INTERVAL_MONTHS,
            'availability_options' => [
                '24_7' => '24/7 Available',
                'office_hours' => 'Office Hours',
                'custom' => 'Custom',
            ],
        ];
    }

    public function listContacts(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EmergencyContactEntry::where('tenant_id', $tenantId)->with(['speedDial', 'calls']);
        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        if (! empty($filters['contact_type'])) {
            $query->where('contact_type', $filters['contact_type']);
        }
        if (! empty($filters['availability'])) {
            $query->where('availability', $filters['availability']);
        }
        if (array_key_exists('is_active', $filters) && $filters['is_active'] !== null) {
            $query->where('is_active', (bool) $filters['is_active']);
        }
        if (! empty($filters['update_status'])) {
            $cutoff = now()->subMonths(self::REMINDER_INTERVAL_MONTHS)->toDateString();
            if ($filters['update_status'] === 'overdue') {
                $query->where(function ($inner) use ($cutoff) {
                    $inner->whereNull('last_updated_date')->orWhere('last_updated_date', '<', $cutoff);
                });
            } elseif ($filters['update_status'] === 'up_to_date') {
                $query->whereNotNull('last_updated_date')->where('last_updated_date', '>=', $cutoff);
            }
        }
        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'like', '%'.$search.'%')
                    ->orWhere('designation', 'like', '%'.$search.'%')
                    ->orWhere('organization', 'like', '%'.$search.'%')
                    ->orWhere('primary_phone', 'like', '%'.$search.'%')
                    ->orWhere('secondary_phone', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%');
            });
        }
        $paginator = $query->orderBy('category')->orderBy('sort_order')->orderBy('name')->paginate($perPage);
        $paginator->getCollection()->transform(fn (EmergencyContactEntry $contact) => $this->contactPayload($contact));

        return $paginator;
    }

    public function showContact(string $tenantId, string $id): array
    {
        return $this->contactPayload($this->findEmergencyContact($tenantId, $id));
    }

    protected function normalizeContactData(string $tenantId, array $data, bool $creating): array
    {
        $status = $data['update_status'] ?? null;
        if ($status === null && ! empty($data['category']) && ! array_key_exists($data['category'], EmergencyContactEntry::CATEGORIES)) {
            $this->fail('category', 'Invalid emergency contact category.');
        }
        if (! empty($data['contact_type']) && ! array_key_exists($data['contact_type'], EmergencyContactEntry::CONTACT_TYPES)) {
            $this->fail('contact_type', 'Invalid emergency contact type.');
        }
        if (! empty($data['availability']) && ! array_key_exists($data['availability'], EmergencyContactEntry::AVAILABILITIES)) {
            $this->fail('availability', 'Invalid availability option.');
        }
        $fields = [
            'category', 'contact_type', 'name', 'designation', 'organization', 'primary_phone',
            'secondary_phone', 'email', 'address', 'response_time', 'availability',
            'backup_contact_name', 'backup_contact_phone', 'sort_order', 'is_active', 'notes',
        ];
        $payload = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        if ($creating) {
            $payload['last_updated_date'] = $data['last_updated_date'] ?? now()->toDateString();
            $payload['is_active'] = $payload['is_active'] ?? true;
            $payload['availability'] = $payload['availability'] ?? '24_7';
            $payload['sort_order'] = $payload['sort_order'] ?? 0;
        } else {
            $payload['last_updated_date'] = $data['last_updated_date'] ?? now()->toDateString();
        }

        return $payload;
    }

    public function createContact(string $tenantId, array $data, User $actor): array
    {
        $payload = $this->normalizeContactData($tenantId, $data, true);
        $payload['tenant_id'] = $tenantId;
        $payload['created_by'] = $actor->id;
        $payload['updated_by'] = $actor->id;
        $contact = EmergencyContactEntry::create($payload);
        if (! empty($data['in_speed_dial'])) {
            EmergencySpeedDial::updateOrCreate(
                ['tenant_id' => $tenantId, 'contact_id' => $contact->id],
                [
                    'label' => $data['speed_dial_label'] ?? $contact->name,
                    'dial_order' => (int) ($data['dial_order'] ?? 0),
                    'is_active' => true,
                    'created_by' => $actor->id,
                ]
            );
        }

        return $this->contactPayload($contact->fresh());
    }

    public function updateContact(string $tenantId, string $id, array $data, User $actor): array
    {
        $contact = $this->findEmergencyContact($tenantId, $id);
        $payload = $this->normalizeContactData($tenantId, $data, false);
        foreach ($payload as $field => $value) {
            $contact->{$field} = $value;
        }
        $contact->last_reminder_sent_at = null;
        $contact->updated_by = $actor->id;
        $contact->save();

        return $this->contactPayload($contact->fresh());
    }

    public function deleteContact(string $tenantId, string $id): array
    {
        $contact = $this->findEmergencyContact($tenantId, $id);
        $contact->delete();

        return ['deleted' => true];
    }

    public function offlineList(string $tenantId): array
    {
        $contacts = EmergencyContactEntry::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with(['speedDial', 'calls'])
            ->orderBy('category')
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return [
            'offline_ready' => true,
            'generated_at' => now()->toIso8601String(),
            'total' => $contacts->count(),
            'contacts' => $contacts->map(fn (EmergencyContactEntry $contact) => $this->contactPayload($contact))->all(),
        ];
    }

    public function contactListDocument(string $tenantId, array $filters = []): array
    {
        $query = EmergencyContactEntry::where('tenant_id', $tenantId)->where('is_active', true);
        if (! empty($filters['category'])) {
            $query->where('category', $filters['category']);
        }
        $contacts = $query->orderBy('category')->orderBy('sort_order')->orderBy('name')->get();
        $rows = $contacts->map(fn (EmergencyContactEntry $contact) => $this->contactPayload($contact))->all();
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row['category']][] = $row;
        }
        $html = $this->contactListHtml($tenantId, $groups);

        return [
            'document_type' => 'emergency_contact_list_pdf',
            'title' => 'Emergency Contact List - '.$this->emergencySchoolName($tenantId),
            'generated_at' => now()->toIso8601String(),
            'total' => count($rows),
            'contacts' => $rows,
            'print_html' => $html,
        ];
    }

    protected function esc($value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    protected function contactListHtml(string $tenantId, array $groups): string
    {
        $e = fn ($value) => $this->esc($value);
        $school = $e($this->emergencySchoolName($tenantId));
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Emergency Contact List</title><style>body{font-family:Arial,sans-serif;margin:24px;color:#111}h1{margin:0 0 4px;color:#b91c1c}h2{margin-top:22px;border-bottom:2px solid #b91c1c;padding-bottom:4px;font-size:17px}table{width:100%;border-collapse:collapse;margin-top:8px;font-size:12px}th,td{border:1px solid #d1d5db;padding:6px;text-align:left;vertical-align:top}th{background:#f3f4f6}small{color:#6b7280}</style></head><body>';
        $html .= '<h1>Emergency Contact List</h1><div>'.$school.' | Generated: '.$e(now()->format('d M Y H:i')).'</div>';
        foreach (EmergencyContactEntry::CATEGORIES as $category => $label) {
            $items = $groups[$category] ?? [];
            if (! $items) {
                continue;
            }
            $html .= '<h2>'.$e($label).'</h2><table><thead><tr><th>Name / Designation</th><th>Primary Phone</th><th>Secondary Phone</th><th>Email</th><th>Response Time</th><th>Availability</th><th>Backup</th><th>Address</th></tr></thead><tbody>';
            foreach ($items as $item) {
                $html .= '<tr><td><strong>'.$e($item['name']).'</strong><br>'.$e($item['designation'] ?? '').' '.($item['organization'] ? '- '.$e($item['organization']) : '').'</td>'
                    .'<td>'.$e($item['primary_phone']).'</td><td>'.$e($item['secondary_phone'] ?? '').'</td><td>'.$e($item['email'] ?? '').'</td>'
                    .'<td>'.$e($item['response_time'] ?? '').'</td><td>'.$e($item['availability_label'] ?? '').'</td>'
                    .'<td>'.trim($e(($item['backup_contact_name'] ?? '').' '.($item['backup_contact_phone'] ?? ''))).'</td><td>'.$e($item['address'] ?? '').'</td></tr>';
            }
            $html .= '</tbody></table>';
        }
        $html .= '<p><small>Emergency numbers: Fire Service 199, Police 999, Ambulance 199.</small></p></body></html>';

        return $html;
    }

    public function dial(string $tenantId, string $id, array $data, User $actor): array
    {
        $contact = $this->findEmergencyContact($tenantId, $id);
        if (! $contact->is_active) {
            $this->fail('contact', 'This emergency contact is inactive.');
        }
        EmergencyContactCall::create([
            'tenant_id' => $tenantId,
            'contact_id' => $contact->id,
            'user_id' => $actor->id,
            'called_at' => now(),
            'notes' => $data['notes'] ?? null,
        ]);

        return $this->contactPayload($contact->fresh());
    }

    public function quickAccess(string $tenantId): array
    {
        return [
            'generated_at' => now()->toIso8601String(),
            'top_contacts' => EmergencyContactEntry::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->with(['speedDial', 'calls'])
                ->orderByDesc('sort_order')
                ->orderBy('name')
                ->limit(10)
                ->get()
                ->map(fn (EmergencyContactEntry $contact) => $this->contactPayload($contact))
                ->all(),
            'speed_dials' => $this->speedDialItems($tenantId),
        ];
    }

    public function dashboard(string $tenantId): array
    {
        $status = $this->updateStatus($tenantId);
        $categoryCounts = EmergencyContactEntry::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->pluck('total', 'category')
            ->all();

        return [
            'generated_at' => now()->toIso8601String(),
            'total_active_contacts' => EmergencyContactEntry::where('tenant_id', $tenantId)->where('is_active', true)->count(),
            'category_counts' => $categoryCounts,
            'top_contacts' => EmergencyContactEntry::where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->with(['speedDial', 'calls'])
                ->orderByDesc('sort_order')
                ->orderBy('name')
                ->limit(6)
                ->get()
                ->map(fn (EmergencyContactEntry $contact) => $this->contactPayload($contact))
                ->all(),
            'speed_dials' => $this->speedDialItems($tenantId),
            'most_called' => $this->mostCalled($tenantId, 5),
            'update_status' => $status,
        ];
    }

    // ===== Speed Dial =====

    protected function speedDialPayload(EmergencySpeedDial $dial): array
    {
        $dial->loadMissing('contact');
        $contactPayload = $dial->contact ? $this->contactPayload($dial->contact) : null;

        return [
            'id' => $dial->id,
            'contact_id' => $dial->contact_id,
            'label' => $dial->label,
            'dial_order' => $dial->dial_order,
            'is_active' => (bool) $dial->is_active,
            'dial_url' => $contactPayload['dial_url'] ?? null,
            'contact' => $contactPayload,
            'created_at' => $dial->created_at?->toIso8601String(),
        ];
    }

    protected function speedDialItems(string $tenantId): array
    {
        $dials = EmergencySpeedDial::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->with(['contact.speedDial', 'contact.calls'])
            ->orderBy('dial_order')
            ->orderBy('created_at')
            ->get();

        return $dials->map(fn (EmergencySpeedDial $dial) => $this->speedDialPayload($dial))->all();
    }

    public function listSpeedDials(string $tenantId): array
    {
        $dials = EmergencySpeedDial::where('tenant_id', $tenantId)
            ->with(['contact.speedDial', 'contact.calls'])
            ->orderBy('dial_order')
            ->orderBy('created_at')
            ->get();

        return [
            'items' => $dials->map(fn (EmergencySpeedDial $dial) => $this->speedDialPayload($dial))->all(),
            'total' => $dials->count(),
        ];
    }

    public function createSpeedDial(string $tenantId, array $data, User $actor): array
    {
        $contact = $this->findEmergencyContact($tenantId, (string) $data['contact_id']);
        $maxOrder = (int) EmergencySpeedDial::where('tenant_id', $tenantId)->max('dial_order');
        $dial = EmergencySpeedDial::updateOrCreate(
            ['tenant_id' => $tenantId, 'contact_id' => $contact->id],
            [
                'label' => $data['label'] ?? $contact->name,
                'dial_order' => (int) ($data['dial_order'] ?? $maxOrder + 1),
                'is_active' => (bool) ($data['is_active'] ?? true),
                'created_by' => $actor->id,
            ]
        );

        return $this->speedDialPayload($dial->fresh());
    }

    public function updateSpeedDial(string $tenantId, string $id, array $data): array
    {
        $dial = \Illuminate\Support\Str::isUuid($id) ? EmergencySpeedDial::where('tenant_id', $tenantId)->find($id) : null;
        if (! $dial) {
            abort(404);
        }
        foreach (['label', 'dial_order', 'is_active'] as $field) {
            if (array_key_exists($field, $data)) {
                $dial->{$field} = $field === 'dial_order' ? (int) $data[$field] : ($field === 'is_active' ? (bool) $data[$field] : $data[$field]);
            }
        }
        $dial->save();

        return $this->speedDialPayload($dial->fresh());
    }

    public function deleteSpeedDial(string $tenantId, string $id): array
    {
        $dial = \Illuminate\Support\Str::isUuid($id) ? EmergencySpeedDial::where('tenant_id', $tenantId)->find($id) : null;
        if (! $dial) {
            abort(404);
        }
        $dial->delete();

        return ['deleted' => true];
    }

    public function mostCalled(string $tenantId, int $limit = 10): array
    {
        $stats = EmergencyContactCall::where('tenant_id', $tenantId)
            ->selectRaw('contact_id, COUNT(*) as calls_count, MAX(called_at) as last_called_at')
            ->groupBy('contact_id')
            ->orderByDesc('calls_count')
            ->limit($limit)
            ->get();
        $contactIds = $stats->pluck('contact_id')->all();
        $contacts = EmergencyContactEntry::where('tenant_id', $tenantId)
            ->whereIn('id', $contactIds)
            ->with(['speedDial', 'calls'])
            ->get()
            ->keyBy('id');

        return $stats->map(function ($stat) use ($contacts) {
            $contact = $contacts->get($stat->contact_id);
            if (! $contact) {
                return null;
            }
            $payload = $this->contactPayload($contact);
            $payload['calls_count'] = (int) $stat->calls_count;
            $payload['last_called_at'] = $stat->last_called_at
                ? Carbon::parse($stat->last_called_at)->toIso8601String()
                : $payload['last_called_at'];

            return $payload;
        })->filter()->values()->all();
    }

    public function updateStatus(string $tenantId): array
    {
        $cutoff = now()->subMonths(self::REMINDER_INTERVAL_MONTHS)->toDateString();
        $contacts = EmergencyContactEntry::where('tenant_id', $tenantId)->where('is_active', true)->with(['speedDial', 'calls'])->get();
        $overdue = $contacts->filter(function (EmergencyContactEntry $contact) use ($cutoff) {
            return $contact->last_updated_date === null || $contact->last_updated_date->lt(Carbon::parse($cutoff));
        })->values();
        $upToDate = $contacts->count() - $overdue->count();
        $lastReminder = $contacts->filter(fn (EmergencyContactEntry $contact) => $contact->last_reminder_sent_at !== null)
            ->sortByDesc('last_reminder_sent_at')
            ->first()?->last_reminder_sent_at;

        return [
            'reminder_interval_months' => self::REMINDER_INTERVAL_MONTHS,
            'cutoff_date' => $cutoff,
            'total_active' => $contacts->count(),
            'up_to_date_count' => $upToDate,
            'overdue_count' => $overdue->count(),
            'compliance_percent' => $contacts->count() > 0 ? round(($upToDate / $contacts->count()) * 100, 2) : 100.0,
            'last_reminder_sent_at' => $lastReminder?->toIso8601String(),
            'overdue_contacts' => $overdue->map(function (EmergencyContactEntry $contact) {
                $payload = $this->contactPayload($contact);
                $payload['days_since_update'] = $contact->last_updated_date
                    ? (int) $contact->last_updated_date->diffInDays(now())
                    : null;

                return $payload;
            })->all(),
        ];
    }

    public function processUpdateReminders(?string $tenantId = null): array
    {
        $cutoff = now()->subMonths(self::REMINDER_INTERVAL_MONTHS);
        $query = EmergencyContactEntry::where('is_active', true)
            ->where(function ($inner) use ($cutoff) {
                $inner->whereNull('last_updated_date')->orWhere('last_updated_date', '<', $cutoff->toDateString());
            })
            ->where(function ($inner) use ($cutoff) {
                $inner->whereNull('last_reminder_sent_at')->orWhere('last_reminder_sent_at', '<', $cutoff);
            });
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }
        $due = $query->get();
        $tenants = $due->pluck('tenant_id')->unique()->values()->all();
        $reminders = 0;
        $notified = 0;

        foreach ($tenants as $tid) {
            $contacts = $due->where('tenant_id', $tid)->values();
            if ($contacts->isEmpty()) {
                continue;
            }
            $recipients = $this->emergencyManagementRecipients($tid);
            $listText = $contacts->map(fn (EmergencyContactEntry $contact) => $contact->name.' ('.$contact->primary_phone.')')->implode(', ');
            $oldest = $contacts->min(fn (EmergencyContactEntry $contact) => $contact->last_updated_date?->toDateString() ?? '0000-00-00');
            $schoolName = $this->emergencySchoolName($tid);
            $now = now();
            $variables = [
                'contacts_count' => (string) $contacts->count(),
                'contacts_list' => $listText,
                'oldest_update_date' => $oldest && $oldest !== '0000-00-00' ? $oldest : 'Never',
                'message' => $contacts->count().' emergency contact(s) have not been updated for 6 months. Please review and update.',
                'school_name' => $schoolName,
                'time' => $now->format('h:i A'),
                'date' => $now->format('d M Y'),
                'subject' => 'Emergency Contact Update Reminder',
            ];
            $result = $this->notifyEmergency($tid, 'emergency.contact_update_reminder', $variables, $recipients);
            EmergencyContactEntry::whereIn('id', $contacts->pluck('id')->all())->update(['last_reminder_sent_at' => $now]);
            $reminders += $contacts->count();
            $notified += (int) ($result['queued'] ?? 0);
        }

        return [
            'contacts_due' => $due->count(),
            'contacts_reminded' => $reminders,
            'notifications_queued' => $notified,
        ];
    }
}
