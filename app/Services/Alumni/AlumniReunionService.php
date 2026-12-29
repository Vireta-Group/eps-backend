<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniBatch;
use App\Models\AlumniBatchCommunication;
use App\Models\AlumniBatchNews;
use App\Models\AlumniContact;
use App\Models\AlumniPortalNotification;
use App\Models\AlumniReunion;
use App\Models\AlumniReunionCoordinator;
use App\Models\AlumniReunionMemory;
use App\Models\AlumniReunionPhoto;
use App\Models\AlumniReunionRegistration;
use App\Models\Event;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use App\Services\Event\EventPlanningService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AlumniReunionService
{
    use AlumniHelpers;

    public function __construct(
        protected EventPlanningService $events
    ) {
    }

    public function meta(): array
    {
        return [
            'reunion_types' => $this->keyOptions(AlumniReunion::TYPES),
            'statuses' => $this->keyOptions(AlumniReunion::STATUSES),
            'meal_preferences' => $this->keyOptions(AlumniReunion::MEAL_PREFERENCES),
            'tshirt_sizes' => AlumniReunion::TSHIRT_SIZES,
            'registration_statuses' => $this->keyOptions(AlumniReunionRegistration::STATUSES),
            'fee_statuses' => $this->keyOptions(AlumniReunionRegistration::FEE_STATUSES),
            'coordinator_statuses' => $this->keyOptions(AlumniReunionCoordinator::STATUSES),
            'communication_types' => $this->keyOptions(AlumniBatchCommunication::TYPES),
            'communication_channels' => $this->keyOptions(AlumniBatchCommunication::CHANNELS),
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniReunion::where('tenant_id', $tenantId)->with(['batch', 'event']);
        if (! empty($filters['reunion_type'])) {
            $query->where('reunion_type', $filters['reunion_type']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('venue_name', 'ilike', '%'.$search.'%')
                    ->orWhere('department_name', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('start_at')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniReunion $reunion) => $this->reunionPayload($reunion, true, false));
    }

    public function publicIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $publicStatuses = [
            AlumniReunion::STATUS_PUBLISHED,
            AlumniReunion::STATUS_REGISTRATION_OPEN,
            AlumniReunion::STATUS_REGISTRATION_CLOSED,
            AlumniReunion::STATUS_COMPLETED,
        ];
        $query = AlumniReunion::where('tenant_id', $tenantId)
            ->whereIn('status', $publicStatuses)
            ->with(['batch']);
        if (! empty($filters['reunion_type'])) {
            $query->where('reunion_type', $filters['reunion_type']);
        }
        if (! empty($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }
        if (! empty($filters['status']) && in_array($filters['status'], $publicStatuses, true)) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('venue_name', 'ilike', '%'.$search.'%')
                    ->orWhere('department_name', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('start_at')
            ->paginate($perPage)
            ->through(fn (AlumniReunion $reunion) => $this->reunionPayload($reunion, false, false));
    }

    public function store(string $tenantId, array $data, User $actor): array
    {
        $reunion = $this->createReunion($tenantId, $data, $actor);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_created', 'alumni_reunion', $reunion->id, null, [
            'title' => $reunion->title,
            'reunion_type' => $reunion->reunion_type,
            'status' => $reunion->status,
        ]);

        return $this->show($tenantId, $reunion->id);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $reunion = $this->findReunion($tenantId, $id);
        $old = $reunion->only(['title', 'reunion_type', 'status', 'batch_id', 'start_at', 'end_at', 'fee_amount']);

        $attributes = [];
        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '' || mb_strlen($title) > 200) {
                $this->fail('Reunion title must be between 1 and 200 characters.', 'title');
            }
            $attributes['title'] = $title;
        }
        if (array_key_exists('reunion_type', $data)) {
            if (! isset(AlumniReunion::TYPES[(string) $data['reunion_type']])) {
                $this->fail('Reunion type is invalid.', 'reunion_type');
            }
            $attributes['reunion_type'] = (string) $data['reunion_type'];
        }
        if (array_key_exists('batch_id', $data)) {
            $attributes['batch_id'] = ! empty($data['batch_id']) ? $this->findBatch($tenantId, (string) $data['batch_id'])->id : null;
        }
        foreach (['department_name', 'description', 'venue_name', 'venue_address', 'venue_arrangement', 'program_schedule', 'cover_image_url'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        foreach (['start_at', 'end_at', 'registration_deadline'] as $dateField) {
            if (array_key_exists($dateField, $data)) {
                $attributes[$dateField] = ! empty($data[$dateField]) ? Carbon::parse($data[$dateField]) : null;
            }
        }
        if (array_key_exists('capacity', $data)) {
            if ($data['capacity'] !== null && $data['capacity'] !== '' && (int) $data['capacity'] < 1) {
                $this->fail('Capacity must be at least 1.', 'capacity');
            }
            $attributes['capacity'] = $data['capacity'] !== null && $data['capacity'] !== '' ? (int) $data['capacity'] : null;
        }
        if (array_key_exists('guest_allowed', $data)) {
            $attributes['guest_allowed'] = $this->boolValue($data['guest_allowed']);
        }
        if (array_key_exists('max_guests', $data)) {
            $maxGuests = (int) $data['max_guests'];
            if ($maxGuests < 0 || $maxGuests > 20) {
                $this->fail('Maximum guests must be between 0 and 20.', 'max_guests');
            }
            $attributes['max_guests'] = $maxGuests;
        }
        if (array_key_exists('meal_options', $data)) {
            $attributes['meal_options'] = $this->normalizeOptions($data['meal_options'], array_keys(AlumniReunion::MEAL_PREFERENCES));
        }
        if (array_key_exists('tshirt_sizes', $data)) {
            $attributes['tshirt_sizes'] = $this->normalizeOptions($data['tshirt_sizes'], AlumniReunion::TSHIRT_SIZES);
        }
        if (array_key_exists('fee_amount', $data)) {
            $fee = round((float) $data['fee_amount'], 2);
            if ($fee < 0) {
                $this->fail('Fee amount cannot be negative.', 'fee_amount');
            }
            $attributes['fee_amount'] = $fee;
        }
        if (array_key_exists('currency', $data) && filled($data['currency'])) {
            $attributes['currency'] = strtoupper(trim((string) $data['currency']));
        }
        if (array_key_exists('status', $data)) {
            if (! isset(AlumniReunion::STATUSES[(string) $data['status']])) {
                $this->fail('Reunion status is invalid.', 'status');
            }
            $attributes['status'] = (string) $data['status'];
        }
        if (array_key_exists('metadata', $data)) {
            $attributes['metadata'] = is_array($data['metadata']) ? $data['metadata'] : null;
        }
        if (isset($attributes['start_at']) && isset($attributes['end_at']) && $attributes['end_at'] && $attributes['end_at']->lt($attributes['start_at'])) {
            $this->fail('Reunion end date must be after or equal to start date.', 'end_at');
        }
        $attributes['updated_by'] = $actor->id;
        $reunion->update($attributes);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_updated', 'alumni_reunion', $reunion->id, $old, $reunion->fresh()->only(['title', 'reunion_type', 'status', 'batch_id', 'start_at', 'end_at', 'fee_amount']));

        return $this->show($tenantId, $reunion->id);
    }

    public function delete(string $tenantId, string $id, User $actor): array
    {
        $reunion = $this->findReunion($tenantId, $id);
        $old = ['title' => $reunion->title, 'slug' => $reunion->slug, 'status' => $reunion->status];
        $reunion->delete();

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_deleted', 'alumni_reunion', $id, $old, null);

        return ['deleted' => true, 'id' => $id];
    }

    public function show(string $tenantId, string $id): array
    {
        $reunion = $this->findReunion($tenantId, $id);
        $reunion->load([
            'batch',
            'event',
            'registrations' => fn ($q) => $q->orderByDesc('created_at'),
            'photos' => fn ($q) => $q->orderByDesc('created_at'),
            'memories' => fn ($q) => $q->orderByDesc('created_at'),
        ]);

        return $this->reunionPayload($reunion, true, true);
    }

    public function publicShow(string $tenantId, string $identifier): array
    {
        $reunion = $this->findPublicReunion($tenantId, $identifier);
        $reunion->load([
            'batch',
            'photos' => fn ($q) => $q->where('is_approved', true)->orderByDesc('created_at'),
            'memories' => fn ($q) => $q->where('is_approved', true)->orderByDesc('created_at'),
        ]);

        return $this->reunionPayload($reunion, false, true);
    }

    public function updateStatus(string $tenantId, string $id, array $data, User $actor): array
    {
        $reunion = $this->findReunion($tenantId, $id);
        $status = (string) ($data['status'] ?? '');
        if (! isset(AlumniReunion::STATUSES[$status])) {
            $this->fail('Reunion status is invalid.', 'status');
        }
        $old = ['status' => $reunion->status];
        $reunion->update(['status' => $status, 'updated_by' => $actor->id]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_status_updated', 'alumni_reunion', $reunion->id, $old, ['status' => $status]);

        return $this->show($tenantId, $reunion->id);
    }

    public function linkEvent(string $tenantId, string $id, array $data, User $actor): array
    {
        $reunion = $this->findReunion($tenantId, $id);
        $old = ['event_id' => $reunion->event_id];
        $event = null;

        if (! empty($data['event_id']) && ! $this->boolValue($data['create_event'] ?? false)) {
            if (! Str::isUuid((string) $data['event_id'])) {
                abort(404);
            }
            $event = Event::where('tenant_id', $tenantId)->find((string) $data['event_id']);
            if (! $event) {
                abort(404);
            }
        } else {
            $event = $this->events->createEvent($tenantId, $actor, [
                'name_en' => ! empty($data['name_en']) ? trim((string) $data['name_en']) : $reunion->title,
                'event_type' => 'custom_event',
                'category' => 'social',
                'scale' => 'internal',
                'description' => $data['description'] ?? $reunion->description,
                'start_at' => $data['start_at'] ?? $reunion->start_at,
                'end_at' => $data['end_at'] ?? ($reunion->end_at ?: Carbon::parse($reunion->start_at)->addHours(3)),
                'venue_type' => ! empty($reunion->venue_name) ? 'external' : 'school',
                'venue_name' => $data['venue_name'] ?? $reunion->venue_name,
                'venue_address' => $data['venue_address'] ?? $reunion->venue_address,
                'cover_image' => $data['cover_image'] ?? $reunion->cover_image_url,
                'visibility' => 'private',
                'skip_default_checklists' => true,
            ]);
        }

        $updates = ['event_id' => $event->id, 'updated_by' => $actor->id];
        if ($reunion->status === AlumniReunion::STATUS_DRAFT) {
            $updates['status'] = AlumniReunion::STATUS_PUBLISHED;
        }
        $reunion->update($updates);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_event_linked', 'alumni_reunion', $reunion->id, $old, ['event_id' => $event->id]);

        return $this->show($tenantId, $reunion->id);
    }

    public function registrations(string $tenantId, string $reunionId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $reunion = $this->findReunion($tenantId, $reunionId);
        $query = AlumniReunionRegistration::where('tenant_id', $tenantId)
            ->where('reunion_id', $reunion->id)
            ->with(['alumni', 'account']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['fee_status'])) {
            $query->where('fee_status', $filters['fee_status']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('registration_number', 'ilike', '%'.$search.'%')
                    ->orWhereHas('alumni', fn ($aq) => $aq->where('full_name_en', 'ilike', '%'.$search.'%'));
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniReunionRegistration $registration) => $this->registrationPayload($registration));
    }

    public function register(string $tenantId, AlumniAccount $account, string $reunionId, array $data): array
    {
        $reunion = $this->findPublicReunion($tenantId, $reunionId);
        if (! in_array($reunion->status, [AlumniReunion::STATUS_PUBLISHED, AlumniReunion::STATUS_REGISTRATION_OPEN], true)) {
            $this->fail('Registration is not open for this reunion.', 'reunion');
        }
        if ($reunion->registration_deadline && now()->gt($reunion->registration_deadline)) {
            $this->fail('The registration deadline for this reunion has passed.', 'reunion');
        }
        $alumni = $this->findAlumni($tenantId, $account->alumni_id);
        $existing = AlumniReunionRegistration::where('tenant_id', $tenantId)
            ->where('reunion_id', $reunion->id)
            ->where('alumni_id', $alumni->id)
            ->first();
        if ($existing) {
            $this->fail('You have already registered for this reunion.', 'reunion');
        }

        $guestCount = max(0, (int) ($data['guest_count'] ?? 0));
        if (! $reunion->guest_allowed && $guestCount > 0) {
            $this->fail('Guest registration is not allowed for this reunion.', 'guest_count');
        }
        $maxGuests = (int) ($reunion->max_guests ?? 0);
        if ($guestCount > $maxGuests) {
            $this->fail('Guest count cannot exceed '.$maxGuests.'.', 'guest_count');
        }
        $rawGuestNames = $data['guest_names'] ?? [];
        if (is_string($rawGuestNames)) {
            $rawGuestNames = array_values(array_filter(array_map('trim', explode(',', $rawGuestNames)), fn ($v) => $v !== ''));
        }
        $guestNames = is_array($rawGuestNames)
            ? array_values(array_filter(array_map(fn ($v) => trim((string) $v), $rawGuestNames), fn ($v) => $v !== ''))
            : [];

        $mealPreference = $data['meal_preference'] ?? null;
        if ($mealPreference !== null && $mealPreference !== '') {
            $allowedMeals = is_array($reunion->meal_options) && $reunion->meal_options !== []
                ? $reunion->meal_options
                : array_keys(AlumniReunion::MEAL_PREFERENCES);
            if (! in_array((string) $mealPreference, $allowedMeals, true)) {
                $this->fail('Meal preference is invalid for this reunion.', 'meal_preference');
            }
        } else {
            $mealPreference = null;
        }
        $tshirtSize = $data['tshirt_size'] ?? null;
        if ($tshirtSize !== null && $tshirtSize !== '') {
            $allowedSizes = is_array($reunion->tshirt_sizes) && $reunion->tshirt_sizes !== []
                ? $reunion->tshirt_sizes
                : AlumniReunion::TSHIRT_SIZES;
            if (! in_array((string) $tshirtSize, $allowedSizes, true)) {
                $this->fail('T-shirt size is invalid for this reunion.', 'tshirt_size');
            }
        } else {
            $tshirtSize = null;
        }

        $occupied = AlumniReunionRegistration::where('tenant_id', $tenantId)
            ->where('reunion_id', $reunion->id)
            ->whereIn('status', [
                AlumniReunionRegistration::STATUS_PENDING,
                AlumniReunionRegistration::STATUS_CONFIRMED,
                AlumniReunionRegistration::STATUS_WAITLISTED,
            ])
            ->count();
        $waitlisted = $reunion->capacity !== null && $occupied >= (int) $reunion->capacity;
        $feeAmount = round((float) $reunion->fee_amount * (1 + $guestCount), 2);
        $tenant = Tenant::find($tenantId);
        $schoolName = $tenant?->name_en ?: ($tenant?->name ?: config('app.name'));

        $registration = AlumniReunionRegistration::create([
            'tenant_id' => $tenantId,
            'reunion_id' => $reunion->id,
            'alumni_id' => $alumni->id,
            'account_id' => $account->id,
            'registration_number' => $this->generateRegistrationNumber($tenantId),
            'status' => $waitlisted ? AlumniReunionRegistration::STATUS_WAITLISTED : AlumniReunionRegistration::STATUS_CONFIRMED,
            'guest_count' => $guestCount,
            'guest_names' => $guestNames ?: null,
            'meal_preference' => $mealPreference,
            'tshirt_size' => $tshirtSize,
            'special_accommodation_need' => $data['special_accommodation_need'] ?? null,
            'fee_amount' => $feeAmount,
            'fee_status' => $feeAmount > 0 ? AlumniReunionRegistration::FEE_STATUS_PENDING : AlumniReunionRegistration::FEE_STATUS_WAIVED,
            'notes' => $data['notes'] ?? null,
        ]);

        $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
        $email = $contact?->email_personal ?: $contact?->email_professional ?: $account->email;
        $variables = [
            'alumni_name' => $alumni->full_name_en ?: ($alumni->full_name_bn ?: 'Alumni'),
            'reunion_title' => $reunion->title,
            'reunion_type' => AlumniReunion::TYPES[$reunion->reunion_type] ?? $reunion->reunion_type,
            'reunion_date' => $reunion->start_at?->format('Y-m-d') ?? '',
            'reunion_time' => $reunion->start_at?->format('h:i A') ?? '',
            'reunion_venue' => (string) ($reunion->venue_name ?: $reunion->venue_address ?: ''),
            'reunion_registration_number' => $registration->registration_number,
            'reunion_fee' => number_format($feeAmount, 2),
            'message' => 'Your reunion registration has been recorded.',
            'school_name' => $schoolName,
            'date' => now()->toDateString(),
        ];
        if ($email) {
            $this->sendAlumniNotification($tenantId, 'alumni.reunion_registration', 'email', $variables, $email);
        }
        $this->notifyPortal(
            $account,
            'Reunion registration recorded',
            $reunion->title.' - '.$registration->registration_number,
            AlumniPortalNotification::TYPE_EVENT,
            'alumni.reunion_registration',
            ['reunion_id' => $reunion->id, 'registration_id' => $registration->id],
            null,
            'alumni_reunion_registration',
            $registration->id
        );

        $this->alumniLogAudit($tenantId, $account, 'alumni_reunion_registered', 'alumni_reunion_registration', $registration->id, null, [
            'reunion_id' => $reunion->id,
            'registration_number' => $registration->registration_number,
            'status' => $registration->status,
            'fee_amount' => $feeAmount,
        ]);

        $registration->load(['reunion', 'alumni']);

        return [
            'registration' => $this->registrationPayload($registration),
            'reunion' => $this->reunionPayload($reunion, false, false),
        ];
    }

    public function myRegistration(AlumniAccount $account, string $reunionId): array
    {
        $reunion = $this->findPublicReunion($account->tenant_id, $reunionId);
        $registration = AlumniReunionRegistration::where('tenant_id', $account->tenant_id)
            ->where('reunion_id', $reunion->id)
            ->where('alumni_id', $account->alumni_id)
            ->first();

        return [
            'registered' => $registration !== null,
            'registration' => $registration ? $this->registrationPayload($registration) : null,
        ];
    }

    public function cancelRegistration(AlumniAccount $account, string $registrationId): array
    {
        if (! Str::isUuid($registrationId)) {
            abort(404);
        }
        $registration = AlumniReunionRegistration::where('tenant_id', $account->tenant_id)->find($registrationId);
        if (! $registration) {
            abort(404);
        }
        if ($registration->alumni_id !== $account->alumni_id) {
            $this->fail('You do not have permission to cancel this registration.', 'registration');
        }
        if ($registration->status === AlumniReunionRegistration::STATUS_CANCELLED) {
            $this->fail('This registration is already cancelled.', 'registration');
        }
        $old = ['status' => $registration->status];
        $registration->update(['status' => AlumniReunionRegistration::STATUS_CANCELLED]);

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_reunion_registration_cancelled', 'alumni_reunion_registration', $registration->id, $old, ['status' => AlumniReunionRegistration::STATUS_CANCELLED]);

        return $this->registrationPayload($registration->fresh());
    }

    public function updateFee(string $tenantId, string $registrationId, array $data, User $actor): array
    {
        if (! Str::isUuid($registrationId)) {
            abort(404);
        }
        $registration = AlumniReunionRegistration::where('tenant_id', $tenantId)->find($registrationId);
        if (! $registration) {
            abort(404);
        }
        $old = $registration->only(['fee_status', 'fee_amount', 'payment_method', 'transaction_id', 'paid_at']);
        $feeStatus = $data['fee_status'] ?? null;
        if (array_key_exists('fee_paid', $data) && $this->boolValue($data['fee_paid'])) {
            $feeStatus = AlumniReunionRegistration::FEE_STATUS_PAID;
        }
        if ($feeStatus !== null && ! isset(AlumniReunionRegistration::FEE_STATUSES[(string) $feeStatus])) {
            $this->fail('Fee status is invalid.', 'fee_status');
        }
        $attributes = [];
        if ($feeStatus !== null) {
            $attributes['fee_status'] = (string) $feeStatus;
            $attributes['paid_at'] = (string) $feeStatus === AlumniReunionRegistration::FEE_STATUS_PAID ? ($registration->paid_at ?? now()) : null;
        }
        if (array_key_exists('fee_amount', $data)) {
            $fee = round((float) $data['fee_amount'], 2);
            if ($fee < 0) {
                $this->fail('Fee amount cannot be negative.', 'fee_amount');
            }
            $attributes['fee_amount'] = $fee;
        }
        foreach (['payment_method', 'transaction_id'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        $registration->update($attributes);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_fee_updated', 'alumni_reunion_registration', $registration->id, $old, $registration->fresh()->only(['fee_status', 'fee_amount', 'payment_method', 'transaction_id', 'paid_at']));

        return $this->registrationPayload($registration->fresh());
    }

    public function photos(string $tenantId, string $reunionId, bool $publicOnly = false): array
    {
        $reunion = $publicOnly ? $this->findPublicReunion($tenantId, $reunionId) : $this->findReunion($tenantId, $reunionId);
        $query = AlumniReunionPhoto::where('tenant_id', $tenantId)->where('reunion_id', $reunion->id);
        if ($publicOnly) {
            $query->where('is_approved', true);
        }

        return $query->orderByDesc('created_at')
            ->get()
            ->map(fn (AlumniReunionPhoto $photo) => $this->photoPayload($photo))
            ->values()
            ->all();
    }

    public function uploadPhoto(string $tenantId, AlumniAccount $account, string $reunionId, array $data): array
    {
        $reunion = $this->findReunion($tenantId, $reunionId);
        if (in_array($reunion->status, [AlumniReunion::STATUS_DRAFT, AlumniReunion::STATUS_CANCELLED], true)) {
            $this->fail('Photos cannot be uploaded for this reunion.', 'reunion');
        }
        $imageUrl = trim((string) ($data['image_url'] ?? $data['photo_url'] ?? ''));
        if ($imageUrl === '') {
            $this->fail('Photo image URL is required.', 'image_url');
        }
        $mediaType = (string) ($data['media_type'] ?? 'image');
        if (! in_array($mediaType, ['image', 'video'], true)) {
            $this->fail('Media type must be image or video.', 'media_type');
        }
        $photo = AlumniReunionPhoto::create([
            'tenant_id' => $tenantId,
            'reunion_id' => $reunion->id,
            'uploaded_by_alumni_id' => $account->alumni_id,
            'title' => $data['title'] ?? null,
            'caption' => $data['caption'] ?? null,
            'image_url' => $imageUrl,
            'media_type' => $mediaType,
            'is_approved' => false,
            'is_featured' => false,
        ]);

        $this->alumniLogAudit($tenantId, $account, 'alumni_reunion_photo_uploaded', 'alumni_reunion_photo', $photo->id, null, [
            'reunion_id' => $reunion->id,
            'title' => $photo->title,
            'media_type' => $photo->media_type,
        ]);

        return $this->photoPayload($photo);
    }

    public function approvePhoto(string $tenantId, string $photoId, array $data, User $actor): array
    {
        $photo = $this->findPhoto($tenantId, $photoId);
        $old = ['is_approved' => (bool) $photo->is_approved, 'is_featured' => (bool) $photo->is_featured];
        $attributes = ['is_approved' => array_key_exists('is_approved', $data) ? $this->boolValue($data['is_approved']) : true];
        if (array_key_exists('is_featured', $data)) {
            $attributes['is_featured'] = $this->boolValue($data['is_featured']);
        }
        $photo->update($attributes);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_photo_approved', 'alumni_reunion_photo', $photo->id, $old, $attributes);

        return $this->photoPayload($photo->fresh());
    }

    public function deletePhoto(string $tenantId, string $photoId, User $actor): array
    {
        $photo = $this->findPhoto($tenantId, $photoId);
        $old = $this->photoPayload($photo);
        $photo->delete();

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_photo_deleted', 'alumni_reunion_photo', $photoId, $old, null);

        return ['deleted' => true, 'id' => $photoId];
    }

    public function memories(string $tenantId, string $reunionId, bool $publicOnly = false): array
    {
        $reunion = $publicOnly ? $this->findPublicReunion($tenantId, $reunionId) : $this->findReunion($tenantId, $reunionId);
        $query = AlumniReunionMemory::where('tenant_id', $tenantId)->where('reunion_id', $reunion->id);
        if ($publicOnly) {
            $query->where('is_approved', true);
        }

        return $query->orderByDesc('created_at')
            ->get()
            ->map(fn (AlumniReunionMemory $memory) => $this->memoryPayload($memory))
            ->values()
            ->all();
    }

    public function addMemory(string $tenantId, AlumniAccount $account, string $reunionId, array $data): array
    {
        $reunion = $this->findReunion($tenantId, $reunionId);
        $title = trim((string) ($data['title'] ?? ''));
        $content = trim((string) ($data['content'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            $this->fail('Memory title is required and must not exceed 200 characters.', 'title');
        }
        if ($content === '') {
            $this->fail('Memory content is required.', 'content');
        }
        $alumni = $this->findAlumni($tenantId, $account->alumni_id);
        $memory = AlumniReunionMemory::create([
            'tenant_id' => $tenantId,
            'reunion_id' => $reunion->id,
            'alumni_id' => $alumni->id,
            'author_name' => $data['author_name'] ?? ($alumni->full_name_en ?: $alumni->full_name_bn),
            'title' => $title,
            'content' => $content,
            'image_url' => $data['image_url'] ?? null,
            'is_approved' => false,
        ]);

        $this->alumniLogAudit($tenantId, $account, 'alumni_reunion_memory_added', 'alumni_reunion_memory', $memory->id, null, [
            'reunion_id' => $reunion->id,
            'title' => $memory->title,
        ]);

        return $this->memoryPayload($memory);
    }

    public function approveMemory(string $tenantId, string $memoryId, array $data, User $actor): array
    {
        $memory = $this->findMemory($tenantId, $memoryId);
        $old = ['is_approved' => (bool) $memory->is_approved];
        $approved = array_key_exists('is_approved', $data) ? $this->boolValue($data['is_approved']) : true;
        $memory->update(['is_approved' => $approved]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_memory_approved', 'alumni_reunion_memory', $memory->id, $old, ['is_approved' => $approved]);

        return $this->memoryPayload($memory->fresh());
    }

    public function deleteMemory(string $tenantId, string $memoryId, User $actor): array
    {
        $memory = $this->findMemory($tenantId, $memoryId);
        $old = $this->memoryPayload($memory);
        $memory->delete();

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_memory_deleted', 'alumni_reunion_memory', $memoryId, $old, null);

        return ['deleted' => true, 'id' => $memoryId];
    }

    public function coordinators(string $tenantId, ?string $batchId = null): array
    {
        $query = AlumniReunionCoordinator::where('tenant_id', $tenantId)->with(['batch', 'alumni', 'account']);
        if ($batchId !== null && $batchId !== '') {
            $query->where('batch_id', $this->findBatch($tenantId, $batchId)->id);
        }

        return $query->orderByDesc('assigned_at')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (AlumniReunionCoordinator $coordinator) => $this->coordinatorPayload($coordinator))
            ->values()
            ->all();
    }

    public function assignCoordinator(string $tenantId, array $data, User $actor): array
    {
        $batch = $this->findBatch($tenantId, (string) ($data['batch_id'] ?? ''));
        $alumni = $this->findAlumni($tenantId, (string) ($data['alumni_id'] ?? ''));
        $status = (string) ($data['status'] ?? AlumniReunionCoordinator::STATUS_ACTIVE);
        if (! isset(AlumniReunionCoordinator::STATUSES[$status])) {
            $this->fail('Coordinator status is invalid.', 'status');
        }
        $account = AlumniAccount::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
        $coordinator = AlumniReunionCoordinator::firstOrNew([
            'batch_id' => $batch->id,
            'alumni_id' => $alumni->id,
        ]);
        $coordinator->fill([
            'tenant_id' => $tenantId,
            'account_id' => $account?->id,
            'assigned_by' => $actor->id,
            'role_title' => $data['role_title'] ?? ($coordinator->role_title ?: 'Batch Coordinator'),
            'status' => $status,
            'notes' => $data['notes'] ?? $coordinator->notes,
            'assigned_at' => $coordinator->assigned_at ?? now(),
        ]);
        $coordinator->save();

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_coordinator_assigned', 'alumni_reunion_coordinator', $coordinator->id, null, [
            'batch_id' => $batch->id,
            'alumni_id' => $alumni->id,
            'status' => $status,
        ]);

        return $this->coordinatorPayload($coordinator->fresh());
    }

    public function updateCoordinatorStatus(string $tenantId, string $coordinatorId, array $data, User $actor): array
    {
        $coordinator = $this->findCoordinator($tenantId, $coordinatorId);
        $status = (string) ($data['status'] ?? '');
        if (! isset(AlumniReunionCoordinator::STATUSES[$status])) {
            $this->fail('Coordinator status is invalid.', 'status');
        }
        $old = ['status' => $coordinator->status];
        $coordinator->update(['status' => $status]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_reunion_coordinator_status_updated', 'alumni_reunion_coordinator', $coordinator->id, $old, ['status' => $status]);

        return $this->coordinatorPayload($coordinator->fresh());
    }

    public function coordinatorBatches(AlumniAccount $account): array
    {
        $coordinators = AlumniReunionCoordinator::where('tenant_id', $account->tenant_id)
            ->where('status', AlumniReunionCoordinator::STATUS_ACTIVE)
            ->where(function ($q) use ($account) {
                $q->where('alumni_id', $account->alumni_id)->orWhere('account_id', $account->id);
            })
            ->with(['batch'])
            ->orderByDesc('assigned_at')
            ->get();

        return $coordinators->map(function (AlumniReunionCoordinator $coordinator) {
            $batch = $coordinator->batch;

            return [
                'coordinator' => $this->coordinatorPayload($coordinator),
                'batch' => $batch ? [
                    'id' => $batch->id,
                    'name' => $batch->name,
                    'graduation_year' => $batch->graduation_year,
                    'member_count' => Alumni::where('tenant_id', $batch->tenant_id)->where('batch_id', $batch->id)->count(),
                ] : null,
            ];
        })->values()->all();
    }

    public function coordinatorDashboard(AlumniAccount $account, string $batchId, array $filters = [], int $perPage = 25): array
    {
        $coordinator = $this->requireCoordinator($account, $batchId);
        $batch = $coordinator->batch ?: $this->findBatch($account->tenant_id, $batchId);
        $members = $this->batchMembersPaginator($account->tenant_id, $batch->id, $filters, $perPage);
        $communications = AlumniBatchCommunication::where('tenant_id', $account->tenant_id)
            ->where('batch_id', $batch->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (AlumniBatchCommunication $communication) => $this->communicationPayload($communication))
            ->values()
            ->all();
        $news = AlumniBatchNews::where('tenant_id', $account->tenant_id)
            ->where('batch_id', $batch->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get()
            ->map(fn (AlumniBatchNews $item) => $this->batchNewsPayload($item))
            ->values()
            ->all();
        $reunions = AlumniReunion::where('tenant_id', $account->tenant_id)
            ->where('batch_id', $batch->id)
            ->orderByDesc('start_at')
            ->get()
            ->map(fn (AlumniReunion $reunion) => $this->reunionPayload($reunion, false, false))
            ->values()
            ->all();

        return [
            'coordinator' => $this->coordinatorPayload($coordinator),
            'batch' => [
                'id' => $batch->id,
                'name' => $batch->name,
                'graduation_year' => $batch->graduation_year,
            ],
            'stats' => [
                'total_members' => Alumni::where('tenant_id', $account->tenant_id)->where('batch_id', $batch->id)->count(),
                'communications' => AlumniBatchCommunication::where('tenant_id', $account->tenant_id)->where('batch_id', $batch->id)->count(),
                'news_posts' => AlumniBatchNews::where('tenant_id', $account->tenant_id)->where('batch_id', $batch->id)->count(),
                'reunions' => AlumniReunion::where('tenant_id', $account->tenant_id)->where('batch_id', $batch->id)->count(),
            ],
            'members' => $members,
            'communications' => $communications,
            'batch_news' => $news,
            'reunions' => $reunions,
        ];
    }

    public function coordinatorMembers(AlumniAccount $account, string $batchId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $coordinator = $this->requireCoordinator($account, $batchId);

        return $this->batchMembersPaginator($account->tenant_id, $coordinator->batch_id, $filters, $perPage);
    }

    public function coordinatorCommunications(AlumniAccount $account, string $batchId, int $perPage = 25): LengthAwarePaginator
    {
        $coordinator = $this->requireCoordinator($account, $batchId);

        return AlumniBatchCommunication::where('tenant_id', $account->tenant_id)
            ->where('batch_id', $coordinator->batch_id)
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniBatchCommunication $communication) => $this->communicationPayload($communication));
    }

    public function coordinatorSendCommunication(AlumniAccount $account, string $batchId, array $data): array
    {
        $coordinator = $this->requireCoordinator($account, $batchId);
        $batch = $this->findBatch($account->tenant_id, $coordinator->batch_id);
        $type = $data['communication_type'] ?? AlumniBatchCommunication::TYPE_GROUP_MESSAGE;
        if (! array_key_exists($type, AlumniBatchCommunication::TYPES)) {
            $this->fail('Invalid communication type.', 'communication_type');
        }
        $channel = $data['channel'] ?? AlumniBatchCommunication::CHANNEL_EMAIL;
        if (! array_key_exists($channel, AlumniBatchCommunication::CHANNELS)) {
            $this->fail('Invalid communication channel.', 'channel');
        }
        $subject = $data['subject'] ?? null;
        $message = trim((string) ($data['message'] ?? ''));
        if ($message === '') {
            $this->fail('Message is required.', 'message');
        }
        $tenantId = $account->tenant_id;
        $tenant = Tenant::find($tenantId);
        $schoolName = $tenant?->name_en ?: ($tenant?->name ?: config('app.name'));
        $recipientCount = 0;
        $sentCount = 0;
        $failedCount = 0;

        Alumni::where('tenant_id', $tenantId)
            ->where('batch_id', $batch->id)
            ->where('status', '!=', Alumni::STATUS_DECEASED)
            ->orderBy('id')
            ->chunkById(100, function ($alumniList) use ($tenantId, $batch, $type, $channel, $subject, $message, $schoolName, &$recipientCount, &$sentCount, &$failedCount) {
                foreach ($alumniList as $alumni) {
                    $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
                    $email = $contact?->email_personal ?: $contact?->email_professional;
                    $mobile = $contact?->mobile_primary;
                    $hasContact = match ($channel) {
                        AlumniBatchCommunication::CHANNEL_EMAIL => filled($email),
                        AlumniBatchCommunication::CHANNEL_SMS => filled($mobile),
                        default => filled($email) || filled($mobile),
                    };
                    if (! $hasContact) {
                        continue;
                    }
                    $recipientCount++;
                    if ($channel === AlumniBatchCommunication::CHANNEL_LETTER) {
                        $sentCount++;
                        continue;
                    }
                    $variables = [
                        'alumni_name' => $alumni->full_name_en ?: $alumni->full_name_bn,
                        'alumni_id' => $alumni->alumni_id,
                        'batch_name' => $batch->name,
                        'batch_year' => (string) $batch->graduation_year,
                        'communication_type' => AlumniBatchCommunication::TYPES[$type] ?? $type,
                        'subject' => (string) ($subject ?? ''),
                        'message' => $message,
                        'school_name' => $schoolName,
                        'date' => now()->toDateString(),
                    ];
                    $dispatchChannel = $channel === AlumniBatchCommunication::CHANNEL_PUSH ? 'push' : $channel;
                    $ok = $this->sendAlumniNotification(
                        $tenantId,
                        'alumni.batch_message',
                        $dispatchChannel,
                        $variables,
                        $email,
                        $mobile
                    );
                    if ($ok) {
                        $sentCount++;
                    } else {
                        $failedCount++;
                    }
                }
            });

        $communication = AlumniBatchCommunication::create([
            'tenant_id' => $tenantId,
            'batch_id' => $batch->id,
            'communication_type' => $type,
            'channel' => $channel,
            'subject' => $subject,
            'message' => $message,
            'recipient_count' => $recipientCount,
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
            'status' => $sentCount > 0 ? AlumniBatchCommunication::STATUS_SENT : AlumniBatchCommunication::STATUS_FAILED,
            'sent_at' => now(),
            'created_by' => $account->id,
            'metadata' => ['sent_by' => $account->id, 'actor_type' => 'alumni_account'],
        ]);

        $this->alumniLogAudit($tenantId, $account, 'alumni_reunion_coordinator_communication_sent', 'alumni_batch_communication', $communication->id, null, [
            'batch_id' => $batch->id,
            'communication_type' => $type,
            'channel' => $channel,
            'recipient_count' => $recipientCount,
            'sent_count' => $sentCount,
            'failed_count' => $failedCount,
        ]);

        return $this->communicationPayload($communication);
    }

    public function batchNewsIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniBatchNews::where('tenant_id', $tenantId)->with(['batch', 'coordinator', 'createdByAlumni']);
        if (! empty($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }
        if (isset($filters['is_published']) && $filters['is_published'] !== '') {
            $query->where('is_published', $this->boolValue($filters['is_published']));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('content', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniBatchNews $news) => $this->batchNewsPayload($news));
    }

    public function createBatchNews(string $tenantId, array $data, User $actor): array
    {
        $batch = $this->findBatch($tenantId, (string) ($data['batch_id'] ?? ''));
        $title = trim((string) ($data['title'] ?? ''));
        $content = trim((string) ($data['content'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            $this->fail('Batch news title is required and must not exceed 200 characters.', 'title');
        }
        if ($content === '') {
            $this->fail('Batch news content is required.', 'content');
        }
        $coordinatorId = null;
        if (! empty($data['coordinator_id'])) {
            $coordinator = $this->findCoordinator($tenantId, (string) $data['coordinator_id']);
            if ($coordinator->batch_id !== $batch->id) {
                $this->fail('Coordinator does not belong to this batch.', 'coordinator_id');
            }
            $coordinatorId = $coordinator->id;
        }
        $isPublished = array_key_exists('is_published', $data) ? $this->boolValue($data['is_published']) : true;
        $news = AlumniBatchNews::create([
            'tenant_id' => $tenantId,
            'batch_id' => $batch->id,
            'coordinator_id' => $coordinatorId,
            'created_by_user_id' => $actor->id,
            'title' => $title,
            'content' => $content,
            'image_url' => $data['image_url'] ?? null,
            'is_published' => $isPublished,
            'published_at' => $isPublished ? now() : null,
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_batch_news_published', 'alumni_batch_news', $news->id, null, [
            'batch_id' => $batch->id,
            'title' => $news->title,
            'is_published' => $isPublished,
        ]);

        return $this->batchNewsPayload($news->load(['batch', 'coordinator', 'createdByAlumni']));
    }

    public function coordinatorBatchNews(AlumniAccount $account, string $batchId, int $perPage = 25): LengthAwarePaginator
    {
        $coordinator = $this->requireCoordinator($account, $batchId);

        return AlumniBatchNews::where('tenant_id', $account->tenant_id)
            ->where('batch_id', $coordinator->batch_id)
            ->with(['batch', 'coordinator', 'createdByAlumni'])
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniBatchNews $news) => $this->batchNewsPayload($news));
    }

    public function coordinatorCreateBatchNews(AlumniAccount $account, string $batchId, array $data): array
    {
        $coordinator = $this->requireCoordinator($account, $batchId);
        $batch = $this->findBatch($account->tenant_id, $coordinator->batch_id);
        $title = trim((string) ($data['title'] ?? ''));
        $content = trim((string) ($data['content'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            $this->fail('Batch news title is required and must not exceed 200 characters.', 'title');
        }
        if ($content === '') {
            $this->fail('Batch news content is required.', 'content');
        }
        $isPublished = array_key_exists('is_published', $data) ? $this->boolValue($data['is_published']) : true;
        $news = AlumniBatchNews::create([
            'tenant_id' => $account->tenant_id,
            'batch_id' => $batch->id,
            'coordinator_id' => $coordinator->id,
            'created_by_alumni_id' => $account->alumni_id,
            'title' => $title,
            'content' => $content,
            'image_url' => $data['image_url'] ?? null,
            'is_published' => $isPublished,
            'published_at' => $isPublished ? now() : null,
        ]);

        if ($isPublished) {
            $this->notifyBatchPortalMembers($account->tenant_id, $batch->id, $title, Str::limit($content, 180, '...'), $news->id);
        }

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_batch_news_published', 'alumni_batch_news', $news->id, null, [
            'batch_id' => $batch->id,
            'title' => $news->title,
            'is_published' => $isPublished,
        ]);

        return $this->batchNewsPayload($news->load(['batch', 'coordinator', 'createdByAlumni']));
    }

    public function coordinatorReunions(AlumniAccount $account, string $batchId): array
    {
        $coordinator = $this->requireCoordinator($account, $batchId);

        return AlumniReunion::where('tenant_id', $account->tenant_id)
            ->where('batch_id', $coordinator->batch_id)
            ->orderByDesc('start_at')
            ->get()
            ->map(fn (AlumniReunion $reunion) => $this->reunionPayload($reunion, false, false))
            ->values()
            ->all();
    }

    public function coordinatorOrganizeReunion(AlumniAccount $account, string $batchId, array $data): array
    {
        $coordinator = $this->requireCoordinator($account, $batchId);
        $batch = $this->findBatch($account->tenant_id, $coordinator->batch_id);
        $payload = $data;
        $payload['reunion_type'] = AlumniReunion::TYPE_BATCH_REUNION;
        $payload['batch_id'] = $batch->id;
        if (empty($payload['title'])) {
            $payload['title'] = $batch->name.' Reunion';
        }
        if (empty($payload['status'])) {
            $payload['status'] = AlumniReunion::STATUS_DRAFT;
        }
        $payload['metadata'] = array_merge(is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [], [
            'created_by_coordinator_id' => $coordinator->id,
            'created_by_account_id' => $account->id,
        ]);
        $reunion = $this->createReunion($account->tenant_id, $payload, $account);

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_reunion_created', 'alumni_reunion', $reunion->id, null, [
            'title' => $reunion->title,
            'reunion_type' => $reunion->reunion_type,
            'status' => $reunion->status,
            'batch_id' => $batch->id,
        ]);

        return $this->show($account->tenant_id, $reunion->id);
    }

    public function findReunion(string $tenantId, string $id): AlumniReunion
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $reunion = AlumniReunion::where('tenant_id', $tenantId)->find($id);
        if (! $reunion) {
            abort(404);
        }

        return $reunion;
    }

    public function findPublicReunion(string $tenantId, string $identifier): AlumniReunion
    {
        $statuses = [
            AlumniReunion::STATUS_PUBLISHED,
            AlumniReunion::STATUS_REGISTRATION_OPEN,
            AlumniReunion::STATUS_REGISTRATION_CLOSED,
            AlumniReunion::STATUS_COMPLETED,
        ];
        $query = AlumniReunion::where('tenant_id', $tenantId)->whereIn('status', $statuses);
        if (Str::isUuid($identifier)) {
            $reunion = (clone $query)->where('id', $identifier)->first();
        } else {
            $reunion = (clone $query)->where('slug', $identifier)->first();
        }
        if (! $reunion) {
            abort(404);
        }

        return $reunion;
    }

    protected function findPhoto(string $tenantId, string $id): AlumniReunionPhoto
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $photo = AlumniReunionPhoto::where('tenant_id', $tenantId)->find($id);
        if (! $photo) {
            abort(404);
        }

        return $photo;
    }

    protected function findMemory(string $tenantId, string $id): AlumniReunionMemory
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $memory = AlumniReunionMemory::where('tenant_id', $tenantId)->find($id);
        if (! $memory) {
            abort(404);
        }

        return $memory;
    }

    protected function findCoordinator(string $tenantId, string $id): AlumniReunionCoordinator
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $coordinator = AlumniReunionCoordinator::where('tenant_id', $tenantId)->find($id);
        if (! $coordinator) {
            abort(404);
        }

        return $coordinator;
    }

    protected function requireCoordinator(AlumniAccount $account, string $batchId): AlumniReunionCoordinator
    {
        $batch = $this->findBatch($account->tenant_id, $batchId);
        $coordinator = AlumniReunionCoordinator::where('tenant_id', $account->tenant_id)
            ->where('batch_id', $batch->id)
            ->where('status', AlumniReunionCoordinator::STATUS_ACTIVE)
            ->where(function ($q) use ($account) {
                $q->where('alumni_id', $account->alumni_id)->orWhere('account_id', $account->id);
            })
            ->first();
        if (! $coordinator) {
            $this->fail('You do not have permission to manage this batch.', 'coordinator');
        }
        if (! $coordinator->relationLoaded('batch')) {
            $coordinator->load('batch');
        }

        return $coordinator;
    }

    protected function createReunion(string $tenantId, array $data, User|AlumniAccount|null $actor = null, ?AlumniBatch $forcedBatch = null): AlumniReunion
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            $this->fail('Reunion title is required.', 'title');
        }
        if (mb_strlen($title) > 200) {
            $this->fail('Reunion title must not exceed 200 characters.', 'title');
        }
        $type = (string) ($data['reunion_type'] ?? '');
        if (! isset(AlumniReunion::TYPES[$type])) {
            $this->fail('Reunion type is invalid.', 'reunion_type');
        }
        $batch = $forcedBatch;
        if (! $batch && ! empty($data['batch_id'])) {
            $batch = $this->findBatch($tenantId, (string) $data['batch_id']);
        }
        if ($type === AlumniReunion::TYPE_BATCH_REUNION && ! $batch) {
            $this->fail('Batch is required for a batch reunion.', 'batch_id');
        }
        if (empty($data['start_at'])) {
            $this->fail('Reunion start date and time is required.', 'start_at');
        }
        $startAt = Carbon::parse($data['start_at']);
        $endAt = ! empty($data['end_at']) ? Carbon::parse($data['end_at']) : null;
        if ($endAt && $endAt->lt($startAt)) {
            $this->fail('Reunion end date must be after or equal to start date.', 'end_at');
        }
        $deadline = ! empty($data['registration_deadline']) ? Carbon::parse($data['registration_deadline']) : null;
        if ($deadline && $deadline->gt($startAt)) {
            $this->fail('Registration deadline must be before the reunion start date.', 'registration_deadline');
        }
        $status = (string) ($data['status'] ?? AlumniReunion::STATUS_DRAFT);
        if (! isset(AlumniReunion::STATUSES[$status])) {
            $this->fail('Reunion status is invalid.', 'status');
        }
        $capacity = null;
        if (isset($data['capacity']) && $data['capacity'] !== null && $data['capacity'] !== '') {
            $capacity = (int) $data['capacity'];
            if ($capacity < 1) {
                $this->fail('Capacity must be at least 1.', 'capacity');
            }
        }
        $maxGuests = isset($data['max_guests']) ? (int) $data['max_guests'] : 2;
        if ($maxGuests < 0 || $maxGuests > 20) {
            $this->fail('Maximum guests must be between 0 and 20.', 'max_guests');
        }
        $feeAmount = isset($data['fee_amount']) ? round((float) $data['fee_amount'], 2) : 0.0;
        if ($feeAmount < 0) {
            $this->fail('Fee amount cannot be negative.', 'fee_amount');
        }
        $mealOptions = array_key_exists('meal_options', $data)
            ? $this->normalizeOptions($data['meal_options'], array_keys(AlumniReunion::MEAL_PREFERENCES))
            : array_keys(AlumniReunion::MEAL_PREFERENCES);
        $tshirtSizes = array_key_exists('tshirt_sizes', $data)
            ? $this->normalizeOptions($data['tshirt_sizes'], AlumniReunion::TSHIRT_SIZES)
            : AlumniReunion::TSHIRT_SIZES;
        $actorUserId = $actor instanceof User ? $actor->id : null;

        return AlumniReunion::create([
            'tenant_id' => $tenantId,
            'title' => $title,
            'slug' => $this->uniqueSlug($tenantId, $title),
            'reunion_type' => $type,
            'batch_id' => $batch?->id,
            'department_name' => $data['department_name'] ?? null,
            'description' => $data['description'] ?? null,
            'venue_name' => $data['venue_name'] ?? null,
            'venue_address' => $data['venue_address'] ?? null,
            'venue_arrangement' => $data['venue_arrangement'] ?? null,
            'start_at' => $startAt,
            'end_at' => $endAt,
            'registration_deadline' => $deadline,
            'capacity' => $capacity,
            'guest_allowed' => array_key_exists('guest_allowed', $data) ? $this->boolValue($data['guest_allowed']) : true,
            'max_guests' => $maxGuests,
            'meal_options' => $mealOptions,
            'tshirt_sizes' => $tshirtSizes,
            'fee_amount' => $feeAmount,
            'currency' => filled($data['currency'] ?? null) ? strtoupper(trim((string) $data['currency'])) : 'BDT',
            'program_schedule' => $data['program_schedule'] ?? null,
            'status' => $status,
            'cover_image_url' => $data['cover_image_url'] ?? null,
            'created_by' => $actorUserId,
            'updated_by' => $actorUserId,
            'metadata' => is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
        ]);
    }

    protected function normalizeOptions(mixed $value, array $allowed): array
    {
        if ($value === null || $value === '') {
            return $allowed;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : array_map('trim', explode(',', $value));
        }
        if (! is_array($value)) {
            return $allowed;
        }
        $selected = array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $value), fn ($v) => $v !== '')));
        $invalid = array_diff($selected, $allowed);
        if ($invalid !== []) {
            $this->fail('One or more selected options are invalid.', 'options');
        }

        return $selected ?: $allowed;
    }

    protected function generateRegistrationNumber(string $tenantId): string
    {
        for ($i = 0; $i < 20; $i++) {
            $candidate = 'REU-'.now()->format('Y').'-'.strtoupper(Str::random(6));
            $exists = AlumniReunionRegistration::where('tenant_id', $tenantId)
                ->where('registration_number', $candidate)
                ->exists();
            if (! $exists) {
                return $candidate;
            }
        }

        return 'REU-'.now()->format('YmdHis').'-'.strtoupper(Str::random(4));
    }

    protected function batchMembersPaginator(string $tenantId, string $batchId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = Alumni::where('tenant_id', $tenantId)->where('batch_id', $batchId);
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('full_name_en', 'ilike', '%'.$search.'%')
                    ->orWhere('full_name_bn', 'ilike', '%'.$search.'%')
                    ->orWhere('alumni_id', 'ilike', '%'.$search.'%')
                    ->orWhere('school_student_id', 'ilike', '%'.$search.'%');
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $paginator = $query->orderBy('full_name_en')->paginate($perPage);
        $alumniIds = collect($paginator->items())->pluck('id')->all();
        $contacts = $alumniIds === []
            ? collect()
            : AlumniContact::where('tenant_id', $tenantId)->whereIn('alumni_id', $alumniIds)->get()->keyBy('alumni_id');

        return $paginator->through(fn (Alumni $alumni) => $this->memberPayload($alumni, $contacts->get($alumni->id)));
    }

    protected function notifyBatchPortalMembers(string $tenantId, string $batchId, string $title, string $body, string $newsId): void
    {
        Alumni::where('tenant_id', $tenantId)
            ->where('batch_id', $batchId)
            ->orderBy('id')
            ->chunkById(100, function ($alumniList) use ($tenantId, $title, $body, $newsId) {
                $ids = $alumniList->pluck('id')->all();
                $accounts = AlumniAccount::where('tenant_id', $tenantId)->whereIn('alumni_id', $ids)->get();
                foreach ($accounts as $account) {
                    $this->notifyPortal(
                        $account,
                        $title,
                        $body,
                        AlumniPortalNotification::TYPE_NEWS,
                        'alumni.batch_message',
                        ['batch_news_id' => $newsId],
                        null,
                        'alumni_batch_news',
                        $newsId
                    );
                }
            });
    }

    protected function reunionPayload(AlumniReunion $reunion, bool $admin = false, bool $withDetails = false): array
    {
        $registrations = AlumniReunionRegistration::where('tenant_id', $reunion->tenant_id)
            ->where('reunion_id', $reunion->id);
        $confirmed = (clone $registrations)->where('status', AlumniReunionRegistration::STATUS_CONFIRMED)->count();
        $waitlisted = (clone $registrations)->where('status', AlumniReunionRegistration::STATUS_WAITLISTED)->count();
        $cancelled = (clone $registrations)->where('status', AlumniReunionRegistration::STATUS_CANCELLED)->count();
        $total = (clone $registrations)->count();
        $paidAmount = (clone $registrations)->where('fee_status', AlumniReunionRegistration::FEE_STATUS_PAID)->sum('fee_amount');

        $payload = [
            'id' => $reunion->id,
            'tenant_id' => $reunion->tenant_id,
            'title' => $reunion->title,
            'slug' => $reunion->slug,
            'reunion_type' => $reunion->reunion_type,
            'reunion_type_label' => AlumniReunion::TYPES[$reunion->reunion_type] ?? $reunion->reunion_type,
            'batch_id' => $reunion->batch_id,
            'batch' => $reunion->relationLoaded('batch') && $reunion->batch ? [
                'id' => $reunion->batch->id,
                'name' => $reunion->batch->name,
                'graduation_year' => $reunion->batch->graduation_year,
            ] : null,
            'department_name' => $reunion->department_name,
            'description' => $reunion->description,
            'venue_name' => $reunion->venue_name,
            'venue_address' => $reunion->venue_address,
            'venue_arrangement' => $reunion->venue_arrangement,
            'start_at' => $reunion->start_at?->toIso8601String(),
            'end_at' => $reunion->end_at?->toIso8601String(),
            'registration_deadline' => $reunion->registration_deadline?->toIso8601String(),
            'capacity' => $reunion->capacity,
            'guest_allowed' => (bool) $reunion->guest_allowed,
            'max_guests' => (int) $reunion->max_guests,
            'meal_options' => $reunion->meal_options,
            'tshirt_sizes' => $reunion->tshirt_sizes,
            'fee_amount' => (float) $reunion->fee_amount,
            'currency' => $reunion->currency,
            'program_schedule' => $reunion->program_schedule,
            'status' => $reunion->status,
            'status_label' => AlumniReunion::STATUSES[$reunion->status] ?? $reunion->status,
            'cover_image_url' => $reunion->cover_image_url,
            'stats' => [
                'total_registrations' => $total,
                'confirmed' => $confirmed,
                'waitlisted' => $waitlisted,
                'cancelled' => $cancelled,
                'seats_remaining' => $reunion->capacity !== null ? max(0, (int) $reunion->capacity - $confirmed - $waitlisted) : null,
                'paid_amount' => round((float) $paidAmount, 2),
            ],
            'created_at' => $reunion->created_at?->toIso8601String(),
        ];
        if ($admin) {
            $payload['event_id'] = $reunion->event_id;
            $payload['event'] = $reunion->relationLoaded('event') && $reunion->event ? [
                'id' => $reunion->event->id,
                'name_en' => $reunion->event->name_en,
                'code' => $reunion->event->code ?? null,
                'status' => $reunion->event->status ?? null,
            ] : null;
            $payload['created_by'] = $reunion->created_by;
            $payload['updated_by'] = $reunion->updated_by;
            $payload['metadata'] = $reunion->metadata;
        }
        if ($withDetails) {
            $registrationsList = $reunion->relationLoaded('registrations')
                ? $reunion->registrations
                : AlumniReunionRegistration::where('tenant_id', $reunion->tenant_id)->where('reunion_id', $reunion->id)->orderByDesc('created_at')->get();
            $payload['registrations'] = $registrationsList
                ->map(fn (AlumniReunionRegistration $registration) => $this->registrationPayload($registration))
                ->values()
                ->all();
            $photos = $reunion->relationLoaded('photos')
                ? $reunion->photos
                : AlumniReunionPhoto::where('tenant_id', $reunion->tenant_id)->where('reunion_id', $reunion->id)->orderByDesc('created_at')->get();
            $payload['photos'] = $photos
                ->map(fn (AlumniReunionPhoto $photo) => $this->photoPayload($photo))
                ->values()
                ->all();
            $memories = $reunion->relationLoaded('memories')
                ? $reunion->memories
                : AlumniReunionMemory::where('tenant_id', $reunion->tenant_id)->where('reunion_id', $reunion->id)->orderByDesc('created_at')->get();
            $payload['memories'] = $memories
                ->map(fn (AlumniReunionMemory $memory) => $this->memoryPayload($memory))
                ->values()
                ->all();
        } else {
            $payload['photo_count'] = AlumniReunionPhoto::where('tenant_id', $reunion->tenant_id)->where('reunion_id', $reunion->id)->where('is_approved', true)->count();
            $payload['memory_count'] = AlumniReunionMemory::where('tenant_id', $reunion->tenant_id)->where('reunion_id', $reunion->id)->where('is_approved', true)->count();
        }

        return $payload;
    }

    protected function registrationPayload(AlumniReunionRegistration $registration): array
    {
        $alumniName = null;
        if ($registration->relationLoaded('alumni') && $registration->alumni) {
            $alumniName = $registration->alumni->full_name_en ?: $registration->alumni->full_name_bn;
        }

        return [
            'id' => $registration->id,
            'reunion_id' => $registration->reunion_id,
            'alumni_id' => $registration->alumni_id,
            'account_id' => $registration->account_id,
            'alumni_name' => $alumniName,
            'registration_number' => $registration->registration_number,
            'status' => $registration->status,
            'status_label' => AlumniReunionRegistration::STATUSES[$registration->status] ?? $registration->status,
            'guest_count' => (int) $registration->guest_count,
            'guest_names' => $registration->guest_names,
            'meal_preference' => $registration->meal_preference,
            'meal_preference_label' => $registration->meal_preference
                ? (AlumniReunion::MEAL_PREFERENCES[$registration->meal_preference] ?? $registration->meal_preference)
                : null,
            'tshirt_size' => $registration->tshirt_size,
            'special_accommodation_need' => $registration->special_accommodation_need,
            'fee_amount' => (float) $registration->fee_amount,
            'fee_status' => $registration->fee_status,
            'fee_status_label' => AlumniReunionRegistration::FEE_STATUSES[$registration->fee_status] ?? $registration->fee_status,
            'payment_method' => $registration->payment_method,
            'transaction_id' => $registration->transaction_id,
            'paid_at' => $registration->paid_at?->toIso8601String(),
            'notes' => $registration->notes,
            'created_at' => $registration->created_at?->toIso8601String(),
        ];
    }

    protected function photoPayload(AlumniReunionPhoto $photo): array
    {
        return [
            'id' => $photo->id,
            'reunion_id' => $photo->reunion_id,
            'uploaded_by_alumni_id' => $photo->uploaded_by_alumni_id,
            'uploaded_by_user_id' => $photo->uploaded_by_user_id,
            'title' => $photo->title,
            'caption' => $photo->caption,
            'image_url' => $photo->image_url,
            'media_type' => $photo->media_type,
            'is_approved' => (bool) $photo->is_approved,
            'is_featured' => (bool) $photo->is_featured,
            'created_at' => $photo->created_at?->toIso8601String(),
        ];
    }

    protected function memoryPayload(AlumniReunionMemory $memory): array
    {
        return [
            'id' => $memory->id,
            'reunion_id' => $memory->reunion_id,
            'alumni_id' => $memory->alumni_id,
            'author_name' => $memory->author_name,
            'title' => $memory->title,
            'content' => $memory->content,
            'image_url' => $memory->image_url,
            'is_approved' => (bool) $memory->is_approved,
            'created_at' => $memory->created_at?->toIso8601String(),
        ];
    }

    protected function coordinatorPayload(AlumniReunionCoordinator $coordinator): array
    {
        $alumni = $coordinator->relationLoaded('alumni') ? $coordinator->alumni : null;

        return [
            'id' => $coordinator->id,
            'batch_id' => $coordinator->batch_id,
            'batch' => $coordinator->relationLoaded('batch') && $coordinator->batch ? [
                'id' => $coordinator->batch->id,
                'name' => $coordinator->batch->name,
                'graduation_year' => $coordinator->batch->graduation_year,
            ] : null,
            'alumni_id' => $coordinator->alumni_id,
            'account_id' => $coordinator->account_id,
            'alumni_name' => $alumni ? ($alumni->full_name_en ?: $alumni->full_name_bn) : null,
            'assigned_by' => $coordinator->assigned_by,
            'role_title' => $coordinator->role_title,
            'status' => $coordinator->status,
            'status_label' => AlumniReunionCoordinator::STATUSES[$coordinator->status] ?? $coordinator->status,
            'notes' => $coordinator->notes,
            'assigned_at' => $coordinator->assigned_at?->toIso8601String(),
            'created_at' => $coordinator->created_at?->toIso8601String(),
        ];
    }

    protected function batchNewsPayload(AlumniBatchNews $news): array
    {
        return [
            'id' => $news->id,
            'batch_id' => $news->batch_id,
            'batch' => $news->relationLoaded('batch') && $news->batch ? [
                'id' => $news->batch->id,
                'name' => $news->batch->name,
                'graduation_year' => $news->batch->graduation_year,
            ] : null,
            'coordinator_id' => $news->coordinator_id,
            'created_by_alumni_id' => $news->created_by_alumni_id,
            'created_by_user_id' => $news->created_by_user_id,
            'title' => $news->title,
            'content' => $news->content,
            'image_url' => $news->image_url,
            'is_published' => (bool) $news->is_published,
            'published_at' => $news->published_at?->toIso8601String(),
            'created_at' => $news->created_at?->toIso8601String(),
        ];
    }

    protected function communicationPayload(AlumniBatchCommunication $communication): array
    {
        return [
            'id' => $communication->id,
            'batch_id' => $communication->batch_id,
            'communication_type' => $communication->communication_type,
            'communication_type_label' => AlumniBatchCommunication::TYPES[$communication->communication_type] ?? $communication->communication_type,
            'channel' => $communication->channel,
            'channel_label' => AlumniBatchCommunication::CHANNELS[$communication->channel] ?? $communication->channel,
            'subject' => $communication->subject,
            'message' => $communication->message,
            'recipient_count' => (int) $communication->recipient_count,
            'sent_count' => (int) $communication->sent_count,
            'failed_count' => (int) $communication->failed_count,
            'status' => $communication->status,
            'sent_at' => $communication->sent_at?->toIso8601String(),
            'created_by' => $communication->created_by,
            'created_at' => $communication->created_at?->toIso8601String(),
        ];
    }

    protected function memberPayload(Alumni $alumni, ?AlumniContact $contact = null): array
    {
        return [
            'id' => $alumni->id,
            'alumni_id' => $alumni->alumni_id,
            'full_name_en' => $alumni->full_name_en,
            'full_name_bn' => $alumni->full_name_bn,
            'batch_id' => $alumni->batch_id,
            'graduation_year' => $alumni->graduation_year,
            'last_class_name' => $alumni->last_class_name,
            'photo_url' => $alumni->photo_url,
            'status' => $alumni->status,
            'email' => $contact?->email_personal ?: $contact?->email_professional,
            'mobile' => $contact?->mobile_primary,
            'whatsapp_number' => $contact?->whatsapp_number,
        ];
    }

    protected function uniqueSlug(string $tenantId, string $title): string
    {
        $base = Str::slug($title);
        if ($base === '') {
            $base = 'reunion';
        }
        $base = Str::limit($base, 200, '');
        $slug = $base;
        $counter = 2;
        while (AlumniReunion::where('tenant_id', $tenantId)->where('slug', $slug)->exists()) {
            $suffix = '-'.$counter;
            $slug = Str::limit($base, 220 - strlen($suffix), '').$suffix;
            $counter++;
        }

        return $slug;
    }

    protected function boolValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        return $parsed ?? false;
    }
}
