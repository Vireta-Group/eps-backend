<?php

namespace App\Services\Certificate\Concerns;

use App\Models\CertificateIssuance;
use App\Models\CertificateRevocation;
use Carbon\Carbon;

trait CertificateAnalyticsHelpers
{
    use CertificateVerificationHelpers;

    /**
     * Resolve a normalized [from, to] Carbon range from request filters.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function analyticsDateRange(array $filters, ?Carbon $defaultFrom = null, ?Carbon $defaultTo = null): array
    {
        $fromRaw = $filters['date_from'] ?? ($filters['from'] ?? null);
        $toRaw = $filters['date_to'] ?? ($filters['to'] ?? null);
        $from = $fromRaw ? Carbon::parse($fromRaw)->startOfDay() : ($defaultFrom ? $defaultFrom->copy()->startOfDay() : now()->startOfMonth()->startOfDay());
        $to = $toRaw ? Carbon::parse($toRaw)->endOfDay() : ($defaultTo ? $defaultTo->copy()->endOfDay() : now()->endOfDay());

        if ($from->gt($to)) {
            $this->fail('date_from', 'The start date must be before or equal to the end date.');
        }

        return [$from, $to];
    }

    protected function analyticsPercent(int $part, int $total): float
    {
        return $total > 0 ? round(($part / $total) * 100, 2) : 0.0;
    }

    protected function analyticsLabel(mixed $value, string $fallback = 'Unspecified'): string
    {
        $text = trim((string) ($value ?? ''));

        return $text !== '' ? $text : $fallback;
    }

    protected function analyticsEscape(mixed $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Resolve verification status for a certificate issuance.
     *
     * @return array{code: string, label: string, valid: bool, color: string}
     */
    protected function analyticsVerificationStatus(CertificateIssuance $issuance): array
    {
        if ($issuance->status === 'revoked') {
            return ['code' => 'revoked', 'label' => 'Revoked', 'valid' => false, 'color' => 'danger'];
        }

        $activeRevocation = CertificateRevocation::where('tenant_id', $issuance->tenant_id)
            ->where('certificate_issuance_id', $issuance->id)
            ->where('status', 'active')
            ->exists();
        if ($activeRevocation) {
            return ['code' => 'revoked', 'label' => 'Revoked', 'valid' => false, 'color' => 'danger'];
        }

        if ($issuance->status !== 'issued') {
            return [
                'code' => (string) $issuance->status,
                'label' => CertificateIssuance::STATUSES[$issuance->status] ?? (string) $issuance->status,
                'valid' => false,
                'color' => 'secondary',
            ];
        }

        if ($issuance->expiry_date) {
            $expiry = $issuance->expiry_date instanceof Carbon
                ? $issuance->expiry_date->copy()
                : Carbon::parse((string) $issuance->expiry_date);
            if ($expiry->endOfDay()->lt(now())) {
                return ['code' => 'expired', 'label' => 'Expired', 'valid' => false, 'color' => 'warning'];
            }
        }

        return ['code' => 'verified', 'label' => 'Authentic', 'valid' => true, 'color' => 'success'];
    }

    /**
     * Compute the canonical certificate hash used for blockchain anchoring.
     */
    protected function analyticsCertificateHash(CertificateIssuance $issuance, string $algorithm = 'sha256'): string
    {
        $algorithm = in_array($algorithm, ['sha256', 'sha512', 'keccak256'], true) ? $algorithm : 'sha256';
        $tamperHash = (string) ($issuance->tamper_hash ?: ($this->verificationRecomputeTamperHash($issuance) ?? ''));
        if ($algorithm === 'sha256' && $tamperHash !== '') {
            return $tamperHash;
        }

        $payload = [
            'tenant_id' => $issuance->tenant_id,
            'certificate_number' => $issuance->certificate_number,
            'certificate_type_id' => $issuance->certificate_type_id,
            'recipient_type' => $issuance->recipient_type,
            'recipient_id' => $issuance->recipient_id,
            'recipient_code' => $issuance->recipient_code,
            'recipient_name' => $issuance->recipient_name,
            'issue_date' => $issuance->issue_date?->format('Y-m-d') ?? (string) $issuance->issue_date,
            'tamper_hash' => $tamperHash ?: null,
        ];
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

        if ($algorithm === 'keccak256' && function_exists('openssl_digest')) {
            $digest = @openssl_digest($encoded, 'sha3-256');
            if (is_string($digest) && $digest !== '') {
                return $digest;
            }
        }

        return hash($algorithm, $encoded);
    }

    protected function analyticsFriendlyDate(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Throwable) {
            return is_scalar($value) ? (string) $value : null;
        }
    }

    protected function analyticsDateTimeIso(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
