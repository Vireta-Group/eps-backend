<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Settings\WebhookService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

#[Group('System Settings', weight: 88)]
class WebhookController extends Controller
{
    public function __construct(private readonly WebhookService $webhooks) {}

    // ── ৮. Webhook Setup ──────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $webhooks = Webhook::where('tenant_id', $request->user()->tenant_id)
            ->withCount(['deliveries as total_deliveries', 'deliveries as failed_deliveries' => fn ($q) => $q->where('status', 'failed')])
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['status' => 'success', 'data' => $webhooks]);
    }

    /**
     * Webhook তৈরি — Secret Key (HMAC Signature) একবার দেখানো হয়।
     */
    public function store(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'endpoint_url' => ['required', 'url', 'max:500'], // HTTPS Required
            'events' => ['sometimes', 'array'], // student.admitted, fee.payment.received, ...
            'events.*' => ['string', 'max:200'],
            'headers' => ['sometimes', 'array'], // Custom headers
            'headers.*' => ['string'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (! str_starts_with($validated['endpoint_url'], 'https://')) {
            return response()->json([
                'status' => 'error',
                'message' => 'Webhook endpoint must use HTTPS.',
            ], 422);
        }

        // HMAC-SHA256 signing secret — একবার দেখানো হয়
        $secret = 'whsec_'.Str::lower(Str::random(32));

        $webhook = Webhook::create([
            'tenant_id' => $tenant->id,
            'name' => $validated['name'],
            'endpoint_url' => $validated['endpoint_url'],
            'events' => $validated['events'] ?? [],
            'secret' => $secret,
            'headers' => $validated['headers'] ?? null,
            'description' => $validated['description'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'created_by' => $request->user()->id,
        ]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'Webhook', entityId: $webhook->id,
            newValues: [
                'name' => $validated['name'],
                'endpoint_url' => $validated['endpoint_url'],
                'events' => $validated['events'] ?? [],
            ],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Webhook created. Save the secret now — it cannot be shown again.',
            'data' => [
                'webhook' => $webhook->makeHidden('secret'),
                'secret' => $secret, // একবার দেখানো হয়
                'signature_guide' => 'Verify X-Signature header: hash_hmac(\'sha256\', raw_request_body, secret). Payload: {event, timestamp, data}.',
            ],
        ], 201);
    }

    public function show(Request $request, Webhook $webhook): JsonResponse
    {
        if ($webhook->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        $webhook->loadCount(['deliveries as total_deliveries', 'deliveries as failed_deliveries' => fn ($q) => $q->where('status', 'failed')]);

        return response()->json(['status' => 'success', 'data' => $webhook]);
    }

    public function update(Request $request, Webhook $webhook): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($webhook->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:200'],
            'endpoint_url' => ['sometimes', 'url', 'max:500'],
            'events' => ['sometimes', 'array'],
            'events.*' => ['string', 'max:200'],
            'headers' => ['sometimes', 'array'],
            'headers.*' => ['string'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['endpoint_url']) && ! str_starts_with($validated['endpoint_url'], 'https://')) {
            return response()->json(['status' => 'error', 'message' => 'Webhook endpoint must use HTTPS.'], 422);
        }

        $old = $webhook->only(array_keys($validated));
        $webhook->update($validated);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'Webhook', entityId: $webhook->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $webhook->fresh()]);
    }

    public function destroy(Request $request, Webhook $webhook): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($webhook->tenant_id !== $tenant->id) {
            abort(404);
        }

        $old = $webhook->only(['name', 'endpoint_url', 'events', 'is_active']);
        $webhook->delete(); // deliveries cascade delete হয়

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'settings', entityType: 'Webhook', entityId: $webhook->id,
            oldValues: $old, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Webhook deleted.']);
    }

    /**
     * Webhook Testing — Test Payload পাঠানো যাবে, response inspect করা যায়।
     */
    public function test(Request $request, Webhook $webhook): JsonResponse
    {
        if ($webhook->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        $delivery = $this->webhooks->sendTest($webhook);

        return response()->json([
            'status' => $delivery->status === WebhookDelivery::STATUS_SENT ? 'success' : 'error',
            'message' => $delivery->status === WebhookDelivery::STATUS_SENT
                ? 'Test payload delivered (HTTP '.$delivery->response_code.').'
                : 'Test delivery failed: '.$delivery->error_message,
            'data' => $delivery,
        ], $delivery->status === WebhookDelivery::STATUS_SENT ? 200 : 422);
    }

    /**
     * Delivery Log — sent/delivered/failed/dead, retry count সহ।
     */
    public function deliveries(Request $request, Webhook $webhook): JsonResponse
    {
        if ($webhook->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        $query = WebhookDelivery::where('webhook_id', $webhook->id);

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        $deliveries = $query->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 25));

        return response()->json(['status' => 'success', 'data' => $deliveries]);
    }

    /**
     * Manual Retry — failed/dead delivery আবার পাঠানো যাবে।
     */
    public function retryDelivery(Request $request, WebhookDelivery $delivery): JsonResponse
    {
        if ($delivery->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        if ($delivery->status === WebhookDelivery::STATUS_SENT) {
            return response()->json(['status' => 'error', 'message' => 'This delivery was already sent.'], 422);
        }

        $delivery = $this->webhooks->attemptDelivery($delivery);

        return response()->json([
            'status' => $delivery->status === WebhookDelivery::STATUS_SENT ? 'success' : 'error',
            'message' => $delivery->status === WebhookDelivery::STATUS_SENT
                ? 'Delivery retried successfully.'
                : 'Retry failed: '.$delivery->error_message,
            'data' => $delivery->fresh(),
        ], $delivery->status === WebhookDelivery::STATUS_SENT ? 200 : 422);
    }
}
