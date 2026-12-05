<?php

namespace App\Services\Settings;

use App\Models\NotificationTemplate;
use App\Models\SystemNotification;
use App\Models\TenantSetting;
use App\Models\UserNotificationPreference;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class NotificationDispatchService
{
    /**
     * Queue a notification: renders the template for the event/channel,
     * respects user channel preferences, and stores it in system_notifications.
     */
    public function queue(
        string $tenantId,
        string $eventKey,
        string $channel,
        array $variables = [],
        ?string $recipientId = null,
        ?string $recipientType = null,
        ?string $recipientPhone = null,
        ?string $recipientEmail = null
    ): ?SystemNotification {
        // Channel on/off + user override check
        if (! $this->channelEnabled($tenantId, $eventKey, $channel)) {
            return null;
        }

        if ($recipientId && ! $this->userAllowsChannel($recipientId, $eventKey, $channel)) {
            return null;
        }

        $template = NotificationTemplate::where('tenant_id', $tenantId)
            ->where('event_key', $eventKey)
            ->where('channel', $channel)
            ->where('is_active', true)
            ->first();

        if (! $template) {
            // fall back to platform default template (tenant_id null)
            $template = NotificationTemplate::whereNull('tenant_id')
                ->where('event_key', $eventKey)
                ->where('channel', $channel)
                ->where('is_active', true)
                ->first();
        }

        $body = $template
            ? $this->render($template->body_template, $variables)
            : json_encode($variables, JSON_UNESCAPED_UNICODE);

        $subject = $template?->subject ? $this->render($template->subject, $variables) : null;

        return SystemNotification::create([
            'tenant_id' => $tenantId,
            'recipient_id' => $recipientId,
            'recipient_type' => $recipientType,
            'recipient_phone' => $recipientPhone,
            'recipient_email' => $recipientEmail,
            'channel' => $channel,
            'event_key' => $eventKey,
            'subject' => $subject,
            'body' => $body,
            'notif_status' => SystemNotification::STATUS_PENDING,
            'scheduled_at' => now(),
        ]);
    }

    /**
     * Render a template body: replaces {variables} with values.
     */
    public function render(string $template, array $variables): string
    {
        $rendered = $template;

        foreach ($variables as $key => $value) {
            $rendered = str_replace('{'.$key.'}', (string) $value, $rendered);
        }

        return $rendered;
    }

    /**
     * Process pending notifications through the configured providers.
     * Email → Laravel Mail; SMS → provider HTTP API (SSL Wireless / Twilio);
     * Push → Firebase HTTP API. Unconfigured providers mark the entry failed.
     */
    public function processPending(int $limit = 50): array
    {
        $pending = SystemNotification::where('notif_status', SystemNotification::STATUS_PENDING)
            ->where('scheduled_at', '<=', now())
            ->orderBy('scheduled_at')
            ->limit($limit)
            ->get();

        $results = ['processed' => 0, 'sent' => 0, 'failed' => 0];

        foreach ($pending as $notification) {
            $results['processed']++;

            $sent = match ($notification->channel) {
                'email' => $this->sendEmail($notification),
                'sms' => $this->sendSms($notification),
                'push' => $this->sendPush($notification),
                'whatsapp' => $this->sendWhatsapp($notification),
                default => false,
            };

            if ($sent) {
                $notification->update([
                    'notif_status' => SystemNotification::STATUS_SENT,
                    'sent_at' => now(),
                ]);
                $results['sent']++;
            } else {
                $notification->update([
                    'notif_status' => SystemNotification::STATUS_FAILED,
                    'error_message' => $notification->error_message ?? 'Provider not configured or delivery failed.',
                ]);
                $results['failed']++;
            }
        }

        return $results;
    }

    /**
     * Send a test message for a channel with the current provider config.
     */
    public function sendTest(string $tenantId, string $channel, string $target, ?string $message = null): array
    {
        $notification = new SystemNotification([
            'tenant_id' => $tenantId,
            'recipient_phone' => $channel === 'sms' ? $target : null,
            'recipient_email' => $channel === 'email' ? $target : null,
            'channel' => $channel,
            'event_key' => 'test',
            'body' => $message ?? 'EPS test message — '.now()->toDateTimeString(),
        ]);

        $sent = match ($channel) {
            'email' => $this->sendEmail($notification),
            'sms' => $this->sendSms($notification),
            'push' => $this->sendPush($notification),
            'whatsapp' => $this->sendWhatsapp($notification),
            default => false,
        };

        return ['success' => $sent, 'message' => $sent ? 'Test message dispatched.' : ($notification->error_message ?? 'Provider not configured.')];
    }

    /**
     * SMS provider balance check (Current Balance Display).
     * SSL Wireless / Twilio এর balance API endpoint provider config এ দিতে হয় —
     * balance_api_url না থাকলে balance unknown রিপোর্ট হয়।
     */
    public function smsBalance(string $tenantId): array
    {
        $provider = $this->providerConfig($tenantId, 'sms');

        if (! $provider) {
            return ['configured' => false, 'balance' => null, 'message' => 'SMS provider not configured.'];
        }

        $balanceUrl = $provider['balance_api_url'] ?? null;

        if (! $balanceUrl) {
            return ['configured' => true, 'balance' => null, 'message' => 'Balance API URL not configured for this provider.'];
        }

        try {
            $response = match ($provider['provider'] ?? null) {
                'ssl_wireless' => Http::timeout(15)->withToken($provider['api_token'] ?? '')->post($balanceUrl),
                'twilio' => Http::timeout(15)->asForm()->withBasicAuth($provider['sid'] ?? '', $provider['token'] ?? '')->post($balanceUrl),
                default => Http::timeout(15)->post($balanceUrl),
            };

            if (! $response->successful()) {
                return ['configured' => true, 'balance' => null, 'message' => 'Balance API error: HTTP '.$response->status()];
            }

            return [
                'configured' => true,
                'balance' => $response->json('balance') ?? $response->json('data.balance') ?? $response->json('remaining'),
                'message' => 'Balance fetched successfully.',
            ];
        } catch (\Throwable $e) {
            return ['configured' => true, 'balance' => null, 'message' => $e->getMessage()];
        }
    }

    protected function sendEmail(SystemNotification $notification): bool
    {
        if (! $notification->recipient_email) {
            $notification->error_message = 'No recipient email.';

            return false;
        }

        $provider = $this->providerConfig($notification->tenant_id, 'email');

        if (! $provider) {
            $notification->error_message = 'Email provider not configured.';

            return false;
        }

        try {
            Mail::raw($notification->body, function ($message) use ($notification, $provider) {
                $message->to($notification->recipient_email)
                    ->subject($notification->subject ?? config('app.name'));
            });

            return true;
        } catch (\Throwable $e) {
            $notification->error_message = $e->getMessage();

            return false;
        }
    }

    protected function sendSms(SystemNotification $notification): bool
    {
        if (! $notification->recipient_phone) {
            $notification->error_message = 'No recipient phone.';

            return false;
        }

        $provider = $this->providerConfig($notification->tenant_id, 'sms');

        if (! $provider) {
            $notification->error_message = 'SMS provider not configured.';

            return false;
        }

        try {
            $response = match ($provider['provider'] ?? null) {
                'ssl_wireless' => Http::timeout(15)->withToken($provider['api_token'] ?? '')
                    ->post($provider['api_url'] ?? 'https://smsplus.sslwireless.com/api/v3/send-sms', [
                        'msisdn' => $notification->recipient_phone,
                        'message' => $notification->body,
                        'csms_id' => uniqid('eps_'),
                    ]),
                'twilio' => Http::timeout(15)->asForm()
                    ->withBasicAuth($provider['sid'] ?? '', $provider['token'] ?? '')
                    ->post('https://api.twilio.com/2010-04-01/Accounts/'.($provider['sid'] ?? '').'/Messages.json', [
                        'To' => $notification->recipient_phone,
                        'From' => $provider['from'] ?? '',
                        'Body' => $notification->body,
                    ]),
                default => null,
            };

            if ($response === null) {
                $notification->error_message = 'Unknown SMS provider.';

                return false;
            }

            if ($response->successful()) {
                $notification->gateway_ref = $response->json('message_id') ?? $response->json('sid');

                return true;
            }

            $notification->error_message = 'SMS gateway error: HTTP '.$response->status();

            return false;
        } catch (\Throwable $e) {
            $notification->error_message = $e->getMessage();

            return false;
        }
    }

    protected function sendPush(SystemNotification $notification): bool
    {
        $provider = $this->providerConfig($notification->tenant_id, 'push');

        if (! $provider || empty($provider['server_key'])) {
            $notification->error_message = 'Firebase push not configured.';

            return false;
        }

        if (empty($provider['device_token'])) {
            $notification->error_message = 'No device token for test push.';

            return false;
        }

        try {
            $response = Http::timeout(15)
                ->withHeaders(['Authorization' => 'key='.$provider['server_key']])
                ->post('https://fcm.googleapis.com/fcm/send', [
                    'to' => $provider['device_token'],
                    'notification' => [
                        'title' => $notification->subject ?? config('app.name'),
                        'body' => $notification->body,
                    ],
                    'data' => ['event' => $notification->event_key],
                ]);

            return $response->successful();
        } catch (\Throwable $e) {
            $notification->error_message = $e->getMessage();

            return false;
        }
    }

    /**
     * WhatsApp channel — Module 48 engine থেকে queue হওয়া notification।
     * WhatsApp Business API config (api_url, token, to) দিলে POST হয় —
     * full integration Module 49 (WhatsApp Integration) এ।
     */
    protected function sendWhatsapp(SystemNotification $notification): bool
    {
        if (! $notification->recipient_phone) {
            $notification->error_message = 'No recipient phone for WhatsApp.';

            return false;
        }

        $provider = $this->providerConfig($notification->tenant_id, 'whatsapp');

        if (! $provider || empty($provider['api_url']) || empty($provider['token'])) {
            $notification->error_message = 'WhatsApp provider not configured (Module 49 — WhatsApp Integration).';

            return false;
        }

        try {
            $response = Http::timeout(15)
                ->withToken($provider['token'])
                ->post($provider['api_url'], [
                    'to' => $notification->recipient_phone,
                    'message' => $notification->body,
                    'event' => $notification->event_key,
                ]);

            if ($response->successful()) {
                $notification->gateway_ref = $response->json('message_id') ?? $response->json('id');

                return true;
            }

            $notification->error_message = 'WhatsApp gateway error: HTTP '.$response->status();

            return false;
        } catch (\Throwable $e) {
            $notification->error_message = $e->getMessage();

            return false;
        }
    }

    /**
     * Global on/off matrix from tenant_settings group 'notification'.
     */
    protected function channelEnabled(string $tenantId, string $eventKey, string $channel): bool
    {
        $row = TenantSetting::where('tenant_id', $tenantId)
            ->where('group_key', 'notification')
            ->first();

        $matrix = (array) ($row?->settings['channel_matrix'] ?? []);

        // Emergency alert lock — বন্ধ করা যাবে না
        if (str_starts_with($eventKey, 'emergency.')) {
            return true;
        }

        if (empty($matrix)) {
            return true; // nothing configured → default on
        }

        return (bool) ($matrix[$eventKey][$channel] ?? true);
    }

    protected function userAllowsChannel(string $userId, string $eventKey, string $channel): bool
    {
        $pref = UserNotificationPreference::where('user_id', $userId)
            ->where('event_key', $eventKey)
            ->first();

        if (! $pref) {
            return true;
        }

        return (bool) ($pref->{$channel} ?? true);
    }

    protected function providerConfig(?string $tenantId, string $type): ?array
    {
        if (! $tenantId) {
            return null;
        }

        $row = TenantSetting::where('tenant_id', $tenantId)
            ->where('group_key', 'notification')
            ->first();

        return $row?->settings[$type.'_provider'] ?? null;
    }
}
