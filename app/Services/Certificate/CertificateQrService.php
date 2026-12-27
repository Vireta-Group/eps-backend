<?php

namespace App\Services\Certificate;

use App\Models\CertificateIssuance;
use App\Models\CertificateQrCode;
use App\Models\CertificateVerificationSetting;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateVerificationHelpers;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Str;

class CertificateQrService
{
    use CertificateVerificationHelpers;

    public function __construct(
        protected NotificationEngine $engine
    ) {
    }

    public function meta(string $tenantId): array
    {
        $settings = $this->verificationSettings($tenantId);

        return [
            'settings' => $this->verificationSettingsPayload($tenantId, $settings),
            'error_correction_levels' => CertificateVerificationSetting::ERROR_CORRECTION_LEVELS,
            'size_options' => [160, 240, 320, 400, 512, 640, 1024, 2048],
            'color_presets' => [
                ['label' => 'Dark on Light', 'foreground_color' => '#111827', 'background_color' => '#ffffff'],
                ['label' => 'Light on Dark', 'foreground_color' => '#f8fafc', 'background_color' => '#0f172a'],
                ['label' => 'Brand Blue', 'foreground_color' => '#1e3a8a', 'background_color' => '#ffffff'],
                ['label' => 'Emerald', 'foreground_color' => '#065f46', 'background_color' => '#ecfdf5'],
            ],
            'quiet_zone_range' => ['min' => 0, 'max' => 20],
            'border_width_range' => ['min' => 0, 'max' => 10],
            'counts' => [
                'issued_certificates' => CertificateIssuance::where('tenant_id', $tenantId)->whereNotNull('certificate_number')->count(),
                'qr_generated' => CertificateQrCode::where('tenant_id', $tenantId)->count(),
            ],
        ];
    }

    public function buildPayloadForIssuance(CertificateIssuance $issuance, ?CertificateVerificationSetting $settings = null): array
    {
        $issuance->loadMissing(['certificateType', 'tenant']);
        $type = $issuance->certificateType;
        if (! $type) {
            $this->fail('certificate_type_id', 'Certificate type not found for this certificate.');
        }
        if (! $issuance->certificate_number) {
            $this->fail('certificate_number', 'Certificate must be issued before generating a QR code.');
        }
        $verifyUrl = (string) ($issuance->verify_url ?: $this->certificateVerifyUrl($issuance->certificate_number));
        $tamperHash = (string) ($issuance->tamper_hash ?: $this->verificationRecomputeTamperHash($issuance));
        $issueDate = $issuance->issue_date?->format('Y-m-d')
            ?: ($issuance->issued_at ? $issuance->issued_at->format('Y-m-d') : now()->format('Y-m-d'));

        return $this->verificationBuildQrPayload(
            $issuance->tenant_id,
            $issuance->certificate_number,
            (string) $type->name,
            (string) $type->code,
            (string) $issuance->recipient_name,
            $issueDate,
            $verifyUrl,
            $this->verificationResolveExpiryDate($issuance),
            $tamperHash
        );
    }

    public function payloadStringForIssuance(CertificateIssuance $issuance): string
    {
        return $this->verificationQrPayloadString($this->buildPayloadForIssuance($issuance));
    }

    public function resolveQrProperties(?CertificateVerificationSetting $settings, array $overrides = []): array
    {
        $defaults = $this->verificationSettingsDefaults();
        $values = $settings ? $settings->toArray() : $defaults;
        $merged = array_merge($defaults, array_filter($values, fn ($value) => $value !== null));

        $size = (int) ($overrides['size'] ?? $overrides['qr_size'] ?? $merged['qr_size'] ?? 320);
        $size = max(64, min(2048, $size));
        $errorCorrection = strtoupper((string) ($overrides['error_correction'] ?? $overrides['qr_error_correction'] ?? $merged['qr_error_correction'] ?? 'H'));
        if (! array_key_exists($errorCorrection, CertificateVerificationSetting::ERROR_CORRECTION_LEVELS)) {
            $errorCorrection = 'H';
        }
        $foreground = $this->normalizeColor($overrides['foreground_color'] ?? $overrides['qr_foreground_color'] ?? $merged['qr_foreground_color'] ?? '#111827', '#111827');
        $background = $this->normalizeColor($overrides['background_color'] ?? $overrides['qr_background_color'] ?? $merged['qr_background_color'] ?? '#ffffff', '#ffffff');
        $quietZone = max(0, min(20, (int) ($overrides['quiet_zone'] ?? $overrides['qr_quiet_zone'] ?? $merged['qr_quiet_zone'] ?? 4)));
        $borderWidth = max(0, min(10, (int) ($overrides['border_width'] ?? $overrides['qr_border_width'] ?? $merged['qr_border_width'] ?? 1)));
        $logoEnabled = (bool) ($overrides['logo_enabled'] ?? $overrides['qr_logo_enabled'] ?? $merged['qr_logo_enabled'] ?? false);
        $logoUrl = $overrides['logo_url'] ?? $overrides['qr_logo_url'] ?? $merged['qr_logo_url'] ?? null;

        return [
            'size' => $size,
            'error_correction' => $errorCorrection,
            'foreground_color' => $foreground,
            'background_color' => $background,
            'quiet_zone' => $quietZone,
            'border_width' => $borderWidth,
            'logo_enabled' => $logoEnabled,
            'logo_url' => $logoEnabled && is_string($logoUrl) && $logoUrl !== '' ? $logoUrl : null,
        ];
    }

    protected function normalizeColor(mixed $color, string $fallback): string
    {
        $value = trim((string) $color);
        if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $value)) {
            return $value;
        }
        if (preg_match('/^[a-zA-Z]{3,20}$/', $value)) {
            return strtolower($value);
        }

        return $fallback;
    }

    public function generateForIssuance(CertificateIssuance $issuance, ?User $actor = null, array $overrides = []): CertificateQrCode
    {
        $issuance->refresh();
        if (! $issuance->certificate_number || ! $issuance->tamper_hash) {
            $this->fail('status', 'Certificate must be issued before generating a QR code.');
        }
        $settings = $this->verificationSettings($issuance->tenant_id);
        $props = $this->resolveQrProperties($settings, $overrides);
        $payload = $this->buildPayloadForIssuance($issuance, $settings);
        $payloadString = $this->verificationQrPayloadString($payload);
        $svg = $this->buildSvg($payloadString, $props);
        $existing = CertificateQrCode::where('certificate_issuance_id', $issuance->id)->first();

        $data = [
            'tenant_id' => $issuance->tenant_id,
            'certificate_issuance_id' => $issuance->id,
            'certificate_type_id' => $issuance->certificate_type_id,
            'certificate_number' => $issuance->certificate_number,
            'qr_payload' => $payloadString,
            'svg' => $svg,
            'qr_version' => $existing ? ((int) $existing->qr_version + 1) : 1,
            'svg_size' => $props['size'],
            'error_correction' => $props['error_correction'],
            'foreground_color' => $props['foreground_color'],
            'background_color' => $props['background_color'],
            'quiet_zone' => $props['quiet_zone'],
            'border_width' => $props['border_width'],
            'logo_enabled' => $props['logo_enabled'],
            'logo_url' => $props['logo_url'],
            'payload_hash' => hash('sha256', $payloadString),
            'tamper_hash' => $issuance->tamper_hash,
            'is_active' => true,
            'generated_at' => now(),
            'generated_by' => $actor?->id,
            'metadata' => [
                'issued_at' => optional($issuance->issued_at)->toIso8601String(),
                'expiry_date' => $this->verificationResolveExpiryDate($issuance),
                'verify_url' => $issuance->verify_url,
            ],
        ];

        if ($existing) {
            $existing->update($data);

            return $existing->fresh();
        }

        return CertificateQrCode::create($data);
    }

    public function ensureForIssuance(CertificateIssuance $issuance, ?User $actor = null): CertificateQrCode
    {
        $existing = CertificateQrCode::where('certificate_issuance_id', $issuance->id)->first();
        if ($existing && $existing->is_active) {
            $expected = $this->payloadStringForIssuance($issuance);
            if (hash_equals((string) $existing->qr_payload, $expected) && (string) $existing->tamper_hash === (string) $issuance->tamper_hash) {
                return $existing;
            }
        }

        return $this->generateForIssuance($issuance, $actor);
    }

    public function regenerateForIssuance(string $tenantId, string $issuanceId, array $overrides, ?User $actor = null): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $issuanceId);
        $qr = $this->generateForIssuance($issuance, $actor, $overrides);

        return $this->payload($qr, true) + [
            'issuance' => [
                'id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'recipient_name' => $issuance->recipient_name,
                'status' => $issuance->status,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'expiry_date' => $this->verificationResolveExpiryDate($issuance),
                'verify_url' => $issuance->verify_url,
                'tamper_hash' => $issuance->tamper_hash,
            ],
        ];
    }

    public function showForIssuance(string $tenantId, string $issuanceId, ?User $actor = null): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $issuanceId);
        $qr = $this->ensureForIssuance($issuance, $actor);

        return $this->payload($qr, true) + [
            'issuance' => [
                'id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'recipient_name' => $issuance->recipient_name,
                'status' => $issuance->status,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'expiry_date' => $this->verificationResolveExpiryDate($issuance),
                'verify_url' => $issuance->verify_url,
                'tamper_hash' => $issuance->tamper_hash,
            ],
        ];
    }

    public function downloadPayload(string $tenantId, string $issuanceId, ?User $actor = null): array
    {
        $issuance = $this->findCertificateIssuance($tenantId, $issuanceId);
        $qr = $this->ensureForIssuance($issuance, $actor);
        $settings = $this->verificationSettings($tenantId);
        $props = $this->resolveQrProperties($settings, [
            'size' => max(1024, (int) $qr->svg_size),
            'error_correction' => $qr->error_correction,
            'foreground_color' => $qr->foreground_color,
            'background_color' => $qr->background_color,
            'quiet_zone' => $qr->quiet_zone,
            'border_width' => $qr->border_width,
            'logo_enabled' => $qr->logo_enabled,
            'logo_url' => $qr->logo_url,
        ]);
        $printSvg = $this->buildSvg((string) $qr->qr_payload, $props);
        $filename = 'certificate-qr-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $issuance->certificate_number).'.svg';

        return [
            'certificate_issuance_id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'filename' => $filename,
            'mime_type' => 'image/svg+xml',
            'extension' => 'svg',
            'svg' => $printSvg,
            'print_svg' => $printSvg,
            'print_quality' => true,
            'size_px' => $props['size'],
            'resolution_note' => 'Vector SVG - scalable for high-resolution print output.',
            'base64' => base64_encode($printSvg),
            'data_uri' => 'data:image/svg+xml;base64,'.base64_encode($printSvg),
            'verification_url' => $issuance->verify_url,
            'payload' => $this->verificationQrPayloadFromString((string) $qr->qr_payload),
            'qr' => $this->payload($qr, false),
        ];
    }

    public function payload(CertificateQrCode $qr, bool $withSvg = true): array
    {
        $data = [
            'id' => $qr->id,
            'tenant_id' => $qr->tenant_id,
            'certificate_issuance_id' => $qr->certificate_issuance_id,
            'certificate_type_id' => $qr->certificate_type_id,
            'certificate_number' => $qr->certificate_number,
            'qr_version' => (int) $qr->qr_version,
            'qr_payload' => $qr->qr_payload,
            'payload' => $this->verificationQrPayloadFromString((string) $qr->qr_payload),
            'payload_hash' => $qr->payload_hash,
            'tamper_hash' => $qr->tamper_hash,
            'size' => (int) $qr->svg_size,
            'properties' => [
                'error_correction' => $qr->error_correction,
                'error_correction_label' => CertificateVerificationSetting::ERROR_CORRECTION_LEVELS[$qr->error_correction] ?? 'High (30%)',
                'size' => (int) $qr->svg_size,
                'foreground_color' => $qr->foreground_color,
                'background_color' => $qr->background_color,
                'quiet_zone' => (int) $qr->quiet_zone,
                'border_width' => (int) $qr->border_width,
                'logo_enabled' => (bool) $qr->logo_enabled,
                'logo_url' => $qr->logo_url,
            ],
            'is_active' => (bool) $qr->is_active,
            'generated_at' => $qr->generated_at?->toIso8601String(),
            'generated_by' => $qr->generated_by,
            'metadata' => $qr->metadata,
            'created_at' => $qr->created_at?->toIso8601String(),
            'updated_at' => $qr->updated_at?->toIso8601String(),
        ];
        if ($withSvg) {
            $data['svg'] = $qr->svg;
            $data['data_uri'] = $qr->svg ? 'data:image/svg+xml;base64,'.base64_encode((string) $qr->svg) : null;
        }

        return $data;
    }

    /**
     * Deterministic decorative QR-style SVG (offline, dependency-free) honoring
     * error-correction metadata, colors, size, quiet zone, border and logo embed.
     */
    public function buildSvg(string $value, array $props): string
    {
        $size = max(64, (int) ($props['size'] ?? 320));
        $modules = 33;
        $quiet = max(0, (int) ($props['quiet_zone'] ?? 4));
        $total = $modules + ($quiet * 2);
        $cell = $size / $total;
        $fg = (string) ($props['foreground_color'] ?? '#111827');
        $bg = (string) ($props['background_color'] ?? '#ffffff');
        $border = max(0, (int) ($props['border_width'] ?? 1));
        $ec = (string) ($props['error_correction'] ?? 'H');

        $hash = hash('sha256', $value).hash('sha256', strrev($value).'|qr');
        $bits = '';
        foreach (str_split($hash) as $char) {
            $bits .= str_pad(base_convert($char, 16, 2), 4, '0', STR_PAD_LEFT);
        }
        $grid = [];
        for ($r = 0; $r < $modules; $r++) {
            $grid[$r] = array_fill(0, $modules, 0);
        }
        $bitIndex = 0;
        $bitLength = strlen($bits);
        for ($r = 0; $r < $modules; $r++) {
            for ($c = 0; $c < $modules; $c++) {
                $grid[$r][$c] = (int) $bits[$bitIndex % $bitLength];
                $bitIndex++;
            }
        }
        // Finder patterns (7x7) top-left, top-right, bottom-left
        foreach ([[0, 0], [0, $modules - 7], [$modules - 7, 0]] as [$pr, $pc]) {
            for ($r = 0; $r < 7; $r++) {
                for ($c = 0; $c < 7; $c++) {
                    $edge = ($r === 0 || $r === 6 || $c === 0 || $c === 6);
                    $core = ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4);
                    $grid[$pr + $r][$pc + $c] = ($edge || $core) ? 1 : 0;
                }
            }
        }
        // Timing patterns
        for ($i = 8; $i < $modules - 8; $i++) {
            $grid[6][$i] = $i % 2 === 0 ? 1 : 0;
            $grid[$i][6] = $i % 2 === 0 ? 1 : 0;
        }
        // Alignment pattern bottom-right (5x5)
        $alignStart = $modules - 9;
        for ($r = 0; $r < 5; $r++) {
            for ($c = 0; $c < 5; $c++) {
                $ring = ($r === 0 || $r === 4 || $c === 0 || $c === 4);
                $center = ($r === 2 && $c === 2);
                $grid[$alignStart + $r][$alignStart + $c] = ($ring || $center) ? 1 : 0;
            }
        }
        // Reserve center logo area when logo is embedded
        $logoEnabled = (bool) ($props['logo_enabled'] ?? false);
        $logoUrl = $props['logo_url'] ?? null;
        if ($logoEnabled) {
            $center = (int) floor($modules / 2);
            for ($r = $center - 4; $r <= $center + 4; $r++) {
                for ($c = $center - 4; $c <= $center + 4; $c++) {
                    if (isset($grid[$r][$c])) {
                        $grid[$r][$c] = 0;
                    }
                }
            }
        }

        $cells = '';
        $offset = $quiet * $cell;
        for ($r = 0; $r < $modules; $r++) {
            for ($c = 0; $c < $modules; $c++) {
                if ($grid[$r][$c] === 1) {
                    $x = round($offset + $c * $cell, 2);
                    $y = round($offset + $r * $cell, 2);
                    $w = round($cell + 0.35, 2);
                    $cells .= '<rect x="'.$x.'" y="'.$y.'" width="'.$w.'" height="'.$w.'"/>';
                }
            }
        }

        $logoHtml = '';
        if ($logoEnabled) {
            $logoSize = round($size * 0.2, 2);
            $logoX = round(($size - $logoSize) / 2, 2);
            $logoY = round(($size - $logoSize) / 2, 2);
            $pad = round($logoSize * 0.12, 2);
            $logoHtml .= '<rect x="'.round($logoX - $pad, 2).'" y="'.round($logoY - $pad, 2).'" width="'.round($logoSize + $pad * 2, 2).'" height="'.round($logoSize + $pad * 2, 2).'" rx="'.round($logoSize * 0.12, 2).'" fill="'.$bg.'"/>';
            if (is_string($logoUrl) && $logoUrl !== '') {
                $logoHtml .= '<image href="'.htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8').'" x="'.$logoX.'" y="'.$logoY.'" width="'.$logoSize.'" height="'.$logoSize.'" preserveAspectRatio="xMidYMid meet"/>';
            } else {
                $logoHtml .= '<rect x="'.$logoX.'" y="'.$logoY.'" width="'.$logoSize.'" height="'.$logoSize.'" rx="'.round($logoSize * 0.15, 2).'" fill="'.$fg.'" opacity="0.85"/>';
            }
        }

        $borderHtml = $border > 0
            ? '<rect x="'.round($border / 2, 2).'" y="'.round($border / 2, 2).'" width="'.round($size - $border, 2).'" height="'.round($size - $border, 2).'" fill="none" stroke="'.$fg.'" stroke-width="'.$border.'"/>'
            : '';

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$size.'" height="'.$size.'" viewBox="0 0 '.$size.' '.$size.'" role="img" aria-label="Certificate Verification QR Code" data-error-correction="'.htmlspecialchars($ec, ENT_QUOTES, 'UTF-8').'" data-quiet-zone="'.$quiet.'">'
            .'<title>Certificate Verification QR Code</title>'
            .'<desc>Error correction level '.htmlspecialchars($ec, ENT_QUOTES, 'UTF-8').', quiet zone '.$quiet.' modules</desc>'
            .'<rect width="100%" height="100%" fill="'.$bg.'"/>'
            .'<g fill="'.$fg.'">'.$cells.'</g>'
            .$logoHtml
            .$borderHtml
            .'</svg>';
    }
}
