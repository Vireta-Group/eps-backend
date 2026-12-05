<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NotificationTriggerRule;
use App\Models\NotificationUnsubscribe;
use App\Models\SystemNotification;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Notification Engine', description: 'Central notification hub — trigger rules, bulk/scheduled broadcast, delivery log & stats, unsubscribe management.', weight: 90)]
class NotificationEngineController extends Controller
{
    public function __construct(private readonly NotificationEngine $engine) {}

    // ── Trigger Rules (কোন Event এ কোন Notification) ─────────────────

    public function indexRules(Request $request): JsonResponse
    {
        $tenantId = $request->user()->tenant_id;

        $rules = NotificationTriggerRule::where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId))
            ->orderBy('event_key')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $rules->map(fn ($rule) => array_merge($rule->toArray(), [
                'is_platform_default' => $rule->tenant_id === null,
                'audience_label' => $rule->audienceLabel(),
            ])),
        ]);
    }

    /**
     * Event registry — সিস্টেমে জানা সব event (trigger rule তৈরির সাজেশন)।
     */
    public function eventRegistry(): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => NotificationEngine::EVENT_REGISTRY,
        ]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $this->ruleValidation($request);

        // একই event এ tenant একটাই active rule per audience রাখা যায় —
        // same name না হলেই যথেষ্ট, event একাধিক rule সাপোর্টেড
        $rule = NotificationTriggerRule::create(array_merge($validated, [
            'tenant_id' => $tenant->id,
            'created_by' => $request->user()->id,
        ]));

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'notification', entityType: 'NotificationTriggerRule', entityId: $rule->id,
            newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'data' => array_merge($rule->toArray(), ['audience_label' => $rule->audienceLabel()]),
        ], 201);
    }

    public function updateRule(Request $request, NotificationTriggerRule $rule): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($rule->tenant_id !== $tenant->id) {
            abort(404); // platform default rule edit করা যাবে না
        }

        $validated = $this->ruleValidation($request);
        $old = $rule->only(array_keys($validated));
        $rule->update($validated);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'notification', entityType: 'NotificationTriggerRule', entityId: $rule->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $rule->fresh()]);
    }

    public function toggleRule(Request $request, NotificationTriggerRule $rule): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($rule->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $old = ['is_active' => $rule->is_active];
        $rule->update($validated);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'notification', entityType: 'NotificationTriggerRule', entityId: $rule->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Rule '.($validated['is_active'] ? 'activated.' : 'deactivated.')]);
    }

    public function deleteRule(Request $request, NotificationTriggerRule $rule): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($rule->tenant_id !== $tenant->id) {
            abort(404);
        }

        $old = $rule->only(['rule_name', 'event_key', 'channels', 'audience']);
        $rule->update(['status' => 'archived', 'is_active' => false]);
        $rule->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'notification', entityType: 'NotificationTriggerRule', entityId: $rule->id,
            oldValues: $old, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Trigger rule deleted.']);
    }

    // ── Trigger / Bulk / Schedule ─────────────────────────────────────

    /**
     * Manual event trigger (Event Simulator) — rule অনুযায়ী notification queue হয়।
     */
    public function triggerEvent(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'event_key' => ['required', 'string', 'max:200'],
            'variables' => ['sometimes', 'array'],
            'student_ids' => ['sometimes', 'array'],
            'student_ids.*' => ['uuid'],
            'user_ids' => ['sometimes', 'array'],
            'user_ids.*' => ['uuid'],
        ]);

        $result = $this->engine->trigger(
            $tenant->id,
            $validated['event_key'],
            $validated['variables'] ?? [],
            [
                'student_ids' => $validated['student_ids'] ?? null,
                'user_ids' => $validated['user_ids'] ?? null,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => "Event triggered — {$result['queued']} notification(s) queued.",
            'data' => $result,
        ]);
    }

    /**
     * Bulk Notification — audience × channels broadcast, optional schedule।
     */
    public function bulkSend(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['string', 'in:sms,email,push,whatsapp'],
            'audience' => ['required', 'array'],
            'audience.type' => ['required', 'string', 'in:all,roles,users,students,parents'],
            'audience.role_slugs' => ['required_if:audience.type,roles', 'array'],
            'audience.role_slugs.*' => ['string', 'max:100'],
            'audience.user_ids' => ['required_if:audience.type,users', 'array'],
            'audience.user_ids.*' => ['uuid'],
            'audience.class_ids' => ['sometimes', 'array'],
            'audience.class_ids.*' => ['uuid'],
            'audience.section_ids' => ['sometimes', 'array'],
            'audience.section_ids.*' => ['uuid'],
            'body' => ['required', 'string', 'max:2000'],
            'subject' => ['nullable', 'string', 'max:300'],
            'schedule_at' => ['nullable', 'date', 'after:now'], // Scheduled Notification
        ]);

        $result = $this->engine->bulk(
            $tenant->id,
            $validated['channels'],
            $validated['audience'],
            $validated['body'],
            $validated['subject'] ?? null,
            isset($validated['schedule_at']) ? Carbon::parse($validated['schedule_at']) : null,
            'broadcast'
        );

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'notification', entityType: 'BulkNotification',
            newValues: [
                'channels' => $validated['channels'],
                'audience' => $validated['audience'],
                'recipients' => $result['recipients'],
                'queued' => $result['queued'],
                'scheduled_at' => $result['scheduled_at'],
            ],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => isset($validated['schedule_at'])
                ? 'Bulk notification scheduled — '.$result['queued'].' queued.'
                : 'Bulk notification dispatched — '.$result['queued'].' queued.',
            'data' => $result,
        ]);
    }

    /**
     * একজন user কে single scheduled notification।
     */
    public function scheduleSingle(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'user_id' => ['required', 'uuid'],
            'channel' => ['required', 'string', 'in:sms,email,push,whatsapp'],
            'body' => ['required', 'string', 'max:2000'],
            'subject' => ['nullable', 'string', 'max:300'],
            'schedule_at' => ['required', 'date', 'after:now'],
        ]);

        $user = \App\Models\User::where('tenant_id', $tenant->id)
            ->where('id', $validated['user_id'])
            ->firstOrFail();

        if ($this->engine->isUnsubscribed($user->id, 'general.notice', $validated['channel'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'Recipient has unsubscribed from notifications on this channel.',
            ], 422);
        }

        $notification = SystemNotification::create([
            'tenant_id' => $tenant->id,
            'recipient_id' => $user->id,
            'recipient_type' => $user->user_type,
            'recipient_phone' => $user->phone,
            'recipient_email' => $user->email,
            'channel' => $validated['channel'],
            'event_key' => 'general.notice',
            'subject' => $validated['subject'] ?? null,
            'body' => $validated['body'],
            'notif_status' => SystemNotification::STATUS_PENDING,
            'scheduled_at' => Carbon::parse($validated['schedule_at']),
        ]);

        return response()->json(['status' => 'success', 'data' => $notification], 201);
    }

    // ── Delivery Log + Status Track ───────────────────────────────────

    /**
     * Notification Log — সব Module এর notification এক জায়গায়।
     */
    public function indexLog(Request $request): JsonResponse
    {
        $query = SystemNotification::where('tenant_id', $request->user()->tenant_id);

        if ($request->filled('status')) {
            $query->where('notif_status', $request->string('status'));
        }
        if ($request->filled('channel')) {
            $query->where('channel', $request->string('channel'));
        }
        if ($request->filled('event_key')) {
            $query->where('event_key', $request->string('event_key'));
        }
        if ($request->filled('recipient_id')) {
            $query->where('recipient_id', $request->string('recipient_id'));
        }
        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', $request->string('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->where('created_at', '<=', $request->string('date_to').' 23:59:59');
        }

        $logs = $query->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 25));

        return response()->json(['status' => 'success', 'data' => $logs]);
    }

    /**
     * Delivery Status Track — stats per channel/event/day।
     */
    public function stats(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'days' => ['sometimes', 'integer', 'min:1', 'max:180'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->engine->stats($request->user()->tenant_id, $validated['days'] ?? 30),
        ]);
    }

    // ── Unsubscribe Management ────────────────────────────────────────

    /**
     * আমার unsubscribe list (self-service)।
     */
    public function myUnsubscribes(Request $request): JsonResponse
    {
        $rows = NotificationUnsubscribe::where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['status' => 'success', 'data' => $rows]);
    }

    /**
     * Notification বন্ধ করা ('*' event = সব, '*' channel = সব channel)।
     * Emergency event ('emergency.*') কখনো বন্ধ করা যাবে না।
     */
    public function unsubscribe(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'event_key' => ['required', 'string', 'max:200'],
            'channel' => ['sometimes', 'string', 'in:sms,email,push,whatsapp,*'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        if (str_starts_with($validated['event_key'], 'emergency.')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Emergency notifications cannot be unsubscribed.',
            ], 422);
        }

        $channel = $validated['channel'] ?? NotificationUnsubscribe::CHANNEL_ALL;

        $row = NotificationUnsubscribe::updateOrCreate(
            ['user_id' => $user->id, 'event_key' => $validated['event_key'], 'channel' => $channel],
            [
                'tenant_id' => $user->tenant_id,
                'reason' => $validated['reason'] ?? null,
                'resubscribed_at' => null,
                'created_by' => $user->id,
            ]
        );

        return response()->json(['status' => 'success', 'data' => $row]);
    }

    /**
     * Resubscribe — আবার notification চালু।
     */
    public function resubscribe(Request $request, NotificationUnsubscribe $unsubscribe): JsonResponse
    {
        if ($unsubscribe->user_id !== $request->user()->id) {
            abort(404);
        }

        $unsubscribe->update(['resubscribed_at' => now()]);

        return response()->json(['status' => 'success', 'message' => 'Subscribed again.']);
    }

    // ── Helpers ───────────────────────────────────────────────────────

    protected function ruleValidation(Request $request): array
    {
        return $request->validate([
            'rule_name' => ['required', 'string', 'max:200'],
            'event_key' => ['required', 'string', 'max:200'],
            'channels' => ['required', 'array', 'min:1'],
            'channels.*' => ['string', 'in:sms,email,push,whatsapp'],
            'audience' => ['required', 'array'],
            'audience.type' => ['required', 'string', 'in:all,roles,users,students,parents'],
            'audience.role_slugs' => ['required_if:audience.type,roles', 'array'],
            'audience.role_slugs.*' => ['string', 'max:100'],
            'audience.user_ids' => ['required_if:audience.type,users', 'array'],
            'audience.user_ids.*' => ['uuid'],
            'audience.class_ids' => ['sometimes', 'array'],
            'audience.class_ids.*' => ['uuid'],
            'audience.section_ids' => ['sometimes', 'array'],
            'audience.section_ids.*' => ['uuid'],
            'priority' => ['sometimes', 'string', 'in:low,normal,high'],
            'cooldown_minutes' => ['sometimes', 'integer', 'min:0', 'max:10080'],
            'quiet_hours' => ['sometimes', 'array'],
            'quiet_hours.enabled' => ['sometimes', 'boolean'],
            'quiet_hours.start' => ['sometimes', 'date_format:H:i'],
            'quiet_hours.end' => ['sometimes', 'date_format:H:i'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
