<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventVolunteer;
use App\Models\EventVolunteerApplication;
use App\Models\EventVolunteerAssignment;
use App\Models\EventVolunteerAttendance;
use App\Models\EventVolunteerBriefing;
use App\Models\EventVolunteerCertificate;
use App\Models\EventVolunteerRating;
use App\Models\EventVolunteerRecruitment;
use App\Models\EventVolunteerRole;
use App\Models\EventVolunteerShift;
use App\Models\EventVolunteerShiftSwapRequest;
use App\Models\Student;
use App\Models\StudentGuardian;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EventVolunteerService
{
    public function __construct(
        protected NotificationDispatchService $dispatcher
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function round2(float $value): float
    {
        return round($value, 2);
    }

    // ===== Recruitment =====

    public function generatePublicToken(): string
    {
        do {
            $token = Str::random(48);
        } while (EventVolunteerRecruitment::where('public_token', $token)->exists());

        return $token;
    }

    public function recruitmentFor(Event $event, ?User $actor = null): EventVolunteerRecruitment
    {
        $recruitment = EventVolunteerRecruitment::where('event_id', $event->id)->first();
        if ($recruitment) {
            return $recruitment;
        }

        return EventVolunteerRecruitment::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'public_token' => $this->generatePublicToken(),
            'status' => EventVolunteerRecruitment::STATUS_DRAFT,
            'notice_title' => 'Call for Volunteers - '.$event->name_en,
            'notice_body' => 'We are looking for enthusiastic volunteers to help make this event a success.',
            'max_volunteers' => null,
            'created_by' => $actor?->id,
        ]);
    }

    public function isAccepting(EventVolunteerRecruitment $recruitment, ?Carbon $now = null): bool
    {
        $now = $now ?? now();
        if ($recruitment->status !== EventVolunteerRecruitment::STATUS_OPEN) {
            return false;
        }
        if ($recruitment->application_deadline && $now->gt($recruitment->application_deadline)) {
            return false;
        }

        return true;
    }

    public function recruitmentPayload(EventVolunteerRecruitment $recruitment, bool $withStats = true): array
    {
        $payload = [
            'id' => $recruitment->id,
            'event_id' => $recruitment->event_id,
            'public_token' => $recruitment->public_token,
            'status' => $recruitment->status,
            'is_accepting' => $this->isAccepting($recruitment),
            'notice_title' => $recruitment->notice_title,
            'notice_body' => $recruitment->notice_body,
            'application_deadline' => $recruitment->application_deadline?->toIso8601String(),
            'max_volunteers' => $recruitment->max_volunteers,
            'notice_sent_at' => $recruitment->notice_sent_at?->toIso8601String(),
            'notice_recipients_count' => (int) $recruitment->notice_recipients_count,
            'created_by' => $recruitment->created_by,
            'created_at' => $recruitment->created_at?->toIso8601String(),
        ];

        if ($withStats) {
            $apps = EventVolunteerApplication::where('event_id', $recruitment->event_id)->get();
            $payload['stats'] = [
                'total_applications' => $apps->count(),
                'pending' => $apps->where('status', EventVolunteerApplication::STATUS_PENDING)->count(),
                'selected' => $apps->where('status', EventVolunteerApplication::STATUS_SELECTED)->count(),
                'waitlisted' => $apps->where('status', EventVolunteerApplication::STATUS_WAITLISTED)->count(),
                'rejected' => $apps->where('status', EventVolunteerApplication::STATUS_REJECTED)->count(),
                'withdrawn' => $apps->where('status', EventVolunteerApplication::STATUS_WITHDRAWN)->count(),
                'remaining_capacity' => $recruitment->max_volunteers !== null
                    ? max(0, (int) $recruitment->max_volunteers - $apps->where('status', EventVolunteerApplication::STATUS_SELECTED)->count())
                    : null,
            ];
        }

        return $payload;
    }

    public function saveRecruitment(Event $event, array $data, User $actor): EventVolunteerRecruitment
    {
        $recruitment = $this->recruitmentFor($event, $actor);
        $fields = ['status', 'notice_title', 'notice_body', 'application_deadline', 'max_volunteers'];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        if (empty($recruitment->created_by)) {
            $update['created_by'] = $actor->id;
        }
        $recruitment->update($update);

        return $recruitment->fresh();
    }

    public function sharePayload(Event $event, ?EventVolunteerRecruitment $recruitment = null): array
    {
        $recruitment = $recruitment ?? $this->recruitmentFor($event);
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $url = $base.'/public/events/'.$event->tenant?->slug.'/volunteer/'.$recruitment->public_token;

        return array_merge($this->recruitmentPayload($recruitment), [
            'public_url' => $url,
            'qr_payload' => json_encode([
                'type' => 'volunteer_recruitment',
                'tenant_id' => $event->tenant_id,
                'event_id' => $event->id,
                'event_code' => $event->code,
                'token' => $recruitment->public_token,
            ]),
            'application_form_fields' => [
                'name', 'phone', 'email', 'availability', 'preferred_role', 'previous_experience',
                'special_skills', 'emergency_contact_name', 'emergency_contact_phone', 'tshirt_size',
            ],
            'availability_options' => collect(EventVolunteerApplication::AVAILABILITIES)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'preferred_role_options' => collect(EventVolunteerApplication::PREFERRED_ROLES)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
        ]);
    }

    public function sendRecruitmentNotice(Event $event, User $actor, array $data): array
    {
        $recruitment = $this->recruitmentFor($event, $actor);
        $channels = $data['channels'] ?? ['email', 'sms', 'push'];
        $channels = array_values(array_intersect($channels, ['email', 'sms', 'push']));
        if (! $channels) {
            $this->fail('channels', 'Select at least one notification channel.');
        }

        $usersQuery = User::where('tenant_id', $event->tenant_id);
        if (! empty($data['user_ids']) && is_array($data['user_ids'])) {
            $usersQuery->whereIn('id', $data['user_ids']);
        } else {
            $audience = $data['audience'] ?? 'all';
            if ($audience === 'students') {
                $usersQuery->where('user_type', 'student');
            } elseif ($audience === 'staff') {
                $usersQuery->whereIn('user_type', ['staff', 'teacher']);
            }
        }
        $users = $usersQuery->get();

        $noticeTitle = $data['notice_title'] ?? $recruitment->notice_title ?? ('Call for Volunteers - '.$event->name_en);
        $noticeBody = $data['notice_body'] ?? $recruitment->notice_body ?? 'We are looking for volunteers for this event.';
        $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        $link = $base.'/public/events/'.$event->tenant?->slug.'/volunteer/'.$recruitment->public_token;

        $variables = [
            'volunteer_name' => '',
            'event_name' => $event->name_en,
            'event_code' => $event->code,
            'notice_title' => $noticeTitle,
            'message' => $noticeBody,
            'deadline' => $recruitment->application_deadline?->format('d M Y, h:i A') ?? 'Open until filled',
            'application_link' => $link,
            'event_date' => $event->start_at?->format('d M Y, h:i A') ?? '',
            'subject' => $noticeTitle,
        ];

        $recipientsCount = 0;
        $queuedCount = 0;
        foreach ($users as $user) {
            $any = false;
            foreach ($channels as $channel) {
                $vars = array_merge($variables, ['volunteer_name' => $user->name_en ?? $user->name_bn ?? 'Volunteer']);
                if ($this->queueForRecipient($event->tenant_id, 'event.volunteer.recruitment_notice', $channel, $vars, $user->email, $user->phone ?? null, $user->id)) {
                    $queuedCount++;
                    $any = true;
                }
            }
            if ($any) {
                $recipientsCount++;
            }
        }

        $recruitment->update([
            'notice_title' => $noticeTitle,
            'notice_body' => $noticeBody,
            'notice_sent_at' => now(),
            'notice_recipients_count' => $recipientsCount,
        ]);

        return [
            'message' => 'Recruitment notice sent to '.$recipientsCount.' recipient(s).',
            'recipients_count' => $recipientsCount,
            'queued_count' => $queuedCount,
            'audience_total' => $users->count(),
        ];
    }

    private function queueForRecipient(
        string $tenantId,
        string $eventKey,
        string $channel,
        array $variables,
        ?string $email,
        ?string $phone,
        ?string $userId,
        string $recipientType = 'user'
    ): bool {
        if ($channel === 'email' && (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL))) {
            return false;
        }
        if ($channel === 'sms' && ! $phone) {
            return false;
        }
        if ($channel === 'push' && ! $userId) {
            return false;
        }

        try {
            $notification = $this->dispatcher->queue(
                $tenantId,
                $eventKey,
                $channel,
                $variables,
                $userId,
                $userId ? $recipientType : 'event_volunteer',
                $phone,
                $email
            );

            return $notification !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    // ===== Public Recruitment & Application =====

    public function findRecruitmentByToken(Tenant $tenant, string $token): EventVolunteerRecruitment
    {
        $recruitment = EventVolunteerRecruitment::where('tenant_id', $tenant->id)
            ->where('public_token', $token)->first();
        if (! $recruitment) {
            $this->fail('token', 'Volunteer recruitment form not found.');
        }

        return $recruitment;
    }

    public function publicRecruitmentPayload(Tenant $tenant, string $token): array
    {
        $recruitment = $this->findRecruitmentByToken($tenant, $token);
        if (! $this->isAccepting($recruitment)) {
            $this->fail('recruitment', 'Volunteer applications are currently closed.');
        }
        $recruitment->loadMissing('event');

        return [
            'recruitment' => [
                'id' => $recruitment->id,
                'status' => $recruitment->status,
                'notice_title' => $recruitment->notice_title,
                'notice_body' => $recruitment->notice_body,
                'application_deadline' => $recruitment->application_deadline?->toIso8601String(),
                'max_volunteers' => $recruitment->max_volunteers,
            ],
            'event' => [
                'id' => $recruitment->event?->id,
                'name_en' => $recruitment->event?->name_en,
                'code' => $recruitment->event?->code,
                'start_at' => $recruitment->event?->start_at?->toIso8601String(),
                'end_at' => $recruitment->event?->end_at?->toIso8601String(),
                'venue_name' => $recruitment->event?->venue_name,
                'venue_address' => $recruitment->event?->venue_address,
            ],
            'school' => [
                'name' => $tenant->name_en,
                'logo_url' => $tenant->logo_url,
            ],
            'availability_options' => collect(EventVolunteerApplication::AVAILABILITIES)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'preferred_role_options' => collect(EventVolunteerApplication::PREFERRED_ROLES)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
        ];
    }

    public function prefillForUser(Event $event, User $user): array
    {
        $student = $this->resolveStudentByUserId($event->tenant_id, $user);
        $guardian = $student ? StudentGuardian::where('student_id', $student->id)->orderByDesc('is_primary')->first() : null;

        return [
            'name' => $student ? ($student->name_en ?: $student->name_bn) : ($user->name_en ?? $user->name_bn),
            'phone' => $student ? ($student->mobile ?: $guardian?->mobile) : $user->phone,
            'email' => $student ? ($student->email ?: $user->email) : $user->email,
            'photo_url' => $student?->photo_url,
            'user_id' => $user->id,
            'student_id' => $student?->id,
            'emergency_contact_name' => $guardian?->name_en,
            'emergency_contact_phone' => $guardian?->mobile,
            'availability_options' => collect(EventVolunteerApplication::AVAILABILITIES)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
            'preferred_role_options' => collect(EventVolunteerApplication::PREFERRED_ROLES)
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values()->all(),
        ];
    }

    private function resolveStudentByUserId(string $tenantId, User $user): ?Student
    {
        if ($user->profile_id) {
            $student = Student::where('tenant_id', $tenantId)->where('id', $user->profile_id)->first();
            if ($student) {
                return $student;
            }
        }
        if ($user->email) {
            return Student::where('tenant_id', $tenantId)->where('email', $user->email)->first();
        }

        return null;
    }

    public function generateVolunteerCode(string $tenantId): string
    {
        $prefix = 'VOL-'.now()->format('Y').'-';
        $codes = EventVolunteer::where('tenant_id', $tenantId)
            ->where('volunteer_code', 'like', $prefix.'%')->pluck('volunteer_code');
        $max = 0;
        foreach ($codes as $code) {
            $seq = (int) substr((string) $code, strlen($prefix));
            if ($seq > $max) {
                $max = $seq;
            }
        }
        $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        while (EventVolunteer::where('tenant_id', $tenantId)->where('volunteer_code', $candidate)->exists()) {
            $max++;
            $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function generateVolunteerQr(): string
    {
        do {
            $raw = Str::random(32);
            $qr = 'VOL.'.$raw.'.'.hash_hmac('sha256', $raw, (string) config('app.key'));
        } while (EventVolunteer::where('qr_code', $qr)->exists());

        return $qr;
    }

    public function findOrCreateVolunteer(Event $event, array $data, ?User $user = null, ?Student $student = null): EventVolunteer
    {
        $tenantId = $event->tenant_id;
        $email = isset($data['email']) ? trim((string) $data['email']) : null;
        $phone = isset($data['phone']) ? trim((string) $data['phone']) : null;

        $query = EventVolunteer::where('tenant_id', $tenantId);
        $query->where(function ($q) use ($user, $student, $email, $phone) {
            if ($user) {
                $q->orWhere('user_id', $user->id);
            }
            if ($student) {
                $q->orWhere('student_id', $student->id);
            }
            if ($email) {
                $q->orWhere('email', $email);
            }
            if ($phone) {
                $q->orWhere('phone', $phone);
            }
        });

        $volunteer = ($user || $student || $email || $phone) ? $query->first() : null;
        if ($volunteer) {
            $update = [];
            if (! $volunteer->user_id && $user) {
                $update['user_id'] = $user->id;
            }
            if (! $volunteer->student_id && $student) {
                $update['student_id'] = $student->id;
            }
            if (! $volunteer->email && $email) {
                $update['email'] = $email;
            }
            if (! $volunteer->phone && $phone) {
                $update['phone'] = $phone;
            }
            if (! $volunteer->photo_url && ! empty($data['photo_url'])) {
                $update['photo_url'] = $data['photo_url'];
            }
            if ($update) {
                $volunteer->update($update);
            }

            return $volunteer->fresh();
        }

        return EventVolunteer::create([
            'tenant_id' => $tenantId,
            'user_id' => $user?->id,
            'student_id' => $student?->id,
            'name' => $data['name'] ?? $user?->name_en ?? $user?->name_bn ?? 'Volunteer',
            'email' => $email,
            'phone' => $phone,
            'photo_url' => $data['photo_url'] ?? $student?->photo_url ?? null,
            'volunteer_code' => $this->generateVolunteerCode($tenantId),
            'qr_code' => $this->generateVolunteerQr(),
            'barcode' => 'VBC'.strtoupper(bin2hex(random_bytes(8))),
        ]);
    }

    public function apply(Event $event, array $data, ?User $actor = null, bool $public = false): array
    {
        $recruitment = $this->recruitmentFor($event, $public ? null : $actor);
        if (! $this->isAccepting($recruitment)) {
            $this->fail('recruitment', 'Volunteer applications are currently closed.');
        }

        $user = $public ? null : $actor;
        $student = $user ? $this->resolveStudentByUserId($event->tenant_id, $user) : null;
        if (! $public && $user) {
            $prefill = $this->prefillForUser($event, $user);
            foreach (['name', 'phone', 'email', 'photo_url'] as $field) {
                if (empty($data[$field]) && ! empty($prefill[$field])) {
                    $data[$field] = $prefill[$field];
                }
            }
        }

        if (empty($data['name'])) {
            $this->fail('name', 'Volunteer name is required.');
        }
        if (empty($data['phone']) && empty($data['email'])) {
            $this->fail('phone', 'Mobile number or email is required.');
        }

        $volunteer = $this->findOrCreateVolunteer($event, $data, $user, $student);

        $duplicate = EventVolunteerApplication::where('event_id', $event->id)
            ->whereIn('status', [
                EventVolunteerApplication::STATUS_PENDING,
                EventVolunteerApplication::STATUS_SELECTED,
                EventVolunteerApplication::STATUS_WAITLISTED,
            ])
            ->where(function ($q) use ($volunteer, $data) {
                $q->where('volunteer_id', $volunteer->id);
                if (! empty($data['email'])) {
                    $q->orWhere('email', $data['email']);
                }
                if (! empty($data['phone'])) {
                    $q->orWhere('phone', $data['phone']);
                }
            })
            ->exists();
        if ($duplicate) {
            $this->fail('application', 'An active volunteer application already exists for this event.');
        }

        $availability = $data['availability'] ?? EventVolunteerApplication::AVAILABILITY_ALL_DAYS;
        if (! array_key_exists($availability, EventVolunteerApplication::AVAILABILITIES)) {
            $availability = EventVolunteerApplication::AVAILABILITY_ALL_DAYS;
        }
        $preferredRole = $data['preferred_role'] ?? 'any_role';
        if (! array_key_exists($preferredRole, EventVolunteerApplication::PREFERRED_ROLES)) {
            $preferredRole = 'any_role';
        }

        $application = EventVolunteerApplication::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'recruitment_id' => $recruitment->id,
            'volunteer_id' => $volunteer->id,
            'user_id' => $user?->id ?? $volunteer->user_id,
            'student_id' => $student?->id ?? $volunteer->student_id,
            'name' => $data['name'],
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'photo_url' => $data['photo_url'] ?? $volunteer->photo_url,
            'availability' => $availability,
            'preferred_role' => $preferredRole,
            'previous_experience' => $data['previous_experience'] ?? null,
            'special_skills' => $data['special_skills'] ?? null,
            'emergency_contact_name' => $data['emergency_contact_name'] ?? null,
            'emergency_contact_phone' => $data['emergency_contact_phone'] ?? null,
            'tshirt_size' => $data['tshirt_size'] ?? null,
            'status' => EventVolunteerApplication::STATUS_PENDING,
            'source' => $public ? EventVolunteerApplication::SOURCE_PUBLIC : EventVolunteerApplication::SOURCE_INTERNAL,
            'submitted_at' => now(),
        ]);

        return [
            'message' => 'Volunteer application submitted successfully.',
            'application' => $this->applicationPayload($application->fresh(), true),
        ];
    }

    // ===== Applications =====

    public function applicationPayload(EventVolunteerApplication $application, bool $includeInsights = false): array
    {
        $application->loadMissing(['volunteer', 'event', 'assignments']);
        $payload = [
            'id' => $application->id,
            'event_id' => $application->event_id,
            'recruitment_id' => $application->recruitment_id,
            'volunteer_id' => $application->volunteer_id,
            'volunteer_code' => $application->volunteer?->volunteer_code,
            'user_id' => $application->user_id,
            'student_id' => $application->student_id,
            'name' => $application->name,
            'phone' => $application->phone,
            'email' => $application->email,
            'photo_url' => $application->photo_url,
            'availability' => $application->availability,
            'availability_label' => EventVolunteerApplication::AVAILABILITIES[$application->availability] ?? $application->availability,
            'preferred_role' => $application->preferred_role,
            'preferred_role_label' => EventVolunteerApplication::PREFERRED_ROLES[$application->preferred_role] ?? $application->preferred_role,
            'previous_experience' => $application->previous_experience,
            'special_skills' => $application->special_skills,
            'emergency_contact_name' => $application->emergency_contact_name,
            'emergency_contact_phone' => $application->emergency_contact_phone,
            'tshirt_size' => $application->tshirt_size,
            'status' => $application->status,
            'waitlist_position' => $application->waitlist_position,
            'review_notes' => $application->review_notes,
            'reviewed_by' => $application->reviewed_by,
            'reviewed_at' => $application->reviewed_at?->toIso8601String(),
            'selection_notified_at' => $application->selection_notified_at?->toIso8601String(),
            'source' => $application->source,
            'submitted_at' => $application->submitted_at?->toIso8601String(),
            'active_assignment' => $application->assignments
                ->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED])
                ->first()?->id,
        ];

        if ($includeInsights && $application->volunteer) {
            $payload['insights'] = $this->volunteerInsights($application->volunteer, $application->event_id);
        }

        return $payload;
    }

    public function listApplications(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventVolunteerApplication::where('event_id', $event->id)
            ->with(['volunteer', 'assignments'])
            ->orderByDesc('submitted_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['preferred_role'])) {
            $query->where('preferred_role', $filters['preferred_role']);
        }
        if (! empty($filters['availability'])) {
            $query->where('availability', $filters['availability']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhere('special_skills', 'like', '%'.$search.'%');
            });
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventVolunteerApplication $app) => $this->applicationPayload($app));

        return $paginator;
    }

    public function findApplication(Event $event, string $id): EventVolunteerApplication
    {
        $application = EventVolunteerApplication::where('event_id', $event->id)->find($id);
        if (! $application) {
            $this->fail('application', 'Volunteer application not found for this event.');
        }

        return $application;
    }

    public function showApplication(EventVolunteerApplication $application): array
    {
        $application->loadMissing(['volunteer', 'event', 'assignments', 'reviewer']);
        $payload = $this->applicationPayload($application, true);
        $payload['assignment_history'] = $application->assignments->map(fn (EventVolunteerAssignment $a) => $this->assignmentPayload($a))->values()->all();

        return $payload;
    }

    public function reviewApplication(EventVolunteerApplication $application, array $data, User $actor): array
    {
        $action = $data['action'] ?? null;
        if (! in_array($action, ['select', 'reject', 'waitlist'], true)) {
            $this->fail('action', 'Action must be select, reject or waitlist.');
        }

        $application = DB::transaction(function () use ($application, $action, $data, $actor) {
            $locked = EventVolunteerApplication::whereKey($application->id)->lockForUpdate()->first();
            if (! $locked) {
                $this->fail('application', 'Volunteer application not found.');
            }
            if (in_array($locked->status, [EventVolunteerApplication::STATUS_WITHDRAWN], true)) {
                $this->fail('application', 'Withdrawn applications cannot be reviewed.');
            }

            $recruitment = $this->recruitmentFor(Event::findOrFail($locked->event_id));
            $update = [
                'review_notes' => $data['notes'] ?? $locked->review_notes,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ];

            if ($action === 'select') {
                if ($recruitment->max_volunteers !== null) {
                    $selected = EventVolunteerApplication::where('event_id', $locked->event_id)
                        ->where('status', EventVolunteerApplication::STATUS_SELECTED)
                        ->where('id', '!=', $locked->id)->count();
                    if ($selected >= (int) $recruitment->max_volunteers) {
                        $this->fail('max_volunteers', 'Maximum volunteer limit reached. Use waitlist instead.');
                    }
                }
                $update['status'] = EventVolunteerApplication::STATUS_SELECTED;
                $update['waitlist_position'] = null;
            } elseif ($action === 'reject') {
                $update['status'] = EventVolunteerApplication::STATUS_REJECTED;
                $update['waitlist_position'] = null;
            } else {
                $maxPos = (int) EventVolunteerApplication::where('event_id', $locked->event_id)
                    ->where('status', EventVolunteerApplication::STATUS_WAITLISTED)->max('waitlist_position');
                $update['status'] = EventVolunteerApplication::STATUS_WAITLISTED;
                $update['waitlist_position'] = $maxPos + 1;
            }

            $locked->update($update);

            return $locked->fresh();
        });

        $notified = $this->notifyApplicationStatus($application);
        $messages = [
            'select' => 'Application selected. Confirmation notification queued.',
            'reject' => 'Application rejected. Polite rejection notification queued.',
            'waitlist' => 'Application added to waitlist. Notification queued.',
        ];

        return [
            'message' => $messages[$action].($notified ? '' : ' (no channel could be queued)'),
            'notified' => $notified > 0,
            'application' => $this->applicationPayload($application->fresh(), true),
        ];
    }

    public function notifyApplicationStatus(EventVolunteerApplication $application): int
    {
        $application->loadMissing(['event', 'volunteer']);
        $event = $application->event;
        $key = match ($application->status) {
            EventVolunteerApplication::STATUS_SELECTED => 'event.volunteer.selected',
            EventVolunteerApplication::STATUS_REJECTED => 'event.volunteer.rejected',
            EventVolunteerApplication::STATUS_WAITLISTED => 'event.volunteer.waitlisted',
            default => null,
        };
        if (! $key || ! $event) {
            return 0;
        }

        $message = match ($application->status) {
            EventVolunteerApplication::STATUS_SELECTED => 'Congratulations! You have been selected as a volunteer for '.$event->name_en.'.',
            EventVolunteerApplication::STATUS_REJECTED => 'Thank you for applying to volunteer for '.$event->name_en.'. We appreciate your interest, but we are unable to offer you a position for this event.',
            default => 'You are on the volunteer waiting list (position '.$application->waitlist_position.') for '.$event->name_en.'.',
        };

        $variables = [
            'volunteer_name' => $application->name,
            'event_name' => $event->name_en,
            'event_code' => $event->code,
            'event_date' => $event->start_at?->format('d M Y, h:i A') ?? '',
            'role' => EventVolunteerApplication::PREFERRED_ROLES[$application->preferred_role] ?? $application->preferred_role,
            'waitlist_position' => (string) ($application->waitlist_position ?? ''),
            'message' => $message,
            'subject' => $event->name_en.' Volunteer Application Update',
        ];

        $queued = 0;
        foreach (['email', 'sms', 'push'] as $channel) {
            if ($this->queueForRecipient($application->tenant_id, $key, $channel, $variables, $application->email, $application->phone, $application->user_id)) {
                $queued++;
            }
        }
        if ($queued > 0) {
            $application->update(['selection_notified_at' => now()]);
        }

        return $queued;
    }

    public function withdrawApplication(EventVolunteerApplication $application): array
    {
        if (in_array($application->status, [EventVolunteerApplication::STATUS_WITHDRAWN, EventVolunteerApplication::STATUS_REJECTED], true)) {
            $this->fail('application', 'This application cannot be withdrawn.');
        }
        $application->update(['status' => EventVolunteerApplication::STATUS_WITHDRAWN, 'waitlist_position' => null]);

        return [
            'message' => 'Volunteer application withdrawn.',
            'application' => $this->applicationPayload($application->fresh(), true),
        ];
    }

    // ===== Volunteer Profiles / Insights =====

    public function volunteerInsights(EventVolunteer $volunteer, ?string $excludeEventId = null): array
    {
        $applications = EventVolunteerApplication::where('volunteer_id', $volunteer->id)
            ->with('event:id,name_en,code,start_at')
            ->orderByDesc('submitted_at')->get();
        $assignmentEventIds = EventVolunteerAssignment::where('volunteer_id', $volunteer->id)->pluck('event_id');
        $certEventIds = EventVolunteerCertificate::where('volunteer_id', $volunteer->id)->pluck('event_id');
        $eventIds = $applications->pluck('event_id')->merge($assignmentEventIds)->merge($certEventIds)->unique()->values();
        if ($excludeEventId) {
            $eventIds = $eventIds->reject(fn ($id) => $id === $excludeEventId)->values();
        }
        $pastEvents = $eventIds->count();

        $totalHours = $this->round2((float) EventVolunteerAttendance::where('volunteer_id', $volunteer->id)->sum('worked_hours'));
        $ratings = EventVolunteerRating::where('volunteer_id', $volunteer->id)->get();
        $avgRating = $ratings->count() ? $this->round2((float) $ratings->avg('overall')) : null;
        $certificatesCount = EventVolunteerCertificate::where('volunteer_id', $volunteer->id)->count();

        $badges = [];
        if ($pastEvents >= 1) {
            $badges[] = ['key' => 'first_timer', 'label' => 'First Timer'];
        }
        if ($pastEvents >= 5) {
            $badges[] = ['key' => 'regular', 'label' => 'Regular Volunteer'];
        }
        if ($pastEvents >= 10) {
            $badges[] = ['key' => 'super', 'label' => 'Super Volunteer'];
        }

        $hoursByEvent = EventVolunteerAttendance::where('volunteer_id', $volunteer->id)
            ->selectRaw('event_id, SUM(worked_hours) as total_hours')
            ->groupBy('event_id')->pluck('total_hours', 'event_id');
        $ratingByEvent = $ratings->groupBy('event_id')->map(fn ($rows) => $this->round2((float) $rows->avg('overall')));

        $history = $applications->map(function (EventVolunteerApplication $app) use ($hoursByEvent, $ratingByEvent) {
            return [
                'event_id' => $app->event_id,
                'event_name' => $app->event?->name_en,
                'event_code' => $app->event?->code,
                'event_date' => $app->event?->start_at?->toIso8601String(),
                'application_status' => $app->status,
                'preferred_role' => $app->preferred_role,
                'preferred_role_label' => EventVolunteerApplication::PREFERRED_ROLES[$app->preferred_role] ?? $app->preferred_role,
                'hours' => $this->round2((float) ($hoursByEvent[$app->event_id] ?? 0)),
                'rating' => $ratingByEvent[$app->event_id] ?? null,
            ];
        })->values()->all();

        return [
            'past_events' => $pastEvents,
            'total_hours' => $totalHours,
            'average_rating' => $avgRating,
            'ratings_count' => $ratings->count(),
            'certificates_count' => $certificatesCount,
            'badges' => $badges,
            'high_performer' => $avgRating !== null && $avgRating >= 4.5,
            'priority' => $avgRating !== null && $avgRating >= 4.5 ? 'high' : ($pastEvents >= 1 ? 'normal' : 'new'),
            'history' => $history,
        ];
    }

    public function volunteerPayload(EventVolunteer $volunteer, bool $detailed = false): array
    {
        $payload = [
            'id' => $volunteer->id,
            'user_id' => $volunteer->user_id,
            'student_id' => $volunteer->student_id,
            'name' => $volunteer->name,
            'email' => $volunteer->email,
            'phone' => $volunteer->phone,
            'photo_url' => $volunteer->photo_url,
            'volunteer_code' => $volunteer->volunteer_code,
            'qr_code' => $volunteer->qr_code,
            'barcode' => $volunteer->barcode,
            'first_volunteered_at' => $volunteer->first_volunteered_at?->toIso8601String(),
            'last_volunteered_at' => $volunteer->last_volunteered_at?->toIso8601String(),
            'notes' => $volunteer->notes,
            'insights' => $this->volunteerInsights($volunteer),
            'created_at' => $volunteer->created_at?->toIso8601String(),
        ];

        if ($detailed) {
            $payload['certificates'] = EventVolunteerCertificate::where('volunteer_id', $volunteer->id)
                ->orderByDesc('issue_date')->get()
                ->map(fn (EventVolunteerCertificate $c) => $this->certificatePayload($c))->values()->all();
            $payload['ratings'] = EventVolunteerRating::where('volunteer_id', $volunteer->id)
                ->with('event:id,name_en,code')->orderByDesc('rated_at')->get()
                ->map(fn (EventVolunteerRating $r) => $this->ratingPayload($r))->values()->all();
        }

        return $payload;
    }

    public function listVolunteers(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventVolunteer::where('tenant_id', $tenantId)->orderByDesc('created_at');
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhere('volunteer_code', 'like', '%'.$search.'%');
            });
        }
        if (! empty($filters['badge'])) {
            $ids = EventVolunteer::where('tenant_id', $tenantId)->pluck('id');
            $filtered = $ids->filter(function ($id) use ($filters) {
                $v = EventVolunteer::find($id);
                if (! $v) {
                    return false;
                }
                $badges = collect($this->volunteerInsights($v)['badges'])->pluck('key')->all();

                return in_array($filters['badge'], $badges, true);
            })->values();
            $query->whereIn('id', $filtered->all() ?: ['00000000-0000-0000-0000-000000000000']);
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventVolunteer $v) => $this->volunteerPayload($v));

        return $paginator;
    }

    public function findVolunteer(string $tenantId, string $id): EventVolunteer
    {
        $volunteer = EventVolunteer::where('tenant_id', $tenantId)->find($id);
        if (! $volunteer) {
            $this->fail('volunteer', 'Volunteer profile not found.');
        }

        return $volunteer;
    }

    // ===== Volunteer Roles =====

    public function listRoles(Event $event): array
    {
        return EventVolunteerRole::where('event_id', $event->id)
            ->orderBy('sort_order')->orderBy('name')->get()
            ->map(fn (EventVolunteerRole $role) => $this->rolePayload($role))
            ->values()->all();
    }

    public function findRole(Event $event, string $id): EventVolunteerRole
    {
        $role = EventVolunteerRole::where('event_id', $event->id)->find($id);
        if (! $role) {
            $this->fail('role', 'Volunteer role not found for this event.');
        }

        return $role;
    }

    public function roleCoverage(EventVolunteerRole $role): array
    {
        $counts = EventVolunteerAssignment::where('role_id', $role->id)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $accepted = (int) ($counts[EventVolunteerAssignment::STATUS_ACCEPTED] ?? 0)
            + (int) ($counts[EventVolunteerAssignment::STATUS_COMPLETED] ?? 0);
        $pending = (int) ($counts[EventVolunteerAssignment::STATUS_PENDING] ?? 0);
        $needed = (int) $role->number_needed;
        $gap = $needed > 0 ? max(0, $needed - $accepted) : 0;

        return [
            'number_needed' => $needed,
            'accepted_count' => $accepted,
            'pending_count' => $pending,
            'declined_count' => (int) ($counts[EventVolunteerAssignment::STATUS_DECLINED] ?? 0),
            'gap' => $gap,
            'coverage_percent' => $needed > 0 ? min(100, (int) round($accepted / $needed * 100)) : 100,
            'status_color' => $gap > 0 ? 'red' : 'green',
            'is_gap' => $gap > 0,
        ];
    }

    public function rolePayload(EventVolunteerRole $role): array
    {
        $role->loadMissing('supervisor:id,name_en,name_bn,email,phone');
        $coverage = $this->roleCoverage($role);

        return [
            'id' => $role->id,
            'event_id' => $role->event_id,
            'name' => $role->name,
            'responsibilities' => $role->responsibilities,
            'required_skills' => $role->required_skills,
            'number_needed' => (int) $role->number_needed,
            'shift' => $role->shift,
            'location' => $role->location,
            'supervisor_id' => $role->supervisor_id,
            'supervisor_name' => $role->supervisor_name ?: ($role->supervisor?->name_en ?? $role->supervisor?->name_bn),
            'supervisor_contact' => $role->supervisor?->phone ?: $role->supervisor?->email,
            'dress_code' => $role->dress_code,
            'special_instructions' => $role->special_instructions,
            'sort_order' => (int) $role->sort_order,
            'coverage' => $coverage,
            'created_at' => $role->created_at?->toIso8601String(),
        ];
    }

    public function createRole(Event $event, User $actor, array $data): EventVolunteerRole
    {
        if (! empty($data['supervisor_id'])) {
            $exists = User::where('tenant_id', $event->tenant_id)->where('id', $data['supervisor_id'])->exists();
            if (! $exists) {
                $this->fail('supervisor_id', 'Supervisor not found in this school.');
            }
        }

        return EventVolunteerRole::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'name' => $data['name'],
            'responsibilities' => $data['responsibilities'] ?? null,
            'required_skills' => $data['required_skills'] ?? null,
            'number_needed' => $data['number_needed'] ?? 0,
            'shift' => $data['shift'] ?? null,
            'location' => $data['location'] ?? null,
            'supervisor_id' => $data['supervisor_id'] ?? null,
            'supervisor_name' => $data['supervisor_name'] ?? null,
            'dress_code' => $data['dress_code'] ?? null,
            'special_instructions' => $data['special_instructions'] ?? null,
            'sort_order' => $data['sort_order'] ?? 0,
            'created_by' => $actor->id,
        ]);
    }

    public function updateRole(EventVolunteerRole $role, array $data): EventVolunteerRole
    {
        if (! empty($data['supervisor_id'])) {
            $exists = User::where('tenant_id', $role->tenant_id)->where('id', $data['supervisor_id'])->exists();
            if (! $exists) {
                $this->fail('supervisor_id', 'Supervisor not found in this school.');
            }
        }
        $fields = [
            'name', 'responsibilities', 'required_skills', 'number_needed', 'shift', 'location',
            'supervisor_id', 'supervisor_name', 'dress_code', 'special_instructions', 'sort_order',
        ];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        $role->update($update);

        return $role->fresh();
    }

    public function deleteRole(EventVolunteerRole $role): void
    {
        if (EventVolunteerAssignment::where('role_id', $role->id)->exists()) {
            $this->fail('role', 'This role has volunteer assignments and cannot be deleted.');
        }
        $role->delete();
    }

    // ===== Assignments =====

    public function assignmentPayload(EventVolunteerAssignment $assignment): array
    {
        $assignment->loadMissing(['role', 'volunteer', 'application', 'shift', 'assigner:id,name_en,name_bn']);

        return [
            'id' => $assignment->id,
            'event_id' => $assignment->event_id,
            'role_id' => $assignment->role_id,
            'role_name' => $assignment->role?->name,
            'volunteer_id' => $assignment->volunteer_id,
            'volunteer' => $assignment->volunteer ? [
                'id' => $assignment->volunteer->id,
                'name' => $assignment->volunteer->name,
                'email' => $assignment->volunteer->email,
                'phone' => $assignment->volunteer->phone,
                'photo_url' => $assignment->volunteer->photo_url,
                'volunteer_code' => $assignment->volunteer->volunteer_code,
            ] : null,
            'application_id' => $assignment->application_id,
            'shift_id' => $assignment->shift_id,
            'shift' => $assignment->shift ? $this->shiftPayload($assignment->shift) : null,
            'status' => $assignment->status,
            'assigned_at' => $assignment->assigned_at?->toIso8601String(),
            'responded_at' => $assignment->responded_at?->toIso8601String(),
            'decline_reason' => $assignment->decline_reason,
            'reporting_time' => $assignment->reporting_time?->toIso8601String(),
            'assigned_by' => $assignment->assigned_by,
            'notification_sent_at' => $assignment->notification_sent_at?->toIso8601String(),
            'absent_alert_sent_at' => $assignment->absent_alert_sent_at?->toIso8601String(),
            'notes' => $assignment->notes,
            'created_at' => $assignment->created_at?->toIso8601String(),
        ];
    }

    public function listAssignments(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventVolunteerAssignment::where('event_id', $event->id)
            ->with(['role', 'volunteer', 'application', 'shift', 'assigner:id,name_en,name_bn'])
            ->orderByDesc('assigned_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['role_id'])) {
            $query->where('role_id', $filters['role_id']);
        }
        if (! empty($filters['shift_id'])) {
            $query->where('shift_id', $filters['shift_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->whereHas('volunteer', function ($q) use ($search) {
                $q->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhere('volunteer_code', 'like', '%'.$search.'%');
            });
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventVolunteerAssignment $a) => $this->assignmentPayload($a));

        return $paginator;
    }

    public function findAssignment(Event $event, string $id): EventVolunteerAssignment
    {
        $assignment = EventVolunteerAssignment::where('event_id', $event->id)->find($id);
        if (! $assignment) {
            $this->fail('assignment', 'Volunteer assignment not found for this event.');
        }

        return $assignment;
    }

    public function createAssignment(Event $event, array $data, User $actor): array
    {
        $role = $this->findRole($event, (string) ($data['role_id'] ?? ''));
        $volunteer = EventVolunteer::where('tenant_id', $event->tenant_id)->find($data['volunteer_id'] ?? '');
        if (! $volunteer) {
            $this->fail('volunteer_id', 'Volunteer not found in this school.');
        }

        $application = null;
        if (! empty($data['application_id'])) {
            $application = EventVolunteerApplication::where('event_id', $event->id)->find($data['application_id']);
            if (! $application) {
                $this->fail('application_id', 'Volunteer application not found for this event.');
            }
            if ($application->volunteer_id !== $volunteer->id) {
                $this->fail('application_id', 'Application does not belong to the selected volunteer.');
            }
        }

        $shift = null;
        if (! empty($data['shift_id'])) {
            $shift = EventVolunteerShift::where('event_id', $event->id)->find($data['shift_id']);
            if (! $shift) {
                $this->fail('shift_id', 'Shift not found for this event.');
            }
        }

        $duplicate = EventVolunteerAssignment::where('event_id', $event->id)
            ->where('volunteer_id', $volunteer->id)
            ->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED])
            ->exists();
        if ($duplicate) {
            $this->fail('volunteer_id', 'This volunteer already has an active assignment for this event.');
        }

        if ((int) $role->number_needed > 0) {
            $active = EventVolunteerAssignment::where('role_id', $role->id)
                ->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED])
                ->count();
            if ($active >= (int) $role->number_needed) {
                $this->fail('role_id', 'All positions for this role are already filled.');
            }
        }

        $assignment = EventVolunteerAssignment::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'role_id' => $role->id,
            'volunteer_id' => $volunteer->id,
            'application_id' => $application?->id,
            'shift_id' => $shift?->id,
            'status' => EventVolunteerAssignment::STATUS_PENDING,
            'assigned_at' => now(),
            'reporting_time' => $data['reporting_time'] ?? $shift?->start_at,
            'assigned_by' => $actor->id,
            'notes' => $data['notes'] ?? null,
        ]);

        if ($application && $application->status !== EventVolunteerApplication::STATUS_SELECTED) {
            $application->update([
                'status' => EventVolunteerApplication::STATUS_SELECTED,
                'waitlist_position' => null,
                'reviewed_by' => $application->reviewed_by ?: $actor->id,
                'reviewed_at' => $application->reviewed_at ?: now(),
            ]);
        }

        $sent = $this->notifyAssignment($assignment);

        return [
            'message' => 'Volunteer assigned successfully.'.($sent > 0 ? ' Notification queued.' : ''),
            'notified' => $sent > 0,
            'assignment' => $this->assignmentPayload($assignment->fresh()),
        ];
    }

    public function notifyAssignment(EventVolunteerAssignment $assignment): int
    {
        $assignment->loadMissing(['event', 'role.supervisor', 'volunteer', 'shift']);
        $event = $assignment->event;
        $role = $assignment->role;
        $volunteer = $assignment->volunteer;
        if (! $event || ! $volunteer) {
            return 0;
        }

        $variables = [
            'volunteer_name' => $volunteer->name,
            'event_name' => $event->name_en,
            'event_code' => $event->code,
            'role_name' => $role?->name ?? '',
            'role_description' => (string) ($role?->responsibilities ?? ''),
            'reporting_time' => $assignment->reporting_time?->format('d M Y, h:i A') ?? '',
            'location' => $role?->location ?? $assignment->shift?->location ?? '',
            'supervisor_name' => $role?->supervisor_name ?: ($role?->supervisor?->name_en ?? $role?->supervisor?->name_bn) ?? '',
            'supervisor_contact' => $role?->supervisor?->phone ?: $role?->supervisor?->email ?? '',
            'dress_code' => (string) ($role?->dress_code ?? ''),
            'instructions' => (string) ($role?->special_instructions ?? ''),
            'message' => 'You have been assigned as '.($role?->name ?? 'a volunteer').' for '.$event->name_en.'. Please confirm your availability.',
            'subject' => 'Volunteer Assignment - '.$event->name_en,
        ];

        $queued = 0;
        foreach (['email', 'sms', 'push'] as $channel) {
            if ($this->queueForRecipient($assignment->tenant_id, 'event.volunteer.assignment', $channel, $variables, $volunteer->email, $volunteer->phone, $volunteer->user_id)) {
                $queued++;
            }
        }
        if ($queued > 0) {
            $assignment->update(['notification_sent_at' => now()]);
        }

        return $queued;
    }

    public function acceptAssignment(EventVolunteerAssignment $assignment): array
    {
        if (! in_array($assignment->status, [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED], true)) {
            $this->fail('assignment', 'This assignment can no longer be accepted.');
        }
        $assignment->update([
            'status' => EventVolunteerAssignment::STATUS_ACCEPTED,
            'responded_at' => $assignment->responded_at ?? now(),
            'decline_reason' => null,
        ]);

        return [
            'message' => 'Assignment accepted.',
            'assignment' => $this->assignmentPayload($assignment->fresh()),
        ];
    }

    public function declineAssignment(EventVolunteerAssignment $assignment, array $data = []): array
    {
        if (! in_array($assignment->status, [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED], true)) {
            $this->fail('assignment', 'This assignment can no longer be declined.');
        }
        $assignment->update([
            'status' => EventVolunteerAssignment::STATUS_DECLINED,
            'responded_at' => now(),
            'decline_reason' => $data['reason'] ?? $data['decline_reason'] ?? null,
        ]);

        $role = EventVolunteerRole::find($assignment->role_id);
        $candidates = $role ? $this->assignNextCandidates($assignment->event, $role, 5) : [];

        return [
            'message' => 'Assignment declined. Next volunteers are suggested for assignment.',
            'assignment' => $this->assignmentPayload($assignment->fresh()),
            'next_candidates' => $candidates,
        ];
    }

    public function updateAssignment(EventVolunteerAssignment $assignment, array $data): array
    {
        $update = [];
        if (! empty($data['role_id']) && $data['role_id'] !== $assignment->role_id) {
            $role = $this->findRole($assignment->event, $data['role_id']);
            if ((int) $role->number_needed > 0) {
                $active = EventVolunteerAssignment::where('role_id', $role->id)
                    ->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED])
                    ->count();
                if ($active >= (int) $role->number_needed) {
                    $this->fail('role_id', 'All positions for this role are already filled.');
                }
            }
            $update['role_id'] = $role->id;
        }
        if (array_key_exists('shift_id', $data)) {
            if ($data['shift_id']) {
                $shift = EventVolunteerShift::where('event_id', $assignment->event_id)->find($data['shift_id']);
                if (! $shift) {
                    $this->fail('shift_id', 'Shift not found for this event.');
                }
                $update['shift_id'] = $shift->id;
            } else {
                $update['shift_id'] = null;
            }
        }
        foreach (['reporting_time', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        $assignment->update($update);

        return [
            'message' => 'Assignment updated.',
            'assignment' => $this->assignmentPayload($assignment->fresh()),
        ];
    }

    public function replaceAssignment(EventVolunteerAssignment $assignment, array $data, User $actor): array
    {
        if (! in_array($assignment->status, [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED], true)) {
            $this->fail('assignment', 'Only pending or accepted assignments can be replaced.');
        }

        $replacement = null;
        if (! empty($data['application_id'])) {
            $replacement = EventVolunteerApplication::where('event_id', $assignment->event_id)->find($data['application_id']);
            if (! $replacement) {
                $this->fail('application_id', 'Replacement application not found for this event.');
            }
            $volunteerId = $replacement->volunteer_id;
        } else {
            $volunteerId = (string) ($data['volunteer_id'] ?? '');
        }
        if ($volunteerId === '' || $volunteerId === $assignment->volunteer_id) {
            $this->fail('volunteer_id', 'Select a different volunteer for replacement.');
        }
        $volunteer = EventVolunteer::where('tenant_id', $assignment->tenant_id)->find($volunteerId);
        if (! $volunteer) {
            $this->fail('volunteer_id', 'Replacement volunteer not found in this school.');
        }

        $result = DB::transaction(function () use ($assignment, $replacement, $volunteerId, $data, $actor) {
            $old = EventVolunteerAssignment::whereKey($assignment->id)->lockForUpdate()->first();
            if (! $old || ! in_array($old->status, [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED], true)) {
                $this->fail('assignment', 'Assignment can no longer be replaced.');
            }
            $old->update([
                'status' => EventVolunteerAssignment::STATUS_REPLACED,
                'responded_at' => now(),
                'notes' => trim((string) ($old->notes ?? '').' Replaced by another volunteer.'),
            ]);

            return $this->createAssignment($this->eventOf($old), [
                'role_id' => $old->role_id,
                'volunteer_id' => $volunteerId,
                'application_id' => $replacement?->id,
                'shift_id' => $old->shift_id,
                'reporting_time' => $data['reporting_time'] ?? $old->reporting_time,
                'notes' => $data['notes'] ?? 'Emergency replacement assignment.',
            ], $actor);
        });

        return [
            'message' => 'Volunteer replaced successfully.',
            'old_assignment' => $this->assignmentPayload($assignment->fresh()),
            'assignment' => $result['assignment'],
        ];
    }

    private function eventOf(EventVolunteerAssignment $assignment): Event
    {
        return Event::findOrFail($assignment->event_id);
    }

    public function assignNextCandidates(Event $event, EventVolunteerRole $role, int $limit = 10): array
    {
        $applications = EventVolunteerApplication::where('event_id', $event->id)
            ->where('status', EventVolunteerApplication::STATUS_SELECTED)
            ->whereDoesntHave('assignments', function ($q) {
                $q->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED]);
            })
            ->with('volunteer')
            ->get();

        $rows = $applications->map(function (EventVolunteerApplication $app) use ($role) {
            $insights = $app->volunteer ? $this->volunteerInsights($app->volunteer, $app->event_id) : [];
            $roleMatch = $app->preferred_role === 'any_role';

            return [
                'application_id' => $app->id,
                'volunteer_id' => $app->volunteer_id,
                'name' => $app->name,
                'email' => $app->email,
                'phone' => $app->phone,
                'preferred_role' => $app->preferred_role,
                'preferred_role_label' => EventVolunteerApplication::PREFERRED_ROLES[$app->preferred_role] ?? $app->preferred_role,
                'availability' => $app->availability,
                'average_rating' => $insights['average_rating'] ?? null,
                'past_events' => $insights['past_events'] ?? 0,
                'total_hours' => $insights['total_hours'] ?? 0,
                'badges' => $insights['badges'] ?? [],
                'submitted_at' => $app->submitted_at?->toIso8601String(),
                '_submitted' => $app->submitted_at?->timestamp ?? 0,
                '_role_match' => $roleMatch,
            ];
        })->sort(function ($a, $b) {
            return [
                $b['_role_match'] ? 1 : 0,
                $b['average_rating'] ?? 0,
                $b['past_events'],
                $b['total_hours'],
                $a['_submitted'],
            ] <=> [
                $a['_role_match'] ? 1 : 0,
                $a['average_rating'] ?? 0,
                $a['past_events'],
                $a['total_hours'],
                $b['_submitted'],
            ];
        })->values();

        return $rows->take($limit)->map(function ($row) {
            unset($row['_submitted'], $row['_role_match']);

            return $row;
        })->all();
    }

    public function assignNext(Event $event, array $data, User $actor): array
    {
        $role = $this->findRole($event, (string) ($data['role_id'] ?? ''));
        $active = EventVolunteerAssignment::where('role_id', $role->id)
            ->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED])->count();
        $needed = (int) $role->number_needed > 0
            ? max(0, (int) $role->number_needed - $active)
            : max(1, (int) ($data['count'] ?? 1));
        if ((int) $role->number_needed > 0 && $needed === 0) {
            $this->fail('role_id', 'This role is already fully staffed.');
        }

        $candidates = $this->assignNextCandidates($event, $role, $needed);
        if (! $candidates) {
            return [
                'message' => 'No unassigned selected candidates are available for this role.',
                'assigned_count' => 0,
                'assigned' => [],
            ];
        }

        $assigned = [];
        foreach ($candidates as $candidate) {
            try {
                $result = $this->createAssignment($event, [
                    'role_id' => $role->id,
                    'volunteer_id' => $candidate['volunteer_id'],
                    'application_id' => $candidate['application_id'],
                    'notes' => 'Auto-assigned as next best candidate.',
                ], $actor);
                $assigned[] = $result['assignment'];
            } catch (ValidationException $e) {
                continue;
            }
        }

        return [
            'message' => count($assigned).' volunteer(s) assigned to '.$role->name.'.',
            'assigned_count' => count($assigned),
            'assigned' => $assigned,
        ];
    }

    // ===== Shifts =====

    public function shiftPayload(EventVolunteerShift $shift): array
    {
        $shift->loadMissing(['role', 'assignments']);
        $active = $shift->assignments->whereIn('status', [
            EventVolunteerAssignment::STATUS_PENDING,
            EventVolunteerAssignment::STATUS_ACCEPTED,
            EventVolunteerAssignment::STATUS_COMPLETED,
        ]);
        $accepted = $shift->assignments->whereIn('status', [
            EventVolunteerAssignment::STATUS_ACCEPTED,
            EventVolunteerAssignment::STATUS_COMPLETED,
        ])->count();
        $required = (int) $shift->required_count;
        $gap = max(0, $required - $active->count());

        return [
            'id' => $shift->id,
            'event_id' => $shift->event_id,
            'role_id' => $shift->role_id,
            'role_name' => $shift->role?->name,
            'title' => $shift->title,
            'start_at' => $shift->start_at?->toIso8601String(),
            'end_at' => $shift->end_at?->toIso8601String(),
            'date' => $shift->start_at?->toDateString(),
            'location' => $shift->location,
            'required_count' => $required,
            'assigned_count' => $active->count(),
            'accepted_count' => $accepted,
            'gap' => $gap,
            'is_gap' => $gap > 0,
            'status_color' => $gap > 0 ? 'red' : 'green',
            'notes' => $shift->notes,
            'created_at' => $shift->created_at?->toIso8601String(),
        ];
    }

    public function listShifts(Event $event, array $filters = []): array
    {
        $query = EventVolunteerShift::where('event_id', $event->id)
            ->with(['role', 'assignments'])
            ->orderBy('start_at');
        if (! empty($filters['role_id'])) {
            $query->where('role_id', $filters['role_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('start_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('start_at', '<=', $filters['date_to']);
        }

        return $query->get()->map(fn (EventVolunteerShift $s) => $this->shiftPayload($s))->values()->all();
    }

    public function findShift(Event $event, string $id): EventVolunteerShift
    {
        $shift = EventVolunteerShift::where('event_id', $event->id)->find($id);
        if (! $shift) {
            $this->fail('shift', 'Shift not found for this event.');
        }

        return $shift;
    }

    public function createShift(Event $event, User $actor, array $data): EventVolunteerShift
    {
        if (! empty($data['role_id'])) {
            $this->findRole($event, $data['role_id']);
        }
        if (! empty($data['start_at']) && ! empty($data['end_at'])
            && Carbon::parse($data['end_at'])->lte(Carbon::parse($data['start_at']))) {
            $this->fail('end_at', 'Shift end time must be after start time.');
        }

        return EventVolunteerShift::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'role_id' => $data['role_id'] ?? null,
            'title' => $data['title'],
            'start_at' => $data['start_at'],
            'end_at' => $data['end_at'],
            'location' => $data['location'] ?? null,
            'required_count' => $data['required_count'] ?? 1,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);
    }

    public function updateShift(EventVolunteerShift $shift, array $data): EventVolunteerShift
    {
        if (! empty($data['role_id'])) {
            $this->findRole($shift->event, $data['role_id']);
        }
        $start = ! empty($data['start_at']) ? Carbon::parse($data['start_at']) : $shift->start_at;
        $end = ! empty($data['end_at']) ? Carbon::parse($data['end_at']) : $shift->end_at;
        if ($start && $end && $end->lte($start)) {
            $this->fail('end_at', 'Shift end time must be after start time.');
        }
        $fields = ['role_id', 'title', 'start_at', 'end_at', 'location', 'required_count', 'notes'];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        $shift->update($update);

        return $shift->fresh();
    }

    public function deleteShift(EventVolunteerShift $shift): void
    {
        if (EventVolunteerAssignment::where('shift_id', $shift->id)->exists()) {
            $this->fail('shift', 'This shift has assignments and cannot be deleted.');
        }
        EventVolunteerShiftSwapRequest::where('shift_id', $shift->id)->delete();
        $shift->delete();
    }

    public function shiftsCalendar(Event $event): array
    {
        $shifts = EventVolunteerShift::where('event_id', $event->id)
            ->with(['role', 'assignments'])
            ->orderBy('start_at')->get();
        $grouped = $shifts->groupBy(fn (EventVolunteerShift $s) => $s->start_at?->toDateString() ?? 'unknown')
            ->map(fn ($rows, $date) => [
                'date' => $date,
                'shift_count' => $rows->count(),
                'total_required' => (int) $rows->sum('required_count'),
                'shifts' => $rows->map(fn (EventVolunteerShift $s) => $this->shiftPayload($s))->values()->all(),
            ])->values()->all();

        return [
            'event' => ['id' => $event->id, 'name_en' => $event->name_en, 'start_at' => $event->start_at?->toIso8601String(), 'end_at' => $event->end_at?->toIso8601String()],
            'days' => $grouped,
            'total_shifts' => $shifts->count(),
        ];
    }

    public function shiftsCoverage(Event $event): array
    {
        $shifts = EventVolunteerShift::where('event_id', $event->id)
            ->with(['role', 'assignments'])
            ->orderBy('start_at')->get();
        $rows = [];
        $totalGap = 0;
        foreach ($shifts as $shift) {
            $payload = $this->shiftPayload($shift);
            $totalGap += $payload['gap'];
            $payload['suggestions'] = [];
            if ($payload['gap'] > 0 && $shift->role) {
                $payload['suggestions'] = $this->assignNextCandidates($event, $shift->role, $payload['gap']);
            } elseif ($payload['gap'] > 0) {
                $payload['suggestions'] = $this->unassignedCandidates($event, $payload['gap']);
            }
            $rows[] = $payload;
        }

        return [
            'total_shifts' => $shifts->count(),
            'gaps_count' => collect($rows)->where('is_gap', true)->count(),
            'total_gap_positions' => $totalGap,
            'shifts' => $rows,
        ];
    }

    private function unassignedCandidates(Event $event, int $limit = 10): array
    {
        return EventVolunteerApplication::where('event_id', $event->id)
            ->where('status', EventVolunteerApplication::STATUS_SELECTED)
            ->whereDoesntHave('assignments', function ($q) {
                $q->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED]);
            })
            ->orderBy('submitted_at')
            ->take($limit)
            ->get()
            ->map(fn (EventVolunteerApplication $app) => [
                'application_id' => $app->id,
                'volunteer_id' => $app->volunteer_id,
                'name' => $app->name,
                'email' => $app->email,
                'phone' => $app->phone,
                'preferred_role' => $app->preferred_role,
                'preferred_role_label' => EventVolunteerApplication::PREFERRED_ROLES[$app->preferred_role] ?? $app->preferred_role,
                'availability' => $app->availability,
            ])->values()->all();
    }

    // ===== Shift Swap Requests =====

    public function swapPayload(EventVolunteerShiftSwapRequest $request): array
    {
        $request->loadMissing([
            'shift.role', 'requesterAssignment.volunteer', 'requesterAssignment.role',
            'requesterAssignment.shift', 'targetAssignment.volunteer', 'targetAssignment.role',
            'targetAssignment.shift', 'reviewer:id,name_en,name_bn',
        ]);

        return [
            'id' => $request->id,
            'event_id' => $request->event_id,
            'shift_id' => $request->shift_id,
            'shift' => $request->shift ? $this->shiftPayload($request->shift) : null,
            'requester_assignment_id' => $request->requester_assignment_id,
            'requester' => [
                'volunteer_name' => $request->requesterAssignment?->volunteer?->name,
                'role_name' => $request->requesterAssignment?->role?->name,
                'shift_title' => $request->requesterAssignment?->shift?->title,
                'shift_start_at' => $request->requesterAssignment?->shift?->start_at?->toIso8601String(),
                'status' => $request->requesterAssignment?->status,
            ],
            'target_assignment_id' => $request->target_assignment_id,
            'target' => $request->targetAssignment ? [
                'volunteer_name' => $request->targetAssignment->volunteer?->name,
                'role_name' => $request->targetAssignment->role?->name,
                'shift_title' => $request->targetAssignment->shift?->title,
                'shift_start_at' => $request->targetAssignment->shift?->start_at?->toIso8601String(),
                'status' => $request->targetAssignment->status,
            ] : null,
            'reason' => $request->reason,
            'status' => $request->status,
            'reviewed_by' => $request->reviewed_by,
            'reviewed_at' => $request->reviewed_at?->toIso8601String(),
            'response_notes' => $request->response_notes,
            'created_at' => $request->created_at?->toIso8601String(),
        ];
    }

    public function listSwapRequests(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventVolunteerShiftSwapRequest::where('event_id', $event->id)
            ->with(['shift.role', 'requesterAssignment.volunteer', 'requesterAssignment.role', 'requesterAssignment.shift', 'targetAssignment.volunteer', 'targetAssignment.role', 'targetAssignment.shift', 'reviewer:id,name_en,name_bn'])
            ->orderByDesc('created_at');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventVolunteerShiftSwapRequest $r) => $this->swapPayload($r));

        return $paginator;
    }

    public function findSwapRequest(Event $event, string $id): EventVolunteerShiftSwapRequest
    {
        $request = EventVolunteerShiftSwapRequest::where('event_id', $event->id)->find($id);
        if (! $request) {
            $this->fail('swap_request', 'Shift swap request not found for this event.');
        }

        return $request;
    }

    public function createSwapRequest(Event $event, array $data, ?User $actor = null): array
    {
        $requester = EventVolunteerAssignment::where('event_id', $event->id)->find($data['requester_assignment_id'] ?? '');
        if (! $requester) {
            $this->fail('requester_assignment_id', 'Requester assignment not found for this event.');
        }
        if (! in_array($requester->status, [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED], true)) {
            $this->fail('requester_assignment_id', 'Only pending or accepted assignments can request a swap.');
        }

        $shiftId = $data['shift_id'] ?? $requester->shift_id;
        if (! $shiftId) {
            $this->fail('shift_id', 'Shift is required for a swap request.');
        }
        $shift = $this->findShift($event, $shiftId);

        $target = null;
        if (! empty($data['target_assignment_id'])) {
            $target = EventVolunteerAssignment::where('event_id', $event->id)->find($data['target_assignment_id']);
            if (! $target) {
                $this->fail('target_assignment_id', 'Target assignment not found for this event.');
            }
            if ($target->id === $requester->id) {
                $this->fail('target_assignment_id', 'You cannot swap a shift with yourself.');
            }
        }

        $pendingExists = EventVolunteerShiftSwapRequest::where('requester_assignment_id', $requester->id)
            ->where('status', EventVolunteerShiftSwapRequest::STATUS_PENDING)->exists();
        if ($pendingExists) {
            $this->fail('requester_assignment_id', 'A pending swap request already exists for this assignment.');
        }

        $request = EventVolunteerShiftSwapRequest::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'shift_id' => $shift->id,
            'requester_assignment_id' => $requester->id,
            'target_assignment_id' => $target?->id,
            'reason' => $data['reason'] ?? null,
            'status' => EventVolunteerShiftSwapRequest::STATUS_PENDING,
        ]);

        return [
            'message' => 'Shift swap request submitted.',
            'swap_request' => $this->swapPayload($request->fresh()),
        ];
    }

    public function reviewSwapRequest(EventVolunteerShiftSwapRequest $request, array $data, User $actor): array
    {
        $decision = $data['decision'] ?? null;
        if (! in_array($decision, ['approve', 'reject'], true)) {
            $this->fail('decision', 'Decision must be approve or reject.');
        }
        if ($request->status !== EventVolunteerShiftSwapRequest::STATUS_PENDING) {
            $this->fail('swap_request', 'Only pending swap requests can be reviewed.');
        }

        if ($decision === 'reject') {
            $request->update([
                'status' => EventVolunteerShiftSwapRequest::STATUS_REJECTED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'response_notes' => $data['response_notes'] ?? null,
            ]);

            return [
                'message' => 'Shift swap request rejected.',
                'swap_request' => $this->swapPayload($request->fresh()),
            ];
        }

        if (! $request->target_assignment_id) {
            $this->fail('target_assignment_id', 'A target assignment is required to approve a swap.');
        }

        $result = DB::transaction(function () use ($request, $data, $actor) {
            $requester = EventVolunteerAssignment::whereKey($request->requester_assignment_id)->lockForUpdate()->first();
            $target = EventVolunteerAssignment::whereKey($request->target_assignment_id)->lockForUpdate()->first();
            if (! $requester || ! $target) {
                $this->fail('swap_request', 'Assignments for this swap request are no longer available.');
            }
            if ($requester->shift_id === $target->shift_id) {
                $this->fail('swap_request', 'Both assignments already have the same shift.');
            }
            $requesterShift = $requester->shift_id;
            $targetShift = $target->shift_id;
            $requester->update(['shift_id' => $targetShift]);
            $target->update(['shift_id' => $requesterShift]);
            $request->update([
                'status' => EventVolunteerShiftSwapRequest::STATUS_APPROVED,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
                'response_notes' => $data['response_notes'] ?? null,
            ]);

            return ['requester' => $requester->fresh(), 'target' => $target->fresh()];
        });

        return [
            'message' => 'Shift swap approved. Both volunteers have been moved to their new shifts.',
            'swap_request' => $this->swapPayload($request->fresh()),
            'requester_assignment' => $this->assignmentPayload($result['requester']),
            'target_assignment' => $this->assignmentPayload($result['target']),
        ];
    }

    public function cancelSwapRequest(EventVolunteerShiftSwapRequest $request): array
    {
        if ($request->status !== EventVolunteerShiftSwapRequest::STATUS_PENDING) {
            $this->fail('swap_request', 'Only pending swap requests can be cancelled.');
        }
        $request->update(['status' => EventVolunteerShiftSwapRequest::STATUS_CANCELLED]);

        return [
            'message' => 'Shift swap request cancelled.',
            'swap_request' => $this->swapPayload($request->fresh()),
        ];
    }

    // ===== Attendance =====

    public function attendancePayload(EventVolunteerAttendance $attendance): array
    {
        $attendance->loadMissing(['volunteer', 'assignment.role', 'shift']);

        return [
            'id' => $attendance->id,
            'event_id' => $attendance->event_id,
            'volunteer_id' => $attendance->volunteer_id,
            'volunteer' => $attendance->volunteer ? [
                'id' => $attendance->volunteer->id,
                'name' => $attendance->volunteer->name,
                'volunteer_code' => $attendance->volunteer->volunteer_code,
                'phone' => $attendance->volunteer->phone,
                'email' => $attendance->volunteer->email,
                'photo_url' => $attendance->volunteer->photo_url,
            ] : null,
            'assignment_id' => $attendance->assignment_id,
            'role_name' => $attendance->assignment?->role?->name,
            'shift_id' => $attendance->shift_id,
            'shift_title' => $attendance->shift?->title,
            'check_in_at' => $attendance->check_in_at?->toIso8601String(),
            'check_out_at' => $attendance->check_out_at?->toIso8601String(),
            'worked_minutes' => $attendance->worked_minutes,
            'worked_hours' => $attendance->worked_hours !== null ? (float) $attendance->worked_hours : null,
            'check_in_method' => $attendance->check_in_method,
            'check_in_latitude' => $attendance->check_in_latitude,
            'check_in_longitude' => $attendance->check_in_longitude,
            'check_out_method' => $attendance->check_out_method,
            'check_out_latitude' => $attendance->check_out_latitude,
            'check_out_longitude' => $attendance->check_out_longitude,
            'checked_in_by' => $attendance->checked_in_by,
            'checked_out_by' => $attendance->checked_out_by,
            'is_open' => $attendance->check_out_at === null,
            'notes' => $attendance->notes,
        ];
    }

    public function checkIn(Event $event, array $data, User $actor, ?User $volunteerUser = null): array
    {
        $volunteer = $this->resolveCheckInVolunteer($event, $data, $volunteerUser);
        if (! $volunteer) {
            $this->fail('volunteer', 'Volunteer not found. Provide a valid volunteer ID or QR code.');
        }

        $assignment = EventVolunteerAssignment::where('event_id', $event->id)
            ->where('volunteer_id', $volunteer->id)
            ->whereIn('status', [
                EventVolunteerAssignment::STATUS_PENDING,
                EventVolunteerAssignment::STATUS_ACCEPTED,
                EventVolunteerAssignment::STATUS_COMPLETED,
            ])
            ->orderByDesc('assigned_at')->first();
        if (! empty($data['assignment_id'])) {
            $assignment = EventVolunteerAssignment::where('event_id', $event->id)
                ->where('volunteer_id', $volunteer->id)->find($data['assignment_id']);
            if (! $assignment) {
                $this->fail('assignment_id', 'Assignment not found for this volunteer and event.');
            }
        }

        $selectedApp = EventVolunteerApplication::where('event_id', $event->id)
            ->where('volunteer_id', $volunteer->id)
            ->where('status', EventVolunteerApplication::STATUS_SELECTED)->exists();
        if (! $assignment && ! $selectedApp) {
            $this->fail('volunteer', 'This volunteer is not selected or assigned for this event.');
        }

        $open = EventVolunteerAttendance::where('event_id', $event->id)
            ->where('volunteer_id', $volunteer->id)
            ->whereNull('check_out_at')->first();
        if ($open) {
            $this->fail('attendance', 'Volunteer is already checked in. Please check out first.');
        }

        $method = $data['check_in_method'] ?? EventVolunteerAttendance::METHOD_SUPERVISOR_MANUAL;
        if (! in_array($method, EventVolunteerAttendance::METHODS, true)) {
            $this->fail('check_in_method', 'Invalid check-in method.');
        }
        if ($method === EventVolunteerAttendance::METHOD_APP_GPS
            && (! isset($data['check_in_latitude']) || ! isset($data['check_in_longitude']))) {
            $this->fail('check_in_latitude', 'GPS latitude and longitude are required for app check-in.');
        }

        if ($assignment && $assignment->status === EventVolunteerAssignment::STATUS_PENDING) {
            $assignment->update([
                'status' => EventVolunteerAssignment::STATUS_ACCEPTED,
                'responded_at' => now(),
            ]);
        }

        $checkInAt = ! empty($data['check_in_at']) ? Carbon::parse($data['check_in_at']) : now();

        $attendance = EventVolunteerAttendance::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'volunteer_id' => $volunteer->id,
            'assignment_id' => $assignment?->id,
            'shift_id' => $data['shift_id'] ?? $assignment?->shift_id,
            'check_in_at' => $checkInAt,
            'check_in_method' => $method,
            'check_in_latitude' => $data['check_in_latitude'] ?? null,
            'check_in_longitude' => $data['check_in_longitude'] ?? null,
            'checked_in_by' => $actor->id,
            'notes' => $data['notes'] ?? null,
        ]);

        $volunteer->update([
            'first_volunteered_at' => $volunteer->first_volunteered_at ?? $checkInAt,
            'last_volunteered_at' => $checkInAt,
        ]);

        return [
            'message' => 'Volunteer checked in successfully.',
            'attendance' => $this->attendancePayload($attendance->fresh()),
        ];
    }

    private function resolveCheckInVolunteer(Event $event, array $data, ?User $user): ?EventVolunteer
    {
        if (! empty($data['volunteer_id'])) {
            return EventVolunteer::where('tenant_id', $event->tenant_id)->find($data['volunteer_id']);
        }
        $code = trim((string) ($data['qr_code'] ?? $data['code'] ?? ''));
        if ($code !== '') {
            return EventVolunteer::where('tenant_id', $event->tenant_id)
                ->where(function ($q) use ($code) {
                    $q->where('qr_code', $code)->orWhere('barcode', $code)->orWhere('volunteer_code', $code);
                })->first();
        }
        if ($user) {
            $student = $this->resolveStudentByUserId($event->tenant_id, $user);
            return EventVolunteer::where('tenant_id', $event->tenant_id)
                ->where(function ($q) use ($user, $student) {
                    $q->where('user_id', $user->id);
                    if ($student) {
                        $q->orWhere('student_id', $student->id);
                    }
                    if ($user->email) {
                        $q->orWhere('email', $user->email);
                    }
                })->first();
        }

        return null;
    }

    public function findAttendance(Event $event, string $id): EventVolunteerAttendance
    {
        $attendance = EventVolunteerAttendance::where('event_id', $event->id)->find($id);
        if (! $attendance) {
            $this->fail('attendance', 'Attendance record not found for this event.');
        }

        return $attendance;
    }

    public function checkOut(EventVolunteerAttendance $attendance, array $data, User $actor): array
    {
        if ($attendance->check_out_at !== null) {
            $this->fail('attendance', 'Volunteer has already checked out.');
        }

        $checkOutAt = ! empty($data['check_out_at']) ? Carbon::parse($data['check_out_at']) : now();
        if ($checkOutAt->lt($attendance->check_in_at)) {
            $this->fail('check_out_at', 'Check-out time cannot be before check-in time.');
        }
        $method = $data['check_out_method'] ?? EventVolunteerAttendance::METHOD_SUPERVISOR_MANUAL;
        if (! in_array($method, EventVolunteerAttendance::METHODS, true)) {
            $this->fail('check_out_method', 'Invalid check-out method.');
        }
        if ($method === EventVolunteerAttendance::METHOD_APP_GPS
            && (! isset($data['check_out_latitude']) || ! isset($data['check_out_longitude']))) {
            $this->fail('check_out_latitude', 'GPS latitude and longitude are required for app check-out.');
        }

        $minutes = max(0, (int) $attendance->check_in_at->diffInMinutes($checkOutAt, false));
        $hours = $this->round2($minutes / 60);

        $attendance->update([
            'check_out_at' => $checkOutAt,
            'worked_minutes' => $minutes,
            'worked_hours' => $hours,
            'check_out_method' => $method,
            'check_out_latitude' => $data['check_out_latitude'] ?? null,
            'check_out_longitude' => $data['check_out_longitude'] ?? null,
            'checked_out_by' => $actor->id,
            'notes' => $data['notes'] ?? $attendance->notes,
        ]);

        if ($attendance->assignment_id) {
            $assignment = EventVolunteerAssignment::find($attendance->assignment_id);
            if ($assignment && $assignment->status === EventVolunteerAssignment::STATUS_ACCEPTED) {
                $assignment->update(['status' => EventVolunteerAssignment::STATUS_COMPLETED]);
            }
        }

        return [
            'message' => 'Volunteer checked out. Worked '.$minutes.' minute(s).',
            'attendance' => $this->attendancePayload($attendance->fresh()),
        ];
    }

    public function attendanceDashboard(Event $event): array
    {
        $today = now()->toDateString();
        $grace = (int) config('event.volunteer_grace_minutes', 30);

        $attendances = EventVolunteerAttendance::where('event_id', $event->id)
            ->with(['volunteer', 'assignment.role', 'shift'])
            ->orderByDesc('check_in_at')->get();
        $todayAttendances = $attendances->filter(fn (EventVolunteerAttendance $a) => $a->check_in_at?->toDateString() === $today);

        $assignments = EventVolunteerAssignment::where('event_id', $event->id)
            ->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED, EventVolunteerAssignment::STATUS_COMPLETED])
            ->with(['role', 'volunteer', 'shift'])->get();

        $absent = [];
        $checkedAssignmentIds = $attendances->pluck('assignment_id')->filter()->unique()->all();
        $checkedVolunteerDates = $attendances->map(fn ($a) => $a->volunteer_id.'|'.$a->check_in_at?->toDateString())->all();

        foreach ($assignments as $assignment) {
            if (! in_array($assignment->status, [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED], true)) {
                continue;
            }
            $expected = $assignment->shift?->start_at ?? $assignment->reporting_time ?? $event->start_at;
            if (! $expected) {
                continue;
            }
            if ($expected->copy()->addMinutes($grace)->gt(now())) {
                continue;
            }
            $expectedDay = $expected->toDateString();
            if (in_array($assignment->id, $checkedAssignmentIds, true)) {
                continue;
            }
            if (in_array($assignment->volunteer_id.'|'.$expectedDay, $checkedVolunteerDates, true)) {
                continue;
            }
            $absent[] = array_merge($this->assignmentPayload($assignment), [
                'expected_time' => $expected->toIso8601String(),
                'grace_minutes' => $grace,
                'absent_minutes' => (int) $expected->diffInMinutes(now()),
            ]);
        }

        $roles = EventVolunteerRole::where('event_id', $event->id)->orderBy('sort_order')->get();
        $roleCoverage = $roles->map(function (EventVolunteerRole $role) use ($attendances) {
            $payload = $this->rolePayload($role);
            $roleAssignments = EventVolunteerAssignment::where('role_id', $role->id)
                ->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED, EventVolunteerAssignment::STATUS_COMPLETED])
                ->pluck('volunteer_id')->unique();
            $checkedIn = $attendances->whereIn('volunteer_id', $roleAssignments)->pluck('volunteer_id')->unique()->count();
            $payload['checked_in_volunteers'] = $checkedIn;
            $payload['gap'] = max(0, (int) $role->number_needed - $checkedIn);

            return $payload;
        })->values()->all();

        return [
            'summary' => [
                'total_volunteers' => EventVolunteerApplication::where('event_id', $event->id)
                    ->whereIn('status', [EventVolunteerApplication::STATUS_SELECTED])->count(),
                'active_assignments' => $assignments->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED])->count(),
                'checked_in_today' => $todayAttendances->count(),
                'currently_present' => $todayAttendances->whereNull('check_out_at')->count(),
                'completed_today' => $todayAttendances->whereNotNull('check_out_at')->count(),
                'total_hours_today' => $this->round2((float) $todayAttendances->sum('worked_hours')),
                'total_hours_event' => $this->round2((float) $attendances->sum('worked_hours')),
                'absent_count' => count($absent),
                'grace_minutes' => $grace,
            ],
            'role_coverage' => $roleCoverage,
            'absent_volunteers' => $absent,
            'cover_suggestions' => $this->unassignedCandidates($event, 10),
            'attendance_today' => $todayAttendances->map(fn (EventVolunteerAttendance $a) => $this->attendancePayload($a))->values()->all(),
            'open_attendances' => $attendances->whereNull('check_out_at')->map(fn (EventVolunteerAttendance $a) => $this->attendancePayload($a))->values()->all(),
        ];
    }

    public function attendanceReport(Event $event): array
    {
        $attendances = EventVolunteerAttendance::where('event_id', $event->id)
            ->with(['volunteer', 'assignment.role', 'shift'])
            ->orderByDesc('check_in_at')->get();

        $byVolunteer = $attendances->groupBy('volunteer_id')->map(function ($rows) {
            $first = $rows->first();

            return [
                'volunteer_id' => $first->volunteer_id,
                'volunteer_name' => $first->volunteer?->name,
                'volunteer_code' => $first->volunteer?->volunteer_code,
                'sessions' => $rows->count(),
                'total_minutes' => (int) $rows->sum('worked_minutes'),
                'total_hours' => $this->round2((float) $rows->sum('worked_hours')),
                'attendances' => $rows->map(fn (EventVolunteerAttendance $a) => $this->attendancePayload($a))->values()->all(),
            ];
        })->values()->all();

        return [
            'summary' => [
                'total_records' => $attendances->count(),
                'completed_records' => $attendances->whereNotNull('check_out_at')->count(),
                'open_records' => $attendances->whereNull('check_out_at')->count(),
                'total_hours' => $this->round2((float) $attendances->sum('worked_hours')),
                'unique_volunteers' => $attendances->pluck('volunteer_id')->unique()->count(),
            ],
            'volunteers' => $byVolunteer,
            'records' => $attendances->map(fn (EventVolunteerAttendance $a) => $this->attendancePayload($a))->values()->all(),
        ];
    }

    public function notifyAbsentVolunteers(?string $tenantId = null): array
    {
        $grace = (int) config('event.volunteer_grace_minutes', 30);
        $query = EventVolunteerAssignment::whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED])
            ->whereNull('absent_alert_sent_at')
            ->with(['event.organizer', 'role.supervisor', 'volunteer', 'shift']);
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $alerted = 0;
        foreach ($query->get() as $assignment) {
            $event = $assignment->event;
            if (! $event) {
                continue;
            }
            $expected = $assignment->shift?->start_at ?? $assignment->reporting_time ?? $event->start_at;
            if (! $expected || $expected->copy()->addMinutes($grace)->gt(now())) {
                continue;
            }
            $checkedIn = EventVolunteerAttendance::where('event_id', $event->id)
                ->where('volunteer_id', $assignment->volunteer_id)
                ->whereDate('check_in_at', $expected->toDateString())
                ->exists();
            if ($checkedIn) {
                continue;
            }

            $variables = [
                'volunteer_name' => $assignment->volunteer?->name ?? 'Volunteer',
                'event_name' => $event->name_en,
                'event_code' => $event->code,
                'role_name' => $assignment->role?->name ?? '',
                'expected_time' => $expected->format('d M Y, h:i A'),
                'grace_minutes' => (string) $grace,
                'message' => ($assignment->volunteer?->name ?? 'A volunteer').' has not checked in for '.($assignment->role?->name ?? 'assigned role').' (expected '.$expected->format('h:i A').').',
                'subject' => 'Volunteer Absent Alert - '.$event->name_en,
            ];

            $recipients = [];
            $supervisor = $assignment->role?->supervisor;
            if ($supervisor) {
                $recipients[$supervisor->id] = $supervisor;
            }
            if ($event->organizer) {
                $recipients[$event->organizer->id] = $event->organizer;
            }
            foreach ($recipients as $recipient) {
                foreach (['push', 'email'] as $channel) {
                    $this->queueForRecipient($event->tenant_id, 'event.volunteer.absent_alert', $channel, $variables, $recipient->email, $recipient->phone ?? null, $recipient->id);
                }
            }

            $assignment->update(['absent_alert_sent_at' => now()]);
            $alerted++;
        }

        return ['alerted_count' => $alerted];
    }

    // ===== Ratings =====

    public function ratingPayload(EventVolunteerRating $rating): array
    {
        $rating->loadMissing(['volunteer', 'event', 'assignment.role', 'rater:id,name_en,name_bn']);

        return [
            'id' => $rating->id,
            'event_id' => $rating->event_id,
            'event_name' => $rating->event?->name_en,
            'volunteer_id' => $rating->volunteer_id,
            'volunteer_name' => $rating->volunteer?->name,
            'assignment_id' => $rating->assignment_id,
            'role_name' => $rating->assignment?->role?->name,
            'punctuality' => (int) $rating->punctuality,
            'task_completion' => (int) $rating->task_completion,
            'teamwork' => (int) $rating->teamwork,
            'initiative' => (int) $rating->initiative,
            'overall' => (float) $rating->overall,
            'comments' => $rating->comments,
            'rated_by' => $rating->rated_by,
            'rater_name' => $rating->rater?->name_en ?? $rating->rater?->name_bn,
            'rated_at' => $rating->rated_at?->toIso8601String(),
        ];
    }

    public function listRatings(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventVolunteerRating::where('event_id', $event->id)
            ->with(['volunteer', 'event', 'assignment.role', 'rater:id,name_en,name_bn'])
            ->orderByDesc('rated_at');
        if (! empty($filters['volunteer_id'])) {
            $query->where('volunteer_id', $filters['volunteer_id']);
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventVolunteerRating $r) => $this->ratingPayload($r));

        return $paginator;
    }

    public function storeRating(Event $event, array $data, User $actor): array
    {
        $volunteer = EventVolunteer::where('tenant_id', $event->tenant_id)->find($data['volunteer_id'] ?? '');
        if (! $volunteer) {
            $this->fail('volunteer_id', 'Volunteer not found in this school.');
        }
        $assignment = null;
        if (! empty($data['assignment_id'])) {
            $assignment = EventVolunteerAssignment::where('event_id', $event->id)
                ->where('volunteer_id', $volunteer->id)->find($data['assignment_id']);
            if (! $assignment) {
                $this->fail('assignment_id', 'Assignment not found for this volunteer and event.');
            }
        }
        $exists = EventVolunteerRating::where('event_id', $event->id)
            ->where('volunteer_id', $volunteer->id)->exists();
        if ($exists) {
            $this->fail('volunteer_id', 'This volunteer has already been rated for this event.');
        }

        $punctuality = (int) $data['punctuality'];
        $taskCompletion = (int) $data['task_completion'];
        $teamwork = (int) $data['teamwork'];
        $initiative = (int) $data['initiative'];
        $overall = isset($data['overall'])
            ? $this->round2((float) $data['overall'])
            : $this->round2(($punctuality + $taskCompletion + $teamwork + $initiative) / 4);

        $rating = EventVolunteerRating::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'volunteer_id' => $volunteer->id,
            'assignment_id' => $assignment?->id,
            'punctuality' => $punctuality,
            'task_completion' => $taskCompletion,
            'teamwork' => $teamwork,
            'initiative' => $initiative,
            'overall' => $overall,
            'comments' => $data['comments'] ?? null,
            'rated_by' => $actor->id,
            'rated_at' => now(),
        ]);

        return [
            'message' => 'Volunteer performance rated successfully.',
            'rating' => $this->ratingPayload($rating->fresh()),
            'volunteer' => $this->volunteerPayload($volunteer->fresh()),
        ];
    }

    public function findRating(Event $event, string $id): EventVolunteerRating
    {
        $rating = EventVolunteerRating::where('event_id', $event->id)->find($id);
        if (! $rating) {
            $this->fail('rating', 'Volunteer rating not found for this event.');
        }

        return $rating;
    }

    public function updateRating(EventVolunteerRating $rating, array $data): array
    {
        $criteria = ['punctuality', 'task_completion', 'teamwork', 'initiative'];
        $update = [];
        foreach ($criteria as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = (int) $data[$field];
            }
        }
        $p = $update['punctuality'] ?? (int) $rating->punctuality;
        $t = $update['task_completion'] ?? (int) $rating->task_completion;
        $w = $update['teamwork'] ?? (int) $rating->teamwork;
        $i = $update['initiative'] ?? (int) $rating->initiative;
        $update['overall'] = isset($data['overall'])
            ? $this->round2((float) $data['overall'])
            : $this->round2(($p + $t + $w + $i) / 4);
        if (array_key_exists('comments', $data)) {
            $update['comments'] = $data['comments'];
        }
        $rating->update($update);

        return [
            'message' => 'Volunteer rating updated.',
            'rating' => $this->ratingPayload($rating->fresh()),
        ];
    }

    // ===== Briefing Sessions =====

    public function briefingPayload(EventVolunteerBriefing $briefing): array
    {
        $briefing->loadMissing(['role', 'creator:id,name_en,name_bn']);

        return [
            'id' => $briefing->id,
            'event_id' => $briefing->event_id,
            'role_id' => $briefing->role_id,
            'role_name' => $briefing->role?->name,
            'title' => $briefing->title,
            'description' => $briefing->description,
            'scheduled_at' => $briefing->scheduled_at?->toIso8601String(),
            'duration_minutes' => $briefing->duration_minutes,
            'location' => $briefing->location,
            'meeting_link' => $briefing->meeting_link,
            'notified_at' => $briefing->notified_at?->toIso8601String(),
            'created_by' => $briefing->created_by,
            'creator_name' => $briefing->creator?->name_en ?? $briefing->creator?->name_bn,
            'created_at' => $briefing->created_at?->toIso8601String(),
        ];
    }

    public function listBriefings(Event $event): array
    {
        return EventVolunteerBriefing::where('event_id', $event->id)
            ->with(['role', 'creator:id,name_en,name_bn'])->orderBy('scheduled_at')->get()
            ->map(fn (EventVolunteerBriefing $b) => $this->briefingPayload($b))->values()->all();
    }

    public function findBriefing(Event $event, string $id): EventVolunteerBriefing
    {
        $briefing = EventVolunteerBriefing::where('event_id', $event->id)->find($id);
        if (! $briefing) {
            $this->fail('briefing', 'Briefing session not found for this event.');
        }

        return $briefing;
    }

    public function createBriefing(Event $event, User $actor, array $data): EventVolunteerBriefing
    {
        if (! empty($data['role_id'])) {
            $this->findRole($event, $data['role_id']);
        }

        return EventVolunteerBriefing::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'role_id' => $data['role_id'] ?? null,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'scheduled_at' => $data['scheduled_at'],
            'duration_minutes' => $data['duration_minutes'] ?? null,
            'location' => $data['location'] ?? null,
            'meeting_link' => $data['meeting_link'] ?? null,
            'created_by' => $actor->id,
        ]);
    }

    public function updateBriefing(EventVolunteerBriefing $briefing, array $data): EventVolunteerBriefing
    {
        if (! empty($data['role_id'])) {
            $this->findRole($briefing->event, $data['role_id']);
        }
        $fields = ['role_id', 'title', 'description', 'scheduled_at', 'duration_minutes', 'location', 'meeting_link'];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        $briefing->update($update);

        return $briefing->fresh();
    }

    public function deleteBriefing(EventVolunteerBriefing $briefing): void
    {
        $briefing->delete();
    }

    public function notifyBriefing(EventVolunteerBriefing $briefing, User $actor): array
    {
        $briefing->loadMissing(['event', 'role']);
        $event = $briefing->event;
        if (! $event) {
            $this->fail('briefing', 'Event not found for this briefing.');
        }

        $query = EventVolunteerAssignment::where('event_id', $event->id)
            ->whereIn('status', [EventVolunteerAssignment::STATUS_PENDING, EventVolunteerAssignment::STATUS_ACCEPTED]);
        if ($briefing->role_id) {
            $query->where('role_id', $briefing->role_id);
        }
        $volunteers = EventVolunteer::whereIn('id', $query->pluck('volunteer_id')->unique())->get();

        $variables = [
            'event_name' => $event->name_en,
            'event_code' => $event->code,
            'role' => $briefing->role?->name ?? 'All Volunteers',
            'briefing_title' => $briefing->title,
            'scheduled_at' => $briefing->scheduled_at?->format('d M Y, h:i A') ?? '',
            'duration_minutes' => (string) ($briefing->duration_minutes ?? ''),
            'location' => (string) ($briefing->location ?? ''),
            'meeting_link' => (string) ($briefing->meeting_link ?? ''),
            'message' => 'Briefing session scheduled: '.$briefing->title.' on '.($briefing->scheduled_at?->format('d M Y, h:i A') ?? '').'.',
            'subject' => 'Volunteer Briefing - '.$briefing->title,
        ];

        $recipients = 0;
        foreach ($volunteers as $volunteer) {
            $vars = array_merge($variables, ['volunteer_name' => $volunteer->name]);
            $any = false;
            foreach (['email', 'sms', 'push'] as $channel) {
                if ($this->queueForRecipient($event->tenant_id, 'event.volunteer.briefing', $channel, $vars, $volunteer->email, $volunteer->phone, $volunteer->user_id)) {
                    $any = true;
                }
            }
            if ($any) {
                $recipients++;
            }
        }

        $briefing->update(['notified_at' => now()]);

        return [
            'message' => 'Briefing notification sent to '.$recipients.' volunteer(s).',
            'recipients_count' => $recipients,
            'briefing' => $this->briefingPayload($briefing->fresh()),
        ];
    }

    // ===== Certificates =====

    public function generateCertificateNumber(string $tenantId): string
    {
        $prefix = 'CERT-'.now()->format('Y').'-';
        $numbers = EventVolunteerCertificate::where('tenant_id', $tenantId)
            ->where('certificate_number', 'like', $prefix.'%')->pluck('certificate_number');
        $max = 0;
        foreach ($numbers as $number) {
            $seq = (int) substr((string) $number, strlen($prefix));
            if ($seq > $max) {
                $max = $seq;
            }
        }
        $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        while (EventVolunteerCertificate::where('tenant_id', $tenantId)->where('certificate_number', $candidate)->exists()) {
            $max++;
            $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    private function generateVerifyCode(): string
    {
        do {
            $raw = Str::random(24);
            $code = $raw.'.'.hash_hmac('sha256', $raw, (string) config('app.key'));
        } while (EventVolunteerCertificate::where('verify_code', $code)->exists());

        return $code;
    }

    public function certificatePayload(EventVolunteerCertificate $certificate, bool $includeVerifyData = true): array
    {
        $certificate->loadMissing(['volunteer', 'event', 'assignment.role', 'issuer:id,name_en,name_bn']);
        $payload = [
            'id' => $certificate->id,
            'event_id' => $certificate->event_id,
            'volunteer_id' => $certificate->volunteer_id,
            'assignment_id' => $certificate->assignment_id,
            'certificate_number' => $certificate->certificate_number,
            'certificate_type' => $certificate->certificate_type,
            'title' => $certificate->title,
            'volunteer_name' => $certificate->volunteer_name,
            'role_position' => $certificate->role_position,
            'event_name' => $certificate->event_name,
            'event_date' => $certificate->event_date?->toDateString(),
            'total_hours' => $certificate->total_hours !== null ? (float) $certificate->total_hours : 0.0,
            'school_name' => $certificate->school_name,
            'school_logo' => $certificate->school_logo,
            'recognition_text' => $certificate->recognition_text,
            'organizer_signature' => $certificate->organizer_signature,
            'principal_signature' => $certificate->principal_signature,
            'issue_date' => $certificate->issue_date?->toDateString(),
            'issued_by' => $certificate->issued_by,
            'issuer_name' => $certificate->issuer?->name_en ?? $certificate->issuer?->name_bn,
            'email_sent_at' => $certificate->email_sent_at?->toIso8601String(),
            'downloaded_at' => $certificate->downloaded_at?->toIso8601String(),
            'created_at' => $certificate->created_at?->toIso8601String(),
        ];

        if ($includeVerifyData) {
            $payload['verify_code'] = $certificate->verify_code;
            $payload['verify_url'] = $this->certificateVerifyUrl($certificate);
        }

        return $payload;
    }

    public function certificateVerifyUrl(EventVolunteerCertificate $certificate): string
    {
        $base = rtrim((string) config('app.url'), '/');

        return $base.'/api/public/events/certificate/'.rawurlencode($certificate->verify_code);
    }

    public function eligibleVolunteers(Event $event): array
    {
        $assignmentVolunteerIds = EventVolunteerAssignment::where('event_id', $event->id)
            ->whereIn('status', [EventVolunteerAssignment::STATUS_ACCEPTED, EventVolunteerAssignment::STATUS_COMPLETED])
            ->pluck('volunteer_id');
        $attendanceVolunteerIds = EventVolunteerAttendance::where('event_id', $event->id)->pluck('volunteer_id');
        $ids = $assignmentVolunteerIds->merge($attendanceVolunteerIds)->unique()->values();
        $certified = EventVolunteerCertificate::where('event_id', $event->id)->pluck('volunteer_id')->unique();

        return EventVolunteer::where('tenant_id', $event->tenant_id)->whereIn('id', $ids)->get()
            ->map(function (EventVolunteer $volunteer) use ($event, $certified) {
                $assignment = EventVolunteerAssignment::where('event_id', $event->id)
                    ->where('volunteer_id', $volunteer->id)
                    ->with('role')
                    ->orderByRaw("CASE WHEN status = 'completed' THEN 0 WHEN status = 'accepted' THEN 1 ELSE 2 END")
                    ->first();
                $hours = $this->round2((float) EventVolunteerAttendance::where('event_id', $event->id)
                    ->where('volunteer_id', $volunteer->id)->sum('worked_hours'));

                return [
                    'volunteer_id' => $volunteer->id,
                    'volunteer_name' => $volunteer->name,
                    'volunteer_code' => $volunteer->volunteer_code,
                    'email' => $volunteer->email,
                    'phone' => $volunteer->phone,
                    'assignment_id' => $assignment?->id,
                    'role_position' => $assignment?->role?->name,
                    'total_hours' => $hours,
                    'has_certificate' => $certified->contains($volunteer->id),
                ];
            })->values()->all();
    }

    public function generateCertificate(Event $event, array $data, User $actor, bool $notify = true): array
    {
        $volunteer = EventVolunteer::where('tenant_id', $event->tenant_id)->find($data['volunteer_id'] ?? '');
        if (! $volunteer) {
            $this->fail('volunteer_id', 'Volunteer not found in this school.');
        }

        $existing = EventVolunteerCertificate::where('event_id', $event->id)
            ->where('volunteer_id', $volunteer->id)->exists();
        if ($existing && empty($data['force'])) {
            $this->fail('volunteer_id', 'A certificate has already been issued to this volunteer for this event.');
        }

        $assignment = null;
        if (! empty($data['assignment_id'])) {
            $assignment = EventVolunteerAssignment::where('event_id', $event->id)
                ->where('volunteer_id', $volunteer->id)->find($data['assignment_id']);
            if (! $assignment) {
                $this->fail('assignment_id', 'Assignment not found for this volunteer and event.');
            }
        } else {
            $assignment = EventVolunteerAssignment::where('event_id', $event->id)
                ->where('volunteer_id', $volunteer->id)
                ->whereIn('status', [EventVolunteerAssignment::STATUS_ACCEPTED, EventVolunteerAssignment::STATUS_COMPLETED])
                ->with('role')->first();
        }

        $type = $data['certificate_type'] ?? EventVolunteerCertificate::TYPE_VOLUNTEERING;
        if (! array_key_exists($type, EventVolunteerCertificate::TYPES)) {
            $type = EventVolunteerCertificate::TYPE_VOLUNTEERING;
        }

        $tenant = Tenant::find($event->tenant_id);
        $event->loadMissing('organizer');
        $hours = EventVolunteerAttendance::where('event_id', $event->id)
            ->where('volunteer_id', $volunteer->id)->sum('worked_hours');

        $certificate = EventVolunteerCertificate::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'volunteer_id' => $volunteer->id,
            'assignment_id' => $assignment?->id,
            'certificate_number' => $this->generateCertificateNumber($event->tenant_id),
            'certificate_type' => $type,
            'title' => $data['title'] ?? EventVolunteerCertificate::TYPES[$type],
            'volunteer_name' => $data['volunteer_name'] ?? $volunteer->name,
            'role_position' => $data['role_position'] ?? $assignment?->role?->name,
            'event_name' => $event->name_en,
            'event_date' => $event->start_at?->toDateString() ?? now()->toDateString(),
            'total_hours' => $data['total_hours'] ?? $this->round2((float) $hours),
            'school_name' => $data['school_name'] ?? $tenant?->name_en ?? 'School',
            'school_logo' => $data['school_logo'] ?? $tenant?->logo_url,
            'recognition_text' => $data['recognition_text'] ?? 'In recognition of your valuable contribution.',
            'organizer_signature' => $data['organizer_signature'] ?? $event->organizer?->name_en ?? $event->organizer?->name_bn ?? $event->organizer_name,
            'principal_signature' => $data['principal_signature'] ?? null,
            'verify_code' => $this->generateVerifyCode(),
            'issue_date' => now()->toDateString(),
            'issued_by' => $actor->id,
        ]);

        $emailed = false;
        if ($notify) {
            $emailed = $this->notifyCertificate($certificate);
        }

        return [
            'message' => 'Volunteer certificate generated successfully.'.($emailed ? ' Email notification queued.' : ''),
            'certificate' => $this->certificatePayload($certificate->fresh(), true),
        ];
    }

    private function notifyCertificate(EventVolunteerCertificate $certificate): bool
    {
        $certificate->loadMissing('volunteer');
        $volunteer = $certificate->volunteer;
        if (! $volunteer) {
            return false;
        }
        $variables = [
            'volunteer_name' => $certificate->volunteer_name,
            'event_name' => $certificate->event_name,
            'event_code' => $certificate->event?->code ?? '',
            'certificate_number' => $certificate->certificate_number,
            'certificate_type' => $certificate->title,
            'verify_url' => $this->certificateVerifyUrl($certificate),
            'message' => 'Your '.$certificate->title.' for '.$certificate->event_name.' is ready. Certificate No: '.$certificate->certificate_number.'.',
            'subject' => $certificate->title.' - '.$certificate->event_name,
        ];

        $emailQueued = $this->queueForRecipient($certificate->tenant_id, 'event.volunteer.certificate', 'email', $variables, $volunteer->email, $volunteer->phone, $volunteer->user_id);
        $this->queueForRecipient($certificate->tenant_id, 'event.volunteer.certificate', 'push', $variables, $volunteer->email, $volunteer->phone, $volunteer->user_id);
        if ($emailQueued) {
            $certificate->update(['email_sent_at' => now()]);
        }

        return $emailQueued;
    }

    public function bulkGenerateCertificates(Event $event, array $data, User $actor): array
    {
        $volunteerIds = $data['volunteer_ids'] ?? null;
        if (! is_array($volunteerIds) || ! count($volunteerIds)) {
            $volunteerIds = collect($this->eligibleVolunteers($event))
                ->where('has_certificate', false)->pluck('volunteer_id')->all();
        }

        $generated = [];
        $skipped = [];
        foreach ($volunteerIds as $volunteerId) {
            try {
                $result = $this->generateCertificate($event, [
                    'volunteer_id' => $volunteerId,
                    'certificate_type' => $data['certificate_type'] ?? EventVolunteerCertificate::TYPE_VOLUNTEERING,
                ], $actor, (bool) ($data['notify'] ?? true));
                $generated[] = $result['certificate'];
            } catch (ValidationException $e) {
                $skipped[] = ['volunteer_id' => $volunteerId, 'reason' => $e->getMessage()];
            }
        }

        return [
            'message' => count($generated).' certificate(s) generated, '.count($skipped).' skipped.',
            'generated_count' => count($generated),
            'skipped_count' => count($skipped),
            'generated' => $generated,
            'skipped' => $skipped,
        ];
    }

    public function listCertificates(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventVolunteerCertificate::where('event_id', $event->id)
            ->with(['volunteer', 'event', 'assignment.role', 'issuer:id,name_en,name_bn'])
            ->orderByDesc('created_at');
        if (! empty($filters['certificate_type'])) {
            $query->where('certificate_type', $filters['certificate_type']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('volunteer_name', 'like', '%'.$search.'%')
                    ->orWhere('certificate_number', 'like', '%'.$search.'%');
            });
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventVolunteerCertificate $c) => $this->certificatePayload($c));

        return $paginator;
    }

    public function findCertificate(Event $event, string $id): EventVolunteerCertificate
    {
        $certificate = EventVolunteerCertificate::where('event_id', $event->id)->find($id);
        if (! $certificate) {
            $this->fail('certificate', 'Certificate not found for this event.');
        }

        return $certificate;
    }

    public function printCertificateHtml(EventVolunteerCertificate $certificate, bool $markDownloaded = false): string
    {
        $certificate->loadMissing('event');
        if ($markDownloaded) {
            $certificate->update(['downloaded_at' => now()]);
        }
        $logo = $certificate->school_logo
            ? '<img src="'.e($certificate->school_logo).'" alt="School Logo" style="max-height:70px">' 
            : '';
        $hours = $certificate->total_hours !== null ? number_format((float) $certificate->total_hours, 2) : '0.00';
        $verifyUrl = $this->certificateVerifyUrl($certificate);

        return '<!doctype html><html><head><meta charset="utf-8"><title>'.e($certificate->certificate_number).'</title>'
            .'<style>body{font-family:Georgia,serif;background:#f8fafc;padding:24px}.cert{max-width:820px;margin:0 auto;background:#fff;border:8px double #b45309;padding:40px;text-align:center}'
            .'h1{color:#b45309;margin:8px 0}.name{font-size:30px;font-weight:bold;margin:16px 0}.meta{color:#475569;margin:6px 0}.sign{display:flex;justify-content:space-around;margin-top:48px}.sign div{border-top:1px solid #334155;padding-top:6px;min-width:180px}</style>'
            .'</head><body><div class="cert">'
            .$logo
            .'<h2>'.e($certificate->school_name).'</h2>'
            .'<h1>'.e($certificate->title).'</h1>'
            .'<p>This is to certify that</p>'
            .'<div class="name">'.e($certificate->volunteer_name).'</div>'
            .'<p>'.e($certificate->recognition_text).'</p>'
            .'<p class="meta">Event: '.e($certificate->event_name).' | Date: '.e($certificate->event_date?->format('d M Y') ?? '').'</p>'
            .'<p class="meta">Role: '.e($certificate->role_position ?? 'Volunteer').' | Total Hours: '.e($hours).'</p>'
            .'<p class="meta">Certificate No: '.e($certificate->certificate_number).' | Issued: '.e($certificate->issue_date?->format('d M Y') ?? '').'</p>'
            .'<p class="meta">Verify: '.e($verifyUrl).'</p>'
            .'<div class="sign">'
            .'<div>'.e($certificate->organizer_signature ?? 'Event Organizer').'<br><small>Event Organizer</small></div>'
            .'<div>'.e($certificate->principal_signature ?? 'Principal').'<br><small>Principal</small></div>'
            .'</div></div></body></html>';
    }

    public function downloadCertificate(EventVolunteerCertificate $certificate): array
    {
        $html = $this->printCertificateHtml($certificate, true);

        return [
            'certificate' => $this->certificatePayload($certificate->fresh(), true),
            'print_html' => $html,
        ];
    }

    public function emailCertificate(EventVolunteerCertificate $certificate): array
    {
        $certificate->loadMissing('volunteer');
        $email = $certificate->volunteer?->email;
        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail('email', 'Volunteer email is not available.');
        }

        $lines = [
            'Dear '.$certificate->volunteer_name.',',
            '',
            'Congratulations! Your '.$certificate->title.' for '.$certificate->event_name.' is attached below.',
            'Certificate Number: '.$certificate->certificate_number,
            'Verify Online: '.$this->certificateVerifyUrl($certificate),
            '',
            'Thank you for your valuable contribution.',
        ];
        try {
            Mail::raw(implode("\n", $lines), function ($message) use ($email, $certificate) {
                $message->to($email)->subject($certificate->title.' - '.$certificate->event_name);
            });
        } catch (\Throwable $e) {
            $this->fail('email', 'Unable to send email: '.$e->getMessage());
        }

        $certificate->update(['email_sent_at' => now()]);

        return [
            'message' => 'Certificate emailed to '.$email.'.',
            'certificate' => $this->certificatePayload($certificate->fresh(), true),
        ];
    }

    public function verifyCertificate(string $code): array
    {
        $certificate = EventVolunteerCertificate::where('verify_code', $code)->first();
        if (! $certificate) {
            return ['valid' => false, 'message' => 'Certificate not found or verification code is invalid.', 'certificate' => null];
        }

        return [
            'valid' => true,
            'message' => 'Certificate is valid.',
            'certificate' => $this->certificatePayload($certificate, false),
        ];
    }
}

