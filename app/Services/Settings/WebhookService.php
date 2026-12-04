<?php

namespace App\Services\Settings;

use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\Http;

class WebhookService
{
    /**
     * Dispatch an event to all active webhooks subscribed to it.
     */
    public function dispatch(string $tenantId, string $eventKey, array $payload): array
    {
        $webhooks = Webhook::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->get()
            ->filter(fn (Webhook $webhook) => empty($webhook->events) || in_array($eventKey, (array) $webhook->events));

        $deliveries = [];

        foreach ($webhooks as $webhook) {
            $deliveries[] = $this->deliver($webhook, $eventKey, $payload);
        }

        return $deliveries;
    }

    /**
     * Create a delivery record and attempt immediate delivery.
     */
    public function deliver(Webhook $webhook, string $eventKey, array $payload, ?string $userId = null): WebhookDelivery
    {
        $delivery = WebhookDelivery::create([
            'tenant_id' => $webhook->tenant_id,
            'webhook_id' => $webhook->id,
            'event_key' => $eventKey,
            'payload' => $payload,
            'status' => WebhookDelivery::STATUS_PENDING,
            'created_by' => $userId,
        ]);

        return $this->attemptDelivery($delivery, $webhook);
    }

    /**
     * Attempt one delivery (HMAC-SHA256 signed POST, JSON).
     */
    public function attemptDelivery(WebhookDelivery $delivery, ?Webhook $webhook = null): WebhookDelivery
    {
        $webhook ??= $delivery->webhook;

        if (! $webhook || ! $webhook->is_active) {
            $delivery->update([
                'status' => WebhookDelivery::STATUS_DEAD,
                'error_message' => 'Webhook inactive or missing.',
            ]);

            return $delivery->fresh();
        }

        $body = json_encode([
            'event' => $delivery->event_key,
            'timestamp' => now()->toIso8601String(),
            'data' => $delivery->payload,
        ], JSON_UNESCAPED_UNICODE);

        $signature = hash_hmac('sha256', $body, $webhook->secret);

        try {
            $response = Http::timeout(10)
                ->withHeaders(array_merge([
                    'Content-Type' => 'application/json',
                    'X-Signature' => $signature, // HMAC-SHA256 signature
                    'X-Event' => $delivery->event_key,
                ], (array) ($webhook->headers ?? [])))
                ->withBody($body, 'application/json')
                ->post($webhook->endpoint_url);

            $ok = $response->successful();
            $delivery->update([
                'signature' => $signature,
                'status' => $ok ? WebhookDelivery::STATUS_SENT : WebhookDelivery::STATUS_FAILED,
                'response_code' => $response->status(),
                'attempts' => $delivery->attempts + 1,
                'delivered_at' => $ok ? now() : null,
                'next_retry_at' => $ok ? null : $this->nextRetryAt($delivery->attempts + 1),
                'error_message' => $ok ? null : 'HTTP '.$response->status(),
            ]);
        } catch (\Throwable $e) {
            $delivery->update([
                'signature' => $signature,
                'status' => WebhookDelivery::STATUS_FAILED,
                'attempts' => $delivery->attempts + 1,
                'next_retry_at' => $this->nextRetryAt($delivery->attempts + 1),
                'error_message' => $e->getMessage(),
            ]);
        }

        return $delivery->fresh();
    }

    /**
     * Retry failed deliveries whose next_retry_at is due. Dead after 3 retries.
     */
    public function processRetries(): array
    {
        $due = WebhookDelivery::where('status', WebhookDelivery::STATUS_FAILED)
            ->whereNotNull('next_retry_at')
            ->where('next_retry_at', '<=', now())
            ->with('webhook')
            ->get();

        $results = ['retried' => 0, 'sent' => 0, 'dead' => 0];

        foreach ($due as $delivery) {
            $results['retried']++;

            if ($delivery->attempts >= 3) {
                $delivery->update([
                    'status' => WebhookDelivery::STATUS_DEAD,
                    'next_retry_at' => null,
                    'error_message' => ($delivery->error_message ?? '').' — max retries exceeded.',
                ]);
                $results['dead']++;

                continue;
            }

            $delivery = $this->attemptDelivery($delivery);

            if ($delivery->status === WebhookDelivery::STATUS_SENT) {
                $results['sent']++;
            }
        }

        return $results;
    }

    /**
     * Send a test payload to a webhook (Test পাঠানো যাবে).
     */
    public function sendTest(Webhook $webhook): WebhookDelivery
    {
        return $this->deliver($webhook, 'webhook.test', [
            'message' => 'This is a test payload from EPS.',
            'sent_at' => now()->toIso8601String(),
        ]);
    }

    protected function nextRetryAt(int $attempts): ?string
    {
        $delays = WebhookDelivery::RETRY_DELAYS_MINUTES; // 1min, 5min, 30min

        $delay = $delays[$attempts - 1] ?? null;

        return $delay ? now()->addMinutes($delay)->toDateTimeString() : null;
    }
}
