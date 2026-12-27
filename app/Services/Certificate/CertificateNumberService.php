<?php

namespace App\Services\Certificate;

use App\Models\CertificateIssuance;
use App\Models\CertificateNumberFormat;
use App\Models\CertificateNumberResetLog;
use App\Models\CertificateNumberSequence;
use App\Models\CertificateReservedRange;
use App\Models\CertificateSerialLog;
use App\Models\CertificateType;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateIssueHelpers;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CertificateNumberService
{
    use CertificateIssueHelpers;

    public function __construct(
        protected CertificateTypeService $types,
        protected NotificationEngine $engine
    ) {
    }

    public function meta(string $tenantId): array
    {
        $this->types->ensureDefaultTypes($tenantId);
        $default = $this->ensureDefaultFormat($tenantId);

        return [
            'format_types' => CertificateNumberFormat::FORMAT_TYPES,
            'sequence_scopes' => CertificateNumberFormat::SEQUENCE_SCOPES,
            'tokens' => CertificateNumberFormat::TOKENS,
            'padding_options' => CertificateNumberFormat::PADDING_OPTIONS,
            'reset_types' => CertificateNumberResetLog::RESET_TYPES,
            'default_format' => $this->formatPayload($default),
            'counts' => [
                'formats' => CertificateNumberFormat::where('tenant_id', $tenantId)->count(),
                'sequences' => CertificateNumberSequence::where('tenant_id', $tenantId)->count(),
                'reserved_ranges' => CertificateReservedRange::where('tenant_id', $tenantId)->count(),
                'serials' => CertificateSerialLog::where('tenant_id', $tenantId)->count(),
            ],
        ];
    }

    public function ensureDefaultFormat(string $tenantId): CertificateNumberFormat
    {
        $existing = CertificateNumberFormat::where('tenant_id', $tenantId)
            ->where('is_default', true)
            ->orderBy('created_at')
            ->first();
        if ($existing) {
            return $existing;
        }
        $any = CertificateNumberFormat::where('tenant_id', $tenantId)->orderBy('created_at')->first();
        if ($any) {
            $any->update(['is_default' => true]);

            return $any;
        }

        return CertificateNumberFormat::create([
            'tenant_id' => $tenantId,
            'name' => 'Default Certificate Number Format',
            'format_type' => 'prefix_year_sequence',
            'prefix' => 'CERT',
            'separator' => '-',
            'include_year' => true,
            'include_type_code' => false,
            'sequence_scope' => 'yearly',
            'padding' => 4,
            'description' => 'Auto-created default format: CERT-YYYY-0001 with yearly reset.',
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    public function listFormats(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $this->ensureDefaultFormat($tenantId);
        $query = CertificateNumberFormat::where('tenant_id', $tenantId)
            ->with(['certificateType:id,name,code']);

        if (isset($filters['is_active']) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($where) use ($search) {
                $where->where('name', 'ilike', '%'.$search.'%')
                    ->orWhere('prefix', 'ilike', '%'.$search.'%')
                    ->orWhere('description', 'ilike', '%'.$search.'%');
            });
        }
        $query->orderByDesc('is_default')->orderBy('name');

        return $query->paginate($perPage)->through(fn (CertificateNumberFormat $format) => $this->formatPayload($format));
    }

    public function showFormat(string $tenantId, string $id): array
    {
        return $this->formatPayload($this->findCertificateNumberFormat($tenantId, $id));
    }

    public function createFormat(string $tenantId, array $data, User $actor): array
    {
        $this->ensureDefaultFormat($tenantId);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            $this->fail('name', 'Format name is required.');
        }
        if (CertificateNumberFormat::where('tenant_id', $tenantId)->where('name', $name)->exists()) {
            $this->fail('name', 'A number format with this name already exists.');
        }
        $formatType = $data['format_type'] ?? 'prefix_year_sequence';
        if (! array_key_exists($formatType, CertificateNumberFormat::FORMAT_TYPES)) {
            $this->fail('format_type', 'Invalid number format type selected.');
        }
        $scope = $data['sequence_scope'] ?? 'yearly';
        if (! array_key_exists($scope, CertificateNumberFormat::SEQUENCE_SCOPES)) {
            $this->fail('sequence_scope', 'Invalid sequence scope selected.');
        }
        $padding = (int) ($data['padding'] ?? 4);
        if (! in_array($padding, CertificateNumberFormat::PADDING_OPTIONS, true)) {
            $this->fail('padding', 'Padding must be one of 3, 4, 5 or 6 digits.');
        }
        $pattern = $this->normalizePattern($formatType, $data['custom_pattern'] ?? null);
        $typeId = $this->resolveOptionalTypeId($tenantId, $data['certificate_type_id'] ?? null);
        $prefix = $this->normalizePrefix($data['prefix'] ?? null);
        $separator = $this->normalizeSeparator($data['separator'] ?? null);
        $isDefault = ! empty($data['is_default']);

        $format = DB::transaction(function () use ($tenantId, $name, $formatType, $scope, $padding, $pattern, $typeId, $prefix, $separator, $isDefault, $data, $actor) {
            if ($isDefault) {
                CertificateNumberFormat::where('tenant_id', $tenantId)->update(['is_default' => false]);
            }

            return CertificateNumberFormat::create([
                'tenant_id' => $tenantId,
                'certificate_type_id' => $typeId,
                'name' => $name,
                'format_type' => $formatType,
                'prefix' => $prefix,
                'separator' => $separator,
                'include_year' => array_key_exists('include_year', $data) ? (bool) $data['include_year'] : true,
                'include_type_code' => array_key_exists('include_type_code', $data) ? (bool) $data['include_type_code'] : ($formatType === 'school_type_year_sequence'),
                'custom_pattern' => $pattern,
                'sequence_scope' => $scope,
                'padding' => $padding,
                'description' => $data['description'] ?? null,
                'is_default' => $isDefault,
                'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'metadata' => $data['metadata'] ?? null,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
        });

        return $this->formatPayload($format->fresh());
    }

    public function updateFormat(string $tenantId, string $id, array $data, User $actor): array
    {
        $format = $this->findCertificateNumberFormat($tenantId, $id);
        $formatType = $data['format_type'] ?? $format->format_type;
        if (! array_key_exists($formatType, CertificateNumberFormat::FORMAT_TYPES)) {
            $this->fail('format_type', 'Invalid number format type selected.');
        }
        $scope = $data['sequence_scope'] ?? $format->sequence_scope;
        if (! array_key_exists($scope, CertificateNumberFormat::SEQUENCE_SCOPES)) {
            $this->fail('sequence_scope', 'Invalid sequence scope selected.');
        }
        $padding = (int) ($data['padding'] ?? $format->padding);
        if (! in_array($padding, CertificateNumberFormat::PADDING_OPTIONS, true)) {
            $this->fail('padding', 'Padding must be one of 3, 4, 5 or 6 digits.');
        }
        $updates = [
            'format_type' => $formatType,
            'sequence_scope' => $scope,
            'padding' => $padding,
            'updated_by' => $actor->id,
        ];

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                $this->fail('name', 'Format name is required.');
            }
            if (CertificateNumberFormat::where('tenant_id', $tenantId)->where('name', $name)->where('id', '!=', $format->id)->exists()) {
                $this->fail('name', 'A number format with this name already exists.');
            }
            $updates['name'] = $name;
        }
        if (array_key_exists('prefix', $data)) {
            $updates['prefix'] = $this->normalizePrefix($data['prefix']);
        }
        if (array_key_exists('separator', $data)) {
            $updates['separator'] = $this->normalizeSeparator($data['separator']);
        }
        if (array_key_exists('include_year', $data)) {
            $updates['include_year'] = (bool) $data['include_year'];
        }
        if (array_key_exists('include_type_code', $data)) {
            $updates['include_type_code'] = (bool) $data['include_type_code'];
        }
        if (array_key_exists('custom_pattern', $data) || $formatType === 'custom') {
            $updates['custom_pattern'] = $this->normalizePattern($formatType, $data['custom_pattern'] ?? $format->custom_pattern);
        } else {
            $updates['custom_pattern'] = null;
        }
        if (array_key_exists('certificate_type_id', $data)) {
            $updates['certificate_type_id'] = $this->resolveOptionalTypeId($tenantId, $data['certificate_type_id']);
        }
        if (array_key_exists('description', $data)) {
            $updates['description'] = $data['description'];
        }
        if (array_key_exists('metadata', $data)) {
            $updates['metadata'] = $data['metadata'];
        }
        if (array_key_exists('is_active', $data)) {
            $updates['is_active'] = (bool) $data['is_active'];
            if (! $updates['is_active'] && $format->is_default) {
                $this->fail('is_active', 'The default number format cannot be deactivated.');
            }
        }
        if (! empty($data['is_default']) && ! $format->is_default) {
            CertificateNumberFormat::where('tenant_id', $tenantId)->update(['is_default' => false]);
            $updates['is_default'] = true;
        } elseif (array_key_exists('is_default', $data) && ! $data['is_default'] && $format->is_default) {
            $this->fail('is_default', 'Select another format as default instead of unsetting the default format.');
        }
        $format->update($updates);

        return $this->formatPayload($format->fresh());
    }

    public function deleteFormat(string $tenantId, string $id): array
    {
        $format = $this->findCertificateNumberFormat($tenantId, $id);
        if ($format->is_default) {
            $this->fail('format', 'The default number format cannot be deleted.');
        }
        if (CertificateSerialLog::where('tenant_id', $tenantId)->where('format_id', $format->id)->exists()) {
            $this->fail('format', 'This format has already been used and cannot be deleted.');
        }
        if (CertificateNumberSequence::where('tenant_id', $tenantId)->where('format_id', $format->id)->where('last_number', '>', 0)->exists()) {
            $this->fail('format', 'This format has an active sequence and cannot be deleted.');
        }
        DB::transaction(function () use ($tenantId, $format) {
            CertificateNumberSequence::where('tenant_id', $tenantId)->where('format_id', $format->id)->delete();
            CertificateReservedRange::where('tenant_id', $tenantId)->where('format_id', $format->id)->delete();
            $format->delete();
        });

        return ['deleted' => true, 'id' => $id];
    }

    public function setDefaultFormat(string $tenantId, string $id, User $actor): array
    {
        $format = $this->findCertificateNumberFormat($tenantId, $id);
        if (! $format->is_active) {
            $this->fail('format', 'An inactive format cannot be set as default.');
        }
        DB::transaction(function () use ($tenantId, $format, $actor) {
            CertificateNumberFormat::where('tenant_id', $tenantId)->update(['is_default' => false]);
            $format->update(['is_default' => true, 'updated_by' => $actor->id]);
        });

        return $this->formatPayload($format->fresh());
    }

    public function previewFormat(string $tenantId, array $data): array
    {
        $this->types->ensureDefaultTypes($tenantId);
        $formatType = $data['format_type'] ?? 'prefix_year_sequence';
        if (! array_key_exists($formatType, CertificateNumberFormat::FORMAT_TYPES)) {
            $this->fail('format_type', 'Invalid number format type selected.');
        }
        $scope = $data['sequence_scope'] ?? 'yearly';
        if (! array_key_exists($scope, CertificateNumberFormat::SEQUENCE_SCOPES)) {
            $this->fail('sequence_scope', 'Invalid sequence scope selected.');
        }
        $padding = (int) ($data['padding'] ?? 4);
        if (! in_array($padding, CertificateNumberFormat::PADDING_OPTIONS, true)) {
            $this->fail('padding', 'Padding must be one of 3, 4, 5 or 6 digits.');
        }
        $pattern = $this->normalizePattern($formatType, $data['custom_pattern'] ?? null);
        $type = null;
        if (! empty($data['certificate_type_id'])) {
            $type = CertificateType::where('tenant_id', $tenantId)->find($data['certificate_type_id']);
            if (! $type) {
                $this->fail('certificate_type_id', 'Certificate type not found in this school.');
            }
        }
        $format = new CertificateNumberFormat();
        $format->forceFill([
            'format_type' => $formatType,
            'prefix' => $this->normalizePrefix($data['prefix'] ?? null),
            'separator' => $this->normalizeSeparator($data['separator'] ?? null),
            'include_year' => array_key_exists('include_year', $data) ? (bool) $data['include_year'] : true,
            'include_type_code' => array_key_exists('include_type_code', $data) ? (bool) $data['include_type_code'] : ($formatType === 'school_type_year_sequence'),
            'custom_pattern' => $pattern,
            'sequence_scope' => $scope,
            'padding' => $padding,
        ]);
        $sequence = max(1, (int) ($data['sequence'] ?? 1));
        $year = (int) ($data['year'] ?? now()->year);
        if ($year < 2000 || $year > 2100) {
            $this->fail('year', 'Year must be between 2000 and 2100.');
        }
        $schoolCode = $this->certificateTenantSchoolCode($tenantId);
        $typeCode = $this->certificateTypeCode($type);

        return [
            'preview_number' => $this->formatNumber($format, $sequence, $year, $typeCode, $schoolCode),
            'format' => [
                'format_type' => $formatType,
                'format_type_label' => CertificateNumberFormat::FORMAT_TYPES[$formatType] ?? $formatType,
                'sequence_scope' => $scope,
                'sequence_scope_label' => CertificateNumberFormat::SEQUENCE_SCOPES[$scope] ?? $scope,
                'padding' => $padding,
                'prefix' => $format->prefix,
                'separator' => $format->separator,
                'custom_pattern' => $pattern,
                'include_year' => (bool) $format->include_year,
                'include_type_code' => (bool) $format->include_type_code,
            ],
            'sample' => [
                'school_code' => $schoolCode,
                'type_code' => $typeCode,
                'year' => $year,
                'sequence' => $sequence,
            ],
            'tokens' => CertificateNumberFormat::TOKENS,
        ];
    }

    public function formatNumber(CertificateNumberFormat $format, int $sequence, int $year, ?string $typeCode, string $schoolCode): string
    {
        $prefix = strtoupper(trim((string) ($format->prefix ?: 'CERT')));
        $typeCode = strtoupper(trim((string) ($typeCode ?: 'CERT')));
        $schoolCode = strtoupper(trim((string) ($schoolCode ?: 'SCHOOL')));
        $padding = (int) ($format->padding ?: 4);
        if ($padding < 1) {
            $padding = 4;
        }
        $padded = str_pad((string) max(0, $sequence), $padding, '0', STR_PAD_LEFT);
        $yearString = (string) $year;
        $yy = substr($yearString, -2);
        $formatType = $format->format_type ?: 'prefix_year_sequence';

        if ($formatType === 'custom' && trim((string) $format->custom_pattern) !== '') {
            return strtr(trim((string) $format->custom_pattern), [
                '{PREFIX}' => $prefix,
                '{SCHOOL_CODE}' => $schoolCode,
                '{TYPE_CODE}' => $typeCode,
                '{YEAR}' => $yearString,
                '{YY}' => $yy,
                '{SEQ}' => (string) $sequence,
                '{PADDED_SEQ}' => $padded,
            ]);
        }

        $separator = $format->separator;
        $separator = ($separator === null || $separator === '') ? '-' : (string) $separator;
        $includeYear = $format->include_year !== null ? (bool) $format->include_year : true;
        $includeType = $format->include_type_code !== null ? (bool) $format->include_type_code : false;

        if ($formatType === 'school_type_year_sequence') {
            $parts = [$schoolCode, $typeCode];
            if ($includeYear) {
                $parts[] = $yearString;
            }
            $parts[] = $padded;
        } else {
            $parts = [$prefix];
            if ($includeType) {
                $parts[] = $typeCode;
            }
            if ($includeYear) {
                $parts[] = $yearString;
            }
            $parts[] = $padded;
        }

        return implode($separator, $parts);
    }

    public function generateNumber(string $tenantId, CertificateType $type, ?User $actor = null, ?CertificateNumberFormat $format = null): array
    {
        $format = $format ?: $this->resolveFormatForType($tenantId, $type);
        $year = (int) now()->year;
        $scope = $this->scopeInfo($format, $type, $year);

        return DB::transaction(function () use ($tenantId, $type, $actor, $format, $year, $scope) {
            $sequence = CertificateNumberSequence::where('tenant_id', $tenantId)
                ->where('format_id', $format->id)
                ->where('scope_key', $scope['scope_key'])
                ->lockForUpdate()
                ->first();
            $resetLog = null;

            if (! $sequence) {
                $attributes = [
                    'tenant_id' => $tenantId,
                    'format_id' => $format->id,
                    'certificate_type_id' => $scope['type_scoped'] ? $type->id : null,
                    'scope_key' => $scope['scope_key'],
                    'year' => $year,
                    'last_number' => 0,
                    'reset_count' => 0,
                ];
                if ($scope['year_scoped']) {
                    $previousQuery = CertificateNumberSequence::where('tenant_id', $tenantId)
                        ->where('format_id', $format->id)
                        ->where('year', '<', $year)
                        ->where('scope_key', '!=', $scope['scope_key']);
                    if ($scope['type_scoped']) {
                        $previousQuery->where('certificate_type_id', $type->id);
                    } else {
                        $previousQuery->whereNull('certificate_type_id');
                    }
                    $previous = $previousQuery->orderByDesc('year')->lockForUpdate()->first();
                    if ($previous && (int) $previous->last_number > 0) {
                        $existsLog = CertificateNumberResetLog::where('tenant_id', $tenantId)
                            ->where('format_id', $format->id)
                            ->where('scope_key', $scope['scope_key'])
                            ->where('reset_type', 'annual')
                            ->exists();
                        if (! $existsLog) {
                            $resetLog = CertificateNumberResetLog::create([
                                'tenant_id' => $tenantId,
                                'format_id' => $format->id,
                                'certificate_type_id' => $scope['type_scoped'] ? $type->id : null,
                                'scope_key' => $scope['scope_key'],
                                'reset_type' => 'annual',
                                'previous_year' => $previous->year,
                                'previous_last_number' => (int) $previous->last_number,
                                'new_start_number' => 1,
                                'reason' => 'Annual sequence reset for '.$year,
                                'reset_by' => $actor?->id,
                                'reset_at' => now(),
                                'metadata' => [
                                    'year' => $year,
                                    'previous_scope_key' => $previous->scope_key,
                                ],
                            ]);
                            $attributes['reset_count'] = 1;
                            $attributes['last_reset_at'] = now();
                        }
                    }
                }
                $sequence = CertificateNumberSequence::create($attributes);
            }

            $candidate = ((int) $sequence->last_number) + 1;
            if ($candidate < 1) {
                $candidate = 1;
            }
            $schoolCode = $this->certificateTenantSchoolCode($tenantId);
            $typeCode = $this->certificateTypeCode($type);
            $number = null;
            $attempts = 0;
            while ($attempts < 100000) {
                $attempts++;
                $proposed = $this->formatNumber($format, $candidate, $year, $typeCode, $schoolCode);
                if ($this->isReservedCandidate($tenantId, $format, $type, $year, $candidate, $proposed)) {
                    $candidate++;
                    continue;
                }
                if (CertificateSerialLog::where('tenant_id', $tenantId)->where('certificate_number', $proposed)->exists()) {
                    $candidate++;
                    continue;
                }
                if (CertificateIssuance::where('tenant_id', $tenantId)->where('certificate_number', $proposed)->exists()) {
                    $candidate++;
                    continue;
                }
                $number = $proposed;
                break;
            }
            if ($number === null) {
                $this->fail('certificate_number', 'Unable to generate a unique certificate number. Please check reserved ranges and number format.');
            }

            $sequence->update([
                'last_number' => $candidate,
                'last_used_number' => $number,
                'last_used_at' => now(),
            ]);

            return [
                'certificate_number' => $number,
                'format_id' => $format->id,
                'format_name' => $format->name,
                'sequence_number' => $candidate,
                'year' => $year,
                'scope_key' => $scope['scope_key'],
                'prefix' => $format->prefix ?: 'CERT',
                'padding' => (int) ($format->padding ?: 4),
                'reset_occurred' => $resetLog !== null,
                'reset_log_id' => $resetLog?->id,
            ];
        });
    }

    public function recordSerialLog(
        string $tenantId,
        array $numberData,
        CertificateType $type,
        string $issuanceId,
        ?User $actor = null,
        Carbon|string|null $issuedAt = null
    ): CertificateSerialLog {
        $at = $issuedAt instanceof Carbon ? $issuedAt : ($issuedAt ? Carbon::parse($issuedAt) : now());

        return CertificateSerialLog::create([
            'tenant_id' => $tenantId,
            'certificate_number' => $numberData['certificate_number'],
            'format_id' => $numberData['format_id'] ?? null,
            'certificate_type_id' => $type->id,
            'certificate_issuance_id' => $issuanceId,
            'sequence_number' => $numberData['sequence_number'] ?? null,
            'year' => $numberData['year'] ?? $at->year,
            'scope_key' => $numberData['scope_key'] ?? null,
            'prefix' => $numberData['prefix'] ?? null,
            'status' => 'used',
            'issued_at' => $at,
            'issued_by' => $actor?->id,
            'metadata' => [
                'format_name' => $numberData['format_name'] ?? null,
                'padding' => $numberData['padding'] ?? null,
                'reset_occurred' => $numberData['reset_occurred'] ?? false,
            ],
        ]);
    }

    public function listSequences(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateNumberSequence::where('tenant_id', $tenantId)
            ->with(['format:id,name,format_type,prefix,sequence_scope,padding', 'certificateType:id,name,code']);
        if (! empty($filters['format_id'])) {
            $query->where('format_id', $filters['format_id']);
        }
        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (isset($filters['year']) && $filters['year'] !== null && $filters['year'] !== '') {
            $query->where('year', (int) $filters['year']);
        }
        $query->orderByDesc('last_used_at')->orderByDesc('updated_at');

        return $query->paginate($perPage)->through(fn (CertificateNumberSequence $sequence) => $this->sequencePayload($sequence));
    }

    public function resetSequence(string $tenantId, string $formatId, array $data, User $actor): array
    {
        $format = $this->findCertificateNumberFormat($tenantId, $formatId);
        $type = null;
        if (! empty($data['certificate_type_id'])) {
            $type = CertificateType::where('tenant_id', $tenantId)->find($data['certificate_type_id']);
            if (! $type) {
                $this->fail('certificate_type_id', 'Certificate type not found in this school.');
            }
        }
        $year = isset($data['year']) && $data['year'] !== null && $data['year'] !== '' ? (int) $data['year'] : (int) now()->year;
        if ($year < 2000 || $year > 2100) {
            $this->fail('year', 'Year must be between 2000 and 2100.');
        }
        $scope = $this->scopeInfo($format, $type, $year);
        $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;
        if ($reason === '') {
            $reason = null;
        }

        return DB::transaction(function () use ($tenantId, $format, $type, $year, $scope, $reason, $actor) {
            $sequence = CertificateNumberSequence::where('tenant_id', $tenantId)
                ->where('format_id', $format->id)
                ->where('scope_key', $scope['scope_key'])
                ->lockForUpdate()
                ->first();
            if (! $sequence) {
                $sequence = CertificateNumberSequence::create([
                    'tenant_id' => $tenantId,
                    'format_id' => $format->id,
                    'certificate_type_id' => $scope['type_scoped'] ? ($type?->id) : null,
                    'scope_key' => $scope['scope_key'],
                    'year' => $year,
                    'last_number' => 0,
                    'reset_count' => 0,
                ]);
            }
            $previous = (int) $sequence->last_number;
            $sequence->update([
                'last_number' => 0,
                'reset_count' => (int) $sequence->reset_count + 1,
                'last_reset_at' => now(),
            ]);
            $log = CertificateNumberResetLog::create([
                'tenant_id' => $tenantId,
                'format_id' => $format->id,
                'certificate_type_id' => $scope['type_scoped'] ? ($type?->id) : null,
                'scope_key' => $scope['scope_key'],
                'reset_type' => 'manual',
                'previous_year' => $year,
                'previous_last_number' => $previous,
                'new_start_number' => 1,
                'reason' => $reason ?: 'Manual sequence reset',
                'reset_by' => $actor->id,
                'reset_at' => now(),
                'metadata' => [
                    'year' => $year,
                    'previous_last_used_number' => $sequence->last_used_number,
                ],
            ]);

            return [
                'sequence' => $this->sequencePayload($sequence->fresh()),
                'reset_log' => $this->resetLogPayload($log->load(['format', 'certificateType', 'resetter'])),
            ];
        });
    }

    public function resetHistory(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateNumberResetLog::where('tenant_id', $tenantId)
            ->with(['format:id,name,prefix', 'certificateType:id,name,code', 'resetter:id,name_en,name_bn,email']);
        if (! empty($filters['format_id'])) {
            $query->where('format_id', $filters['format_id']);
        }
        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (! empty($filters['reset_type'])) {
            $query->where('reset_type', $filters['reset_type']);
        }
        if (isset($filters['year']) && $filters['year'] !== null && $filters['year'] !== '') {
            $query->where('previous_year', (int) $filters['year']);
        }
        $query->orderByDesc('reset_at');

        return $query->paginate($perPage)->through(fn (CertificateNumberResetLog $log) => $this->resetLogPayload($log));
    }

    public function listReservedRanges(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateReservedRange::where('tenant_id', $tenantId)
            ->with(['format:id,name,prefix', 'certificateType:id,name,code', 'reserver:id,name_en,name_bn,email']);
        if (! empty($filters['format_id'])) {
            $query->where('format_id', $filters['format_id']);
        }
        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (isset($filters['is_active']) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (isset($filters['year']) && $filters['year'] !== null && $filters['year'] !== '') {
            $query->where(function ($where) use ($filters) {
                $where->where('year', (int) $filters['year'])->orWhereNull('year');
            });
        }
        $query->orderByDesc('created_at');

        return $query->paginate($perPage)->through(fn (CertificateReservedRange $range) => $this->reservedRangePayload($range));
    }

    public function createReservedRange(string $tenantId, array $data, User $actor): array
    {
        $formatId = ! empty($data['format_id']) ? $this->findCertificateNumberFormat($tenantId, $data['format_id'])->id : null;
        $type = null;
        if (! empty($data['certificate_type_id'])) {
            $type = CertificateType::where('tenant_id', $tenantId)->find($data['certificate_type_id']);
            if (! $type) {
                $this->fail('certificate_type_id', 'Certificate type not found in this school.');
            }
        }
        $start = (int) ($data['range_start'] ?? 0);
        $end = (int) ($data['range_end'] ?? 0);
        if ($start < 1) {
            $this->fail('range_start', 'Range start must be at least 1.');
        }
        if ($end < $start) {
            $this->fail('range_end', 'Range end must be greater than or equal to range start.');
        }
        $year = isset($data['year']) && $data['year'] !== null && $data['year'] !== '' ? (int) $data['year'] : null;
        if ($year !== null && ($year < 2000 || $year > 2100)) {
            $this->fail('year', 'Year must be between 2000 and 2100.');
        }
        $prefix = isset($data['prefix']) ? trim((string) $data['prefix']) : null;
        $prefix = $prefix === '' ? null : strtoupper($prefix);
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true;
        if ($isActive && $this->hasOverlappingReservedRange($tenantId, $formatId, $type?->id, $year, $start, $end)) {
            $this->fail('range_start', 'Reserved range overlaps with an existing active range.');
        }

        $range = CertificateReservedRange::create([
            'tenant_id' => $tenantId,
            'format_id' => $formatId,
            'certificate_type_id' => $type?->id,
            'prefix' => $prefix,
            'year' => $year,
            'range_start' => $start,
            'range_end' => $end,
            'reason' => $data['reason'] ?? null,
            'is_active' => $isActive,
            'reserved_by' => $actor->id,
        ]);

        return $this->reservedRangePayload($range->load(['format', 'certificateType', 'reserver']));
    }

    public function updateReservedRange(string $tenantId, string $id, array $data, User $actor): array
    {
        $range = $this->findCertificateReservedRange($tenantId, $id);
        $formatId = $range->format_id;
        if (array_key_exists('format_id', $data)) {
            $formatId = ! empty($data['format_id']) ? $this->findCertificateNumberFormat($tenantId, $data['format_id'])->id : null;
        }
        $typeId = $range->certificate_type_id;
        if (array_key_exists('certificate_type_id', $data)) {
            $typeId = null;
            if (! empty($data['certificate_type_id'])) {
                $type = CertificateType::where('tenant_id', $tenantId)->find($data['certificate_type_id']);
                if (! $type) {
                    $this->fail('certificate_type_id', 'Certificate type not found in this school.');
                }
                $typeId = $type->id;
            }
        }
        $start = array_key_exists('range_start', $data) ? (int) $data['range_start'] : (int) $range->range_start;
        $end = array_key_exists('range_end', $data) ? (int) $data['range_end'] : (int) $range->range_end;
        if ($start < 1) {
            $this->fail('range_start', 'Range start must be at least 1.');
        }
        if ($end < $start) {
            $this->fail('range_end', 'Range end must be greater than or equal to range start.');
        }
        $year = array_key_exists('year', $data)
            ? ($data['year'] !== null && $data['year'] !== '' ? (int) $data['year'] : null)
            : $range->year;
        if ($year !== null && ($year < 2000 || $year > 2100)) {
            $this->fail('year', 'Year must be between 2000 and 2100.');
        }
        $prefix = array_key_exists('prefix', $data) ? trim((string) ($data['prefix'] ?? '')) : $range->prefix;
        $prefix = $prefix === null || $prefix === '' ? null : strtoupper($prefix);
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) $range->is_active;
        if ($isActive && $this->hasOverlappingReservedRange($tenantId, $formatId, $typeId, $year, $start, $end, $range->id)) {
            $this->fail('range_start', 'Reserved range overlaps with an existing active range.');
        }

        $range->update([
            'format_id' => $formatId,
            'certificate_type_id' => $typeId,
            'prefix' => $prefix,
            'year' => $year,
            'range_start' => $start,
            'range_end' => $end,
            'reason' => array_key_exists('reason', $data) ? $data['reason'] : $range->reason,
            'is_active' => $isActive,
            'reserved_by' => $actor->id,
        ]);

        return $this->reservedRangePayload($range->fresh()->load(['format', 'certificateType', 'reserver']));
    }

    public function deleteReservedRange(string $tenantId, string $id): array
    {
        $range = $this->findCertificateReservedRange($tenantId, $id);
        $range->delete();

        return ['deleted' => true, 'id' => $id];
    }

    public function listSerials(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateSerialLog::where('tenant_id', $tenantId)
            ->with(['format:id,name,prefix', 'certificateType:id,name,code', 'issuer:id,name_en,name_bn,email']);
        if (! empty($filters['format_id'])) {
            $query->where('format_id', $filters['format_id']);
        }
        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['year']) && $filters['year'] !== null && $filters['year'] !== '') {
            $query->where('year', (int) $filters['year']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where('certificate_number', 'ilike', '%'.$search.'%');
        }
        $query->orderByDesc('issued_at')->orderByDesc('created_at');

        return $query->paginate($perPage)->through(fn (CertificateSerialLog $log) => $this->serialPayload($log));
    }

    public function lastUsed(string $tenantId, array $filters = []): array
    {
        $logQuery = CertificateSerialLog::where('tenant_id', $tenantId);
        $seqQuery = CertificateNumberSequence::where('tenant_id', $tenantId);
        if (! empty($filters['format_id'])) {
            $logQuery->where('format_id', $filters['format_id']);
            $seqQuery->where('format_id', $filters['format_id']);
        }
        if (! empty($filters['certificate_type_id'])) {
            $logQuery->where('certificate_type_id', $filters['certificate_type_id']);
            $seqQuery->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (isset($filters['year']) && $filters['year'] !== null && $filters['year'] !== '') {
            $logQuery->where('year', (int) $filters['year']);
            $seqQuery->where('year', (int) $filters['year']);
        }
        $last = (clone $logQuery)
            ->with(['format:id,name,prefix', 'certificateType:id,name,code', 'issuer:id,name_en,name_bn,email'])
            ->orderByDesc('sequence_number')
            ->orderByDesc('issued_at')
            ->first();
        $sequences = $seqQuery
            ->with(['format:id,name,format_type,prefix,sequence_scope,padding', 'certificateType:id,name,code'])
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get()
            ->map(fn (CertificateNumberSequence $sequence) => $this->sequencePayload($sequence))
            ->values()
            ->all();

        return [
            'last_used_number' => $last?->certificate_number,
            'last_sequence_number' => $last?->sequence_number,
            'last_year' => $last?->year,
            'last_issued_at' => $last?->issued_at?->toIso8601String(),
            'last' => $last ? $this->serialPayload($last) : null,
            'sequences' => $sequences,
        ];
    }

    public function lookupNumber(string $tenantId, string $number): array
    {
        $number = trim($number);
        if ($number === '') {
            $this->fail('number', 'Certificate number is required.');
        }
        $issuance = CertificateIssuance::where('tenant_id', $tenantId)
            ->where('certificate_number', $number)
            ->with(['certificateType:id,name,code', 'batch:id,batch_number', 'request:id,request_number'])
            ->first();
        if (! $issuance) {
            $issuance = CertificateIssuance::where('tenant_id', $tenantId)
                ->whereRaw('LOWER(certificate_number) = ?', [strtolower($number)])
                ->with(['certificateType:id,name,code', 'batch:id,batch_number', 'request:id,request_number'])
                ->first();
        }
        if ($issuance) {
            return [
                'found' => true,
                'certificate_number' => $issuance->certificate_number,
                'issuance' => [
                    'id' => $issuance->id,
                    'certificate_number' => $issuance->certificate_number,
                    'status' => $issuance->status,
                    'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
                    'source' => $issuance->source,
                    'source_label' => CertificateIssuance::SOURCES[$issuance->source] ?? $issuance->source,
                    'certificate_type_id' => $issuance->certificate_type_id,
                    'certificate_type_name' => $issuance->certificateType?->name,
                    'certificate_type_code' => $issuance->certificateType?->code,
                    'recipient_type' => $issuance->recipient_type,
                    'recipient_id' => $issuance->recipient_id,
                    'recipient_code' => $issuance->recipient_code,
                    'recipient_name' => $issuance->recipient_name,
                    'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                    'issue_date_text' => $issuance->issue_date_text,
                    'issued_at' => $issuance->issued_at?->toIso8601String(),
                    'verify_url' => $issuance->verify_url,
                    'tamper_hash' => $issuance->tamper_hash,
                    'batch_number' => $issuance->batch?->batch_number,
                    'request_number' => $issuance->request?->request_number,
                ],
                'serial_log' => null,
            ];
        }
        $serial = CertificateSerialLog::where('tenant_id', $tenantId)
            ->where('certificate_number', $number)
            ->with(['format:id,name,prefix', 'certificateType:id,name,code', 'issuer:id,name_en,name_bn,email'])
            ->first();

        return [
            'found' => false,
            'certificate_number' => $number,
            'issuance' => null,
            'serial_log' => $serial ? $this->serialPayload($serial) : null,
        ];
    }

    // ===== Payloads =====

    protected function formatPayload(CertificateNumberFormat $format): array
    {
        $format->loadMissing('certificateType:id,name,code');

        return [
            'id' => $format->id,
            'name' => $format->name,
            'certificate_type_id' => $format->certificate_type_id,
            'certificate_type' => $format->certificateType ? [
                'id' => $format->certificateType->id,
                'name' => $format->certificateType->name,
                'code' => $format->certificateType->code,
            ] : null,
            'format_type' => $format->format_type,
            'format_type_label' => CertificateNumberFormat::FORMAT_TYPES[$format->format_type] ?? $format->format_type,
            'prefix' => $format->prefix,
            'separator' => $format->separator,
            'include_year' => (bool) $format->include_year,
            'include_type_code' => (bool) $format->include_type_code,
            'custom_pattern' => $format->custom_pattern,
            'sequence_scope' => $format->sequence_scope,
            'sequence_scope_label' => CertificateNumberFormat::SEQUENCE_SCOPES[$format->sequence_scope] ?? $format->sequence_scope,
            'padding' => (int) $format->padding,
            'description' => $format->description,
            'is_default' => (bool) $format->is_default,
            'is_active' => (bool) $format->is_active,
            'metadata' => $format->metadata,
            'created_by' => $format->created_by,
            'updated_by' => $format->updated_by,
            'created_at' => $format->created_at?->toIso8601String(),
            'updated_at' => $format->updated_at?->toIso8601String(),
        ];
    }

    protected function sequencePayload(CertificateNumberSequence $sequence): array
    {
        $sequence->loadMissing(['format:id,name,format_type,prefix,sequence_scope,padding', 'certificateType:id,name,code']);

        return [
            'id' => $sequence->id,
            'format_id' => $sequence->format_id,
            'format' => $sequence->format ? [
                'id' => $sequence->format->id,
                'name' => $sequence->format->name,
                'format_type' => $sequence->format->format_type,
                'prefix' => $sequence->format->prefix,
                'sequence_scope' => $sequence->format->sequence_scope,
                'padding' => (int) $sequence->format->padding,
            ] : null,
            'certificate_type_id' => $sequence->certificate_type_id,
            'certificate_type' => $sequence->certificateType ? [
                'id' => $sequence->certificateType->id,
                'name' => $sequence->certificateType->name,
                'code' => $sequence->certificateType->code,
            ] : null,
            'scope_key' => $sequence->scope_key,
            'year' => (int) $sequence->year,
            'last_number' => (int) $sequence->last_number,
            'last_used_number' => $sequence->last_used_number,
            'last_used_at' => $sequence->last_used_at?->toIso8601String(),
            'reset_count' => (int) $sequence->reset_count,
            'last_reset_at' => $sequence->last_reset_at?->toIso8601String(),
            'created_at' => $sequence->created_at?->toIso8601String(),
            'updated_at' => $sequence->updated_at?->toIso8601String(),
        ];
    }

    protected function resetLogPayload(CertificateNumberResetLog $log): array
    {
        $log->loadMissing(['format:id,name,prefix', 'certificateType:id,name,code', 'resetter:id,name_en,name_bn,email']);

        return [
            'id' => $log->id,
            'format_id' => $log->format_id,
            'format' => $log->format ? [
                'id' => $log->format->id,
                'name' => $log->format->name,
                'prefix' => $log->format->prefix,
            ] : null,
            'certificate_type_id' => $log->certificate_type_id,
            'certificate_type' => $log->certificateType ? [
                'id' => $log->certificateType->id,
                'name' => $log->certificateType->name,
                'code' => $log->certificateType->code,
            ] : null,
            'scope_key' => $log->scope_key,
            'reset_type' => $log->reset_type,
            'reset_type_label' => CertificateNumberResetLog::RESET_TYPES[$log->reset_type] ?? $log->reset_type,
            'previous_year' => $log->previous_year !== null ? (int) $log->previous_year : null,
            'previous_last_number' => (int) $log->previous_last_number,
            'new_start_number' => (int) $log->new_start_number,
            'reason' => $log->reason,
            'reset_by' => $log->reset_by,
            'resetter_name' => $log->resetter ? ($log->resetter->name_en ?: ($log->resetter->name_bn ?: $log->resetter->email)) : null,
            'reset_at' => $log->reset_at?->toIso8601String(),
            'metadata' => $log->metadata,
        ];
    }

    protected function reservedRangePayload(CertificateReservedRange $range): array
    {
        $range->loadMissing(['format:id,name,prefix', 'certificateType:id,name,code', 'reserver:id,name_en,name_bn,email']);

        return [
            'id' => $range->id,
            'format_id' => $range->format_id,
            'format' => $range->format ? [
                'id' => $range->format->id,
                'name' => $range->format->name,
                'prefix' => $range->format->prefix,
            ] : null,
            'certificate_type_id' => $range->certificate_type_id,
            'certificate_type' => $range->certificateType ? [
                'id' => $range->certificateType->id,
                'name' => $range->certificateType->name,
                'code' => $range->certificateType->code,
            ] : null,
            'prefix' => $range->prefix,
            'year' => $range->year !== null ? (int) $range->year : null,
            'range_start' => (int) $range->range_start,
            'range_end' => (int) $range->range_end,
            'range_size' => max(0, (int) $range->range_end - (int) $range->range_start + 1),
            'reason' => $range->reason,
            'is_active' => (bool) $range->is_active,
            'reserved_by' => $range->reserved_by,
            'reserver_name' => $range->reserver ? ($range->reserver->name_en ?: ($range->reserver->name_bn ?: $range->reserver->email)) : null,
            'created_at' => $range->created_at?->toIso8601String(),
            'updated_at' => $range->updated_at?->toIso8601String(),
        ];
    }

    protected function serialPayload(CertificateSerialLog $log): array
    {
        $log->loadMissing(['format:id,name,prefix', 'certificateType:id,name,code', 'issuer:id,name_en,name_bn,email']);

        return [
            'id' => $log->id,
            'certificate_number' => $log->certificate_number,
            'format_id' => $log->format_id,
            'format' => $log->format ? [
                'id' => $log->format->id,
                'name' => $log->format->name,
                'prefix' => $log->format->prefix,
            ] : null,
            'certificate_type_id' => $log->certificate_type_id,
            'certificate_type' => $log->certificateType ? [
                'id' => $log->certificateType->id,
                'name' => $log->certificateType->name,
                'code' => $log->certificateType->code,
            ] : null,
            'certificate_issuance_id' => $log->certificate_issuance_id,
            'sequence_number' => $log->sequence_number !== null ? (int) $log->sequence_number : null,
            'year' => $log->year !== null ? (int) $log->year : null,
            'scope_key' => $log->scope_key,
            'prefix' => $log->prefix,
            'status' => $log->status,
            'status_label' => CertificateSerialLog::STATUSES[$log->status] ?? $log->status,
            'issued_at' => $log->issued_at?->toIso8601String(),
            'issued_by' => $log->issued_by,
            'issuer_name' => $log->issuer ? ($log->issuer->name_en ?: ($log->issuer->name_bn ?: $log->issuer->email)) : null,
            'metadata' => $log->metadata,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    // ===== Normalization / resolution =====

    protected function normalizePattern(string $formatType, ?string $pattern): ?string
    {
        $pattern = trim((string) $pattern);
        if ($formatType !== 'custom') {
            return $pattern === '' ? null : $pattern;
        }
        if ($pattern === '') {
            $this->fail('custom_pattern', 'Custom number pattern is required.');
        }
        $allowed = CertificateNumberFormat::TOKENS;
        preg_match_all('/\{[A-Z_]+\}/', $pattern, $matches);
        foreach ($matches[0] as $token) {
            if (! in_array($token, $allowed, true)) {
                $this->fail('custom_pattern', 'Pattern contains an unsupported token: '.$token);
            }
        }
        $stripped = preg_replace('/\{[A-Z_]+\}/', '', $pattern);
        if ($stripped === null || strlen((string) $stripped) > 60) {
            $this->fail('custom_pattern', 'Pattern is too long or invalid.');
        }
        if (! str_contains($pattern, '{PADDED_SEQ}') && ! str_contains($pattern, '{SEQ}')) {
            $this->fail('custom_pattern', 'Pattern must include {SEQ} or {PADDED_SEQ}.');
        }

        return $pattern;
    }

    protected function normalizePrefix(?string $prefix): string
    {
        $prefix = strtoupper(trim((string) $prefix));
        $prefix = preg_replace('/[^A-Z0-9_]/', '', $prefix) ?? '';

        return $prefix !== '' ? substr($prefix, 0, 40) : 'CERT';
    }

    protected function normalizeSeparator(?string $separator): string
    {
        $separator = trim((string) $separator);
        if ($separator === '') {
            return '-';
        }

        return substr($separator, 0, 5);
    }

    protected function resolveOptionalTypeId(string $tenantId, ?string $typeId): ?string
    {
        if ($typeId === null || trim($typeId) === '') {
            return null;
        }
        $type = CertificateType::where('tenant_id', $tenantId)->find($typeId);
        if (! $type) {
            $this->fail('certificate_type_id', 'Certificate type not found in this school.');
        }

        return $type->id;
    }

    protected function resolveFormatForType(string $tenantId, CertificateType $type): CertificateNumberFormat
    {
        $specific = CertificateNumberFormat::where('tenant_id', $tenantId)
            ->where('certificate_type_id', $type->id)
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('created_at')
            ->first();
        if ($specific) {
            return $specific;
        }
        $default = CertificateNumberFormat::where('tenant_id', $tenantId)
            ->where('is_default', true)
            ->where('is_active', true)
            ->first();
        if ($default) {
            return $default;
        }
        $any = CertificateNumberFormat::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('created_at')
            ->first();
        if ($any) {
            return $any;
        }

        return $this->ensureDefaultFormat($tenantId);
    }

    protected function scopeInfo(CertificateNumberFormat $format, ?CertificateType $type, int $year): array
    {
        $scope = $format->sequence_scope ?: 'yearly';
        $typeScoped = in_array($scope, ['per_type', 'per_type_yearly'], true);
        $yearScoped = in_array($scope, ['yearly', 'per_type_yearly'], true);
        $typeId = $type?->id ?: $format->certificate_type_id;

        if ($typeScoped) {
            $key = 'type:'.($typeId ?: 'none');
        } else {
            $key = 'global';
        }
        if ($yearScoped) {
            $key .= ':year:'.$year;
        }

        return [
            'scope' => $scope,
            'scope_key' => $key,
            'type_scoped' => $typeScoped,
            'year_scoped' => $yearScoped,
            'type_id' => $typeId,
            'year' => $year,
        ];
    }

    protected function isReservedCandidate(
        string $tenantId,
        CertificateNumberFormat $format,
        ?CertificateType $type,
        int $year,
        int $sequence,
        string $number
    ): bool {
        $ranges = CertificateReservedRange::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($where) use ($format, $type, $year) {
                $where->whereNull('format_id')->orWhere('format_id', $format->id);
            })
            ->where(function ($where) use ($type) {
                $where->whereNull('certificate_type_id');
                if ($type) {
                    $where->orWhere('certificate_type_id', $type->id);
                }
            })
            ->where(function ($where) use ($year) {
                $where->whereNull('year')->orWhere('year', $year);
            })
            ->get();
        foreach ($ranges as $range) {
            if ($sequence < (int) $range->range_start || $sequence > (int) $range->range_end) {
                continue;
            }
            if ($range->prefix && strtoupper(trim((string) $range->prefix)) !== '' && ! str_starts_with(strtoupper($number), strtoupper(trim((string) $range->prefix)))) {
                continue;
            }

            return true;
        }

        return false;
    }

    protected function hasOverlappingReservedRange(
        string $tenantId,
        ?string $formatId,
        ?string $typeId,
        ?int $year,
        int $start,
        int $end,
        ?string $ignoreId = null
    ): bool {
        $query = CertificateReservedRange::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->where(function ($where) use ($start, $end) {
                $where->where('range_start', '<=', $end)->where('range_end', '>=', $start);
            })
            ->where(function ($where) use ($formatId) {
                if ($formatId) {
                    $where->whereNull('format_id')->orWhere('format_id', $formatId);
                } else {
                    $where->whereNull('format_id');
                }
            })
            ->where(function ($where) use ($typeId) {
                if ($typeId) {
                    $where->whereNull('certificate_type_id')->orWhere('certificate_type_id', $typeId);
                } else {
                    $where->whereNull('certificate_type_id');
                }
            })
            ->where(function ($where) use ($year) {
                if ($year !== null) {
                    $where->whereNull('year')->orWhere('year', $year);
                } else {
                    $where->whereNull('year');
                }
            });
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->exists();
    }
}
