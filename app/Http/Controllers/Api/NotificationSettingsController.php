<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NotificationTemplate;
use App\Models\SystemNotification;
use App\Models\TenantSetting;
use App\Models\UserNotificationPreference;
use App\Services\Settings\NotificationDispatchService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('System Settings', weight: 82)]
class NotificationSettingsController extends Controller
{
    public function __construct(private readonly NotificationDispatchService $dispatcher) {}

    // ── ৩. Notification Settings ──────────────────────────────────────

    /**
     * Channel on/off matrix — Notification Type × Channel (SMS/Email/Push/WhatsApp)।
     */
    public function showChannels(Request $request): JsonResponse
    {
        $row = TenantSetting::where('tenant_id', $request->user()->tenant_id)
            ->where('group_key', 'notification')->first();

        $settings = (array) ($row?->settings ?? []);

        // Emergency Alert lock — বন্ধ করা যাবে না
        if (! isset($settings['channel_matrix']['emergency.alert'])) {
            $settings['channel_matrix']['emergency.alert'] = ['sms' => true, 'email' => true, 'push' => true, 'whatsapp' => true, 'locked' => true];
        }

        return response()->json(['status' => 'success', 'data' => $settings]);
    }

    public function updateChannels(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'channel_matrix' => ['sometimes', 'array'],
            'channel_matrix.*' => ['array'],
            'channel_matrix.*.sms' => ['sometimes', 'boolean'],
            'channel_matrix.*.email' => ['sometimes', 'boolean'],
            'channel_matrix.*.push' => ['sometimes', 'boolean'],
            'channel_matrix.*.whatsapp' => ['sometimes', 'boolean'],
            'min_required' => ['sometimes', 'array'], // Admin override করা যাবে না এমন minimum
            'min_required.*' => ['string'],
            'low_balance_threshold' => ['sometimes', 'integer', 'min:0'],
        ]);

        $row = TenantSetting::firstOrNew([
            'tenant_id' => $tenant->id,
            'group_key' => 'notification',
        ]);

        $old = $row->exists ? $row->settings : null;
        $settings = array_merge((array) ($row->settings ?? []), $validated);

        // Emergency alert কখনো বন্ধ করা যাবে না
        $matrix = $settings['channel_matrix'] ?? [];
        $matrix['emergency.alert'] = ['sms' => true, 'email' => true, 'push' => true, 'whatsapp' => true, 'locked' => true];
        $settings['channel_matrix'] = $matrix;

        $row->settings = $settings;
        $row->save();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'NotificationChannels', entityId: $row->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $settings]);
    }

    /**
     * Provider configuration (SMS gateway, SMTP, Firebase) — masked করে ফেরত আসে।
     */
    public function showProviders(Request $request): JsonResponse
    {
        $row = TenantSetting::where('tenant_id', $request->user()->tenant_id)
            ->where('group_key', 'notification')->first();

        $settings = (array) ($row?->settings ?? []);
        $masked = [];

        foreach (['sms_provider', 'email_provider', 'push_provider'] as $key) {
            $provider = $settings[$key] ?? null;

            if (! is_array($provider)) {
                $masked[$key] = null;
                continue;
            }

            $masked[$key] = collect($provider)->map(function ($value, $field) {
                if (is_string($value) && preg_match('/(key|token|password|secret|pass)/i', $field)) {
                    return $value === '' ? null : '••••••••';
                }

                return $value;
            })->all();
        }

        return response()->json(['status' => 'success', 'data' => $masked]);
    }

    public function updateProviders(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'sms_provider' => ['sometimes', 'array'],
            'sms_provider.provider' => ['required_with:sms_provider', 'string', 'in:ssl_wireless,twilio,infobip,custom'],
            'sms_provider.api_url' => ['sometimes', 'nullable', 'url'],
            'sms_provider.api_token' => ['sometimes', 'nullable', 'string'],
            'sms_provider.sid' => ['sometimes', 'nullable', 'string'],
            'sms_provider.token' => ['sometimes', 'nullable', 'string'],
            'sms_provider.from' => ['sometimes', 'nullable', 'string', 'max:30'],
            'sms_provider.sender_id' => ['sometimes', 'nullable', 'string', 'max:50'],
            'sms_provider.encoding' => ['sometimes', 'string', 'in:unicode,ascii'],
            'sms_provider.timeout' => ['sometimes', 'integer', 'min:5', 'max:60'],
            'sms_provider.retry_attempts' => ['sometimes', 'integer', 'min:0', 'max:10'],

            'email_provider' => ['sometimes', 'array'],
            'email_provider.provider' => ['required_with:email_provider', 'string', 'in:smtp,ses,gmail,sendgrid,mailgun,postmark'],
            'email_provider.host' => ['sometimes', 'nullable', 'string', 'max:200'],
            'email_provider.port' => ['sometimes', 'nullable', 'integer'],
            'email_provider.encryption' => ['sometimes', 'nullable', 'string', 'in:tls,ssl,none'],
            'email_provider.username' => ['sometimes', 'nullable', 'string', 'max:200'],
            'email_provider.password' => ['sometimes', 'nullable', 'string'],
            'email_provider.from_email' => ['sometimes', 'nullable', 'email'],
            'email_provider.from_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'email_provider.reply_to' => ['sometimes', 'nullable', 'email'],

            'push_provider' => ['sometimes', 'array'],
            'push_provider.project_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'push_provider.sender_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'push_provider.server_key' => ['sometimes', 'nullable', 'string'],
        ]);

        $row = TenantSetting::firstOrNew([
            'tenant_id' => $tenant->id,
            'group_key' => 'notification',
        ]);

        $settings = (array) ($row->settings ?? []);

        // Secret ফিল্ড empty এলে আগের মান রাখা হয় (masked থেকে re-save সমস্যা এড়াতে)
        foreach (['sms_provider', 'email_provider', 'push_provider'] as $key) {
            if (! isset($validated[$key])) {
                continue;
            }

            $incoming = $validated[$key];
            $existing = $settings[$key] ?? [];

            foreach ($incoming as $field => $value) {
                if ($value === null || $value === '••••••••') {
                    unset($incoming[$field]);
                }
            }

            $settings[$key] = array_merge($existing, $incoming);
        }

        $row->settings = $settings;
        $row->save();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'NotificationProviders', entityId: $row->id,
            newValues: $this->maskProviderConfig($validated), ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Provider configuration saved.']);
    }

    /**
     * SMS Balance — Current Balance Display + Low Balance Alert threshold।
     */
    public function smsBalance(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $result = $this->dispatcher->smsBalance($tenantId);

        // Low Balance Alert threshold
        $row = TenantSetting::where('tenant_id', $tenantId)
            ->where('group_key', 'notification')->first();

        $threshold = $row?->settings['low_balance_threshold'] ?? null;
        $balance = $result['balance'];

        return response()->json([
            'status' => 'success',
            'data' => array_merge($result, [
                'low_balance_threshold' => $threshold,
                'low_balance' => $threshold !== null && $balance !== null && $balance <= $threshold,
            ]),
        ]);
    }

    /**
     * Test SMS / Email / Push — Configuration Save করার পরে পাঠানো যাবে।
     */
    public function testSend(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'channel' => ['required', 'string', 'in:sms,email,push'],
            'target' => ['required', 'string', 'max:254'], // phone / email / device token
            'message' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $this->dispatcher->sendTest(
            $request->user()->tenant_id,
            $validated['channel'],
            $validated['target'],
            $validated['message'] ?? null
        );

        return response()->json([
            'status' => $result['success'] ? 'success' : 'error',
            'message' => $result['message'],
        ], $result['success'] ? 200 : 422);
    }

    // ── Notification Template Management ──────────────────────────────

    public function indexTemplates(Request $request): JsonResponse
    {
        $query = NotificationTemplate::where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $request->user()->tenant_id));

        if ($request->filled('event_key')) {
            $query->where('event_key', $request->string('event_key'));
        }
        if ($request->filled('channel')) {
            $query->where('channel', $request->string('channel'));
        }

        return response()->json([
            'status' => 'success',
            'data' => $query->orderBy('event_key')->orderBy('channel')->get(),
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $this->templateValidation($request);

        $exists = NotificationTemplate::where('tenant_id', $tenant->id)
            ->where('event_key', $validated['event_key'])
            ->where('channel', $validated['channel'])
            ->where('language', $validated['language'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A template for this event/channel/language already exists.',
            ], 422);
        }

        $template = NotificationTemplate::create(array_merge($validated, [
            'tenant_id' => $tenant->id,
            'created_by' => $request->user()->id,
        ]));

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'NotificationTemplate', entityId: $template->id,
            newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $template], 201);
    }

    public function updateTemplate(Request $request, NotificationTemplate $template): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($template->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $this->templateValidation($request);
        $old = $template->only(array_keys($validated));
        $template->update(array_merge($validated, ['updated_by' => $request->user()->id]));

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'NotificationTemplate', entityId: $template->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $template->fresh()]);
    }

    public function deleteTemplate(Request $request, NotificationTemplate $template): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($template->tenant_id !== $tenant->id) {
            abort(404);
        }

        $old = $template->only(['event_key', 'channel', 'language', 'subject', 'body_template']);
        $template->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'settings', entityType: 'NotificationTemplate', entityId: $template->id,
            oldValues: $old, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Template deleted.']);
    }

    /**
     * Template Preview — variables সহ render।
     */
    public function previewTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'template_id' => ['sometimes', 'uuid'],
            'body_template' => ['required_without:template_id', 'string', 'max:2000'],
            'subject' => ['nullable', 'string', 'max:300'],
            'variables' => ['sometimes', 'array'],
            'variables.*' => ['nullable'],
        ]);

        $template = null;

        if (isset($validated['template_id'])) {
            $template = NotificationTemplate::where('id', $validated['template_id'])
                ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $request->user()->tenant_id))
                ->firstOrFail();
        }

        $sampleVariables = [
            'student_name' => 'রাহুল আহমেদ',
            'parent_name' => 'মোঃ করিম আহমেদ',
            'class' => '৫ম শ্রেণি', 'section' => 'ক', 'roll' => '১২',
            'date' => now()->format('d-m-Y'), 'time' => now()->format('h:i A'),
            'month' => now()->locale('bn')->translatedFormat('F'), 'year' => now()->format('Y'),
            'amount' => '১,৫০০', 'due_date' => now()->addDays(7)->format('d-m-Y'),
            'school_name' => $request->user()->tenant?->name_bn ?? 'School Name',
            'principal_name' => 'প্রধান শিক্ষক',
            'link' => 'https://example.com/pay', 'app_link' => 'https://example.com/app',
            'exam_name' => 'অর্ধবার্ষিক পরীক্ষা', 'gpa' => '4.50', 'grade' => 'A',
        ];

        $variables = array_merge($sampleVariables, $validated['variables'] ?? []);

        $body = $this->dispatcher->render(
            $template?->body_template ?? $validated['body_template'],
            $variables
        );

        $subject = $this->dispatcher->render(
            $validated['subject'] ?? $template?->subject ?? '',
            $variables
        );

        // Available (unreplaced) variables list
        preg_match_all('/\{([a-z0-9_]+)\}/i', $body, $missing);

        return response()->json([
            'status' => 'success',
            'data' => [
                'subject' => $subject !== '' ? $subject : null,
                'body' => $body,
                'sample_variables' => $variables,
                'unresolved_variables' => array_values(array_unique($missing[1] ?? [])),
            ],
        ]);
    }

    // ── User Notification Preferences (User Override) ─────────────────

    public function myPreferences(Request $request): JsonResponse
    {
        $prefs = UserNotificationPreference::where('user_id', $request->user()->id)
            ->get();

        // Minimum required (admin-set, override করা যাবে না)
        $row = TenantSetting::where('tenant_id', $request->user()->tenant_id)
            ->where('group_key', 'notification')->first();

        return response()->json([
            'status' => 'success',
            'data' => [
                'preferences' => $prefs,
                'min_required_events' => $row?->settings['min_required'] ?? [],
            ],
        ]);
    }

    public function updateMyPreferences(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'event_key' => ['required', 'string', 'max:200'],
            'sms' => ['sometimes', 'boolean'],
            'email' => ['sometimes', 'boolean'],
            'push' => ['sometimes', 'boolean'],
            'whatsapp' => ['sometimes', 'boolean'],
        ]);

        // Emergency ও admin-minimum events override করা যাবে না
        $row = TenantSetting::where('tenant_id', $user->tenant_id)
            ->where('group_key', 'notification')->first();

        $minRequired = $row?->settings['min_required'] ?? [];
        $locked = str_starts_with($validated['event_key'], 'emergency.') || in_array($validated['event_key'], $minRequired, true);

        if ($locked) {
            return response()->json([
                'status' => 'error',
                'message' => 'This notification type is mandatory and cannot be disabled.',
            ], 422);
        }

        $pref = UserNotificationPreference::updateOrCreate(
            ['user_id' => $user->id, 'event_key' => $validated['event_key']],
            array_merge($validated, [
                'tenant_id' => $user->tenant_id,
                'created_by' => $user->id,
            ])
        );

        return response()->json(['status' => 'success', 'data' => $pref]);
    }

    // ── আমার Notification List ────────────────────────────────────────

    public function myNotifications(Request $request): JsonResponse
    {
        $query = SystemNotification::where('recipient_id', $request->user()->id);

        if ($request->filled('unread')) {
            $query->whereNull('read_at');
        }
        if ($request->filled('channel')) {
            $query->where('channel', $request->string('channel'));
        }

        $notifications = $query->orderByDesc('scheduled_at')
            ->paginate($request->integer('per_page', 25));

        return response()->json(['status' => 'success', 'data' => $notifications]);
    }

    public function markNotificationRead(Request $request, SystemNotification $notification): JsonResponse
    {
        if ($notification->recipient_id !== $request->user()->id) {
            abort(404);
        }

        $notification->update(['read_at' => now()]);

        return response()->json(['status' => 'success', 'message' => 'Marked as read.']);
    }

    // ── Helpers ───────────────────────────────────────────────────────

    protected function templateValidation(Request $request): array
    {
        return $request->validate([
            'event_key' => ['required', 'string', 'max:200'], // attendance.absent, fee.reminder, ...
            'channel' => ['required', 'string', 'in:sms,email,push,whatsapp'],
            'language' => ['required', 'string', 'max:10'],
            'subject' => ['nullable', 'string', 'max:300'],
            'body_template' => ['required', 'string', 'max:2000'],
            'variables' => ['sometimes', 'array'],
            'variables.*' => ['string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    protected function maskProviderConfig(array $config): array
    {
        return collect($config)->map(function ($provider) {
            if (! is_array($provider)) {
                return $provider;
            }

            return collect($provider)->map(function ($value, $field) {
                if (is_string($value) && preg_match('/(key|token|password|secret|pass)/i', $field)) {
                    return $value === '' ? null : '[masked]';
                }

                return $value;
            })->all();
        })->all();
    }
}
