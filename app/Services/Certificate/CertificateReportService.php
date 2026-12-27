<?php

namespace App\Services\Certificate;

use App\Models\CertificateIssuance;
use App\Models\CertificateVerificationLog;
use App\Services\Certificate\Concerns\CertificateAnalyticsHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CertificateReportService
{
    use CertificateAnalyticsHelpers;

    protected const ISSUED_STATUSES = ['issued', 'revoked'];

    // ===== Issue Report =====

    protected function issueReportQuery(string $tenantId, array $filters, Carbon $from, Carbon $to)
    {
        $query = CertificateIssuance::where('tenant_id', $tenantId)
            ->whereIn('status', self::ISSUED_STATUSES)
            ->whereBetween('issue_date', [$from->toDateString(), $to->toDateString()]);

        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', (string) $filters['certificate_type_id']);
        }
        if (! empty($filters['recipient_type'])) {
            $query->where('recipient_type', (string) $filters['recipient_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        return $query;
    }

    protected function issuingAuthorityName(CertificateIssuance $issuance): string
    {
        $authority = is_array($issuance->authority_snapshot) ? $issuance->authority_snapshot : [];
        $name = $authority['authority_name']
            ?? ($authority['principal_name'] ?? null)
            ?? ($authority['school_name'] ?? null)
            ?? ($issuance->issued_by_name ?: null);

        return $this->analyticsLabel($name, 'Unspecified Authority');
    }

    protected function issuingAuthorityDesignation(CertificateIssuance $issuance): ?string
    {
        $authority = is_array($issuance->authority_snapshot) ? $issuance->authority_snapshot : [];

        return $authority['authority_designation'] ?? ($authority['principal_designation'] ?? null);
    }

    protected function classOrDepartment(CertificateIssuance $issuance): string
    {
        if ($issuance->recipient_type === 'staff') {
            $parts = array_filter([$issuance->recipient_department, $issuance->recipient_designation]);

            return $parts !== [] ? implode(' / ', $parts) : 'Unspecified';
        }
        if ($issuance->recipient_type === 'student') {
            $parts = array_filter([$issuance->recipient_class, $issuance->recipient_section ? 'Section '.$issuance->recipient_section : null]);

            return $parts !== [] ? implode(' - ', $parts) : 'Unspecified';
        }

        return 'Unspecified';
    }

    protected function issueRecordPayload(CertificateIssuance $issuance): array
    {
        return [
            'id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'certificate_type_id' => $issuance->certificate_type_id,
            'certificate_type' => $issuance->certificateType?->name,
            'certificate_type_code' => $issuance->certificateType?->code,
            'recipient_type' => $issuance->recipient_type,
            'recipient_type_label' => CertificateIssuance::RECIPIENT_TYPES[$issuance->recipient_type] ?? $issuance->recipient_type,
            'recipient_name' => $issuance->recipient_name,
            'recipient_code' => $issuance->recipient_code,
            'recipient_class' => $issuance->recipient_class,
            'recipient_section' => $issuance->recipient_section,
            'recipient_department' => $issuance->recipient_department,
            'recipient_designation' => $issuance->recipient_designation,
            'class_or_department' => $this->classOrDepartment($issuance),
            'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            'expiry_date' => $issuance->expiry_date?->format('Y-m-d'),
            'status' => $issuance->status,
            'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
            'issuing_authority' => $this->issuingAuthorityName($issuance),
            'issuing_authority_designation' => $this->issuingAuthorityDesignation($issuance),
            'issued_by_name' => $issuance->issued_by_name,
            'verify_url' => $issuance->verify_url,
        ];
    }

    public function issueReport(string $tenantId, array $filters = []): array
    {
        [$from, $to] = $this->analyticsDateRange($filters);
        $issuances = $this->issueReportQuery($tenantId, $filters, $from, $to)
            ->with(['certificateType:id,name,code'])
            ->orderBy('issue_date')
            ->orderBy('certificate_number')
            ->get();

        $total = $issuances->count();
        $byType = [];
        $byRecipient = [];
        foreach (array_keys(CertificateIssuance::RECIPIENT_TYPES) as $typeKey) {
            $byRecipient[$typeKey] = [
                'recipient_type' => $typeKey,
                'label' => CertificateIssuance::RECIPIENT_TYPES[$typeKey],
                'count' => 0,
                'percentage' => 0.0,
            ];
        }
        $byClass = [];
        $byDepartment = [];
        $byAuthority = [];
        $uniqueRecipients = [];
        $revokedCount = 0;
        $firstDate = null;
        $lastDate = null;

        foreach ($issuances as $issuance) {
            $typeId = (string) ($issuance->certificate_type_id ?: 'unspecified');
            if (! isset($byType[$typeId])) {
                $byType[$typeId] = [
                    'certificate_type_id' => $issuance->certificate_type_id,
                    'name' => $issuance->certificateType?->name ?? 'Unspecified',
                    'code' => $issuance->certificateType?->code,
                    'count' => 0,
                    'percentage' => 0.0,
                ];
            }
            $byType[$typeId]['count']++;

            $recipientType = (string) ($issuance->recipient_type ?: 'other');
            if (! isset($byRecipient[$recipientType])) {
                $byRecipient[$recipientType] = [
                    'recipient_type' => $recipientType,
                    'label' => CertificateIssuance::RECIPIENT_TYPES[$recipientType] ?? Str::headline($recipientType),
                    'count' => 0,
                    'percentage' => 0.0,
                ];
            }
            $byRecipient[$recipientType]['count']++;

            if ($issuance->recipient_type === 'student') {
                $className = $this->analyticsLabel($issuance->recipient_class, 'Unspecified Class');
                $byClass[$className] = ($byClass[$className] ?? 0) + 1;
            } elseif ($issuance->recipient_type === 'staff') {
                $deptName = $this->analyticsLabel($issuance->recipient_department, 'Unspecified Department');
                $byDepartment[$deptName] = ($byDepartment[$deptName] ?? 0) + 1;
            }

            $authorityName = $this->issuingAuthorityName($issuance);
            if (! isset($byAuthority[$authorityName])) {
                $byAuthority[$authorityName] = [
                    'issuing_authority' => $authorityName,
                    'designation' => $this->issuingAuthorityDesignation($issuance),
                    'count' => 0,
                    'percentage' => 0.0,
                ];
            }
            $byAuthority[$authorityName]['count']++;

            $recipientKey = $issuance->recipient_type.'|'.($issuance->recipient_id ?: ($issuance->recipient_code ?: $issuance->recipient_name));
            $uniqueRecipients[$recipientKey] = true;

            if ($issuance->status === 'revoked') {
                $revokedCount++;
            }
            $issueDate = $issuance->issue_date?->format('Y-m-d');
            if ($issueDate) {
                $firstDate = $firstDate === null || $issueDate < $firstDate ? $issueDate : $firstDate;
                $lastDate = $lastDate === null || $issueDate > $lastDate ? $issueDate : $lastDate;
            }
        }

        $finalizeBreakdown = function (array $rows) use ($total): array {
            $result = [];
            foreach ($rows as $row) {
                $row['percentage'] = $this->analyticsPercent((int) $row['count'], $total);
                $result[] = $row;
            }
            usort($result, fn ($a, $b) => $b['count'] <=> $a['count']);

            return $result;
        };

        $byTypeRows = $finalizeBreakdown(array_values($byType));
        $byRecipientRows = $finalizeBreakdown(array_values($byRecipient));
        $byAuthorityRows = $finalizeBreakdown(array_values($byAuthority));
        $byClassRows = collect($byClass)->map(fn ($count, $name) => [
            'class_name' => $name,
            'count' => (int) $count,
            'percentage' => $this->analyticsPercent((int) $count, $total),
        ])->sortByDesc('count')->values()->all();
        $byDepartmentRows = collect($byDepartment)->map(fn ($count, $name) => [
            'department_name' => $name,
            'count' => (int) $count,
            'percentage' => $this->analyticsPercent((int) $count, $total),
        ])->sortByDesc('count')->values()->all();
        $classDepartment = [];
        foreach ($byClassRows as $row) {
            $classDepartment[] = ['group_type' => 'class', 'name' => $row['class_name'], 'count' => $row['count'], 'percentage' => $row['percentage']];
        }
        foreach ($byDepartmentRows as $row) {
            $classDepartment[] = ['group_type' => 'department', 'name' => $row['department_name'], 'count' => $row['count'], 'percentage' => $row['percentage']];
        }

        $days = max(1, $from->diffInDays($to) + 1);
        $studentCount = (int) ($byRecipient['student']['count'] ?? 0);
        $staffCount = (int) ($byRecipient['staff']['count'] ?? 0);
        $otherCount = (int) ($byRecipient['other']['count'] ?? 0);

        return [
            'tenant_id' => $tenantId,
            'filters' => [
                'date_from' => $from->format('Y-m-d'),
                'date_to' => $to->format('Y-m-d'),
                'certificate_type_id' => $filters['certificate_type_id'] ?? null,
                'recipient_type' => $filters['recipient_type'] ?? null,
                'status' => $filters['status'] ?? null,
            ],
            'summary' => [
                'total_issued' => $total,
                'active_issued_count' => $total - $revokedCount,
                'revoked_count' => $revokedCount,
                'unique_recipients' => count($uniqueRecipients),
                'student_count' => $studentCount,
                'staff_count' => $staffCount,
                'other_count' => $otherCount,
                'distinct_types' => count($byType),
                'first_issue_date' => $firstDate,
                'last_issue_date' => $lastDate,
                'range_days' => $days,
                'average_per_day' => round($total / $days, 2),
                'range_from' => $from->toIso8601String(),
                'range_to' => $to->toIso8601String(),
            ],
            'by_type' => $byTypeRows,
            'by_recipient_type' => $byRecipientRows,
            'by_class' => $byClassRows,
            'by_department' => $byDepartmentRows,
            'class_department' => $classDepartment,
            'by_issuing_authority' => $byAuthorityRows,
            'records' => $issuances->map(fn (CertificateIssuance $issuance) => $this->issueRecordPayload($issuance))->values()->all(),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function issueExportData(string $tenantId, array $filters = []): array
    {
        [$from, $to] = $this->analyticsDateRange($filters);
        $issuances = $this->issueReportQuery($tenantId, $filters, $from, $to)
            ->with(['certificateType:id,name,code'])
            ->orderBy('certificate_number')
            ->get();

        $headers = [
            'Certificate Number',
            'Certificate Type',
            'Recipient Name',
            'Recipient Type',
            'Recipient Code',
            'Class / Department',
            'Issue Date',
            'Expiry Date',
            'Status',
            'Issuing Authority',
            'Issued By',
            'Verification URL',
        ];
        $rows = [];
        foreach ($issuances as $issuance) {
            $rows[] = [
                $issuance->certificate_number,
                $issuance->certificateType?->name,
                $issuance->recipient_name,
                CertificateIssuance::RECIPIENT_TYPES[$issuance->recipient_type] ?? $issuance->recipient_type,
                $issuance->recipient_code,
                $this->classOrDepartment($issuance),
                $issuance->issue_date?->format('Y-m-d'),
                $issuance->expiry_date?->format('Y-m-d'),
                CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
                $this->issuingAuthorityName($issuance),
                $issuance->issued_by_name,
                $issuance->verify_url,
            ];
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
            'total' => count($rows),
            'date_from' => $from->format('Y-m-d'),
            'date_to' => $to->format('Y-m-d'),
        ];
    }

    protected function rowsTableHtml(array $headers, array $rows, string $emptyMessage = 'No records found.'): string
    {
        $head = '';
        foreach ($headers as $header) {
            $head .= '<th>'.$this->analyticsEscape($header).'</th>';
        }
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr>';
            foreach (array_values($row) as $value) {
                $body .= '<td>'.$this->analyticsEscape($value ?? '-').'</td>';
            }
            $body .= '</tr>';
        }
        if ($body === '') {
            $body = '<tr><td colspan="'.max(1, count($headers)).'">'.$this->analyticsEscape($emptyMessage).'</td></tr>';
        }

        return '<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table>';
    }

    protected function breakdownTableHtml(string $labelHeader, string $countHeader, array $rows, string $labelKey, string $extraKey = ''): string
    {
        $html = '<table><thead><tr><th>'.$this->analyticsEscape($labelHeader).'</th>'
            .($extraKey !== '' ? '<th>'.$this->analyticsEscape($extraKey).'</th>' : '')
            .'<th>'.$this->analyticsEscape($countHeader).'</th><th>Share</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $label = $row[$labelKey] ?? ($row['label'] ?? 'Unspecified');
            $html .= '<tr><td>'.$this->analyticsEscape($label).'</td>';
            if ($extraKey !== '') {
                $html .= '<td>'.$this->analyticsEscape($row['certificate_type_code'] ?? ($row['code'] ?? ($row['designation'] ?? '-'))).'</td>';
            }
            $html .= '<td>'.$this->analyticsEscape($row['count'] ?? 0).'</td><td>'.$this->analyticsEscape($row['percentage'] ?? 0).'%</td></tr>';
        }
        if (($rows ?? []) === []) {
            $html .= '<tr><td colspan="'.($extraKey !== '' ? 4 : 3).'">No data available.</td></tr>';
        }

        return $html.'</tbody></table>';
    }

    protected function reportDocumentHtml(string $tenantId, string $title, string $bodyHtml, ?string $subtitle = null): string
    {
        $school = $this->certificateSchoolInfo($tenantId);
        $esc = fn ($value) => $this->analyticsEscape($value);

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$esc($title).' - '.$esc($school['name']).'</title>'
            .'<style>body{font-family:Arial,sans-serif;font-size:11px;color:#111827;margin:18px;}h1{margin:0 0 4px;font-size:20px;}h2{font-size:14px;margin:16px 0 6px;}h3{font-size:12px;margin:12px 0 4px;}table{width:100%;border-collapse:collapse;margin-bottom:14px;}th,td{border:1px solid #cbd5e1;padding:5px;text-align:left;vertical-align:top;}th{background:#f1f5f9;}.meta{color:#475569;font-size:10px;}.cards{display:flex;flex-wrap:wrap;gap:8px;margin:10px 0;}.card{border:1px solid #cbd5e1;border-radius:6px;padding:8px 12px;min-width:130px;}.card strong{display:block;font-size:16px;}.summary-line{margin:8px 0;}@media print{body{margin:0;}}</style>'
            .'</head><body>'
            .'<h1>'.$esc($school['name']).'</h1>'
            .'<div class="meta">'.trim($esc($school['address'] ?? '').($school['eiin_number'] ? ' | EIIN: '.$esc($school['eiin_number']) : '')).'</div>'
            .'<h2>'.$esc($title).'</h2>'
            .($subtitle ? '<div class="meta">'.$esc($subtitle).'</div>' : '')
            .$bodyHtml
            .'<p class="meta">Generated: '.$esc(now()->format('Y-m-d H:i:s')).'</p>'
            .'</body></html>';
    }

    public function issuePrintHtml(string $tenantId, array $report, array $export): string
    {
        $summary = $report['summary'] ?? [];
        $body = '<div class="cards">'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['total_issued'] ?? 0).'</strong>Total Issued</div>'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['unique_recipients'] ?? 0).'</strong>Unique Recipients</div>'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['student_count'] ?? 0).'</strong>Students</div>'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['staff_count'] ?? 0).'</strong>Staff</div>'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['revoked_count'] ?? 0).'</strong>Revoked</div>'
            .'</div>'
            .'<h3>By Certificate Type</h3>'.$this->breakdownTableHtml('Certificate Type', 'Issued', $report['by_type'] ?? [], 'name', 'Type Code')
            .'<h3>By Recipient Type</h3>'.$this->breakdownTableHtml('Recipient Type', 'Issued', $report['by_recipient_type'] ?? [], 'label')
            .'<h3>By Class</h3>'.$this->breakdownTableHtml('Class', 'Issued', $report['by_class'] ?? [], 'class_name')
            .'<h3>By Department</h3>'.$this->breakdownTableHtml('Department', 'Issued', $report['by_department'] ?? [], 'department_name')
            .'<h3>By Issuing Authority</h3>'.$this->breakdownTableHtml('Issuing Authority', 'Issued', $report['by_issuing_authority'] ?? [], 'issuing_authority', 'Designation')
            .'<h3>Issued Certificates</h3>'.$this->rowsTableHtml($export['headers'] ?? [], $export['rows'] ?? [], 'No certificates issued in this period.');

        $subtitle = 'Period: '.($export['date_from'] ?? '').' to '.($export['date_to'] ?? '');

        return $this->reportDocumentHtml($tenantId, 'Certificate Issue Report', $body, $subtitle);
    }

    // ===== Verification Report =====

    protected function verificationReportQuery(string $tenantId, array $filters, Carbon $from, Carbon $to)
    {
        $query = CertificateVerificationLog::where('tenant_id', $tenantId)
            ->whereBetween('verified_at', [$from, $to]);

        if (! empty($filters['result'])) {
            $query->where('result', (string) $filters['result']);
        }
        if (! empty($filters['source'])) {
            $query->where('source', (string) $filters['source']);
        }
        if (! empty($filters['method'])) {
            $query->where('method', (string) $filters['method']);
        }
        if (! empty($filters['certificate_number'])) {
            $query->where('certificate_number', (string) $filters['certificate_number']);
        }

        return $query;
    }

    public function verificationReport(string $tenantId, array $filters = []): array
    {
        [$from, $to] = $this->analyticsDateRange($filters);
        $logs = $this->verificationReportQuery($tenantId, $filters, $from, $to)
            ->orderBy('verified_at')
            ->get();

        $total = $logs->count();
        $resultCounts = array_fill_keys(array_keys(CertificateVerificationLog::RESULTS), 0);
        $sourceCounts = array_fill_keys(array_keys(CertificateVerificationLog::SOURCES), 0);
        $methodCounts = array_fill_keys(array_keys(CertificateVerificationLog::METHODS), 0);
        $countries = [];
        $hours = array_fill(0, 24, 0);
        $daysOfWeek = array_fill(0, 7, 0);
        $dates = [];
        $certificateNumbers = [];
        $suspiciousCount = 0;

        foreach ($logs as $log) {
            $result = (string) ($log->result ?: 'invalid');
            $resultCounts[$result] = ($resultCounts[$result] ?? 0) + 1;
            $source = (string) ($log->source ?: 'public');
            $sourceCounts[$source] = ($sourceCounts[$source] ?? 0) + 1;
            $method = (string) ($log->method ?: 'manual_number');
            $methodCounts[$method] = ($methodCounts[$method] ?? 0) + 1;
            if ($log->is_suspicious) {
                $suspiciousCount++;
            }
            if ($log->certificate_number) {
                $certificateNumbers[$log->certificate_number] = true;
            }

            $country = trim((string) ($log->country ?? ''));
            $countryKey = $country !== '' ? $country : 'Unknown';
            $city = trim((string) ($log->city ?? ''));
            $cityKey = $city !== '' ? $city : 'Unknown';
            if (! isset($countries[$countryKey])) {
                $countries[$countryKey] = ['country' => $countryKey, 'count' => 0, 'cities' => []];
            }
            $countries[$countryKey]['count']++;
            $countries[$countryKey]['cities'][$cityKey] = ($countries[$countryKey]['cities'][$cityKey] ?? 0) + 1;

            $verifiedAt = $log->verified_at;
            if ($verifiedAt) {
                $hours[(int) $verifiedAt->format('G')]++;
                $daysOfWeek[(int) $verifiedAt->format('w')]++;
                $dateKey = $verifiedAt->format('Y-m-d');
                $dates[$dateKey] = ($dates[$dateKey] ?? 0) + 1;
            }
        }

        $successCount = (int) ($resultCounts['authentic'] ?? 0);
        $failedCount = $total - $successCount;
        $resultRows = [];
        foreach (CertificateVerificationLog::RESULTS as $key => $label) {
            $count = (int) ($resultCounts[$key] ?? 0);
            $resultRows[] = [
                'result' => $key,
                'label' => $label,
                'count' => $count,
                'percentage' => $this->analyticsPercent($count, $total),
            ];
        }
        $sourceRows = [];
        foreach (CertificateVerificationLog::SOURCES as $key => $label) {
            $count = (int) ($sourceCounts[$key] ?? 0);
            $sourceRows[] = [
                'source' => $key,
                'label' => $label,
                'count' => $count,
                'percentage' => $this->analyticsPercent($count, $total),
            ];
        }
        $methodRows = [];
        foreach (CertificateVerificationLog::METHODS as $key => $label) {
            $count = (int) ($methodCounts[$key] ?? 0);
            $methodRows[] = [
                'method' => $key,
                'label' => $label,
                'count' => $count,
                'percentage' => $this->analyticsPercent($count, $total),
            ];
        }

        $geographic = collect($countries)
            ->map(function ($row) use ($total) {
                $cities = collect($row['cities'])
                    ->map(fn ($count, $city) => ['city' => $city, 'count' => (int) $count, 'percentage' => $this->analyticsPercent((int) $count, $row['count'])])
                    ->sortByDesc('count')
                    ->values()
                    ->all();

                return [
                    'country' => $row['country'],
                    'count' => (int) $row['count'],
                    'percentage' => $this->analyticsPercent((int) $row['count'], $total),
                    'cities' => $cities,
                ];
            })
            ->sortByDesc('count')
            ->values()
            ->all();

        $dayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $byHour = [];
        $peakHour = ['hour' => null, 'count' => 0];
        for ($hour = 0; $hour < 24; $hour++) {
            $count = (int) $hours[$hour];
            $byHour[] = ['hour' => $hour, 'label' => str_pad((string) $hour, 2, '0', STR_PAD_LEFT).':00', 'count' => $count];
            if ($count > $peakHour['count']) {
                $peakHour = ['hour' => $hour, 'label' => str_pad((string) $hour, 2, '0', STR_PAD_LEFT).':00', 'count' => $count];
            }
        }
        $byDayOfWeek = [];
        $peakDay = ['day' => null, 'label' => null, 'count' => 0];
        for ($day = 0; $day < 7; $day++) {
            $count = (int) $daysOfWeek[$day];
            $byDayOfWeek[] = ['day' => $day, 'label' => $dayNames[$day], 'count' => $count, 'percentage' => $this->analyticsPercent($count, $total)];
            if ($count > $peakDay['count']) {
                $peakDay = ['day' => $day, 'label' => $dayNames[$day], 'count' => $count];
            }
        }
        $byDate = collect($dates)->sortKeys()->map(fn ($count, $date) => ['date' => $date, 'count' => (int) $count])->values()->all();

        $apiCount = (int) ($sourceCounts['api'] ?? 0);
        $publicCount = (int) ($sourceCounts['public'] ?? 0);
        $otherCount = $total - $apiCount - $publicCount;
        $uniqueCertificates = count($certificateNumbers);

        return [
            'tenant_id' => $tenantId,
            'filters' => [
                'date_from' => $from->format('Y-m-d'),
                'date_to' => $to->format('Y-m-d'),
                'result' => $filters['result'] ?? null,
                'source' => $filters['source'] ?? null,
                'method' => $filters['method'] ?? null,
                'certificate_number' => $filters['certificate_number'] ?? null,
            ],
            'summary' => [
                'total_verifications' => $total,
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'success_rate_percent' => $this->analyticsPercent($successCount, $total),
                'failed_rate_percent' => $this->analyticsPercent($failedCount, $total),
                'authentic_count' => $successCount,
                'invalid_count' => (int) ($resultCounts['invalid'] ?? 0),
                'revoked_count' => (int) ($resultCounts['revoked'] ?? 0),
                'expired_count' => (int) ($resultCounts['expired'] ?? 0),
                'unique_certificates' => $uniqueCertificates,
                'suspicious_count' => $suspiciousCount,
                'range_from' => $from->toIso8601String(),
                'range_to' => $to->toIso8601String(),
            ],
            'success_vs_failed' => [
                'total' => $total,
                'success' => $successCount,
                'failed' => $failedCount,
                'success_rate_percent' => $this->analyticsPercent($successCount, $total),
                'failed_rate_percent' => $this->analyticsPercent($failedCount, $total),
                'by_result' => $resultRows,
            ],
            'geographic_distribution' => $geographic,
            'time_analysis' => [
                'by_hour' => $byHour,
                'by_day_of_week' => $byDayOfWeek,
                'by_date' => $byDate,
                'peak_hour' => $peakHour,
                'peak_day_of_week' => $peakDay,
            ],
            'api_vs_public' => [
                'api_count' => $apiCount,
                'public_count' => $publicCount,
                'other_count' => $otherCount,
                'api_percentage' => $this->analyticsPercent($apiCount, $total),
                'public_percentage' => $this->analyticsPercent($publicCount, $total),
                'other_percentage' => $this->analyticsPercent($otherCount, $total),
                'by_source' => $sourceRows,
                'by_method' => $methodRows,
            ],
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function verificationExportData(string $tenantId, array $filters = []): array
    {
        [$from, $to] = $this->analyticsDateRange($filters);
        $logs = $this->verificationReportQuery($tenantId, $filters, $from, $to)
            ->orderByDesc('verified_at')
            ->get();

        $headers = [
            'Verified At',
            'Certificate Number',
            'Result',
            'Source',
            'Method',
            'Country',
            'City',
            'Location',
            'Device',
            'IP Address',
        ];
        $rows = [];
        foreach ($logs as $log) {
            $rows[] = [
                $log->verified_at?->format('Y-m-d H:i:s'),
                $log->certificate_number,
                CertificateVerificationLog::RESULTS[$log->result] ?? $log->result,
                CertificateVerificationLog::SOURCES[$log->source] ?? $log->source,
                CertificateVerificationLog::METHODS[$log->method] ?? $log->method,
                $log->country,
                $log->city,
                $log->location_label,
                $log->device_type,
                $log->ip_address,
            ];
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
            'total' => count($rows),
            'date_from' => $from->format('Y-m-d'),
            'date_to' => $to->format('Y-m-d'),
        ];
    }

    public function verificationPrintHtml(string $tenantId, array $report, array $export): string
    {
        $summary = $report['summary'] ?? [];
        $time = $report['time_analysis'] ?? [];
        $api = $report['api_vs_public'] ?? [];

        $geoRows = [];
        foreach (($report['geographic_distribution'] ?? []) as $row) {
            $geoRows[] = [
                'country' => $row['country'],
                'count' => $row['count'],
                'percentage' => $row['percentage'],
                'top_cities' => collect($row['cities'] ?? [])->take(3)->map(fn ($city) => $city['city'].' ('.$city['count'].')')->implode(', '),
            ];
        }
        $geoTable = '<table><thead><tr><th>Country</th><th>Verifications</th><th>Share</th><th>Top Cities</th></tr></thead><tbody>';
        foreach ($geoRows as $row) {
            $geoTable .= '<tr><td>'.$this->analyticsEscape($row['country']).'</td><td>'.$this->analyticsEscape($row['count']).'</td><td>'.$this->analyticsEscape($row['percentage']).'%</td><td>'.$this->analyticsEscape($row['top_cities']).'</td></tr>';
        }
        if ($geoRows === []) {
            $geoTable .= '<tr><td colspan="4">No geographic data available.</td></tr>';
        }
        $geoTable .= '</tbody></table>';

        $timeRows = [];
        foreach (($time['by_day_of_week'] ?? []) as $row) {
            $timeRows[] = ['weekday' => $row['label'], 'count' => $row['count'], 'percentage' => $row['percentage']];
        }
        $body = '<div class="cards">'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['total_verifications'] ?? 0).'</strong>Total Verifications</div>'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['success_count'] ?? 0).'</strong>Successful</div>'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['failed_count'] ?? 0).'</strong>Failed</div>'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['success_rate_percent'] ?? 0).'%</strong>Success Rate</div>'
            .'<div class="card"><strong>'.$this->analyticsEscape($summary['unique_certificates'] ?? 0).'</strong>Unique Certificates</div>'
            .'</div>'
            .'<h3>Success vs Failed</h3>'.$this->breakdownTableHtml('Result', 'Verifications', $report['success_vs_failed']['by_result'] ?? [], 'label')
            .'<h3>API vs Public Verification</h3>'
            .'<p class="summary-line">Public: '.$this->analyticsEscape($api['public_count'] ?? 0).' ('.$this->analyticsEscape($api['public_percentage'] ?? 0).'%) | '
            .'API: '.$this->analyticsEscape($api['api_count'] ?? 0).' ('.$this->analyticsEscape($api['api_percentage'] ?? 0).'%) | '
            .'Other: '.$this->analyticsEscape($api['other_count'] ?? 0).' ('.$this->analyticsEscape($api['other_percentage'] ?? 0).'%)</p>'
            .$this->breakdownTableHtml('Source', 'Verifications', $api['by_source'] ?? [], 'label')
            .'<h3>Geographic Distribution</h3>'.$geoTable
            .'<h3>Time-based Analysis</h3>'
            .'<p class="summary-line">Peak Hour: '.$this->analyticsEscape($time['peak_hour']['label'] ?? '-').' ('.$this->analyticsEscape($time['peak_hour']['count'] ?? 0).' verifications) | '
            .'Peak Day: '.$this->analyticsEscape($time['peak_day_of_week']['label'] ?? '-').' ('.$this->analyticsEscape($time['peak_day_of_week']['count'] ?? 0).' verifications)</p>'
            .$this->breakdownTableHtml('Day of Week', 'Verifications', $timeRows, 'weekday')
            .'<h3>Verification Logs</h3>'.$this->rowsTableHtml($export['headers'] ?? [], $export['rows'] ?? [], 'No verification logs found in this period.');

        $subtitle = 'Period: '.($export['date_from'] ?? '').' to '.($export['date_to'] ?? '');

        return $this->reportDocumentHtml($tenantId, 'Certificate Verification Report', $body, $subtitle);
    }

    // ===== Certificate Register =====

    protected function registerQuery(string $tenantId, array $filters)
    {
        $query = CertificateIssuance::where('tenant_id', $tenantId)
            ->whereIn('status', self::ISSUED_STATUSES)
            ->whereNotNull('certificate_number');

        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', (string) $filters['certificate_type_id']);
        }
        if (! empty($filters['recipient_type'])) {
            $query->where('recipient_type', (string) $filters['recipient_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }
        if (! empty($filters['class_name'])) {
            $query->where('recipient_class', 'ilike', '%'.trim((string) $filters['class_name']).'%');
        }
        if (! empty($filters['department'])) {
            $query->where('recipient_department', 'ilike', '%'.trim((string) $filters['department']).'%');
        }
        $from = $filters['date_from'] ?? ($filters['from'] ?? null);
        $to = $filters['date_to'] ?? ($filters['to'] ?? null);
        if ($from) {
            $query->where('issue_date', '>=', Carbon::parse($from)->toDateString());
        }
        if ($to) {
            $query->where('issue_date', '<=', Carbon::parse($to)->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $pattern = '%'.$search.'%';
            $query->where(function ($where) use ($pattern) {
                $where->where('certificate_number', 'ilike', $pattern)
                    ->orWhere('recipient_name', 'ilike', $pattern)
                    ->orWhere('recipient_name_en', 'ilike', $pattern)
                    ->orWhere('recipient_name_bn', 'ilike', $pattern)
                    ->orWhere('recipient_code', 'ilike', $pattern)
                    ->orWhere('recipient_email', 'ilike', $pattern)
                    ->orWhere('recipient_class', 'ilike', $pattern)
                    ->orWhere('recipient_department', 'ilike', $pattern)
                    ->orWhere('issued_by_name', 'ilike', $pattern);
            });
        }

        return $query;
    }

    protected function registerPayload(CertificateIssuance $issuance): array
    {
        $verification = $this->analyticsVerificationStatus($issuance);

        return [
            'id' => $issuance->id,
            'certificate_number' => $issuance->certificate_number,
            'serial_number' => $issuance->serialLog?->sequence_number,
            'serial_year' => $issuance->serialLog?->year,
            'certificate_type_id' => $issuance->certificate_type_id,
            'certificate_type' => $issuance->certificateType?->name,
            'certificate_type_code' => $issuance->certificateType?->code,
            'recipient_type' => $issuance->recipient_type,
            'recipient_type_label' => CertificateIssuance::RECIPIENT_TYPES[$issuance->recipient_type] ?? $issuance->recipient_type,
            'recipient_name' => $issuance->recipient_name,
            'recipient_code' => $issuance->recipient_code,
            'recipient_class' => $issuance->recipient_class,
            'recipient_section' => $issuance->recipient_section,
            'recipient_department' => $issuance->recipient_department,
            'recipient_designation' => $issuance->recipient_designation,
            'class_or_department' => $this->classOrDepartment($issuance),
            'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            'expiry_date' => $issuance->expiry_date?->format('Y-m-d'),
            'status' => $issuance->status,
            'status_label' => CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
            'verification_status' => $verification,
            'issued_by_name' => $issuance->issued_by_name,
            'issuing_authority' => $this->issuingAuthorityName($issuance),
            'verify_url' => $issuance->verify_url,
            'tamper_hash' => $issuance->tamper_hash,
            'issued_at' => $issuance->issued_at?->toIso8601String(),
        ];
    }

    public function register(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = $this->registerQuery($tenantId, $filters);
        $paginator = $query->with(['certificateType:id,name,code', 'serialLog:id,certificate_issuance_id,sequence_number,year'])
            ->orderBy('certificate_number')
            ->orderBy('issue_date')
            ->paginate($perPage);

        $paginator->getCollection()->transform(fn (CertificateIssuance $issuance) => $this->registerPayload($issuance));

        return $paginator;
    }

    public function registerExportData(string $tenantId, array $filters = []): array
    {
        $issuances = $this->registerQuery($tenantId, $filters)
            ->with(['certificateType:id,name,code', 'serialLog:id,certificate_issuance_id,sequence_number,year'])
            ->orderBy('certificate_number')
            ->orderBy('issue_date')
            ->get();

        $headers = [
            'Sl.',
            'Certificate Number',
            'Serial Sequence',
            'Certificate Type',
            'Recipient Name',
            'Recipient Type',
            'Recipient Code',
            'Class / Department',
            'Issue Date',
            'Expiry Date',
            'Status',
            'Issued By',
            'Issuing Authority',
            'Verification URL',
            'Tamper Hash',
        ];
        $rows = [];
        $index = 1;
        foreach ($issuances as $issuance) {
            $serial = $issuance->serialLog?->sequence_number;
            $rows[] = [
                $index++,
                $issuance->certificate_number,
                $serial !== null ? (string) $serial : '',
                $issuance->certificateType?->name,
                $issuance->recipient_name,
                CertificateIssuance::RECIPIENT_TYPES[$issuance->recipient_type] ?? $issuance->recipient_type,
                $issuance->recipient_code,
                $this->classOrDepartment($issuance),
                $issuance->issue_date?->format('Y-m-d'),
                $issuance->expiry_date?->format('Y-m-d'),
                CertificateIssuance::STATUSES[$issuance->status] ?? $issuance->status,
                $issuance->issued_by_name,
                $this->issuingAuthorityName($issuance),
                $issuance->verify_url,
                $issuance->tamper_hash,
            ];
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
            'total' => count($rows),
            'date_from' => $filters['date_from'] ?? ($filters['from'] ?? null),
            'date_to' => $filters['date_to'] ?? ($filters['to'] ?? null),
            'filters' => $filters,
        ];
    }

    public function registerPrintHtml(string $tenantId, array $filters, array $export): string
    {
        $school = $this->certificateSchoolInfo($tenantId);
        $esc = fn ($value) => $this->analyticsEscape($value);
        $rows = $export['rows'] ?? [];
        $columnIndexes = [0, 1, 3, 4, 7, 8, 10, 11, 12];
        $columnLabels = ['Sl.', 'Certificate Number', 'Certificate Type', 'Recipient Name', 'Class / Department', 'Issue Date', 'Status', 'Issued By', 'Issuing Authority'];

        $head = '';
        foreach ($columnLabels as $label) {
            $head .= '<th>'.$esc($label).'</th>';
        }
        $body = '';
        foreach ($rows as $row) {
            $body .= '<tr>';
            foreach ($columnIndexes as $column) {
                $body .= '<td>'.$esc($row[$column] ?? '-').'</td>';
            }
            $body .= '</tr>';
        }
        if ($body === '') {
            $body = '<tr><td colspan="'.count($columnLabels).'">No certificates found in the register.</td></tr>';
        }

        $period = 'All records';
        if (! empty($export['date_from']) || ! empty($export['date_to'])) {
            $period = 'From '.($export['date_from'] ?: 'beginning').' to '.($export['date_to'] ?: 'date');
        }
        $filterParts = [];
        foreach (['search', 'certificate_type_id', 'recipient_type', 'status', 'class_name', 'department'] as $key) {
            if (! empty($filters[$key])) {
                $filterParts[] = Str::headline($key).': '.$filters[$key];
            }
        }
        $filterText = $filterParts !== [] ? implode(' | ', $filterParts) : 'None';

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Official Certificate Register - '.$esc($school['name']).'</title>'
            .'<style>@page{size:A4 landscape;margin:10mm;}body{font-family:Arial,sans-serif;font-size:9px;color:#111827;margin:0;}h1{margin:0;font-size:17px;text-align:center;letter-spacing:0.5px;}h2{margin:2px 0 10px;font-size:13px;text-align:center;text-transform:uppercase;}'
            .'.header{text-align:center;border-bottom:2px solid #111827;padding-bottom:8px;margin-bottom:10px;}.meta{font-size:9px;color:#374151;}'
            .'table{width:100%;border-collapse:collapse;}thead{display:table-header-group;}tr{page-break-inside:avoid;}'
            .'th,td{border:1px solid #64748b;padding:4px 5px;text-align:left;vertical-align:top;}th{background:#e5e7eb;font-weight:bold;}'
            .'.info{margin-bottom:8px;font-size:9px;}.signatures{display:flex;justify-content:space-between;margin-top:42px;page-break-inside:avoid;}'
            .'.sig{width:30%;border-top:1px solid #111827;text-align:center;padding-top:4px;font-size:9px;}'
            .'@media print{body{margin:0;}}</style></head><body>'
            .'<div class="header"><h1>'.$esc($school['name']).'</h1>'
            .'<div class="meta">'.trim($esc($school['address'] ?? '').($school['eiin_number'] ? ' | EIIN: '.$esc($school['eiin_number']) : '')).'</div>'
            .'<h2>Official Certificate Register</h2></div>'
            .'<div class="info"><strong>Period:</strong> '.$esc($period).' | <strong>Total Certificates:</strong> '.$esc(count($rows)).' | <strong>Filters:</strong> '.$esc($filterText).' | <strong>Generated:</strong> '.$esc(now()->format('Y-m-d H:i:s')).'</div>'
            .'<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table>'
            .'<div class="signatures"><div class="sig">Prepared By</div><div class="sig">Verified By</div><div class="sig">Principal / Head of Institution</div></div>'
            .'</body></html>';
    }
}
