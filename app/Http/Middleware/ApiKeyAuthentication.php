<?php

namespace App\Http\Middleware;

use App\Models\ApiKey;
use App\Models\ApiLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware: auth.apikey
 *
 * X-Api-Key header দিয়ে third-party request authenticate করে:
 * - Key prefix lookup + SHA-256 hash verify (key পুনরায় দেখা যায় না — একবারই generate হয়)
 * - Expiry / revoke / status check
 * - Key type enforcement: read_only → GET only, webhook → API access denied
 * - IP restriction (single IP, CIDR range, IP range)
 * - Module scope restriction ([] = সব module)
 * - Per-minute rate limit (breach হলে 429)
 * - প্রতিটি call এর api_logs এ usage log (endpoint, method, IP, status, response time, error)
 * - usage_count ও last_used_at আপডেট
 */
class ApiKeyAuthentication
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('X-Api-Key');

        if (! $key) {
            return $this->deny('Missing X-Api-Key header.', 401);
        }

        // Prefix দিয়ে candidate row lookup, তারপর hash verify
        $apiKey = ApiKey::query()
            ->where('key_prefix', substr($key, 0, 10))
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->whereNull('deleted_at')
            ->first();

        if (! $apiKey || ! hash_equals((string) $apiKey->key_hash, hash('sha256', $key))) {
            return $this->deny('Invalid API key.', 401);
        }

        // Request attributes — terminate() এ usage log এর জন্য
        $request->attributes->set('apiKey', $apiKey);
        $request->attributes->set('api_request_started_at', microtime(true));

        if ($apiKey->expires_at && $apiKey->expires_at->isPast()) {
            return $this->deny('API key has expired.', 401);
        }

        // Webhook key শুধু outgoing event signature এর জন্য — direct API access নয়
        if ($apiKey->key_type === ApiKey::TYPE_WEBHOOK) {
            return $this->deny('Webhook keys cannot be used for API access.', 403);
        }

        // Read-only key: শুধু Data পড়তে পারবে
        if ($apiKey->key_type === ApiKey::TYPE_READ_ONLY && ! $request->isMethod('get')) {
            return $this->deny('Read-only API key cannot perform write operations.', 403);
        }

        // IP restriction ([] = all)
        $allowedIps = $apiKey->allowed_ips ?? [];
        if ($allowedIps !== [] && ! $this->ipMatches($request->ip(), $allowedIps)) {
            return $this->deny('Request IP is not allowed for this API key.', 403);
        }

        // Module scope ([] = all)
        $allowedModules = $apiKey->allowed_modules ?? [];
        if ($allowedModules !== [] && ! $this->moduleAllowed($request, $allowedModules)) {
            return $this->deny('API key does not have access to this module.', 403);
        }

        // Rate limit — fixed per-minute window (portable cache pattern)
        $limit = $apiKey->rate_limit_per_min > 0 ? $apiKey->rate_limit_per_min : 60;
        $bucket = (int) floor(now()->timestamp / 60);
        $cacheKey = "apikey_rate:{$apiKey->id}:{$bucket}";

        Cache::add($cacheKey, 0, now()->addMinutes(2));
        $hits = (int) Cache::get($cacheKey, 0) + 1;
        Cache::put($cacheKey, $hits, now()->addMinutes(2));

        if ($hits > $limit) {
            return $this->deny('Rate limit exceeded for this API key.', 429, 60 - (now()->timestamp % 60));
        }

        return $next($request);
    }

    /**
     * Usage log — valid key দিয়ে হওয়া প্রতিটি request (policy-denied সহ)।
     */
    public function terminate(Request $request, Response $response): void
    {
        $apiKey = $request->attributes->get('apiKey');

        if (! $apiKey instanceof ApiKey) {
            return;
        }

        $startedAt = $request->attributes->get('api_request_started_at');

        if ($apiKey->tenant_id) {
            ApiLog::create([
                'tenant_id' => $apiKey->tenant_id,
                'api_key_id' => $apiKey->id,
                'endpoint' => '/'.$request->path(),
                'method' => $request->method(),
                'ip_address' => $request->ip(),
                'status_code' => $response->getStatusCode(),
                'response_time_ms' => $startedAt ? (int) round((microtime(true) - $startedAt) * 1000) : null,
                'error_message' => $this->errorMessage($response),
            ]);
        }

        $apiKey->update([
            'usage_count' => $apiKey->usage_count + 1,
            'last_used_at' => now(),
        ]);
    }

    protected function deny(string $message, int $status, ?int $retryAfter = null): Response
    {
        $headers = $retryAfter !== null ? ['Retry-After' => max(1, $retryAfter)] : [];

        return response()->json([
            'status' => 'error',
            'message' => $message,
        ], $status, $headers);
    }

    protected function errorMessage(Response $response): ?string
    {
        if ($response->getStatusCode() < 400) {
            return null;
        }

        $json = json_decode($response->getContent(), true);

        $message = $json['message'] ?? mb_substr((string) $response->getContent(), 0, 200);

        return $message !== '' && $message !== null ? $message : null;
    }

    /**
     * Module = path এর দ্বিতীয় segment (/api/{module}/...)।
     */
    protected function moduleAllowed(Request $request, array $allowedModules): bool
    {
        $segments = explode('/', trim($request->getPathInfo(), '/'));
        $module = strtolower($segments[1] ?? '');

        if ($module === '') {
            return false;
        }

        $allowed = array_map(fn ($m) => strtolower(trim((string) $m)), $allowedModules);

        return in_array($module, $allowed, true);
    }

    /**
     * Single IP, CIDR (103.151.x.x/24) ও IP range (start-end) সাপোর্ট করে।
     */
    protected function ipMatches(?string $ip, array $allowed): bool
    {
        if ($ip === null) {
            return false;
        }

        foreach ($allowed as $entry) {
            $entry = trim((string) $entry);

            if ($entry === '') {
                continue;
            }

            // Single IP (IPv4 or IPv6)
            if (filter_var($entry, FILTER_VALIDATE_IP) !== false) {
                if (strcasecmp($entry, $ip) === 0) {
                    return true;
                }

                continue;
            }

            // CIDR notation
            if (str_contains($entry, '/')) {
                [$subnet, $bits] = explode('/', $entry, 2);

                if ($this->inCidr($ip, $subnet, (int) $bits)) {
                    return true;
                }

                continue;
            }

            // IP range: 103.151.10.1 - 103.151.10.254
            if (str_contains($entry, '-')) {
                [$start, $end] = array_map('trim', explode('-', $entry, 2));

                $ipLong = ip2long($ip);
                $startLong = ip2long($start);
                $endLong = ip2long($end);

                if ($ipLong !== false && $startLong !== false && $endLong !== false
                    && $ipLong >= min($startLong, $endLong)
                    && $ipLong <= max($startLong, $endLong)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function inCidr(string $ip, string $subnet, int $bits): bool
    {
        $ipLong = ip2long($ip);
        $subnetLong = ip2long($subnet);

        if ($ipLong === false || $subnetLong === false) {
            return false;
        }

        $bits = max(0, min(32, $bits));
        $mask = $bits === 0 ? 0 : (-1 << (32 - $bits)) & 0xFFFFFFFF;

        return ($ipLong & $mask) === ($subnetLong & $mask);
    }
}
