<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventCommunication;
use App\Models\EventEntryPass;
use App\Models\EventParticipant;
use App\Models\EventRegistrationForm;
use App\Models\EventRegistrationImportBatch;
use App\Models\Student;
use App\Models\StudentAcademicHistory;
use App\Models\StudentGuardian;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Library\SpreadsheetService;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class EventRegistrationService
{
    public const IMPORT_COLUMNS = [
        'name',
        'participant_type',
        'email',
        'phone',
        'student_code',
        'class_name',
        'section_name',
        'age_group',
        'team_name',
        'event_category',
        'tshirt_size',
        'food_preference',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_relation',
        'payment_status',
        'payment_amount',
        'payment_reference',
        'seat_number',
        'pass_type',
        'notes',
    ];

    public function __construct(
        protected NotificationDispatchService $dispatcher,
        protected EventEntryPassService $passes,
        protected SpreadsheetService $sheets
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    public function generateRegistrationNumber(string $tenantId): string
    {
        $prefix = 'REG-'.now()->format('Ymd').'-';

        $numbers = EventParticipant::where('tenant_id', $tenantId)
            ->where('registration_number', 'like', $prefix.'%')
            ->pluck('registration_number');

        $max = 0;
        foreach ($numbers as $number) {
            $seq = (int) substr((string) $number, strlen($prefix));
            if ($seq > $max) {
                $max = $seq;
            }
        }

        $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        while (EventParticipant::where('tenant_id', $tenantId)->where('registration_number', $candidate)->exists()) {
            $max++;
            $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    // ===== Registration Form =====

    public function defaultForm(Event $event, ?User $actor = null): EventRegistrationForm
    {
        $form = EventRegistrationForm::where('event_id', $event->id)->first();
        if ($form) {
            return $form;
        }

        return EventRegistrationForm::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'public_token' => $this->generatePublicToken(),
            'status' => EventRegistrationForm::STATUS_DRAFT,
            'capacity_limit' => $event->max_capacity,
            'fee_amount' => 0,
            'currency' => 'BDT',
            'allow_waiting_list' => true,
            'waiting_confirm_deadline_hours' => 24,
            'require_consent' => true,
            'consent_text' => 'I agree to participate in this event and accept the event rules and cancellation policy.',
            'instructions' => 'Please bring this confirmation / entry pass and arrive at least 15 minutes before the event starts.',
            'cancellation_policy' => 'Registration may be cancelled before the registration deadline by contacting the event coordinator.',
            'custom_fields' => [],
            'created_by' => $actor?->id,
        ]);
    }

    public function generatePublicToken(): string
    {
        do {
            $token = Str::random(48);
        } while (EventRegistrationForm::where('public_token', $token)->exists());

        return $token;
    }

    public function isFormAccepting(EventRegistrationForm $form, ?Carbon $now = null): bool
    {
        $now = $now ?? now();
        if ($form->status !== EventRegistrationForm::STATUS_OPEN) {
            return false;
        }
        if ($form->opens_at && $now->lt($form->opens_at)) {
            return false;
        }
        if ($form->closes_at && $now->gt($form->closes_at)) {
            return false;
        }

        return true;
    }

    public function saveForm(Event $event, array $data, User $actor): EventRegistrationForm
    {
        $form = $this->defaultForm($event, $actor);
        $updates = [];

        foreach ([
            'status', 'opens_at', 'closes_at', 'capacity_limit', 'fee_amount', 'currency',
            'allow_waiting_list', 'waiting_confirm_deadline_hours', 'require_consent',
            'consent_text', 'instructions', 'cancellation_policy',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }

        if (array_key_exists('custom_fields', $data)) {
            $updates['custom_fields'] = $this->normalizeCustomFields($data['custom_fields'] ?? []);
        }

        if (array_key_exists('opens_at', $updates) && array_key_exists('closes_at', $updates)
            && $updates['opens_at'] && $updates['closes_at']
            && Carbon::parse($updates['closes_at'])->lte(Carbon::parse($updates['opens_at']))) {
            $this->fail('closes_at', 'Form deadline must be after the opening time.');
        }

        if (array_key_exists('waiting_confirm_deadline_hours', $updates) && (int) $updates['waiting_confirm_deadline_hours'] < 1) {
            $this->fail('waiting_confirm_deadline_hours', 'Waiting list confirm deadline must be at least 1 hour.');
        }

        $form->update($updates);
        $form->refresh();

        return $form;
    }

    private function normalizeCustomFields(array $fields): array
    {
        $normalized = [];
        foreach (array_values($fields) as $index => $field) {
            if (! is_array($field)) {
                continue;
            }
            $label = trim((string) ($field['label'] ?? $field['name'] ?? ''));
            if ($label === '') {
                continue;
            }
            $key = trim((string) ($field['key'] ?? ''));
            if ($key === '') {
                $key = Str::slug($label, '_');
            }
            if ($key === '') {
                $key = 'field_'.($index + 1);
            }
            $type = in_array(($field['type'] ?? 'text'), ['text', 'textarea', 'select', 'number', 'date', 'checkbox', 'email', 'phone'], true)
                ? $field['type']
                : 'text';
            $options = [];
            if ($type === 'select' && is_array($field['options'] ?? null)) {
                $options = array_values(array_map(fn ($o) => (string) $o, $field['options']));
            }
            $normalized[] = [
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'required' => (bool) ($field['required'] ?? false),
                'options' => $options,
                'placeholder' => $field['placeholder'] ?? null,
            ];
        }

        return $normalized;
    }

    public function formPayload(EventRegistrationForm $form, bool $includeShare = true): array
    {
        $form->loadMissing('event.tenant');
        $event = $form->event;
        $counts = $this->participantCounts($event);

        $payload = [
            'id' => $form->id,
            'event_id' => $form->event_id,
            'status' => $form->status,
            'opens_at' => $form->opens_at?->toIso8601String(),
            'closes_at' => $form->closes_at?->toIso8601String(),
            'capacity_limit' => $form->capacity_limit,
            'fee_amount' => (float) $form->fee_amount,
            'currency' => $form->currency,
            'allow_waiting_list' => $form->allow_waiting_list,
            'waiting_confirm_deadline_hours' => $form->waiting_confirm_deadline_hours,
            'require_consent' => $form->require_consent,
            'consent_text' => $form->consent_text,
            'instructions' => $form->instructions,
            'cancellation_policy' => $form->cancellation_policy,
            'custom_fields' => $form->custom_fields ?? [],
            'public_token' => $form->public_token,
            'is_accepting' => $this->isFormAccepting($form),
            'counts' => $counts,
            'participant_types' => collect(EventParticipant::TYPES)->map(fn ($label, $key) => [
                'value' => $key,
                'label' => $label,
            ])->values()->all(),
            'food_preferences' => EventParticipant::FOOD_PREFERENCES,
            'pass_types' => collect(EventEntryPass::TYPES)->map(fn ($label, $key) => [
                'value' => $key,
                'label' => $label,
            ])->values()->all(),
        ];

        if ($includeShare && $event) {
            $payload['share'] = $this->sharePayload($event, $form);
        }

        return $payload;
    }

    public function sharePayload(Event $event, ?EventRegistrationForm $form = null): array
    {
        $form = $form ?? $this->defaultForm($event);
        $event->loadMissing('tenant');
        $tenant = $event->tenant;
        $identifier = $tenant?->slug ?: $tenant?->id ?: $event->tenant_id;
        $base = rtrim((string) config('app.url', ''), '/');
        if ($base === '') {
            $base = rtrim(url('/'), '/');
        }
        $link = $base.'/api/public/events/'.$identifier.'/form/'.$form->public_token;

        return [
            'event_id' => $event->id,
            'form_status' => $form->status,
            'is_accepting' => $this->isFormAccepting($form),
            'public_token' => $form->public_token,
            'registration_link' => $link,
            'qr_code' => $link,
            'embed_code' => '<iframe src="'.$link.'" width="100%" height="900" frameborder="0" allowfullscreen></iframe>',
            'deadline' => $form->closes_at?->toIso8601String(),
            'opens_at' => $form->opens_at?->toIso8601String(),
        ];
    }

    public function publicFormPayload(Tenant $tenant, string $token): array
    {
        $form = EventRegistrationForm::where('tenant_id', $tenant->id)
            ->where('public_token', $token)
            ->first();

        if (! $form) {
            $this->fail('token', 'Registration form not found.');
        }

        $form->loadMissing('event');
        $event = $form->event;
        $counts = $this->participantCounts($event);
        $capacity = $form->capacity_limit ?? $event->max_capacity;

        return [
            'event' => [
                'id' => $event->id,
                'name_en' => $event->name_en,
                'name_bn' => $event->name_bn,
                'code' => $event->code,
                'event_type' => $event->event_type,
                'category' => $event->category,
                'description' => $event->description,
                'start_at' => $event->start_at?->toIso8601String(),
                'end_at' => $event->end_at?->toIso8601String(),
                'venue_type' => $event->venue_type,
                'venue_name' => $event->venue_name,
                'venue_room' => $event->venue_room,
                'venue_address' => $event->venue_address,
                'cover_image' => $event->cover_image,
            ],
            'form' => [
                'public_token' => $form->public_token,
                'status' => $form->status,
                'is_accepting' => $this->isFormAccepting($form),
                'opens_at' => $form->opens_at?->toIso8601String(),
                'closes_at' => $form->closes_at?->toIso8601String(),
                'capacity_limit' => $capacity,
                'capacity_remaining' => $capacity !== null ? max(0, (int) $capacity - ($counts['confirmed'] + $counts['offered'])) : null,
                'is_full' => $capacity !== null && ($counts['confirmed'] + $counts['offered']) >= (int) $capacity,
                'allow_waiting_list' => $form->allow_waiting_list,
                'waiting_confirm_deadline_hours' => $form->waiting_confirm_deadline_hours,
                'fee_amount' => (float) $form->fee_amount,
                'currency' => $form->currency,
                'require_consent' => $form->require_consent,
                'consent_text' => $form->consent_text,
                'instructions' => $form->instructions,
                'cancellation_policy' => $form->cancellation_policy,
                'custom_fields' => $form->custom_fields ?? [],
                'participant_types' => collect(EventParticipant::TYPES)->map(fn ($label, $key) => [
                    'value' => $key,
                    'label' => $label,
                ])->values()->all(),
                'food_preferences' => EventParticipant::FOOD_PREFERENCES,
            ],
        ];
    }

    // ===== Public Registration =====

    public function publicRegister(Tenant $tenant, string $token, array $data): array
    {
        $form = EventRegistrationForm::where('tenant_id', $tenant->id)
            ->where('public_token', $token)
            ->first();

        if (! $form) {
            $this->fail('token', 'Registration form not found.');
        }

        if (! $this->isFormAccepting($form)) {
            if ($form->closes_at && now()->gt($form->closes_at)) {
                $this->fail('form', 'Registration deadline has passed.');
            }
            if ($form->opens_at && now()->lt($form->opens_at)) {
                $this->fail('form', 'Registration has not opened yet.');
            }
            $this->fail('form', 'Registration is not open at this time.');
        }

        $form->loadMissing('event');
        $event = $form->event;
        if (! $event) {
            $this->fail('event', 'Event not found for this registration form.');
        }

        $data['source'] = EventParticipant::SOURCE_PUBLIC;

        if ($form->require_consent && empty($data['consent_accepted'])) {
            $this->fail('consent_accepted', 'Consent is required to complete registration.');
        }

        return $this->storeParticipant($event, $form, $data, null, EventParticipant::SOURCE_PUBLIC, null, false);
    }

    public function publicStatus(Tenant $tenant, string $token, string $registrationNumber): array
    {
        $form = EventRegistrationForm::where('tenant_id', $tenant->id)
            ->where('public_token', $token)
            ->first();

        if (! $form) {
            $this->fail('token', 'Registration form not found.');
        }

        $participant = EventParticipant::where('event_id', $form->event_id)
            ->where('registration_number', $registrationNumber)
            ->first();

        if (! $participant) {
            $this->fail('registration_number', 'Registration not found.');
        }

        $participant->load(['event', 'form', 'entryPass']);

        return $this->confirmationPayload($participant);
    }

    public function publicConfirmWaiting(Tenant $tenant, string $token, string $registrationNumber): array
    {
        $form = EventRegistrationForm::where('tenant_id', $tenant->id)
            ->where('public_token', $token)
            ->first();

        if (! $form) {
            $this->fail('token', 'Registration form not found.');
        }

        $participant = EventParticipant::where('event_id', $form->event_id)
            ->where('registration_number', $registrationNumber)
            ->first();

        if (! $participant) {
            $this->fail('registration_number', 'Registration not found.');
        }

        return $this->confirmWaiting($participant, null, true);
    }

    // ===== Internal Registration =====

    public function prefillForUser(Event $event, User $user): array
    {
        $student = $this->resolveStudentByUserId($event->tenant_id, $user);

        if ($student) {
            $prefill = $this->prefillFromStudent($student);
        } else {
            $prefill = [
                'participant_type' => 'staff',
                'user_id' => $user->id,
                'name' => $user->name_en ?: $user->name_bn,
                'email' => $user->email,
                'phone' => $user->phone,
                'photo_url' => $user->profile_photo_url,
            ];
        }

        $existing = $this->findDuplicate($event, $prefill);

        return [
            'event_id' => $event->id,
            'prefill' => $prefill,
            'already_registered' => $existing !== null,
            'existing_registration' => $existing ? [
                'id' => $existing->id,
                'registration_number' => $existing->registration_number,
                'status' => $existing->status,
            ] : null,
        ];
    }

    public function oneClickRegister(Event $event, User $user, array $data = []): array
    {
        $form = $this->defaultForm($event, $user);
        $prefill = $this->prefillForUser($event, $user);
        $payload = array_merge($prefill['prefill'], array_filter($data, fn ($v) => $v !== null && $v !== ''));
        $payload['user_id'] = $user->id;

        return $this->storeParticipant(
            $event,
            $form,
            $payload,
            $user,
            EventParticipant::SOURCE_ONE_CLICK,
            $user,
            true
        );
    }

    public function manualRegister(Event $event, User $actor, array $data): array
    {
        $form = $this->defaultForm($event, $actor);

        return $this->storeParticipant(
            $event,
            $form,
            $data,
            $actor,
            EventParticipant::SOURCE_ADMIN_MANUAL,
            $actor,
            true
        );
    }

    public function classBulkRegister(Event $event, User $actor, array $data): array
    {
        if (empty($data['school_class_id'])) {
            $this->fail('school_class_id', 'Class is required for class-wise bulk registration.');
        }

        $form = $this->defaultForm($event, $actor);

        $query = StudentAcademicHistory::where('tenant_id', $event->tenant_id)
            ->where('school_class_id', $data['school_class_id'])
            ->where('is_current', true)
            ->with(['student', 'schoolClass', 'schoolSection']);

        if (! empty($data['school_section_id'])) {
            $query->where('school_section_id', $data['school_section_id']);
        }

        $histories = $query->get();

        $summary = [
            'event_id' => $event->id,
            'school_class_id' => $data['school_class_id'],
            'school_section_id' => $data['school_section_id'] ?? null,
            'total_students' => $histories->count(),
            'registered' => 0,
            'confirmed' => 0,
            'waiting' => 0,
            'skipped' => 0,
            'errors' => [],
            'registrations' => [],
        ];

        $overrides = [];
        foreach ([
            'age_group', 'team_name', 'event_category', 'tshirt_size', 'food_preference',
            'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relation',
        ] as $field) {
            if (! empty($data[$field])) {
                $overrides[$field] = $data[$field];
            }
        }

        foreach ($histories as $history) {
            $student = $history->student;
            if (! $student) {
                continue;
            }

            $payload = array_merge($this->prefillFromStudent($student), $overrides);
            $payload['consent_accepted'] = true;

            try {
                $result = $this->storeParticipant(
                    $event,
                    $form,
                    $payload,
                    $actor,
                    EventParticipant::SOURCE_CLASS_BULK,
                    $actor,
                    true
                );

                $summary['registered']++;
                $status = $result['registration']['status'];
                if ($status === EventParticipant::STATUS_WAITING) {
                    $summary['waiting']++;
                } else {
                    $summary['confirmed']++;
                }
                $summary['registrations'][] = [
                    'id' => $result['registration']['id'],
                    'registration_number' => $result['registration']['registration_number'],
                    'name' => $result['registration']['name'],
                    'status' => $status,
                ];
            } catch (ValidationException $e) {
                $summary['skipped']++;
                $summary['errors'][] = [
                    'student_id' => $student->id,
                    'student_code' => $student->student_id,
                    'name' => $student->name_en,
                    'message' => $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                $summary['skipped']++;
                $summary['errors'][] = [
                    'student_id' => $student->id,
                    'student_code' => $student->student_id,
                    'name' => $student->name_en,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return $summary;
    }

    public function importParticipants(Event $event, User $actor, UploadedFile $file): array
    {
        try {
            $parsed = $this->sheets->read($file);
        } catch (InvalidArgumentException $e) {
            $this->fail('file', $e->getMessage());
        }

        $headers = $parsed['headers'] ?? [];
        $looksValid = false;
        foreach (['name', 'full_name', 'student_code', 'email', 'phone'] as $requiredLike) {
            if (in_array($requiredLike, $headers, true)) {
                $looksValid = true;
                break;
            }
        }
        if (! $looksValid) {
            $this->fail('file', 'Import file must contain at least name, student_code, email or phone column. Please use the provided template.');
        }

        $form = $this->defaultForm($event, $actor);
        $rows = $parsed['rows'] ?? [];

        $batch = EventRegistrationImportBatch::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'filename' => $file->getClientOriginalName(),
            'total_rows' => count($rows),
            'imported' => 0,
            'waiting' => 0,
            'failed' => 0,
            'errors' => [],
            'created_by' => $actor->id,
        ]);

        $errors = [];
        $imported = 0;
        $waiting = 0;
        $failed = 0;

        foreach ($rows as $row) {
            $rowNo = $row['row'] ?? null;
            $rowData = $this->normalizeImportRow($row['data'] ?? []);

            try {
                $payload = $this->importRowPayload($rowData);
                $payload['consent_accepted'] = true;

                $result = $this->storeParticipant(
                    $event,
                    $form,
                    $payload,
                    $actor,
                    EventParticipant::SOURCE_IMPORT,
                    $actor,
                    true
                );

                $imported++;
                if ($result['registration']['status'] === EventParticipant::STATUS_WAITING) {
                    $waiting++;
                }
            } catch (ValidationException $e) {
                $failed++;
                $errors[] = [
                    'row' => $rowNo,
                    'name' => $rowData['name'] ?? null,
                    'errors' => $e->errors(),
                    'message' => $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = [
                    'row' => $rowNo,
                    'name' => $rowData['name'] ?? null,
                    'errors' => ['row' => [$e->getMessage()]],
                    'message' => $e->getMessage(),
                ];
            }
        }

        $batch->update([
            'imported' => $imported,
            'waiting' => $waiting,
            'failed' => $failed,
            'errors' => $errors,
        ]);
        $batch->refresh();

        return [
            'batch' => [
                'id' => $batch->id,
                'filename' => $batch->filename,
                'total_rows' => $batch->total_rows,
                'imported' => $batch->imported,
                'waiting' => $batch->waiting,
                'failed' => $batch->failed,
                'errors' => $batch->errors ?? [],
                'created_at' => $batch->created_at?->toIso8601String(),
            ],
        ];
    }

    private function normalizeImportRow(array $row): array
    {
        $normalized = [];
        foreach ($row as $key => $value) {
            $cleanKey = strtolower(trim((string) $key));
            $cleanKey = preg_replace('/[^a-z0-9]+/', '_', $cleanKey);
            $cleanKey = trim((string) $cleanKey, '_');
            if ($cleanKey === '') {
                continue;
            }
            if (is_string($value)) {
                $value = trim($value);
            }
            if ($value === '' || $value === null) {
                continue;
            }
            $normalized[$cleanKey] = $value;
        }

        return $normalized;
    }

    private function importRowPayload(array $row): array
    {
        $type = strtolower((string) ($row['participant_type'] ?? 'external_guest'));
        $type = str_replace([' ', '-'], '_', $type);
        $typeAliases = [
            'guest' => 'external_guest',
            'external' => 'external_guest',
            'teacher' => 'staff',
            'employee' => 'staff',
            'volunteer' => 'staff',
        ];
        if (isset($typeAliases[$type])) {
            $type = $typeAliases[$type];
        }
        if (! array_key_exists($type, EventParticipant::TYPES)) {
            $this->fail('participant_type', 'Invalid participant type: '.$type);
        }

        $food = isset($row['food_preference']) ? strtolower(str_replace([' ', '-'], '_', (string) $row['food_preference'])) : null;
        if ($food !== null && ! in_array($food, EventParticipant::FOOD_PREFERENCES, true)) {
            $food = null;
        }

        $paymentStatus = isset($row['payment_status']) ? strtolower((string) $row['payment_status']) : null;
        if ($paymentStatus !== null && $paymentStatus !== '' && ! in_array($paymentStatus, EventParticipant::PAYMENT_STATUSES, true)) {
            $this->fail('payment_status', 'Invalid payment status: '.$paymentStatus);
        }

        $payload = [
            'participant_type' => $type,
            'name' => $row['name'] ?? $row['full_name'] ?? null,
            'email' => $row['email'] ?? null,
            'phone' => $row['phone'] ?? $row['mobile'] ?? null,
            'student_code' => $row['student_code'] ?? null,
            'class_name' => $row['class_name'] ?? $row['class'] ?? null,
            'section_name' => $row['section_name'] ?? $row['section'] ?? null,
            'age_group' => $row['age_group'] ?? null,
            'team_name' => $row['team_name'] ?? null,
            'event_category' => $row['event_category'] ?? null,
            'tshirt_size' => $row['tshirt_size'] ?? null,
            'food_preference' => $food,
            'emergency_contact_name' => $row['emergency_contact_name'] ?? null,
            'emergency_contact_phone' => $row['emergency_contact_phone'] ?? null,
            'emergency_contact_relation' => $row['emergency_contact_relation'] ?? null,
            'payment_status' => $paymentStatus ?: null,
            'payment_amount' => isset($row['payment_amount']) && is_numeric($row['payment_amount']) ? $row['payment_amount'] : null,
            'payment_reference' => $row['payment_reference'] ?? null,
            'seat_number' => $row['seat_number'] ?? null,
            'pass_type' => $row['pass_type'] ?? null,
            'notes' => $row['notes'] ?? null,
        ];

        if ($payload['pass_type'] !== null && $payload['pass_type'] !== ''
            && ! array_key_exists($payload['pass_type'], EventEntryPass::TYPES)) {
            $this->fail('pass_type', 'Invalid pass type: '.$payload['pass_type']);
        }

        return array_filter($payload, fn ($v) => $v !== null && $v !== '');
    }

    // ===== Core Registration Flow =====

    private function storeParticipant(
        Event $event,
        EventRegistrationForm $form,
        array $data,
        ?User $actor,
        string $source,
        ?User $registeredBy,
        bool $internal
    ): array {
        $data = $this->resolvePrefillData($event, $data);

        if (! isset($data['name']) || trim((string) $data['name']) === '') {
            $this->fail('name', 'Participant name is required.');
        }
        if (! empty($data['email']) && ! filter_var((string) $data['email'], FILTER_VALIDATE_EMAIL)) {
            $this->fail('email', 'Email address is not valid.');
        }

        $type = $data['participant_type'] ?? 'external_guest';
        if (! array_key_exists($type, EventParticipant::TYPES)) {
            $this->fail('participant_type', 'Invalid participant type.');
        }

        $consentAccepted = array_key_exists('consent_accepted', $data)
            ? (bool) $data['consent_accepted']
            : ($source !== EventParticipant::SOURCE_PUBLIC);

        if ($source === EventParticipant::SOURCE_PUBLIC && $form->require_consent && ! $consentAccepted) {
            $this->fail('consent_accepted', 'Consent is required to complete registration.');
        }

        $duplicate = $this->findDuplicate($event, $data);
        if ($duplicate) {
            $this->fail(
                'participant',
                'A registration already exists for this participant ('.$duplicate->registration_number.', '.$duplicate->status.').'
            );
        }

        $fee = (float) ($form->fee_amount ?? 0);
        $paymentStatus = $data['payment_status'] ?? null;
        if (! $paymentStatus || ! in_array($paymentStatus, EventParticipant::PAYMENT_STATUSES, true)) {
            $paymentStatus = $fee > 0 ? EventParticipant::PAYMENT_UNPAID : EventParticipant::PAYMENT_NOT_REQUIRED;
        }
        $paymentAmount = isset($data['payment_amount']) && is_numeric($data['payment_amount'])
            ? (float) $data['payment_amount']
            : $fee;
        if ($source === EventParticipant::SOURCE_PUBLIC) {
            $paymentStatus = $fee > 0 ? EventParticipant::PAYMENT_UNPAID : EventParticipant::PAYMENT_NOT_REQUIRED;
            $paymentAmount = $fee;
        }
        if ($paymentStatus === EventParticipant::PAYMENT_NOT_REQUIRED && $fee > 0 && ! $internal) {
            $paymentStatus = EventParticipant::PAYMENT_UNPAID;
        }

        $passType = $data['pass_type'] ?? null;
        if ($passType !== null && $passType !== '' && ! array_key_exists($passType, EventEntryPass::TYPES)) {
            $passType = null;
        }

        $participant = DB::transaction(function () use (
            $event, $form, $data, $actor, $source, $registeredBy, $type,
            $consentAccepted, $paymentStatus, $paymentAmount, $passType
        ) {
            $capacity = $form->capacity_limit ?? $event->max_capacity;
            $occupied = EventParticipant::where('event_id', $event->id)
                ->whereIn('status', [EventParticipant::STATUS_CONFIRMED, EventParticipant::STATUS_OFFERED])
                ->count();

            $isFull = $capacity !== null && $occupied >= (int) $capacity;
            if ($isFull && ! $form->allow_waiting_list) {
                $this->fail('event', 'Event capacity is full and waiting list is not enabled.');
            }

            $status = $isFull ? EventParticipant::STATUS_WAITING : EventParticipant::STATUS_CONFIRMED;

            $waitingPosition = null;
            if ($status === EventParticipant::STATUS_WAITING) {
                $waitingPosition = (int) EventParticipant::where('event_id', $event->id)
                    ->whereIn('status', [EventParticipant::STATUS_WAITING, EventParticipant::STATUS_OFFERED])
                    ->max('waiting_list_position') + 1;
            }

            $paidAt = null;
            if ($paymentStatus === EventParticipant::PAYMENT_PAID) {
                $paidAt = ! empty($data['paid_at']) ? Carbon::parse($data['paid_at']) : now();
            }

            $participant = EventParticipant::create([
                'tenant_id' => $event->tenant_id,
                'event_id' => $event->id,
                'form_id' => $form->id,
                'registration_number' => $this->generateRegistrationNumber($event->tenant_id),
                'participant_type' => $type,
                'user_id' => $data['user_id'] ?? null,
                'student_id' => $data['student_id'] ?? null,
                'student_code' => $data['student_code'] ?? null,
                'name' => $data['name'],
                'phone' => $data['phone'] ?? null,
                'email' => isset($data['email']) ? strtolower(trim((string) $data['email'])) : null,
                'photo_url' => $data['photo_url'] ?? null,
                'school_class_id' => $data['school_class_id'] ?? null,
                'school_section_id' => $data['school_section_id'] ?? null,
                'class_name' => $data['class_name'] ?? null,
                'section_name' => $data['section_name'] ?? null,
                'age_group' => $data['age_group'] ?? null,
                'team_name' => $data['team_name'] ?? null,
                'event_category' => $data['event_category'] ?? null,
                'tshirt_size' => $data['tshirt_size'] ?? null,
                'food_preference' => $data['food_preference'] ?? null,
                'emergency_contact_name' => $data['emergency_contact_name'] ?? null,
                'emergency_contact_phone' => $data['emergency_contact_phone'] ?? null,
                'emergency_contact_relation' => $data['emergency_contact_relation'] ?? null,
                'custom_field_values' => $data['custom_field_values'] ?? null,
                'consent_accepted' => $consentAccepted,
                'consent_accepted_at' => $consentAccepted ? now() : null,
                'source' => $source,
                'registered_by' => $registeredBy?->id ?? $actor?->id,
                'status' => $status,
                'waiting_list_position' => $waitingPosition,
                'registered_at' => now(),
                'payment_status' => $paymentStatus,
                'payment_amount' => $paymentAmount,
                'payment_reference' => $data['payment_reference'] ?? null,
                'paid_at' => $paidAt,
                'attendance_status' => EventParticipant::ATTENDANCE_NOT_ATTENDED,
                'seat_number' => $data['seat_number'] ?? null,
                'pass_type' => $passType ?: null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor?->id,
            ]);

            if ($status === EventParticipant::STATUS_CONFIRMED) {
                $this->passes->ensurePassForParticipant($participant, $actor);
            }

            return $participant;
        });

        $participant = EventParticipant::with(['event', 'form', 'entryPass'])->find($participant->id);

        if ($participant->status === EventParticipant::STATUS_CONFIRMED) {
            $this->notifyConfirmation($participant);
        } elseif ($participant->status === EventParticipant::STATUS_WAITING) {
            $this->notifyWaitlisted($participant);
        }

        $participant = EventParticipant::with(['event', 'form', 'entryPass'])->find($participant->id);

        return $this->confirmationPayload($participant);
    }

    private function resolvePrefillData(Event $event, array $data): array
    {
        $type = $data['participant_type'] ?? null;
        $needsStudent = $type === 'student'
            || ! empty($data['student_code'])
            || ! empty($data['student_id']);

        if ($needsStudent) {
            $student = $this->resolveStudent($event->tenant_id, $data);
            if ($student) {
                $prefill = $this->prefillFromStudent($student);
                foreach ($prefill as $key => $value) {
                    if ($value !== null && $value !== '' && (! isset($data[$key]) || $data[$key] === '' || $data[$key] === null)) {
                        $data[$key] = $value;
                    }
                }
                if (empty($data['participant_type'])) {
                    $data['participant_type'] = 'student';
                }
                if (empty($data['user_id']) && ! empty($prefill['user_id'])) {
                    $data['user_id'] = $prefill['user_id'];
                }
            }
        }

        if ($type === 'staff' && empty($data['user_id']) && ! empty($data['email'])) {
            $user = User::where('tenant_id', $event->tenant_id)
                ->where('email', $data['email'])
                ->first();
            if ($user) {
                $data['user_id'] = $user->id;
            }
        }

        return $data;
    }

    private function findDuplicate(Event $event, array $data): ?EventParticipant
    {
        $email = isset($data['email']) ? strtolower(trim((string) $data['email'])) : '';
        $phone = isset($data['phone']) ? trim((string) $data['phone']) : '';
        $studentId = $data['student_id'] ?? null;
        $userId = $data['user_id'] ?? null;

        if ($email === '' && $phone === '' && ! $studentId && ! $userId) {
            return null;
        }

        return EventParticipant::where('event_id', $event->id)
            ->whereIn('status', [
                EventParticipant::STATUS_CONFIRMED,
                EventParticipant::STATUS_WAITING,
                EventParticipant::STATUS_OFFERED,
            ])
            ->where(function ($q) use ($email, $phone, $studentId, $userId) {
                if ($email !== '') {
                    $q->orWhere('email', $email);
                }
                if ($phone !== '') {
                    $q->orWhere('phone', $phone);
                }
                if ($studentId) {
                    $q->orWhere('student_id', $studentId);
                }
                if ($userId) {
                    $q->orWhere('user_id', $userId);
                }
            })
            ->first();
    }

    private function resolveStudent(string $tenantId, array $data): ?Student
    {
        $query = Student::where('tenant_id', $tenantId);

        if (! empty($data['student_id']) && Str::isUuid((string) $data['student_id'])) {
            return (clone $query)->where('id', $data['student_id'])->first();
        }
        if (! empty($data['student_code'])) {
            return (clone $query)->where('student_id', trim((string) $data['student_code']))->first();
        }

        return null;
    }

    private function resolveStudentByUserId(string $tenantId, User $user): ?Student
    {
        if (! $user->profile_id) {
            return null;
        }

        $student = Student::where('tenant_id', $tenantId)
            ->where('id', $user->profile_id)
            ->first();

        if ($student) {
            return $student;
        }

        if ($user->email) {
            return Student::where('tenant_id', $tenantId)
                ->where('email', $user->email)
                ->first();
        }

        return null;
    }

    private function prefillFromStudent(Student $student): array
    {
        $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $academic = $student->currentAcademic;
        $guardian = StudentGuardian::where('student_id', $student->id)
            ->orderByDesc('is_primary')
            ->first();
        $userId = User::where('tenant_id', $student->tenant_id)
            ->where('profile_id', $student->id)
            ->value('id');

        return [
            'participant_type' => 'student',
            'user_id' => $userId,
            'student_id' => $student->id,
            'student_code' => $student->student_id,
            'name' => $student->name_en ?: $student->name_bn,
            'phone' => $student->mobile ?: $guardian?->mobile,
            'email' => $student->email ?: $guardian?->email,
            'photo_url' => $student->photo_url,
            'school_class_id' => $academic?->school_class_id,
            'school_section_id' => $academic?->school_section_id,
            'class_name' => $academic?->schoolClass?->class_name,
            'section_name' => $academic?->schoolSection?->section_name,
            'emergency_contact_name' => $guardian?->name_en,
            'emergency_contact_phone' => $guardian?->mobile,
            'emergency_contact_relation' => $guardian?->guardian_type,
        ];
    }

    // ===== Confirmation / Payloads =====

    public function confirmationPayload(EventParticipant $participant): array
    {
        $participant->loadMissing(['event', 'form', 'entryPass']);

        $event = $participant->event;
        $form = $participant->form;
        $pass = $participant->entryPass;
        $passPayload = $pass ? $this->passes->payload($pass, false) : null;

        $message = match ($participant->status) {
            EventParticipant::STATUS_CONFIRMED => 'Registration confirmed.',
            EventParticipant::STATUS_WAITING => 'Event is full. Participant added to the waiting list.',
            EventParticipant::STATUS_OFFERED => 'Waiting list seat offered. Please confirm before the deadline.',
            EventParticipant::STATUS_CANCELLED => 'Registration cancelled.',
            default => 'Registration recorded.',
        };

        return [
            'registration' => $this->registrationPayload($participant),
            'event' => $event ? [
                'id' => $event->id,
                'name_en' => $event->name_en,
                'name_bn' => $event->name_bn,
                'code' => $event->code,
                'start_at' => $event->start_at?->toIso8601String(),
                'end_at' => $event->end_at?->toIso8601String(),
                'venue_name' => $event->venue_name,
                'venue_room' => $event->venue_room,
                'venue_address' => $event->venue_address,
                'cover_image' => $event->cover_image,
            ] : null,
            'entry_pass' => $passPayload,
            'instructions' => $form?->instructions,
            'cancellation_policy' => $form?->cancellation_policy,
            'payment' => [
                'required' => $form ? ((float) $form->fee_amount > 0) : false,
                'fee_amount' => $form ? (float) $form->fee_amount : 0,
                'currency' => $form?->currency ?? 'BDT',
                'status' => $participant->payment_status,
                'amount' => (float) $participant->payment_amount,
                'reference' => $participant->payment_reference,
            ],
            'message' => $message,
        ];
    }

    public function registrationPayload(EventParticipant $participant): array
    {
        $type = $participant->participant_type;

        return [
            'id' => $participant->id,
            'registration_number' => $participant->registration_number,
            'event_id' => $participant->event_id,
            'status' => $participant->status,
            'source' => $participant->source,
            'participant_type' => $type,
            'participant_type_label' => EventParticipant::TYPES[$type] ?? $type,
            'name' => $participant->name,
            'email' => $participant->email,
            'phone' => $participant->phone,
            'photo_url' => $participant->photo_url,
            'student_code' => $participant->student_code,
            'class_name' => $participant->class_name,
            'section_name' => $participant->section_name,
            'age_group' => $participant->age_group,
            'team_name' => $participant->team_name,
            'event_category' => $participant->event_category,
            'tshirt_size' => $participant->tshirt_size,
            'food_preference' => $participant->food_preference,
            'emergency_contact_name' => $participant->emergency_contact_name,
            'emergency_contact_phone' => $participant->emergency_contact_phone,
            'emergency_contact_relation' => $participant->emergency_contact_relation,
            'custom_field_values' => $participant->custom_field_values ?? [],
            'consent_accepted' => $participant->consent_accepted,
            'waiting_list_position' => $participant->waiting_list_position,
            'waiting_notified_at' => $participant->waiting_notified_at?->toIso8601String(),
            'waiting_confirm_deadline' => $participant->waiting_confirm_deadline?->toIso8601String(),
            'offered_at' => $participant->offered_at?->toIso8601String(),
            'promoted_at' => $participant->promoted_at?->toIso8601String(),
            'registered_at' => $participant->registered_at?->toIso8601String(),
            'cancel_reason' => $participant->cancel_reason,
            'cancelled_at' => $participant->cancelled_at?->toIso8601String(),
            'payment_status' => $participant->payment_status,
            'payment_amount' => (float) $participant->payment_amount,
            'payment_reference' => $participant->payment_reference,
            'paid_at' => $participant->paid_at?->toIso8601String(),
            'attendance_status' => $participant->attendance_status,
            'checked_in_at' => $participant->checked_in_at?->toIso8601String(),
            'seat_number' => $participant->seat_number,
            'pass_type' => $participant->pass_type,
            'confirmation_email_sent_at' => $participant->confirmation_email_sent_at?->toIso8601String(),
            'confirmation_sms_sent_at' => $participant->confirmation_sms_sent_at?->toIso8601String(),
            'confirmation_push_sent_at' => $participant->confirmation_push_sent_at?->toIso8601String(),
            'notes' => $participant->notes,
        ];
    }

    public function participantPayload(EventParticipant $participant): array
    {
        $participant->loadMissing('entryPass');

        return $this->registrationPayload($participant) + [
            'entry_pass' => $participant->entryPass ? $this->passes->payload($participant->entryPass, false) : null,
        ];
    }

    // ===== Participant Management =====

    private function filteredParticipantsQuery(Event $event, array $filters = [])
    {
        $query = EventParticipant::where('event_id', $event->id)->with('entryPass');

        foreach ([
            'participant_type', 'status', 'event_category', 'age_group', 'team_name',
            'payment_status', 'attendance_status', 'source', 'class_name', 'section_name',
        ] as $field) {
            if (! empty($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        if (! empty($filters['date_from'])) {
            $query->where('registered_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }
        if (! empty($filters['date_to'])) {
            $query->where('registered_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('registration_number', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhere('student_code', 'like', '%'.$search.'%')
                    ->orWhere('team_name', 'like', '%'.$search.'%')
                    ->orWhere('class_name', 'like', '%'.$search.'%');
            });
        }

        return $query;
    }

    public function listParticipants(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $paginator = $this->filteredParticipantsQuery($event, $filters)
            ->orderByDesc('registered_at')
            ->orderByDesc('created_at')
            ->paginate($perPage);

        $paginator->getCollection()->transform(fn (EventParticipant $p) => $this->participantPayload($p));

        return $paginator;
    }

    public function exportParticipantsData(Event $event, array $filters = []): array
    {
        $headers = [
            'Registration Number', 'Name', 'Participant Type', 'Email', 'Phone', 'Student Code',
            'Class', 'Section', 'Age Group', 'Team', 'Event Category', 'T-Shirt Size',
            'Food Preference', 'Emergency Contact', 'Emergency Phone', 'Status', 'Waiting Position',
            'Payment Status', 'Payment Amount', 'Payment Reference', 'Attendance Status',
            'Checked In At', 'Pass Number', 'Pass Type', 'Seat Number', 'Source', 'Registered At',
        ];

        $participants = $this->filteredParticipantsQuery($event, $filters)
            ->orderBy('registered_at')
            ->get();

        $rows = $participants->map(function (EventParticipant $p) {
            return [
                $p->registration_number,
                $p->name,
                EventParticipant::TYPES[$p->participant_type] ?? $p->participant_type,
                $p->email,
                $p->phone,
                $p->student_code,
                $p->class_name,
                $p->section_name,
                $p->age_group,
                $p->team_name,
                $p->event_category,
                $p->tshirt_size,
                $p->food_preference,
                $p->emergency_contact_name,
                $p->emergency_contact_phone,
                $p->status,
                $p->waiting_list_position,
                $p->payment_status,
                (float) $p->payment_amount,
                $p->payment_reference,
                $p->attendance_status,
                $p->checked_in_at?->format('Y-m-d H:i'),
                $p->entryPass?->pass_number,
                $p->entryPass?->pass_type,
                $p->seat_number ?? $p->entryPass?->seat_number,
                $p->source,
                $p->registered_at?->format('Y-m-d H:i'),
            ];
        })->all();

        return [
            'headers' => $headers,
            'rows' => $rows,
            'total' => count($rows),
        ];
    }

    public function participantsPrintData(Event $event, array $filters = []): array
    {
        $data = $this->exportParticipantsData($event, $filters);
        $head = '';
        foreach ($data['headers'] as $header) {
            $head .= '<th>'.e($header).'</th>';
        }
        $body = '';
        foreach ($data['rows'] as $row) {
            $body .= '<tr>';
            foreach ($row as $value) {
                $body .= '<td>'.e((string) ($value ?? '-')).'</td>';
            }
            $body .= '</tr>';
        }

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Event Participants - '.e($event->name_en).'</title>'
            .'<style>body{font-family:Arial,sans-serif;font-size:11px;color:#111827;}table{width:100%;border-collapse:collapse;}th,td{border:1px solid #cbd5e1;padding:5px;text-align:left;}th{background:#f1f5f9;}</style>'
            .'</head><body><h1>'.e($event->name_en).' - Participant List</h1>'
            .'<p>Event Code: '.e($event->code).' | Total: '.$data['total'].' | Generated: '.e(now()->format('d M Y, h:i A')).'</p>'
            .'<table><thead><tr>'.$head.'</tr></thead><tbody>'.$body.'</tbody></table></body></html>';

        return [
            'event' => ['id' => $event->id, 'name_en' => $event->name_en, 'code' => $event->code],
            'filters' => $filters,
            'total' => $data['total'],
            'headers' => $data['headers'],
            'rows' => $data['rows'],
            'generated_at' => now()->toIso8601String(),
            'print_html' => $html,
        ];
    }

    public function updateParticipant(EventParticipant $participant, array $data): EventParticipant
    {
        $updates = [];

        if (array_key_exists('participant_type', $data) && $data['participant_type'] !== null) {
            if (! array_key_exists($data['participant_type'], EventParticipant::TYPES)) {
                $this->fail('participant_type', 'Invalid participant type.');
            }
            $updates['participant_type'] = $data['participant_type'];
        }

        foreach ([
            'name', 'phone', 'email', 'photo_url', 'class_name', 'section_name', 'age_group',
            'team_name', 'event_category', 'tshirt_size', 'food_preference',
            'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relation',
            'seat_number', 'notes', 'payment_reference',
        ] as $field) {
            if (array_key_exists($field, $data)) {
                $updates[$field] = $data[$field];
            }
        }

        if (isset($updates['email']) && $updates['email'] !== null) {
            $updates['email'] = strtolower(trim((string) $updates['email'])) ?: null;
        }

        if (array_key_exists('custom_field_values', $data)) {
            $updates['custom_field_values'] = $data['custom_field_values'] ?? [];
        }

        if (array_key_exists('pass_type', $data)) {
            $passType = $data['pass_type'];
            if ($passType !== null && $passType !== '' && ! array_key_exists($passType, EventEntryPass::TYPES)) {
                $this->fail('pass_type', 'Invalid pass type.');
            }
            $updates['pass_type'] = $passType ?: null;
        }

        if (array_key_exists('payment_amount', $data) && $data['payment_amount'] !== null) {
            $updates['payment_amount'] = $data['payment_amount'];
        }

        if (array_key_exists('payment_status', $data) && $data['payment_status'] !== null) {
            if (! in_array($data['payment_status'], EventParticipant::PAYMENT_STATUSES, true)) {
                $this->fail('payment_status', 'Invalid payment status.');
            }
            $updates['payment_status'] = $data['payment_status'];
            if ($data['payment_status'] === EventParticipant::PAYMENT_PAID && ! $participant->paid_at) {
                $updates['paid_at'] = now();
            }
        }

        $participant->update($updates);
        $participant->refresh();

        $pass = EventEntryPass::where('participant_id', $participant->id)->first();
        if ($pass) {
            $type = $this->passes->resolvePassType($participant);
            $pass->update([
                'pass_type' => $type,
                'color' => EventEntryPass::COLORS[$type] ?? $pass->color,
                'access_levels' => EventEntryPass::ACCESS_LEVELS[$type] ?? $pass->access_levels,
                'seat_number' => $participant->seat_number ?? $pass->seat_number,
            ]);
        }

        return $participant->fresh(['entryPass', 'event', 'form']);
    }

    public function cancelParticipant(EventParticipant $participant, ?User $actor = null, ?string $reason = null): array
    {
        $participant->loadMissing(['event', 'form', 'entryPass']);

        if ($participant->status === EventParticipant::STATUS_CANCELLED) {
            $this->fail('participant', 'Registration is already cancelled.');
        }
        if ($participant->attendance_status === EventParticipant::ATTENDANCE_CHECKED_IN) {
            $this->fail('participant', 'Participant has already checked in and cannot be cancelled.');
        }

        $previousStatus = $participant->status;
        $event = $participant->event;

        DB::transaction(function () use ($participant, $actor, $reason) {
            $participant->update([
                'status' => EventParticipant::STATUS_CANCELLED,
                'cancel_reason' => $reason,
                'cancelled_at' => now(),
                'cancelled_by' => $actor?->id,
                'waiting_list_position' => null,
                'waiting_confirm_deadline' => null,
            ]);

            EventEntryPass::where('participant_id', $participant->id)
                ->where('status', EventEntryPass::STATUS_ACTIVE)
                ->update(['status' => EventEntryPass::STATUS_REVOKED]);
        });

        $participant = EventParticipant::with(['event', 'form', 'entryPass'])->find($participant->id);
        $this->notifyCancelled($participant, $reason ?: 'Registration cancelled by organizer.');

        $promoted = null;
        if (in_array($previousStatus, [EventParticipant::STATUS_CONFIRMED, EventParticipant::STATUS_OFFERED], true)) {
            $promoted = $this->offerNextWaiting($event, $participant->form);
        }
        $this->resequenceWaiting($event);

        return [
            'participant' => $this->participantPayload($participant),
            'promoted_participant' => $promoted ? $this->participantPayload($promoted) : null,
            'message' => 'Registration cancelled.',
        ];
    }

    // ===== Waiting List =====

    public function waitingList(Event $event): array
    {
        $form = $this->defaultForm($event);
        $participants = EventParticipant::where('event_id', $event->id)
            ->whereIn('status', [EventParticipant::STATUS_WAITING, EventParticipant::STATUS_OFFERED])
            ->orderByRaw('COALESCE(waiting_list_position, 999999)')
            ->orderBy('registered_at')
            ->get();

        $counts = $this->participantCounts($event);
        $capacity = $form->capacity_limit ?? $event->max_capacity;

        return [
            'event_id' => $event->id,
            'capacity_limit' => $capacity,
            'occupied' => $counts['confirmed'] + $counts['offered'],
            'available_slots' => $capacity !== null ? max(0, (int) $capacity - ($counts['confirmed'] + $counts['offered'])) : null,
            'waiting_count' => $participants->where('status', EventParticipant::STATUS_WAITING)->count(),
            'offered_count' => $participants->where('status', EventParticipant::STATUS_OFFERED)->count(),
            'allow_waiting_list' => $form->allow_waiting_list,
            'waiting_confirm_deadline_hours' => $form->waiting_confirm_deadline_hours,
            'waiting' => $participants->map(fn (EventParticipant $p) => $this->registrationPayload($p))->values()->all(),
        ];
    }

    public function offerNextWaiting(Event $event, ?EventRegistrationForm $form = null): ?EventParticipant
    {
        $form = $form ?? $event->registrationForm ?? $this->defaultForm($event);
        if (! $form->allow_waiting_list) {
            return null;
        }

        $capacity = $form->capacity_limit ?? $event->max_capacity;
        $occupied = EventParticipant::where('event_id', $event->id)
            ->whereIn('status', [EventParticipant::STATUS_CONFIRMED, EventParticipant::STATUS_OFFERED])
            ->count();

        if ($capacity !== null && $occupied >= (int) $capacity) {
            return null;
        }

        $next = EventParticipant::where('event_id', $event->id)
            ->where('status', EventParticipant::STATUS_WAITING)
            ->orderByRaw('COALESCE(waiting_list_position, 999999)')
            ->orderBy('registered_at')
            ->first();

        if (! $next) {
            return null;
        }

        $hours = max(1, (int) ($form->waiting_confirm_deadline_hours ?: 24));

        $next->update([
            'status' => EventParticipant::STATUS_OFFERED,
            'offered_at' => now(),
            'waiting_notified_at' => now(),
            'waiting_confirm_deadline' => now()->addHours($hours),
            'waiting_list_position' => null,
        ]);

        $this->resequenceWaiting($event);

        $next = EventParticipant::with(['event', 'form', 'entryPass'])->find($next->id);
        $this->notifyWaitlistOffered($next);

        return EventParticipant::with(['event', 'form', 'entryPass'])->find($next->id);
    }

    public function confirmWaiting(EventParticipant $participant, ?User $actor = null, bool $public = false): array
    {
        $participant->loadMissing(['event', 'form', 'entryPass']);

        if ($participant->status === EventParticipant::STATUS_CANCELLED) {
            $this->fail('participant', 'Registration is cancelled.');
        }
        if ($participant->status === EventParticipant::STATUS_CONFIRMED) {
            return $this->confirmationPayload($participant);
        }

        $form = $participant->form;
        $event = $participant->event;

        if ($participant->status === EventParticipant::STATUS_OFFERED
            && $participant->waiting_confirm_deadline
            && now()->gt($participant->waiting_confirm_deadline)) {
            $this->fail('participant', 'Waiting list confirmation deadline has passed.');
        }

        DB::transaction(function () use ($participant, $form, $event, $actor) {
            if ($participant->status === EventParticipant::STATUS_WAITING) {
                $capacity = $form?->capacity_limit ?? $event->max_capacity;
                $occupied = EventParticipant::where('event_id', $event->id)
                    ->whereIn('status', [EventParticipant::STATUS_CONFIRMED, EventParticipant::STATUS_OFFERED])
                    ->count();
                if ($capacity !== null && $occupied >= (int) $capacity) {
                    $this->fail('participant', 'Event capacity is full. Participant remains on the waiting list.');
                }
            }

            $participant->update([
                'status' => EventParticipant::STATUS_CONFIRMED,
                'promoted_at' => now(),
                'waiting_list_position' => null,
                'waiting_confirm_deadline' => null,
                'registered_at' => $participant->registered_at ?? now(),
            ]);

            $this->passes->ensurePassForParticipant($participant, $actor);
        });

        $this->resequenceWaiting($event);

        $participant = EventParticipant::with(['event', 'form', 'entryPass'])->find($participant->id);
        $this->notifyConfirmation($participant);
        $participant = EventParticipant::with(['event', 'form', 'entryPass'])->find($participant->id);

        return $this->confirmationPayload($participant);
    }

    public function processExpiredWaitlistOffers(?string $tenantId = null): array
    {
        $query = EventParticipant::where('status', EventParticipant::STATUS_OFFERED)
            ->whereNotNull('waiting_confirm_deadline')
            ->where('waiting_confirm_deadline', '<', now())
            ->with(['event', 'form']);

        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $expired = [];
        $promoted = [];

        foreach ($query->get() as $participant) {
            $event = $participant->event;
            if (! $event) {
                continue;
            }

            $participant->update([
                'status' => EventParticipant::STATUS_CANCELLED,
                'cancel_reason' => 'Waiting list offer expired without confirmation.',
                'cancelled_at' => now(),
                'waiting_confirm_deadline' => null,
                'waiting_list_position' => null,
            ]);

            $expired[] = [
                'participant_id' => $participant->id,
                'registration_number' => $participant->registration_number,
                'event_id' => $event->id,
            ];

            $participant = EventParticipant::with(['event', 'form', 'entryPass'])->find($participant->id);
            $this->notifyCancelled($participant, 'Waiting list offer expired without confirmation.');

            $next = $this->offerNextWaiting($event, $participant->form);
            if ($next) {
                $promoted[] = [
                    'participant_id' => $next->id,
                    'registration_number' => $next->registration_number,
                    'event_id' => $event->id,
                    'waiting_confirm_deadline' => $next->waiting_confirm_deadline?->toIso8601String(),
                ];
            }
        }

        return [
            'expired_count' => count($expired),
            'promoted_count' => count($promoted),
            'expired' => $expired,
            'promoted' => $promoted,
        ];
    }

    private function resequenceWaiting(Event $event): void
    {
        $waiting = EventParticipant::where('event_id', $event->id)
            ->where('status', EventParticipant::STATUS_WAITING)
            ->orderByRaw('COALESCE(waiting_list_position, 999999)')
            ->orderBy('registered_at')
            ->get();

        $position = 1;
        foreach ($waiting as $row) {
            if ((int) $row->waiting_list_position !== $position) {
                $row->update(['waiting_list_position' => $position]);
            }
            $position++;
        }
    }

    // ===== Bulk Actions & Communication =====

    public function bulkAction(Event $event, User $actor, array $data): array
    {
        $ids = array_values(array_unique($data['participant_ids'] ?? []));
        $action = $data['action'] ?? null;

        if (empty($ids)) {
            $this->fail('participant_ids', 'Select at least one participant.');
        }

        $participants = EventParticipant::where('event_id', $event->id)
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        if ($action === 'email') {
            $communication = $this->sendCommunication($event, $actor, [
                'channel' => $data['channel'] ?? 'email',
                'type' => $data['type'] ?? 'update',
                'subject' => $data['subject'] ?? null,
                'body' => $data['body'] ?? null,
                'recipient_ids' => $ids,
            ]);

            return [
                'action' => 'email',
                'total' => count($ids),
                'processed' => $communication->recipient_count,
                'skipped' => max(0, count($ids) - $communication->recipient_count),
                'errors' => [],
                'communication' => $this->communicationPayload($communication),
            ];
        }

        if (! in_array($action, ['confirm', 'cancel'], true)) {
            $this->fail('action', 'Invalid bulk action.');
        }

        $processed = 0;
        $skipped = 0;
        $errors = [];
        $details = [];

        foreach ($ids as $id) {
            $participant = $participants->get($id);
            if (! $participant) {
                $skipped++;
                $errors[] = ['participant_id' => $id, 'message' => 'Participant not found for this event.'];
                continue;
            }

            try {
                if ($action === 'confirm') {
                    if ($participant->status === EventParticipant::STATUS_CONFIRMED) {
                        $skipped++;
                        continue;
                    }
                    $result = $this->confirmWaiting($participant, $actor);
                    $processed++;
                    $details[] = [
                        'participant_id' => $participant->id,
                        'registration_number' => $participant->registration_number,
                        'status' => $result['registration']['status'],
                    ];
                } else {
                    $result = $this->cancelParticipant($participant, $actor, $data['reason'] ?? null);
                    $processed++;
                    $details[] = [
                        'participant_id' => $participant->id,
                        'registration_number' => $participant->registration_number,
                        'status' => 'cancelled',
                        'promoted_registration_number' => $result['promoted_participant']['registration_number'] ?? null,
                    ];
                }
            } catch (ValidationException $e) {
                $skipped++;
                $errors[] = [
                    'participant_id' => $participant->id,
                    'registration_number' => $participant->registration_number,
                    'message' => $e->getMessage(),
                ];
            } catch (\Throwable $e) {
                $skipped++;
                $errors[] = [
                    'participant_id' => $participant->id,
                    'registration_number' => $participant->registration_number,
                    'message' => $e->getMessage(),
                ];
            }
        }

        return [
            'action' => $action,
            'total' => count($ids),
            'processed' => $processed,
            'skipped' => $skipped,
            'errors' => $errors,
            'details' => $details,
        ];
    }

    public function sendCommunication(Event $event, User $actor, array $data): EventCommunication
    {
        $channel = $data['channel'] ?? 'email';
        $type = $data['type'] ?? 'update';
        $body = trim((string) ($data['body'] ?? ''));

        if (! in_array($channel, EventCommunication::CHANNELS, true)) {
            $this->fail('channel', 'Invalid communication channel.');
        }
        if (! in_array($type, EventCommunication::TYPES, true)) {
            $this->fail('type', 'Invalid communication type.');
        }
        if ($body === '') {
            $this->fail('body', 'Message body is required.');
        }

        $filters = is_array($data['filters'] ?? null) ? $data['filters'] : [];
        $recipientIds = is_array($data['recipient_ids'] ?? null) ? array_values($data['recipient_ids']) : [];
        $subject = isset($data['subject']) && trim((string) $data['subject']) !== ''
            ? trim((string) $data['subject'])
            : ucfirst($type).' - '.$event->name_en;

        $recipients = $this->communicationRecipients($event, $filters, $recipientIds);
        $channels = $channel === 'all' ? ['email', 'sms', 'push'] : [$channel];
        $eventKey = $this->communicationEventKey($type);

        $queued = 0;
        foreach ($recipients as $participant) {
            $variables = $this->notificationVariables($participant, [
                'subject' => $subject,
                'message' => $body,
            ]);

            foreach ($channels as $targetChannel) {
                if ($targetChannel === 'email') {
                    if (! $participant->email || ! filter_var($participant->email, FILTER_VALIDATE_EMAIL)) {
                        continue;
                    }
                } elseif ($targetChannel === 'sms') {
                    if (! $participant->phone) {
                        continue;
                    }
                } elseif ($targetChannel === 'push') {
                    if (! $participant->user_id) {
                        continue;
                    }
                }

                try {
                    $notification = $this->dispatcher->queue(
                        $event->tenant_id,
                        $eventKey,
                        $targetChannel,
                        $variables,
                        $participant->user_id,
                        $participant->user_id ? 'user' : 'event_participant',
                        $participant->phone,
                        $participant->email
                    );
                    if ($notification) {
                        $queued++;
                    }
                } catch (\Throwable $e) {
                    // Continue sending to remaining participants.
                }
            }
        }

        $communication = EventCommunication::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'channel' => $channel,
            'type' => $type,
            'subject' => $subject,
            'body' => $body,
            'recipient_count' => $recipients->count(),
            'recipient_ids' => $recipients->pluck('id')->values()->all(),
            'filters' => $filters ?: ($recipientIds ? ['participant_ids' => $recipientIds] : null),
            'status' => 'sent',
            'created_by' => $actor->id,
            'sent_at' => now(),
        ]);

        $communication->setAttribute('queued_messages', $queued);

        return $communication;
    }

    private function communicationRecipients(Event $event, array $filters, array $recipientIds)
    {
        $query = EventParticipant::where('event_id', $event->id);

        if (! empty($recipientIds)) {
            $query->whereIn('id', $recipientIds);
        } else {
            if (! empty($filters['status'])) {
                $query->where('status', $filters['status']);
            } else {
                $query->where('status', EventParticipant::STATUS_CONFIRMED);
            }
            foreach (['participant_type', 'event_category', 'age_group', 'team_name', 'payment_status', 'attendance_status', 'source'] as $field) {
                if (! empty($filters[$field])) {
                    $query->where($field, $filters[$field]);
                }
            }
        }

        return $query->orderBy('registered_at')->get();
    }

    private function communicationEventKey(string $type): string
    {
        return match ($type) {
            'reminder' => 'event.communication.reminder',
            'cancellation' => 'event.communication.cancellation',
            'change' => 'event.communication.change',
            default => 'event.communication.update',
        };
    }

    public function communicationPayload(EventCommunication $communication): array
    {
        $communication->loadMissing('creator:id,name_en,name_bn');

        return [
            'id' => $communication->id,
            'event_id' => $communication->event_id,
            'channel' => $communication->channel,
            'type' => $communication->type,
            'subject' => $communication->subject,
            'body' => $communication->body,
            'recipient_count' => $communication->recipient_count,
            'queued_messages' => $communication->getAttribute('queued_messages'),
            'recipient_ids' => $communication->recipient_ids ?? [],
            'filters' => $communication->filters,
            'status' => $communication->status,
            'created_by' => $communication->created_by,
            'created_by_name' => $communication->creator?->name_en ?? $communication->creator?->name_bn,
            'sent_at' => $communication->sent_at?->toIso8601String(),
            'created_at' => $communication->created_at?->toIso8601String(),
        ];
    }

    public function listCommunications(Event $event, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $query = EventCommunication::where('event_id', $event->id)->with('creator:id,name_en,name_bn');

        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (! empty($filters['channel'])) {
            $query->where('channel', $filters['channel']);
        }

        $paginator = $query->orderByDesc('created_at')->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventCommunication $c) => $this->communicationPayload($c));

        return $paginator;
    }

    // ===== Notifications =====

    public function notificationVariables(EventParticipant $participant, array $extra = []): array
    {
        $participant->loadMissing(['event', 'form', 'entryPass']);
        $event = $participant->event;
        $form = $participant->form;

        $venue = trim((string) (($event?->venue_name ?? '').' '.($event?->venue_room ?? '').' '.($event?->venue_address ?? '')));

        return array_merge([
            'participant_name' => $participant->name,
            'event_name' => $event?->name_en ?? '',
            'event_code' => $event?->code ?? '',
            'registration_number' => $participant->registration_number,
            'participant_type' => EventParticipant::TYPES[$participant->participant_type] ?? $participant->participant_type,
            'event_date' => $event?->start_at?->format('d M Y, h:i A') ?? '',
            'venue' => $venue,
            'entry_pass' => $participant->entryPass?->pass_number ?? '',
            'entry_pass_qr' => $participant->entryPass?->qr_code ?? '',
            'waiting_position' => (string) ($participant->waiting_list_position ?? ''),
            'deadline' => $participant->waiting_confirm_deadline?->format('d M Y, h:i A') ?? '',
            'instructions' => (string) ($form?->instructions ?? ''),
            'cancellation_policy' => (string) ($form?->cancellation_policy ?? ''),
            'payment_status' => $participant->payment_status,
            'payment_amount' => (string) ((float) $participant->payment_amount),
            'message' => '',
            'subject' => ($event?->name_en ?? 'Event').' Update',
        ], $extra);
    }

    private function queueForParticipant(EventParticipant $participant, string $eventKey, string $channel, array $extra = []): bool
    {
        if ($channel === 'email' && (! $participant->email || ! filter_var($participant->email, FILTER_VALIDATE_EMAIL))) {
            return false;
        }
        if ($channel === 'sms' && ! $participant->phone) {
            return false;
        }
        if ($channel === 'push' && ! $participant->user_id) {
            return false;
        }

        try {
            $notification = $this->dispatcher->queue(
                $participant->tenant_id,
                $eventKey,
                $channel,
                $this->notificationVariables($participant, $extra),
                $participant->user_id,
                $participant->user_id ? 'user' : 'event_participant',
                $participant->phone,
                $participant->email
            );

            return $notification !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function notifyConfirmation(EventParticipant $participant): void
    {
        $flags = [];
        if ($this->queueForParticipant($participant, 'event.registration.confirmed', 'email')) {
            $flags['confirmation_email_sent_at'] = now();
        }
        if ($this->queueForParticipant($participant, 'event.registration.confirmed', 'sms')) {
            $flags['confirmation_sms_sent_at'] = now();
        }
        if ($this->queueForParticipant($participant, 'event.registration.confirmed', 'push')) {
            $flags['confirmation_push_sent_at'] = now();
        }
        if ($flags) {
            $participant->update($flags);
        }
    }

    private function notifyWaitlisted(EventParticipant $participant): void
    {
        $this->queueForParticipant($participant, 'event.registration.waitlisted', 'sms', [
            'message' => sprintf(
                'Event is full. You are on the waiting list (position %s) for %s.',
                $participant->waiting_list_position,
                $participant->event?->name_en ?? 'the event'
            ),
        ]);
        $this->queueForParticipant($participant, 'event.registration.waitlisted', 'push', [
            'message' => sprintf(
                'You are on the waiting list (position %s) for %s.',
                $participant->waiting_list_position,
                $participant->event?->name_en ?? 'the event'
            ),
        ]);
    }

    private function notifyWaitlistOffered(EventParticipant $participant): void
    {
        $participant->loadMissing(['event', 'form', 'entryPass']);
        $extra = [
            'message' => sprintf(
                'A seat is available for %s. Please confirm your waiting list registration before %s.',
                $participant->event?->name_en ?? 'the event',
                $participant->waiting_confirm_deadline?->format('d M Y, h:i A') ?? 'the deadline'
            ),
        ];

        $this->queueForParticipant($participant, 'event.registration.waitlist_offered', 'email', $extra);
        $this->queueForParticipant($participant, 'event.registration.waitlist_offered', 'sms', $extra);
        $this->queueForParticipant($participant, 'event.registration.waitlist_offered', 'push', $extra);
    }

    private function notifyCancelled(EventParticipant $participant, ?string $reason = null): void
    {
        $participant->loadMissing(['event', 'form', 'entryPass']);
        $extra = [
            'message' => sprintf(
                'Registration %s for %s has been cancelled. %s',
                $participant->registration_number,
                $participant->event?->name_en ?? 'the event',
                $reason ?: ''
            ),
        ];

        $this->queueForParticipant($participant, 'event.registration.cancelled', 'email', $extra);
        $this->queueForParticipant($participant, 'event.registration.cancelled', 'sms', $extra);
        $this->queueForParticipant($participant, 'event.registration.cancelled', 'push', $extra);
    }

    // ===== Helpers =====

    private function participantCounts(Event $event): array
    {
        $rows = EventParticipant::where('event_id', $event->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'total' => (int) $rows->sum(),
            'confirmed' => (int) ($rows[EventParticipant::STATUS_CONFIRMED] ?? 0),
            'waiting' => (int) ($rows[EventParticipant::STATUS_WAITING] ?? 0),
            'offered' => (int) ($rows[EventParticipant::STATUS_OFFERED] ?? 0),
            'cancelled' => (int) ($rows[EventParticipant::STATUS_CANCELLED] ?? 0),
        ];
    }
}
