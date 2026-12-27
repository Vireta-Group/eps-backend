<?php

namespace App\Services\Certificate;

use App\Models\CertificateDistribution;
use App\Models\CertificateIssueBatch;
use App\Models\CertificateIssueBatchItem;
use App\Models\CertificateIssuance;
use App\Models\CertificateTemplate;
use App\Models\CertificateType;
use App\Models\Event;
use App\Models\EventParticipant;
use App\Models\Student;
use App\Models\StudentAcademicHistory;
use App\Models\SystemNotification;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateIssueHelpers;
use App\Services\Library\SpreadsheetService;
use App\Services\Notifications\NotificationEngine;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Illuminate\Validation\ValidationException;

class CertificateBulkService
{
    use CertificateIssueHelpers;

    protected const IMPORT_RESERVED = [
        'student_id',
        'student_code',
        'recipient_type',
        'recipient_id',
        'recipient_code',
        'recipient_name',
        'name',
        'recipient_email',
        'email',
        'recipient_mobile',
        'mobile',
        'class_name',
        'section_name',
        'roll_number',
    ];

    protected const MAX_IMPORT_ROWS = 5000;

    public function __construct(
        protected CertificateIssueService $issues,
        protected CertificateTypeService $types,
        protected CertificateNumberService $numbers,
        protected SpreadsheetService $sheet,
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(string $tenantId): array
    {
        $this->types->ensureDefaultTypes($tenantId);
        $types = CertificateType::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (CertificateType $type) => [
                'id' => $type->id,
                'name' => $type->name,
                'code' => $type->code,
                'system_key' => $type->system_key,
                'approval_required' => (bool) $type->approval_required,
                'fields_count' => $type->fields()->count(),
            ])->values()->all();
        $templates = CertificateTemplate::where('tenant_id', $tenantId)
            ->where('status', 'published')
            ->orderBy('name')
            ->get(['id', 'name', 'certificate_type_id', 'canvas_size', 'version'])
            ->map(fn (CertificateTemplate $template) => [
                'id' => $template->id,
                'name' => $template->name,
                'certificate_type_id' => $template->certificate_type_id,
                'canvas_size' => $template->canvas_size,
                'version' => (int) $template->version,
            ])->values()->all();
        $template = $this->importTemplate();

        return [
            'source_types' => CertificateIssueBatch::SOURCE_TYPES,
            'batch_statuses' => CertificateIssueBatch::STATUSES,
            'item_statuses' => CertificateIssueBatchItem::STATUSES,
            'date_formats' => CertificateIssuance::DATE_FORMATS,
            'languages' => CertificateTemplate::LANGUAGES,
            'certificate_types' => $types,
            'templates' => $templates,
            'import_headers' => $template['headers'],
            'import_reserved_columns' => self::IMPORT_RESERVED,
            'max_import_rows' => self::MAX_IMPORT_ROWS,
            'default_batch_size' => 25,
            'max_batch_size' => 100,
        ];
    }

    public function recipientsPreview(string $tenantId, array $filters = [], ?UploadedFile $file = null): array
    {
        $sourceType = (string) ($filters['source_type'] ?? 'manual_select');
        if (! array_key_exists($sourceType, CertificateIssueBatch::SOURCE_TYPES)) {
            $this->fail('source_type', 'Invalid recipient source type selected.');
        }
        $resolved = $this->resolveBulkRecipients($tenantId, $sourceType, $filters, $file);

        return [
            'source_type' => $sourceType,
            'source_type_label' => CertificateIssueBatch::SOURCE_TYPES[$sourceType] ?? $sourceType,
            'count' => count($resolved['recipients']),
            'recipients' => $resolved['recipients'],
            'errors' => $resolved['errors'],
            'source_reference' => $resolved['source_reference'],
            'file_name' => $resolved['file_name'] ?? null,
        ];
    }

    public function importTemplate(): array
    {
        $headers = [
            'student_id',
            'student_code',
            'recipient_type',
            'recipient_id',
            'recipient_name',
            'recipient_email',
            'recipient_mobile',
            'class_name',
            'section_name',
            'roll_number',
        ];
        $labels = [
            'student_id' => 'Student ID / UUID',
            'student_code' => 'Student Code',
            'recipient_type' => 'Recipient Type (student, staff, other)',
            'recipient_id' => 'Recipient UUID / Employee ID',
            'recipient_name' => 'Recipient Name (required for other)',
            'recipient_email' => 'Recipient Email',
            'recipient_mobile' => 'Recipient Mobile',
            'class_name' => 'Class Name',
            'section_name' => 'Section Name',
            'roll_number' => 'Roll Number',
        ];
        $sampleRows = [
            ['', 'STU-2025-0001', 'student', '', '', '', '', 'Class Ten', 'A', '12'],
            ['', 'STU-2025-0002', 'student', '', '', '', '', 'Class Ten', 'A', '13'],
            ['', '', 'other', '', 'External Guest Name', 'guest@example.com', '01700000000', '', '', ''],
        ];
        $csv = $this->sheet->csvBytes($headers, $sampleRows);

        return [
            'headers' => $headers,
            'labels' => $labels,
            'sample_rows' => $sampleRows,
            'csv' => $csv,
            'filename' => 'certificate_bulk_import_template.csv',
            'notes' => [
                'Upload .csv or .xlsx using these headers. Additional columns are treated as certificate field values (matched by field key or label).',
                'For student recipients provide student_id or student_code (or recipient_id). For staff provide recipient_id or recipient_code. For other recipients provide recipient_name.',
                'Use one row per certificate recipient.',
            ],
        ];
    }

    public function importPreview(string $tenantId, UploadedFile $file, ?string $certificateTypeId = null): array
    {
        try {
            $parsed = $this->sheet->read($file);
        } catch (InvalidArgumentException $e) {
            $this->fail('file', $e->getMessage());
        }
        $type = null;
        if ($certificateTypeId !== null && trim($certificateTypeId) !== '') {
            $type = $this->findCertificateType($tenantId, $certificateTypeId);
        }
        $rows = $this->normalizeImportRows($tenantId, $parsed['rows'] ?? [], $type);
        $valid = count(array_filter($rows, fn ($row) => $row['valid']));
        $invalid = count($rows) - $valid;

        return [
            'file_name' => $file->getClientOriginalName(),
            'headers' => $parsed['headers'] ?? [],
            'total_rows' => count($rows),
            'valid_rows' => $valid,
            'invalid_rows' => $invalid,
            'rows' => $rows,
            'errors' => array_values(array_filter(array_map(
                fn ($row) => $row['valid'] ? null : [
                    'row_number' => $row['row_number'],
                    'recipient_name' => $row['recipient_name'],
                    'error_message' => $row['error_message'],
                ],
                $rows
            ))),
        ];
    }

    public function preview(string $tenantId, array $input, User $actor): array
    {
        $type = $this->findCertificateType($tenantId, (string) ($input['certificate_type_id'] ?? ''));
        $sourceType = (string) ($input['source_type'] ?? 'manual_select');
        $recipients = is_array($input['recipients'] ?? null) ? $input['recipients'] : [];
        $errors = [];
        if ($recipients === []) {
            if (! array_key_exists($sourceType, CertificateIssueBatch::SOURCE_TYPES)) {
                $this->fail('source_type', 'Invalid recipient source type selected.');
            }
            $resolved = $this->resolveBulkRecipients($tenantId, $sourceType, $input, null);
            $recipients = $resolved['recipients'];
            $errors = $resolved['errors'];
        }
        if ($recipients === []) {
            $this->fail('recipients', 'Select at least one recipient for bulk preview.');
        }
        $mode = ($input['mode'] ?? 'sample') === 'all' ? 'all' : 'sample';
        $sampleSize = max(1, min(50, (int) ($input['sample_size'] ?? 5)));
        $previewLimit = $mode === 'all' ? min(count($recipients), 50) : min(count($recipients), $sampleSize);
        $commonFields = is_array($input['common_fields'] ?? null) ? $input['common_fields'] : [];
        $baseInput = [
            'certificate_type_id' => $type->id,
            'template_id' => $input['template_id'] ?? null,
            'language' => $input['language'] ?? null,
            'date_format' => $input['date_format'] ?? 'bn',
            'issue_date' => $input['issue_date'] ?? null,
            'backdate_reason' => $input['backdate_reason'] ?? null,
        ];
        $previews = [];
        foreach (array_slice($recipients, 0, $previewLimit) as $index => $recipient) {
            $issueInput = $this->issueInputFromRecipient($baseInput, $recipient, $commonFields);
            try {
                $preview = $this->issues->preview($tenantId, $issueInput, $actor, 'bulk');
                $previews[] = [
                    'row_number' => $recipient['row_number'] ?? ($index + 1),
                    'recipient_name' => $preview['recipient']['recipient_name'] ?? ($recipient['recipient_name'] ?? null),
                    'recipient_code' => $preview['recipient']['recipient_code'] ?? ($recipient['recipient_code'] ?? null),
                    'class_name' => $preview['recipient']['recipient_class'] ?? ($recipient['class_name'] ?? null),
                    'section_name' => $preview['recipient']['recipient_section'] ?? ($recipient['section_name'] ?? null),
                    'html' => $preview['html'],
                    'variables' => $preview['variables'],
                    'field_values' => $preview['field_values'],
                    'issue_date_text' => $preview['issue_date_text'],
                ];
            } catch (ValidationException $e) {
                $errors[] = [
                    'row_number' => $recipient['row_number'] ?? ($index + 1),
                    'recipient_name' => $recipient['recipient_name'] ?? null,
                    'error_message' => $e->getMessage(),
                    'errors' => $e->errors(),
                ];
            }
        }

        return [
            'certificate_type_id' => $type->id,
            'certificate_type_name' => $type->name,
            'mode' => $mode,
            'total_recipients' => count($recipients),
            'previewed' => count($previews),
            'previews' => $previews,
            'errors' => $errors,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    protected function resolveBulkRecipients(string $tenantId, string $sourceType, array $filters, ?UploadedFile $file): array
    {
        $recipients = [];
        $errors = [];
        $sourceReference = [];

        if ($sourceType === 'class_section') {
            $classId = $filters['school_class_id'] ?? ($filters['class_id'] ?? null);
            $sectionId = $filters['school_section_id'] ?? ($filters['section_id'] ?? null);
            if (! $classId) {
                $this->fail('school_class_id', 'Select a class to load recipients.');
            }
            $query = StudentAcademicHistory::where('tenant_id', $tenantId)
                ->where('is_current', true)
                ->where('school_class_id', $classId);
            if ($sectionId) {
                $query->where('school_section_id', $sectionId);
            }
            $histories = $query->orderBy('roll_number')->get();
            $studentIds = $histories->pluck('student_id')->unique()->values()->all();
            $students = Student::where('tenant_id', $tenantId)
                ->whereIn('id', $studentIds)
                ->with(['currentAcademic.schoolClass', 'currentAcademic.schoolSection'])
                ->get()
                ->keyBy('id');
            $row = 0;
            foreach ($histories as $history) {
                $student = $students->get($history->student_id);
                if (! $student) {
                    continue;
                }
                $row++;
                $data = $this->certificateStudentData($student);
                $recipients[] = $this->recipientRowFromData('class_section', $row, $data, null, null);
            }
            if ($recipients === []) {
                $this->fail('school_class_id', 'No students found for the selected class or section.');
            }
            $sourceReference = [
                'school_class_id' => $classId,
                'school_section_id' => $sectionId,
            ];
        } elseif ($sourceType === 'event_participants') {
            $eventId = $filters['event_id'] ?? null;
            if (! $eventId) {
                $this->fail('event_id', 'Select an event to load participants.');
            }
            $event = Event::where('tenant_id', $tenantId)->find($eventId);
            if (! $event) {
                $this->fail('event_id', 'Event not found in this school.');
            }
            $query = EventParticipant::where('tenant_id', $tenantId)
                ->where('event_id', $event->id)
                ->where('status', '!=', EventParticipant::STATUS_CANCELLED);
            if (! empty($filters['participant_type'])) {
                $query->where('participant_type', $filters['participant_type']);
            }
            $participants = $query->orderBy('name')->get();
            $row = 0;
            foreach ($participants as $participant) {
                $row++;
                $student = null;
                if ($participant->student_id) {
                    $student = Student::where('tenant_id', $tenantId)->find($participant->student_id);
                }
                if (! $student && $participant->student_code) {
                    $student = Student::where('tenant_id', $tenantId)->where('student_id', $participant->student_code)->first();
                }
                if ($student) {
                    $data = $this->certificateStudentData($student);
                    $recipients[] = $this->recipientRowFromData('event_participants', $row, $data, 'event_participant', $participant->id);
                    continue;
                }
                $name = trim((string) ($participant->name ?? ''));
                $recipients[] = [
                    'row_number' => $row,
                    'source_type' => 'event_participants',
                    'source_id' => $participant->id,
                    'recipient_type' => 'other',
                    'recipient_id' => null,
                    'recipient_code' => $participant->student_code ?: null,
                    'recipient_name' => $name !== '' ? $name : null,
                    'recipient_email' => $participant->email,
                    'recipient_mobile' => $participant->phone,
                    'class_name' => $participant->class_name,
                    'section_name' => $participant->section_name,
                    'roll_number' => null,
                    'field_values' => [],
                ];
            }
            if ($recipients === []) {
                $this->fail('event_id', 'No participants found for the selected event.');
            }
            $sourceReference = ['event_id' => $event->id];
        } elseif ($sourceType === 'excel_import') {
            if (! $file) {
                $this->fail('file', 'Please upload a CSV or XLSX file for import.');
            }
            try {
                $parsed = $this->sheet->read($file);
            } catch (InvalidArgumentException $e) {
                $this->fail('file', $e->getMessage());
            }
            $rows = $this->normalizeImportRows($tenantId, $parsed['rows'] ?? [], null);
            foreach ($rows as $row) {
                if ($row['valid']) {
                    $recipients[] = $this->stripImportRowForRecipient($row);
                } else {
                    $errors[] = [
                        'row_number' => $row['row_number'],
                        'recipient_name' => $row['recipient_name'],
                        'error_message' => $row['error_message'],
                    ];
                }
            }
            if ($recipients === []) {
                $this->fail('file', 'No valid recipient rows found in the uploaded file.');
            }
            $sourceReference = ['file_name' => $file->getClientOriginalName()];
        } else {
            $list = is_array($filters['recipients'] ?? null) ? array_values($filters['recipients']) : [];
            if ($list === [] && ! empty($filters['student_ids'])) {
                $ids = is_array($filters['student_ids'])
                    ? $filters['student_ids']
                    : array_filter(array_map('trim', explode(',', (string) $filters['student_ids'])));
                foreach ($ids as $id) {
                    $list[] = ['recipient_type' => 'student', 'recipient_id' => trim((string) $id), 'recipient_code' => trim((string) $id)];
                }
            }
            if ($list === []) {
                $this->fail('recipients', 'Select at least one recipient.');
            }
            $index = 0;
            foreach ($list as $entry) {
                $index++;
                if (is_string($entry)) {
                    $entry = ['recipient_type' => 'student', 'recipient_id' => $entry, 'recipient_code' => $entry];
                }
                if (! is_array($entry)) {
                    continue;
                }
                try {
                    $recipients[] = $this->normalizeRecipientEntry($tenantId, $sourceType, $entry, (int) ($entry['row_number'] ?? $index));
                } catch (ValidationException $e) {
                    $errors[] = [
                        'row_number' => (int) ($entry['row_number'] ?? $index),
                        'recipient_name' => $entry['recipient_name'] ?? ($entry['name'] ?? null),
                        'error_message' => $e->getMessage(),
                        'errors' => $e->errors(),
                    ];
                }
            }
            if ($recipients === []) {
                $this->fail('recipients', 'No valid recipients were selected.');
            }
        }

        return [
            'recipients' => $recipients,
            'errors' => $errors,
            'source_reference' => $sourceReference,
            'file_name' => $file?->getClientOriginalName(),
        ];
    }

    protected function recipientRowFromData(string $sourceType, int $rowNumber, array $data, ?string $sourceTable, ?string $sourceId): array
    {
        return [
            'row_number' => $rowNumber,
            'source_type' => $sourceTable ?: $sourceType,
            'source_id' => $sourceId,
            'recipient_type' => 'student',
            'recipient_id' => $data['recipient_id'] ?? null,
            'recipient_code' => $data['recipient_id_number'] ?? ($data['recipient_code'] ?? null),
            'recipient_name' => $data['recipient_name'] ?? null,
            'recipient_email' => $data['recipient_email'] ?? null,
            'recipient_mobile' => $data['recipient_mobile'] ?? null,
            'class_name' => $data['recipient_class'] ?? null,
            'section_name' => $data['recipient_section'] ?? null,
            'roll_number' => isset($data['recipient_roll']) && $data['recipient_roll'] !== null ? (string) $data['recipient_roll'] : null,
            'field_values' => [],
        ];
    }

    protected function normalizeRecipientEntry(string $tenantId, string $sourceType, array $entry, int $rowNumber): array
    {
        $recipientType = strtolower(trim((string) ($entry['recipient_type'] ?? 'student')));
        if (! array_key_exists($recipientType, CertificateIssuance::RECIPIENT_TYPES)) {
            $this->fail('recipient_type', 'Invalid recipient type selected.');
        }
        $recipientId = $entry['recipient_id'] ?? ($entry['student_id'] ?? null);
        $recipientCode = $entry['recipient_code'] ?? ($entry['student_code'] ?? null);
        $override = $entry + [
            'recipient_name' => $entry['recipient_name'] ?? ($entry['name'] ?? null),
            'recipient_email' => $entry['recipient_email'] ?? ($entry['email'] ?? null),
            'recipient_mobile' => $entry['recipient_mobile'] ?? ($entry['mobile'] ?? null),
            'recipient_class' => $entry['recipient_class'] ?? ($entry['class_name'] ?? null),
            'recipient_section' => $entry['recipient_section'] ?? ($entry['section_name'] ?? null),
            'recipient_roll' => $entry['recipient_roll'] ?? ($entry['roll_number'] ?? null),
        ];
        $resolved = $this->certificateResolveRecipient(
            $tenantId,
            $recipientType,
            $recipientId !== null && trim((string) $recipientId) !== '' ? (string) $recipientId : null,
            $recipientCode !== null && trim((string) $recipientCode) !== '' ? (string) $recipientCode : null,
            $override
        );
        $fieldValues = is_array($entry['field_values'] ?? null) ? $entry['field_values'] : [];

        return [
            'row_number' => (int) ($entry['row_number'] ?? $rowNumber),
            'source_type' => (string) ($entry['source_type'] ?? $sourceType),
            'source_id' => $entry['source_id'] ?? null,
            'recipient_type' => $resolved['recipient_type'],
            'recipient_id' => $resolved['recipient_id'] ?? null,
            'recipient_code' => $resolved['recipient_code'] ?? null,
            'recipient_name' => $resolved['recipient_name'] ?? null,
            'recipient_email' => $resolved['recipient_email'] ?? null,
            'recipient_mobile' => $resolved['recipient_mobile'] ?? null,
            'class_name' => $resolved['recipient_class'] ?? null,
            'section_name' => $resolved['recipient_section'] ?? null,
            'roll_number' => isset($resolved['recipient_roll']) && $resolved['recipient_roll'] !== null ? (string) $resolved['recipient_roll'] : null,
            'recipient_designation' => $resolved['recipient_designation'] ?? null,
            'recipient_department' => $resolved['recipient_department'] ?? null,
            'field_values' => $fieldValues,
        ];
    }

    protected function normalizeImportRows(string $tenantId, array $rows, ?CertificateType $type): array
    {
        if (count($rows) > self::MAX_IMPORT_ROWS) {
            $this->fail('file', 'Import file exceeds the maximum of '.self::MAX_IMPORT_ROWS.' rows.');
        }
        $aliases = [];
        if ($type) {
            $type->loadMissing('fields');
            foreach ($type->fields as $field) {
                $aliases[$field->field_key] = $field->field_key;
                $aliases[$this->normalizeImportKey($field->label)] = $field->field_key;
            }
        }
        $output = [];
        $autoIndex = 1;
        foreach ($rows as $row) {
            $rowNo = (int) ($row['row'] ?? $autoIndex);
            $autoIndex++;
            $data = is_array($row['data'] ?? null) ? $row['data'] : [];
            $reserved = [];
            $fields = [];
            foreach ($data as $rawKey => $value) {
                $key = $this->normalizeImportKey((string) $rawKey);
                if ($key === '') {
                    continue;
                }
                if (is_string($value)) {
                    $value = trim($value);
                }
                if ($value === null || $value === '' || (is_array($value) && $value === [])) {
                    continue;
                }
                if (in_array($key, self::IMPORT_RESERVED, true)) {
                    $reserved[$key] = is_scalar($value) ? trim((string) $value) : $value;
                    continue;
                }
                $fieldKey = $aliases[$key] ?? $key;
                $fields[$fieldKey] = is_scalar($value) ? trim((string) $value) : $value;
            }
            $recipientType = strtolower(trim((string) ($reserved['recipient_type'] ?? 'student')));
            if (! in_array($recipientType, ['student', 'staff', 'other'], true)) {
                $output[] = [
                    'row_number' => $rowNo,
                    'recipient_type' => 'other',
                    'recipient_id' => null,
                    'recipient_code' => null,
                    'recipient_name' => $reserved['recipient_name'] ?? ($reserved['name'] ?? null),
                    'recipient_email' => $reserved['recipient_email'] ?? ($reserved['email'] ?? null),
                    'recipient_mobile' => $reserved['recipient_mobile'] ?? ($reserved['mobile'] ?? null),
                    'class_name' => $reserved['class_name'] ?? null,
                    'section_name' => $reserved['section_name'] ?? null,
                    'roll_number' => $reserved['roll_number'] ?? null,
                    'field_values' => $fields,
                    'valid' => false,
                    'error_message' => 'Invalid recipient type. Use student, staff or other.',
                ];
                continue;
            }
            $recipientId = $reserved['recipient_id'] ?? ($reserved['student_id'] ?? null);
            $recipientCode = $reserved['recipient_code'] ?? ($reserved['student_code'] ?? null);
            $override = [
                'recipient_name' => $reserved['recipient_name'] ?? ($reserved['name'] ?? null),
                'recipient_email' => $reserved['recipient_email'] ?? ($reserved['email'] ?? null),
                'recipient_mobile' => $reserved['recipient_mobile'] ?? ($reserved['mobile'] ?? null),
                'recipient_class' => $reserved['class_name'] ?? null,
                'recipient_section' => $reserved['section_name'] ?? null,
                'recipient_roll' => $reserved['roll_number'] ?? null,
            ];
            try {
                $resolved = $this->certificateResolveRecipient(
                    $tenantId,
                    $recipientType,
                    $recipientId !== null && $recipientId !== '' ? (string) $recipientId : null,
                    $recipientCode !== null && $recipientCode !== '' ? (string) $recipientCode : null,
                    $override
                );
                $output[] = [
                    'row_number' => $rowNo,
                    'recipient_type' => $resolved['recipient_type'],
                    'recipient_id' => $resolved['recipient_id'] ?? null,
                    'recipient_code' => $resolved['recipient_code'] ?? null,
                    'recipient_name' => $resolved['recipient_name'] ?? null,
                    'recipient_email' => $resolved['recipient_email'] ?? ($override['recipient_email'] ?? null),
                    'recipient_mobile' => $resolved['recipient_mobile'] ?? ($override['recipient_mobile'] ?? null),
                    'class_name' => $resolved['recipient_class'] ?? ($override['recipient_class'] ?? null),
                    'section_name' => $resolved['recipient_section'] ?? ($override['recipient_section'] ?? null),
                    'roll_number' => isset($resolved['recipient_roll']) && $resolved['recipient_roll'] !== null
                        ? (string) $resolved['recipient_roll']
                        : ($override['recipient_roll'] ?? null),
                    'field_values' => $fields,
                    'valid' => true,
                    'error_message' => null,
                ];
            } catch (ValidationException $e) {
                $output[] = [
                    'row_number' => $rowNo,
                    'recipient_type' => $recipientType,
                    'recipient_id' => $recipientId,
                    'recipient_code' => $recipientCode,
                    'recipient_name' => $override['recipient_name'] ?? null,
                    'recipient_email' => $override['recipient_email'] ?? null,
                    'recipient_mobile' => $override['recipient_mobile'] ?? null,
                    'class_name' => $override['recipient_class'] ?? null,
                    'section_name' => $override['recipient_section'] ?? null,
                    'roll_number' => $override['recipient_roll'] ?? null,
                    'field_values' => $fields,
                    'valid' => false,
                    'error_message' => $e->getMessage(),
                ];
            }
        }

        return $output;
    }

    protected function normalizeImportKey(string $value): string
    {
        $key = strtolower(trim($value));
        $key = preg_replace('/[^a-z0-9]+/', '_', $key) ?? '';

        return trim($key, '_');
    }

    protected function stripImportRowForRecipient(array $row): array
    {
        return [
            'row_number' => $row['row_number'],
            'source_type' => 'excel_import',
            'source_id' => null,
            'recipient_type' => $row['recipient_type'],
            'recipient_id' => $row['recipient_id'],
            'recipient_code' => $row['recipient_code'],
            'recipient_name' => $row['recipient_name'],
            'recipient_email' => $row['recipient_email'],
            'recipient_mobile' => $row['recipient_mobile'],
            'class_name' => $row['class_name'],
            'section_name' => $row['section_name'],
            'roll_number' => $row['roll_number'],
            'field_values' => $row['field_values'],
        ];
    }

    protected function issueInputFromRecipient(array $baseInput, array $recipient, array $commonFields = []): array
    {
        return array_merge($baseInput, [
            'recipient_type' => $recipient['recipient_type'] ?? 'student',
            'recipient_id' => $recipient['recipient_id'] ?? null,
            'recipient_code' => $recipient['recipient_code'] ?? null,
            'recipient_name' => $recipient['recipient_name'] ?? null,
            'recipient_email' => $recipient['recipient_email'] ?? null,
            'recipient_mobile' => $recipient['recipient_mobile'] ?? null,
            'recipient_class' => $recipient['class_name'] ?? null,
            'recipient_section' => $recipient['section_name'] ?? null,
            'recipient_roll' => $recipient['roll_number'] ?? null,
            'recipient_designation' => $recipient['recipient_designation'] ?? null,
            'recipient_department' => $recipient['recipient_department'] ?? null,
            'field_values' => array_merge($commonFields, is_array($recipient['field_values'] ?? null) ? $recipient['field_values'] : []),
        ]);
    }

    public function createBatch(string $tenantId, array $input, User $actor): array
    {
        $this->types->ensureDefaultTypes($tenantId);
        $type = $this->findCertificateType($tenantId, (string) ($input['certificate_type_id'] ?? ''));
        if (! $type->is_active) {
            $this->fail('certificate_type_id', 'Selected certificate type is inactive.');
        }
        $this->certificateAssertCanIssue($type, $actor);
        $sourceType = (string) ($input['source_type'] ?? 'manual_select');
        if (! array_key_exists($sourceType, CertificateIssueBatch::SOURCE_TYPES)) {
            $this->fail('source_type', 'Invalid recipient source type selected.');
        }
        $template = $this->certificateResolveTemplate($tenantId, $type, $input['template_id'] ?? null);
        $recipients = is_array($input['recipients'] ?? null) ? array_values($input['recipients']) : [];
        if ($recipients === []) {
            $this->fail('recipients', 'Select at least one recipient for bulk issue.');
        }
        if (count($recipients) > self::MAX_IMPORT_ROWS) {
            $this->fail('recipients', 'Bulk batch cannot exceed '.self::MAX_IMPORT_ROWS.' recipients.');
        }
        $commonFields = is_array($input['common_fields'] ?? null) ? $input['common_fields'] : [];
        $language = $this->certificateNormalizeLanguage($input['language'] ?? null, $template?->default_language ?: 'bn');
        $dateFormat = (string) ($input['date_format'] ?? 'bn');
        if (! array_key_exists($dateFormat, CertificateIssuance::DATE_FORMATS)) {
            $dateFormat = 'bn';
        }
        $today = now()->startOfDay();
        $issueDateRaw = $input['issue_date'] ?? null;
        if ($issueDateRaw === null || trim((string) $issueDateRaw) === '') {
            $issueDate = $today->copy();
        } else {
            try {
                $issueDate = Carbon::parse((string) $issueDateRaw)->startOfDay();
            } catch (\Throwable $e) {
                $this->fail('issue_date', 'Issue date must be a valid date.');
            }
        }
        $isBackdated = $issueDate->lt($today);
        $backdateReason = trim((string) ($input['backdate_reason'] ?? ''));
        if ($isBackdated) {
            if (! $this->certificateIsAdmin($actor)) {
                $this->fail('issue_date', 'Only administrators have permission to issue backdated certificates.');
            }
            if ($backdateReason === '') {
                $this->fail('backdate_reason', 'A reason is required when issuing backdated certificates.');
            }
        } else {
            $backdateReason = '';
        }
        $approvalRequired = (bool) $type->approval_required;
        $issueDateText = $this->certificateFormatDate($issueDate, $dateFormat);

        $batch = DB::transaction(function () use ($tenantId, $type, $template, $sourceType, $input, $recipients, $commonFields, $language, $dateFormat, $issueDate, $isBackdated, $backdateReason, $approvalRequired, $issueDateText, $actor) {
            $batch = CertificateIssueBatch::create([
                'tenant_id' => $tenantId,
                'batch_number' => $this->generateBatchNumber($tenantId),
                'certificate_type_id' => $type->id,
                'template_id' => $template?->id,
                'template_version' => $template?->version,
                'title' => trim((string) ($input['title'] ?? '')) !== '' ? trim((string) $input['title']) : $type->name.' - Bulk Issue',
                'source_type' => $sourceType,
                'source_reference' => is_array($input['source_reference'] ?? null) ? $input['source_reference'] : (isset($input['file_name']) ? ['file_name' => $input['file_name']] : null),
                'common_fields' => $commonFields,
                'language' => $language,
                'date_format' => $dateFormat,
                'issue_date' => $issueDate->format('Y-m-d'),
                'approval_required' => $approvalRequired,
                'status' => 'confirmed',
                'total_items' => count($recipients),
                'confirmed_at' => now(),
                'confirmed_by' => $actor->id,
                'notes' => $input['notes'] ?? null,
                'metadata' => array_merge(is_array($input['metadata'] ?? null) ? $input['metadata'] : [], [
                    'is_backdated' => $isBackdated,
                    'backdate_reason' => $backdateReason !== '' ? $backdateReason : null,
                    'issue_date_text' => $issueDateText,
                ]),
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            foreach ($recipients as $index => $recipient) {
                if (! is_array($recipient)) {
                    continue;
                }
                $rowNumber = (int) ($recipient['row_number'] ?? ($index + 1));
                $status = 'pending';
                $errorMessage = null;
                try {
                    $normalized = $this->normalizeRecipientEntry($tenantId, $sourceType, $recipient, $rowNumber);
                    $auto = $this->certificateAutoFieldValues($normalized);
                    $this->certificateNormalizeFieldValues(
                        $type,
                        array_merge($commonFields, $normalized['field_values']),
                        $auto
                    );
                } catch (ValidationException $e) {
                    $status = 'failed';
                    $errorMessage = $e->getMessage();
                    $fallbackType = (string) ($recipient['recipient_type'] ?? 'other');
                    if (! in_array($fallbackType, ['student', 'staff', 'other'], true)) {
                        $fallbackType = 'other';
                    }
                    $normalized = [
                        'recipient_type' => $fallbackType,
                        'recipient_id' => $recipient['recipient_id'] ?? null,
                        'recipient_code' => $recipient['recipient_code'] ?? ($recipient['student_code'] ?? null),
                        'recipient_name' => $recipient['recipient_name'] ?? ($recipient['name'] ?? null),
                        'recipient_email' => $recipient['recipient_email'] ?? ($recipient['email'] ?? null),
                        'recipient_mobile' => $recipient['recipient_mobile'] ?? ($recipient['mobile'] ?? null),
                        'class_name' => $recipient['class_name'] ?? null,
                        'section_name' => $recipient['section_name'] ?? null,
                        'roll_number' => $recipient['roll_number'] ?? null,
                        'field_values' => is_array($recipient['field_values'] ?? null) ? $recipient['field_values'] : [],
                    ];
                }

                CertificateIssueBatchItem::create([
                    'tenant_id' => $tenantId,
                    'batch_id' => $batch->id,
                    'row_number' => $rowNumber,
                    'source_type' => (string) ($recipient['source_type'] ?? $sourceType),
                    'source_id' => $recipient['source_id'] ?? null,
                    'recipient_type' => $normalized['recipient_type'],
                    'recipient_id' => $normalized['recipient_id'] ?? null,
                    'recipient_code' => $normalized['recipient_code'] ?? null,
                    'recipient_name' => $normalized['recipient_name'] ?? null,
                    'recipient_email' => $normalized['recipient_email'] ?? null,
                    'recipient_mobile' => $normalized['recipient_mobile'] ?? null,
                    'class_name' => $normalized['class_name'] ?? null,
                    'section_name' => $normalized['section_name'] ?? null,
                    'roll_number' => $normalized['roll_number'] ?? null,
                    'field_values' => $normalized['field_values'] ?? [],
                    'status' => $status,
                    'error_message' => $errorMessage,
                    'retry_count' => 0,
                    'processed_at' => $status === 'failed' ? now() : null,
                ]);
            }

            $batch = $this->recalculateBatch($batch, $actor);

            return $batch;
        });

        $batch = $batch->fresh();

        return [
            'batch' => $this->batchPayload($batch, true),
            'progress' => $this->batchProgress($tenantId, $batch->id),
        ];
    }

    public function processBatch(string $tenantId, string $batchId, int $limit = 25, ?User $actor = null): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        if (in_array($batch->status, ['completed', 'completed_with_errors', 'cancelled'], true)) {
            $this->fail('batch', 'This batch is already completed or cancelled.');
        }
        $limit = max(1, min(100, $limit));
        if (! $actor && $batch->created_by) {
            $actor = User::find($batch->created_by);
        }
        if (! $actor) {
            $this->fail('actor', 'Batch creator user not found for processing.');
        }
        $batch->update([
            'status' => 'processing',
            'started_at' => $batch->started_at ?: now(),
            'updated_by' => $actor->id,
        ]);
        $items = CertificateIssueBatchItem::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->where('status', 'pending')
            ->orderBy('row_number')
            ->limit($limit)
            ->get();
        $attempted = 0;
        $issuedNow = 0;
        foreach ($items as $item) {
            $attempted++;
            $item->update(['status' => 'processing', 'error_message' => null]);
            try {
                $issueInput = [
                    'certificate_type_id' => $batch->certificate_type_id,
                    'template_id' => $batch->template_id,
                    'language' => $batch->language,
                    'date_format' => $batch->date_format,
                    'issue_date' => $batch->issue_date?->format('Y-m-d'),
                    'backdate_reason' => is_array($batch->metadata) ? ($batch->metadata['backdate_reason'] ?? null) : null,
                    'recipient_type' => $item->recipient_type,
                    'recipient_id' => $item->recipient_id,
                    'recipient_code' => $item->recipient_code,
                    'recipient_name' => $item->recipient_name,
                    'recipient_name_en' => $item->recipient_name,
                    'recipient_email' => $item->recipient_email,
                    'recipient_mobile' => $item->recipient_mobile,
                    'recipient_class' => $item->class_name,
                    'recipient_section' => $item->section_name,
                    'recipient_roll' => $item->roll_number,
                    'field_values' => array_merge((array) ($batch->common_fields ?? []), (array) ($item->field_values ?? [])),
                ];
                $issuance = $this->issues->createIssuance($tenantId, $issueInput, $actor, 'bulk', $batch->id);
                $itemStatus = match ($issuance->status) {
                    'issued' => 'issued',
                    'pending_approval' => 'pending_approval',
                    'scheduled' => 'scheduled',
                    'rejected' => 'failed',
                    default => 'processing',
                };
                if ($itemStatus === 'issued') {
                    $issuedNow++;
                }
                $item->update([
                    'certificate_issuance_id' => $issuance->id,
                    'status' => $itemStatus,
                    'error_message' => $issuance->status === 'rejected' ? ($issuance->rejection_reason ?: 'Certificate was rejected.') : null,
                    'processed_at' => now(),
                ]);
            } catch (ValidationException $e) {
                $item->update([
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'processed_at' => now(),
                ]);
            } catch (\Throwable $e) {
                $item->update([
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                    'processed_at' => now(),
                ]);
            }
        }
        $batch = $this->recalculateBatch($batch, $actor);
        $remaining = CertificateIssueBatchItem::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->whereIn('status', ['pending', 'processing'])
            ->count();
        $finalized = false;
        if ($remaining === 0 && (int) $batch->total_items > 0) {
            $issuedOrPending = (int) $batch->issued_items + (int) $batch->pending_approval_items + (int) $batch->scheduled_items;
            $finalStatus = (int) $batch->failed_items === 0
                ? 'completed'
                : ($issuedOrPending > 0 ? 'completed_with_errors' : 'failed');
            $batch->update([
                'status' => $finalStatus,
                'completed_at' => now(),
                'completed_by' => $actor->id,
                'notification_sent_at' => now(),
                'updated_by' => $actor->id,
            ]);
            $batch = $batch->fresh();
            $this->notifyBulkCompleted($batch, $actor);
            $finalized = true;
        }

        return [
            'batch' => $this->batchPayload($batch->fresh(), true),
            'progress' => $this->batchProgress($tenantId, $batch->id),
            'attempted' => $attempted,
            'issued_now' => $issuedNow,
            'finalized' => $finalized,
        ];
    }

    public function processPendingBatches(?string $tenantId = null): array
    {
        $query = CertificateIssueBatch::whereIn('status', ['confirmed', 'processing'])->orderBy('created_at');
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }
        $batches = $query->limit(500)->get();
        $summary = [
            'batches_processed' => 0,
            'batches_completed' => 0,
            'items_attempted' => 0,
            'errors' => [],
        ];
        foreach ($batches as $batch) {
            $actor = $batch->created_by ? User::find($batch->created_by) : null;
            if (! $actor) {
                $summary['errors'][] = ['batch_id' => $batch->id, 'error' => 'Batch creator user not found.'];
                continue;
            }
            $summary['batches_processed']++;
            try {
                $guard = 0;
                do {
                    $result = $this->processBatch($batch->tenant_id, $batch->id, 100, $actor);
                    $summary['items_attempted'] += $result['attempted'];
                    $batch = $batch->fresh();
                    $pending = CertificateIssueBatchItem::where('tenant_id', $batch->tenant_id)
                        ->where('batch_id', $batch->id)
                        ->whereIn('status', ['pending', 'processing'])
                        ->count();
                    $guard++;
                } while (in_array($batch->status, ['confirmed', 'processing'], true) && $pending > 0 && $guard < 200);
                if (in_array($batch->status, ['completed', 'completed_with_errors', 'failed'], true)) {
                    $summary['batches_completed']++;
                }
            } catch (\Throwable $e) {
                $summary['errors'][] = ['batch_id' => $batch->id, 'error' => $e->getMessage()];
            }
        }

        return $summary;
    }

    // ===== Batch listing / progress / management =====

    public function listBatches(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateIssueBatch::where('tenant_id', $tenantId)
            ->with(['certificateType:id,name,code', 'template:id,name,version', 'creator:id,name_en,name_bn,email']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (! empty($filters['source_type'])) {
            $query->where('source_type', $filters['source_type']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function ($where) use ($search) {
                $where->where('batch_number', 'ilike', $search)
                    ->orWhere('title', 'ilike', $search);
            });
        }
        $query->orderByDesc('created_at')->orderByDesc('id');

        return $query->paginate($perPage)->through(fn (CertificateIssueBatch $batch) => $this->batchPayload($batch, false));
    }

    public function showBatch(string $tenantId, string $batchId): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        $batch->load([
            'certificateType:id,name,code,system_key',
            'template:id,name,version,canvas_size',
            'creator:id,name_en,name_bn,email',
            'confirmer:id,name_en,name_bn,email',
            'completer:id,name_en,name_bn,email',
            'items' => fn ($query) => $query->orderBy('row_number'),
            'distributions' => fn ($query) => $query->orderByDesc('created_at'),
        ]);
        $data = $this->batchPayload($batch, true);
        $data['distributions'] = $batch->distributions
            ->map(fn (CertificateDistribution $distribution) => $this->distributionPayload($distribution, false))
            ->values()
            ->all();

        return [
            'batch' => $data,
            'progress' => $this->batchProgress($tenantId, $batch->id),
        ];
    }

    public function listBatchItems(string $tenantId, string $batchId, array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        $query = CertificateIssueBatchItem::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->with(['certificateIssuance:id,certificate_number,status,issue_date']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function ($where) use ($search) {
                $where->where('recipient_name', 'ilike', $search)
                    ->orWhere('recipient_code', 'ilike', $search)
                    ->orWhere('recipient_email', 'ilike', $search)
                    ->orWhere('class_name', 'ilike', $search);
            });
        }
        $query->orderBy('row_number')->orderBy('created_at');

        return $query->paginate($perPage)->through(fn (CertificateIssueBatchItem $item) => $this->itemPayload($item));
    }

    public function batchProgress(string $tenantId, string $batchId): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        $items = CertificateIssueBatchItem::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $counts = [];
        foreach (array_keys(CertificateIssueBatchItem::STATUSES) as $status) {
            $counts[$status] = (int) ($items[$status] ?? 0);
        }
        $total = (int) $batch->total_items ?: array_sum($counts);
        $processed = $counts['issued'] + $counts['pending_approval'] + $counts['scheduled'] + $counts['failed'] + $counts['skipped'];
        $pending = $counts['pending'] + $counts['processing'];
        $percentage = $total > 0 ? round(min(100, ($processed / $total) * 100), 2) : 0.0;

        return [
            'batch_id' => $batch->id,
            'batch_number' => $batch->batch_number,
            'title' => $batch->title,
            'status' => $batch->status,
            'status_label' => CertificateIssueBatch::STATUSES[$batch->status] ?? $batch->status,
            'total_items' => $total,
            'processed_items' => $processed,
            'pending_items' => $pending,
            'counts' => $counts,
            'issued_items' => $counts['issued'],
            'pending_approval_items' => $counts['pending_approval'],
            'scheduled_items' => $counts['scheduled'],
            'failed_items' => $counts['failed'],
            'skipped_items' => $counts['skipped'],
            'percentage' => $percentage,
            'is_complete' => in_array($batch->status, ['completed', 'completed_with_errors', 'failed', 'cancelled'], true),
            'started_at' => $batch->started_at?->toIso8601String(),
            'completed_at' => $batch->completed_at?->toIso8601String(),
        ];
    }

    public function failedItems(string $tenantId, string $batchId): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        $items = CertificateIssueBatchItem::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->where('status', 'failed')
            ->orderBy('row_number')
            ->get();

        return [
            'batch_id' => $batch->id,
            'batch_number' => $batch->batch_number,
            'count' => $items->count(),
            'items' => $items->map(fn (CertificateIssueBatchItem $item) => $this->itemPayload($item))->values()->all(),
        ];
    }

    public function retryFailed(string $tenantId, string $batchId, int $limit = 100, ?User $actor = null): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        if ($batch->status === 'cancelled') {
            $this->fail('batch', 'Cancelled batches cannot be retried.');
        }
        $limit = max(1, min(500, $limit));
        $failed = CertificateIssueBatchItem::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->where('status', 'failed')
            ->orderBy('row_number')
            ->limit($limit)
            ->get();
        if ($failed->isEmpty()) {
            $this->fail('batch', 'This batch has no failed items to retry.');
        }
        DB::transaction(function () use ($failed, $batch, $actor) {
            foreach ($failed as $item) {
                $item->update([
                    'status' => 'pending',
                    'error_message' => null,
                    'retry_count' => ((int) $item->retry_count) + 1,
                    'processed_at' => null,
                    'certificate_issuance_id' => null,
                ]);
            }
            $batch->update([
                'status' => 'processing',
                'completed_at' => null,
                'completed_by' => null,
                'notification_sent_at' => null,
                'updated_by' => $actor?->id ?: $batch->updated_by,
            ]);
        });
        $result = $this->processBatch($tenantId, $batch->id, $limit, $actor);

        return array_merge($result, ['retried' => $failed->count()]);
    }

    public function cancelBatch(string $tenantId, string $batchId, ?User $actor = null, ?string $reason = null): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        if (! in_array($batch->status, ['confirmed', 'processing'], true)) {
            $this->fail('batch', 'Only confirmed or processing batches can be cancelled.');
        }
        $reason = trim((string) $reason);
        DB::transaction(function () use ($tenantId, $batch, $actor, $reason) {
            CertificateIssueBatchItem::where('tenant_id', $tenantId)
                ->where('batch_id', $batch->id)
                ->whereIn('status', ['pending', 'processing'])
                ->update([
                    'status' => 'skipped',
                    'error_message' => $reason !== '' ? 'Batch cancelled: '.$reason : 'Batch cancelled.',
                    'processed_at' => now(),
                    'updated_at' => now(),
                ]);
            $metadata = is_array($batch->metadata) ? $batch->metadata : [];
            $metadata['cancellation_reason'] = $reason !== '' ? $reason : null;
            $metadata['cancelled_at'] = now()->toIso8601String();
            $batch->update([
                'status' => 'cancelled',
                'completed_at' => now(),
                'completed_by' => $actor?->id,
                'metadata' => $metadata,
                'updated_by' => $actor?->id ?: $batch->updated_by,
            ]);
            $this->recalculateBatch($batch, $actor);
        });
        $batch = $batch->fresh();

        return [
            'batch' => $this->batchPayload($batch, false),
            'progress' => $this->batchProgress($tenantId, $batch->id),
        ];
    }

    // ===== Bulk Distribution =====

    public function distributeZip(string $tenantId, string $batchId, User $actor): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        $issuances = $this->batchIssuedIssuances($tenantId, $batch);
        if ($issuances->isEmpty()) {
            $this->fail('batch', 'No issued certificates are available in this batch for distribution.');
        }
        $files = [];
        foreach ($issuances as $issuance) {
            $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) ($issuance->certificate_number ?: $issuance->id)) ?: $issuance->id;
            $files[] = [
                'file_name' => $base.'.html',
                'issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'recipient_name' => $issuance->recipient_name,
                'mime_type' => 'text/html',
                'content' => (string) $issuance->rendered_html,
            ];
        }
        $count = count($files);
        $distribution = CertificateDistribution::create([
            'tenant_id' => $tenantId,
            'batch_id' => $batch->id,
            'distribution_type' => 'zip_download',
            'recipient_type' => 'batch',
            'recipient_name' => $batch->title,
            'status' => $count > 0 ? 'completed' : 'failed',
            'total_count' => $count,
            'delivered_count' => $count,
            'failed_count' => 0,
            'payload' => [
                'file_count' => $count,
                'files' => $files,
                'notes' => 'ZIP download package represented as print-ready HTML files (JSON payload).',
            ],
            'distributed_by' => $actor->id,
            'distributed_at' => now(),
        ]);
        $this->notifyDistributionCompleted($batch, $distribution, $actor);

        return [
            'distribution' => $this->distributionPayload($distribution->fresh(), true),
            'files' => $files,
        ];
    }

    public function distributeSinglePdf(string $tenantId, string $batchId, User $actor): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        $issuances = $this->batchIssuedIssuances($tenantId, $batch);
        if ($issuances->isEmpty()) {
            $this->fail('batch', 'No issued certificates are available in this batch for distribution.');
        }
        $pages = [];
        $issuanceIds = [];
        foreach ($issuances as $issuance) {
            $issuanceIds[] = $issuance->id;
            $pages[] = '<div class="certificate-page" style="page-break-after: always;">'.$issuance->rendered_html.'</div>';
        }
        $combinedHtml = implode("\n", $pages);
        $fileName = 'batch-'.($batch->batch_number ?: $batch->id).'-certificates.html';
        $count = $issuances->count();
        $distribution = CertificateDistribution::create([
            'tenant_id' => $tenantId,
            'batch_id' => $batch->id,
            'distribution_type' => 'single_pdf',
            'recipient_type' => 'batch',
            'recipient_name' => $batch->title,
            'status' => 'completed',
            'total_count' => $count,
            'delivered_count' => $count,
            'failed_count' => 0,
            'payload' => [
                'file_name' => $fileName,
                'certificate_count' => $count,
                'issuance_ids' => $issuanceIds,
                'html' => $combinedHtml,
                'notes' => 'Combined print-ready HTML for all issued certificates in this batch (print/save as single PDF).',
            ],
            'distributed_by' => $actor->id,
            'distributed_at' => now(),
        ]);
        $this->notifyDistributionCompleted($batch, $distribution, $actor);

        return [
            'distribution' => $this->distributionPayload($distribution->fresh(), true),
            'file_name' => $fileName,
            'certificate_count' => $count,
            'html' => $combinedHtml,
        ];
    }

    public function distributeEmail(string $tenantId, string $batchId, User $actor): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        $issuances = $this->batchIssuedIssuances($tenantId, $batch);
        if ($issuances->isEmpty()) {
            $this->fail('batch', 'No issued certificates are available in this batch for distribution.');
        }
        $entries = [];
        $delivered = 0;
        $failed = 0;
        foreach ($issuances as $issuance) {
            $email = trim((string) ($issuance->recipient_email ?? ''));
            if ($email === '') {
                $failed++;
                $entries[] = [
                    'issuance_id' => $issuance->id,
                    'certificate_number' => $issuance->certificate_number,
                    'recipient_name' => $issuance->recipient_name,
                    'recipient_email' => null,
                    'delivered' => false,
                    'notification_id' => null,
                    'error' => 'Recipient email address is missing.',
                ];
                continue;
            }
            $variables = $this->distributionIssuanceVariables($issuance, $batch, 'email', 1, 0, 1);
            try {
                $notification = $this->dispatcher->queue($tenantId, 'certificate.distributed', 'email', $variables, null, null, null, $email);
            } catch (\Throwable $e) {
                $notification = null;
            }
            $ok = $notification !== null;
            $ok ? $delivered++ : $failed++;
            $entries[] = [
                'issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'recipient_name' => $issuance->recipient_name,
                'recipient_email' => $email,
                'delivered' => $ok,
                'notification_id' => $notification?->id,
                'error' => $ok ? null : 'Email channel disabled, unavailable, or recipient unsubscribed.',
            ];
        }
        $total = count($entries);
        $status = $delivered === 0 ? 'failed' : ($failed === 0 ? 'completed' : 'partial');
        $distribution = CertificateDistribution::create([
            'tenant_id' => $tenantId,
            'batch_id' => $batch->id,
            'distribution_type' => 'email',
            'recipient_type' => 'batch',
            'recipient_name' => $batch->title,
            'status' => $status,
            'total_count' => $total,
            'delivered_count' => $delivered,
            'failed_count' => $failed,
            'payload' => [
                'entries' => $entries,
                'total_count' => $total,
                'delivered_count' => $delivered,
                'failed_count' => $failed,
            ],
            'error_message' => $delivered === 0 && $failed > 0 ? 'Email distribution failed for all recipients. Check email channel settings and recipient addresses.' : null,
            'distributed_by' => $actor->id,
            'distributed_at' => now(),
        ]);
        if ($delivered > 0) {
            $this->notifyDistributionCompleted($batch, $distribution, $actor);
        }

        return [
            'distribution' => $this->distributionPayload($distribution->fresh(), true),
            'entries' => $entries,
            'total' => $total,
            'delivered' => $delivered,
            'failed' => $failed,
        ];
    }

    public function distributeApp(string $tenantId, string $batchId, User $actor): array
    {
        $batch = $this->findCertificateIssueBatch($tenantId, $batchId);
        $issuances = $this->batchIssuedIssuances($tenantId, $batch);
        if ($issuances->isEmpty()) {
            $this->fail('batch', 'No issued certificates are available in this batch for distribution.');
        }
        $entries = [];
        $delivered = 0;
        $failed = 0;
        foreach ($issuances as $issuance) {
            $userIds = $this->certificateRecipientUserIds($issuance);
            if ($userIds === []) {
                $failed++;
                $entries[] = [
                    'issuance_id' => $issuance->id,
                    'certificate_number' => $issuance->certificate_number,
                    'recipient_name' => $issuance->recipient_name,
                    'user_id' => null,
                    'delivered' => false,
                    'notification_id' => null,
                    'error' => 'No linked system user found for this recipient.',
                ];
                continue;
            }
            foreach ($userIds as $userId) {
                $variables = $this->distributionIssuanceVariables($issuance, $batch, 'app_notification', 1, 0, 1);
                try {
                    $notification = $this->dispatcher->queue($tenantId, 'certificate.distributed', 'push', $variables, $userId, 'user', null, null);
                } catch (\Throwable $e) {
                    $notification = null;
                }
                $ok = $notification !== null;
                $ok ? $delivered++ : $failed++;
                $entries[] = [
                    'issuance_id' => $issuance->id,
                    'certificate_number' => $issuance->certificate_number,
                    'recipient_name' => $issuance->recipient_name,
                    'user_id' => $userId,
                    'delivered' => $ok,
                    'notification_id' => $notification?->id,
                    'error' => $ok ? null : 'Push channel disabled, unavailable, or user unsubscribed.',
                ];
            }
        }
        $total = count($entries);
        $status = $delivered === 0 ? 'failed' : ($failed === 0 ? 'completed' : 'partial');
        $distribution = CertificateDistribution::create([
            'tenant_id' => $tenantId,
            'batch_id' => $batch->id,
            'distribution_type' => 'app_notification',
            'recipient_type' => 'batch',
            'recipient_name' => $batch->title,
            'status' => $status,
            'total_count' => $total,
            'delivered_count' => $delivered,
            'failed_count' => $failed,
            'payload' => [
                'entries' => $entries,
                'total_count' => $total,
                'delivered_count' => $delivered,
                'failed_count' => $failed,
            ],
            'error_message' => $delivered === 0 && $failed > 0 ? 'App notification failed for all recipients. Check push channel settings and linked user accounts.' : null,
            'distributed_by' => $actor->id,
            'distributed_at' => now(),
        ]);
        if ($delivered > 0) {
            $this->notifyDistributionCompleted($batch, $distribution, $actor);
        }

        return [
            'distribution' => $this->distributionPayload($distribution->fresh(), true),
            'entries' => $entries,
            'total' => $total,
            'delivered' => $delivered,
            'failed' => $failed,
        ];
    }

    public function listDistributions(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateDistribution::where('tenant_id', $tenantId)
            ->with([
                'batch:id,batch_number,title',
                'issuance:id,certificate_number,recipient_name',
                'distributor:id,name_en,name_bn,email',
            ]);
        if (! empty($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }
        if (! empty($filters['certificate_issuance_id'])) {
            $query->where('certificate_issuance_id', $filters['certificate_issuance_id']);
        }
        if (! empty($filters['distribution_type'])) {
            $query->where('distribution_type', $filters['distribution_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $query->orderByDesc('created_at')->orderByDesc('id');

        return $query->paginate($perPage)->through(fn (CertificateDistribution $distribution) => $this->distributionPayload($distribution, false));
    }

    public function showDistribution(string $tenantId, string $distributionId): array
    {
        $distribution = $this->findCertificateDistribution($tenantId, $distributionId);
        $distribution->load([
            'batch:id,batch_number,title',
            'issuance:id,certificate_number,recipient_name,status',
            'distributor:id,name_en,name_bn,email',
        ]);

        return $this->distributionPayload($distribution, true);
    }

    // ===== Helpers =====

    protected function generateBatchNumber(string $tenantId): string
    {
        $prefix = 'BULK-'.now()->year.'-';
        $last = CertificateIssueBatch::where('tenant_id', $tenantId)
            ->where('batch_number', 'like', $prefix.'%')
            ->orderByDesc('batch_number')
            ->value('batch_number');
        $sequence = 1;
        if ($last) {
            $sequence = ((int) substr((string) $last, strlen($prefix))) + 1;
        }
        do {
            $number = $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
            $exists = CertificateIssueBatch::where('tenant_id', $tenantId)->where('batch_number', $number)->exists();
            if ($exists) {
                $sequence++;
            }
        } while ($exists);

        return $number;
    }

    protected function recalculateBatch(CertificateIssueBatch $batch, ?User $actor = null): CertificateIssueBatch
    {
        $counts = CertificateIssueBatchItem::where('tenant_id', $batch->tenant_id)
            ->where('batch_id', $batch->id)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $issued = (int) ($counts['issued'] ?? 0);
        $pendingApproval = (int) ($counts['pending_approval'] ?? 0);
        $scheduled = (int) ($counts['scheduled'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);
        $skipped = (int) ($counts['skipped'] ?? 0);
        $processed = $issued + $pendingApproval + $scheduled + $failed + $skipped;
        $updates = [
            'processed_items' => $processed,
            'issued_items' => $issued,
            'pending_approval_items' => $pendingApproval,
            'scheduled_items' => $scheduled,
            'failed_items' => $failed,
        ];
        if ($actor) {
            $updates['updated_by'] = $actor->id;
        }
        $batch->update($updates);

        return $batch->fresh();
    }

    protected function batchIssuedIssuances(string $tenantId, CertificateIssueBatch $batch)
    {
        return CertificateIssuance::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->where('status', 'issued')
            ->whereNotNull('rendered_html')
            ->with(['certificateType:id,name,code'])
            ->orderBy('certificate_number')
            ->get();
    }

    protected function batchPayload(CertificateIssueBatch $batch, bool $withItems = false): array
    {
        $batch->loadMissing([
            'certificateType:id,name,code,system_key',
            'template:id,name,version,canvas_size',
            'creator:id,name_en,name_bn,email',
            'confirmer:id,name_en,name_bn,email',
            'completer:id,name_en,name_bn,email',
        ]);
        $total = (int) $batch->total_items;
        $processed = (int) $batch->processed_items;
        $percentage = $total > 0 ? round(min(100, ($processed / $total) * 100), 2) : 0.0;

        $data = [
            'id' => $batch->id,
            'tenant_id' => $batch->tenant_id,
            'batch_number' => $batch->batch_number,
            'certificate_type_id' => $batch->certificate_type_id,
            'certificate_type' => $batch->certificateType ? [
                'id' => $batch->certificateType->id,
                'name' => $batch->certificateType->name,
                'code' => $batch->certificateType->code,
                'system_key' => $batch->certificateType->system_key,
            ] : null,
            'template_id' => $batch->template_id,
            'template_version' => $batch->template_version !== null ? (int) $batch->template_version : null,
            'template' => $batch->template ? [
                'id' => $batch->template->id,
                'name' => $batch->template->name,
                'version' => (int) $batch->template->version,
                'canvas_size' => $batch->template->canvas_size,
            ] : null,
            'title' => $batch->title,
            'source_type' => $batch->source_type,
            'source_type_label' => CertificateIssueBatch::SOURCE_TYPES[$batch->source_type] ?? $batch->source_type,
            'source_reference' => $batch->source_reference,
            'common_fields' => $batch->common_fields ?? [],
            'language' => $batch->language,
            'date_format' => $batch->date_format,
            'date_format_label' => CertificateIssuance::DATE_FORMATS[$batch->date_format] ?? $batch->date_format,
            'issue_date' => $batch->issue_date?->format('Y-m-d'),
            'approval_required' => (bool) $batch->approval_required,
            'status' => $batch->status,
            'status_label' => CertificateIssueBatch::STATUSES[$batch->status] ?? $batch->status,
            'total_items' => $total,
            'processed_items' => $processed,
            'pending_items' => max(0, $total - $processed),
            'issued_items' => (int) $batch->issued_items,
            'pending_approval_items' => (int) $batch->pending_approval_items,
            'scheduled_items' => (int) $batch->scheduled_items,
            'failed_items' => (int) $batch->failed_items,
            'percentage' => $percentage,
            'started_at' => $batch->started_at?->toIso8601String(),
            'completed_at' => $batch->completed_at?->toIso8601String(),
            'completed_by' => $batch->completed_by,
            'completer_name' => $batch->completer ? $this->certificateDisplayName($batch->completer) : null,
            'notification_sent_at' => $batch->notification_sent_at?->toIso8601String(),
            'confirmed_at' => $batch->confirmed_at?->toIso8601String(),
            'confirmed_by' => $batch->confirmed_by,
            'confirmer_name' => $batch->confirmer ? $this->certificateDisplayName($batch->confirmer) : null,
            'notes' => $batch->notes,
            'metadata' => $batch->metadata,
            'created_by' => $batch->created_by,
            'creator_name' => $batch->creator ? $this->certificateDisplayName($batch->creator) : null,
            'updated_by' => $batch->updated_by,
            'created_at' => $batch->created_at?->toIso8601String(),
            'updated_at' => $batch->updated_at?->toIso8601String(),
        ];
        if ($withItems) {
            $items = $batch->relationLoaded('items')
                ? $batch->items
                : CertificateIssueBatchItem::where('tenant_id', $batch->tenant_id)
                    ->where('batch_id', $batch->id)
                    ->with('certificateIssuance:id,certificate_number,status')
                    ->orderBy('row_number')
                    ->get();
            $data['items'] = $items->map(fn (CertificateIssueBatchItem $item) => $this->itemPayload($item))->values()->all();
        }

        return $data;
    }

    protected function itemPayload(CertificateIssueBatchItem $item): array
    {
        $item->loadMissing('certificateIssuance:id,certificate_number,status,issue_date');
        $issuance = $item->certificateIssuance;

        return [
            'id' => $item->id,
            'batch_id' => $item->batch_id,
            'row_number' => (int) $item->row_number,
            'source_type' => $item->source_type,
            'source_id' => $item->source_id,
            'recipient_type' => $item->recipient_type,
            'recipient_id' => $item->recipient_id,
            'recipient_code' => $item->recipient_code,
            'recipient_name' => $item->recipient_name,
            'recipient_email' => $item->recipient_email,
            'recipient_mobile' => $item->recipient_mobile,
            'class_name' => $item->class_name,
            'section_name' => $item->section_name,
            'roll_number' => $item->roll_number,
            'field_values' => $item->field_values ?? [],
            'status' => $item->status,
            'status_label' => CertificateIssueBatchItem::STATUSES[$item->status] ?? $item->status,
            'error_message' => $item->error_message,
            'retry_count' => (int) $item->retry_count,
            'certificate_issuance_id' => $item->certificate_issuance_id,
            'certificate_issuance' => $issuance ? [
                'id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'status' => $issuance->status,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
            ] : null,
            'processed_at' => $item->processed_at?->toIso8601String(),
            'created_at' => $item->created_at?->toIso8601String(),
            'updated_at' => $item->updated_at?->toIso8601String(),
        ];
    }

    protected function distributionPayload(CertificateDistribution $distribution, bool $withPayload = true): array
    {
        $distribution->loadMissing([
            'batch:id,batch_number,title',
            'issuance:id,certificate_number,recipient_name',
            'distributor:id,name_en,name_bn,email',
        ]);

        return [
            'id' => $distribution->id,
            'tenant_id' => $distribution->tenant_id,
            'certificate_issuance_id' => $distribution->certificate_issuance_id,
            'certificate_number' => $distribution->issuance?->certificate_number,
            'batch_id' => $distribution->batch_id,
            'batch_number' => $distribution->batch?->batch_number,
            'batch_title' => $distribution->batch?->title,
            'distribution_type' => $distribution->distribution_type,
            'distribution_type_label' => CertificateDistribution::TYPES[$distribution->distribution_type] ?? $distribution->distribution_type,
            'recipient_type' => $distribution->recipient_type,
            'recipient_id' => $distribution->recipient_id,
            'recipient_name' => $distribution->recipient_name,
            'recipient_email' => $distribution->recipient_email,
            'recipient_phone' => $distribution->recipient_phone,
            'recipient_user_id' => $distribution->recipient_user_id,
            'status' => $distribution->status,
            'status_label' => CertificateDistribution::STATUSES[$distribution->status] ?? $distribution->status,
            'total_count' => (int) $distribution->total_count,
            'delivered_count' => (int) $distribution->delivered_count,
            'failed_count' => (int) $distribution->failed_count,
            'payload' => $withPayload ? $distribution->payload : null,
            'error_message' => $distribution->error_message,
            'distributed_by' => $distribution->distributed_by,
            'distributor_name' => $distribution->distributor ? $this->certificateDisplayName($distribution->distributor) : null,
            'distributed_at' => $distribution->distributed_at?->toIso8601String(),
            'created_at' => $distribution->created_at?->toIso8601String(),
            'updated_at' => $distribution->updated_at?->toIso8601String(),
        ];
    }

    protected function bulkBaseVariables(CertificateIssueBatch $batch): array
    {
        $batch->loadMissing('certificateType:id,name,code');
        $now = now();

        return [
            'message' => '',
            'school_name' => $this->certificateNotificationSchoolName($batch->tenant_id),
            'date' => $now->format('Y-m-d'),
            'time' => $now->format('H:i'),
            'subject' => '',
            'action' => '',
            'status' => '',
            'status_label' => '',
            'certificate_type' => $batch->certificateType?->name ?? '',
            'certificate_type_code' => $batch->certificateType?->code ?? '',
            'certificate_number' => '',
            'recipient_name' => '',
            'student_name' => '',
            'student_code' => '',
            'class_name' => '',
            'section_name' => '',
            'issue_date' => $batch->issue_date?->format('Y-m-d') ?? '',
            'authority_name' => '',
            'issued_by' => '',
            'request_number' => '',
            'purpose' => '',
            'fee_amount' => '',
            'payment_status_label' => '',
            'estimated_delivery_date' => '',
            'batch_number' => (string) $batch->batch_number,
            'batch_title' => (string) $batch->title,
            'total_items' => (string) $batch->total_items,
            'issued_items' => (string) $batch->issued_items,
            'pending_approval_items' => (string) $batch->pending_approval_items,
            'scheduled_items' => (string) $batch->scheduled_items,
            'failed_items' => (string) $batch->failed_items,
            'reason' => '',
            'rejection_reason' => '',
            'approver_role' => '',
            'approver_roles' => '',
            'comments' => '',
            'distribution_type' => '',
            'delivered_count' => '',
            'failed_count' => '',
        ];
    }

    protected function distributionIssuanceVariables(
        CertificateIssuance $issuance,
        CertificateIssueBatch $batch,
        string $distributionType,
        int $delivered,
        int $failed,
        int $total
    ): array {
        $issuance->loadMissing('certificateType:id,name,code');
        $authority = (array) ($issuance->authority_snapshot ?? []);
        $typeLabel = $issuance->certificateType?->name ?? 'Certificate';
        $number = (string) ($issuance->certificate_number ?? '');
        $recipientName = (string) ($issuance->recipient_name ?? '');

        return array_merge($this->bulkBaseVariables($batch), [
            'message' => $typeLabel.' '.$number.' has been distributed to '.$recipientName.'.',
            'action' => 'distributed',
            'status' => 'distributed',
            'status_label' => CertificateDistribution::STATUSES['completed'] ?? 'Completed',
            'certificate_type' => $typeLabel,
            'certificate_type_code' => $issuance->certificateType?->code ?? '',
            'certificate_number' => $number,
            'recipient_name' => $recipientName,
            'student_name' => $issuance->recipient_type === 'student' ? $recipientName : '',
            'student_code' => $issuance->recipient_type === 'student' ? (string) ($issuance->recipient_code ?? '') : '',
            'class_name' => (string) ($issuance->recipient_class ?? ''),
            'section_name' => (string) ($issuance->recipient_section ?? ''),
            'issue_date' => $issuance->issue_date?->format('Y-m-d') ?? '',
            'authority_name' => (string) ($authority['principal_name'] ?? ''),
            'issued_by' => (string) ($issuance->issued_by_name ?? ''),
            'distribution_type' => CertificateDistribution::TYPES[$distributionType] ?? $distributionType,
            'delivered_count' => (string) $delivered,
            'failed_count' => (string) $failed,
            'total_items' => (string) $total,
        ]);
    }

    protected function notifyBulkCompleted(CertificateIssueBatch $batch, ?User $actor = null): array
    {
        $batch->loadMissing('certificateType:id,name,code');
        $statusLabel = CertificateIssueBatch::STATUSES[$batch->status] ?? $batch->status;
        $variables = array_merge($this->bulkBaseVariables($batch), [
            'message' => 'Bulk certificate batch '.$batch->batch_number.' completed with status '.$statusLabel
                .' (issued: '.$batch->issued_items.', pending approval: '.$batch->pending_approval_items
                .', scheduled: '.$batch->scheduled_items.', failed: '.$batch->failed_items.').',
            'action' => 'completed',
            'status' => $batch->status,
            'status_label' => $statusLabel,
            'issued_by' => $actor ? $this->certificateDisplayName($actor) : '',
        ]);
        $targets = array_values(array_unique(array_filter([
            $batch->created_by,
            $actor?->id,
            $batch->completed_by,
        ])));

        return $this->notifyCertificateBulkCompleted($batch->tenant_id, $variables, $targets);
    }

    protected function notifyDistributionCompleted(
        CertificateIssueBatch $batch,
        CertificateDistribution $distribution,
        User $actor
    ): array {
        $batch->loadMissing('certificateType:id,name,code');
        $typeLabel = CertificateDistribution::TYPES[$distribution->distribution_type] ?? $distribution->distribution_type;
        $statusLabel = CertificateDistribution::STATUSES[$distribution->status] ?? $distribution->status;
        $variables = array_merge($this->bulkBaseVariables($batch), [
            'message' => 'Distribution completed for batch '.$batch->batch_number.' via '.$typeLabel
                .' (delivered: '.$distribution->delivered_count.'/'.$distribution->total_count.', failed: '.$distribution->failed_count.').',
            'action' => 'distributed',
            'status' => $distribution->status,
            'status_label' => $statusLabel,
            'distribution_type' => $typeLabel,
            'delivered_count' => (string) $distribution->delivered_count,
            'failed_count' => (string) $distribution->failed_count,
            'total_items' => (string) $distribution->total_count,
            'issued_by' => $this->certificateDisplayName($actor),
        ]);
        $targets = array_values(array_unique(array_filter([
            $actor->id,
            $batch->created_by,
        ])));

        return $this->notifyCertificateDistributed($batch->tenant_id, $variables, $targets);
    }
}
