<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniContact;
use App\Models\AlumniMenteeApplication;
use App\Models\AlumniMentor;
use App\Models\AlumniMentorship;
use App\Models\AlumniMentorshipProgram;
use App\Models\AlumniMentorshipSession;
use App\Models\AlumniPortalNotification;
use App\Models\AlumniProfessionalProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

class AlumniMentorshipService
{
    use AlumniHelpers;

    public function meta(): array
    {
        return [
            'program_types' => $this->keyOptions(AlumniMentorshipProgram::TYPES),
            'program_statuses' => $this->keyOptions(AlumniMentorshipProgram::STATUSES),
            'preferred_mentees' => $this->keyOptions(AlumniMentor::PREFERRED_MENTEES),
            'communication_preferences' => $this->keyOptions(AlumniMentor::COMMUNICATION_PREFERENCES),
            'mentor_statuses' => $this->keyOptions(AlumniMentor::STATUSES),
            'applicant_types' => $this->keyOptions(AlumniMenteeApplication::APPLICANT_TYPES),
            'application_statuses' => $this->keyOptions(AlumniMenteeApplication::STATUSES),
            'mentorship_statuses' => $this->keyOptions(AlumniMentorship::STATUSES),
            'session_statuses' => $this->keyOptions(AlumniMentorshipSession::STATUSES),
            'industries' => $this->keyOptions(AlumniProfessionalProfile::INDUSTRIES),
        ];
    }

    // ===== Programs =====

    public function programs(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniMentorshipProgram::where('tenant_id', $tenantId);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['program_type'])) {
            $query->where('program_type', $filters['program_type']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('description', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniMentorshipProgram $program) => $this->programPayload($program, true));
    }

    public function publicPrograms(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniMentorshipProgram::where('tenant_id', $tenantId)
            ->where('status', AlumniMentorshipProgram::STATUS_ACTIVE);
        if (! empty($filters['program_type'])) {
            $query->where('program_type', $filters['program_type']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where('title', 'ilike', '%'.$search.'%');
        }

        return $query->orderByDesc('start_date')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniMentorshipProgram $program) => $this->programPayload($program, false));
    }

    public function storeProgram(string $tenantId, array $data, User $actor): array
    {
        $program = $this->createProgram($tenantId, $data, $actor);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentorship_program_created', 'alumni_mentorship_program', $program->id, null, [
            'title' => $program->title,
            'program_type' => $program->program_type,
            'status' => $program->status,
        ]);

        return $this->showProgram($tenantId, $program->id);
    }

    public function updateProgram(string $tenantId, string $id, array $data, User $actor): array
    {
        $program = $this->findProgram($tenantId, $id);
        $old = $program->only(['title', 'program_type', 'status', 'start_date', 'end_date', 'max_mentors', 'max_mentees']);

        $attributes = [];
        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '' || mb_strlen($title) > 200) {
                $this->fail('Program title must be between 1 and 200 characters.', 'title');
            }
            $attributes['title'] = $title;
        }
        if (array_key_exists('program_type', $data)) {
            if (! isset(AlumniMentorshipProgram::TYPES[(string) $data['program_type']])) {
                $this->fail('Program type is invalid.', 'program_type');
            }
            $attributes['program_type'] = (string) $data['program_type'];
        }
        if (array_key_exists('status', $data)) {
            if (! isset(AlumniMentorshipProgram::STATUSES[(string) $data['status']])) {
                $this->fail('Program status is invalid.', 'status');
            }
            $attributes['status'] = (string) $data['status'];
        }
        foreach (['description', 'objectives'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        foreach (['start_date', 'end_date'] as $dateField) {
            if (array_key_exists($dateField, $data)) {
                $attributes[$dateField] = ! empty($data[$dateField]) ? Carbon::parse($data[$dateField])->toDateString() : null;
            }
        }
        foreach (['max_mentors', 'max_mentees'] as $limitField) {
            if (array_key_exists($limitField, $data)) {
                if ($data[$limitField] !== null && $data[$limitField] !== '' && (int) $data[$limitField] < 1) {
                    $this->fail('Limit must be at least 1.', $limitField);
                }
                $attributes[$limitField] = $data[$limitField] !== null && $data[$limitField] !== '' ? (int) $data[$limitField] : null;
            }
        }
        if (array_key_exists('settings', $data)) {
            $attributes['settings'] = is_array($data['settings']) ? $data['settings'] : null;
        }
        $start = $attributes['start_date'] ?? $program->start_date?->toDateString();
        $end = $attributes['end_date'] ?? $program->end_date?->toDateString();
        if ($start && $end && Carbon::parse($end)->lt(Carbon::parse($start))) {
            $this->fail('Program end date must be after or equal to start date.', 'end_date');
        }
        $attributes['updated_by'] = $actor->id;
        $program->update($attributes);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentorship_program_updated', 'alumni_mentorship_program', $program->id, $old, $program->fresh()->only(['title', 'program_type', 'status', 'start_date', 'end_date', 'max_mentors', 'max_mentees']));

        return $this->showProgram($tenantId, $program->id);
    }

    public function deleteProgram(string $tenantId, string $id, User $actor): array
    {
        $program = $this->findProgram($tenantId, $id);
        $old = $this->programPayload($program, false);
        $program->delete();

        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentorship_program_deleted', 'alumni_mentorship_program', $id, $old, null);

        return ['deleted' => true, 'id' => $id];
    }

    public function showProgram(string $tenantId, string $id): array
    {
        $program = $this->findProgram($tenantId, $id);

        return $this->programPayload($program, true);
    }

    // ===== Mentors =====

    public function mentorApply(AlumniAccount $account, array $data): array
    {
        $tenantId = $account->tenant_id;
        $alumni = $this->findAlumni($tenantId, $account->alumni_id);
        $alumni->loadMissing(['professionalProfile', 'contact']);
        $program = null;
        if (! empty($data['program_id'])) {
            $program = $this->findProgram($tenantId, (string) $data['program_id']);
            if ($program->status === AlumniMentorshipProgram::STATUS_CLOSED) {
                $this->fail('This mentorship program is closed.', 'program_id');
            }
        }

        $fullName = trim((string) ($data['full_name'] ?? ($alumni->full_name_en ?: $alumni->full_name_bn ?: '')));
        if ($fullName === '' || mb_strlen($fullName) > 200) {
            $this->fail('Full name is required and must not exceed 200 characters.', 'full_name');
        }

        $preferredMentee = (string) ($data['preferred_mentee'] ?? AlumniMentor::PREFERRED_ANY_ALUMNI);
        if (! isset(AlumniMentor::PREFERRED_MENTEES[$preferredMentee])) {
            $this->fail('Preferred mentee is invalid.', 'preferred_mentee');
        }
        $communication = (string) ($data['communication_preference'] ?? AlumniMentor::COMMUNICATION_ONLINE);
        if (! isset(AlumniMentor::COMMUNICATION_PREFERENCES[$communication])) {
            $this->fail('Communication preference is invalid.', 'communication_preference');
        }
        $industry = isset($data['industry']) && $data['industry'] !== '' ? (string) $data['industry'] : null;
        if ($industry !== null && ! isset(AlumniProfessionalProfile::INDUSTRIES[$industry])) {
            $this->fail('Industry is invalid.', 'industry');
        }
        $areas = $this->listValue($data['mentorship_areas'] ?? $data['mentorship_area'] ?? null);
        if ($areas === [] && $alumni->professionalProfile?->expertise_areas) {
            $areas = $this->listValue($alumni->professionalProfile->expertise_areas);
        }
        $languages = $this->listValue($data['languages'] ?? null);
        $expertise = $data['expertise'] ?? null;
        if ($expertise === null && $alumni->professionalProfile?->expertise_areas) {
            $expertiseAreas = $this->listValue($alumni->professionalProfile->expertise_areas);
            $expertise = $expertiseAreas === [] ? null : implode(', ', $expertiseAreas);
        }

        $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
        $professional = AlumniProfessionalProfile::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
        $defaultProfession = trim(implode(' ', array_filter([
            $professional?->current_designation,
            $professional?->current_organization ? 'at '.$professional->current_organization : null,
        ])));
        $email = $data['email'] ?? $account->email ?? $contact?->email_personal ?? $contact?->email_professional;
        $phone = $data['phone'] ?? $account->mobile ?? $contact?->mobile_primary;

        $existingQuery = AlumniMentor::where('tenant_id', $tenantId)
            ->where('alumni_id', $alumni->id);
        if ($program) {
            $existingQuery->where('program_id', $program->id);
        } else {
            $existingQuery->whereNull('program_id');
        }
        $mentor = $existingQuery->first();

        $status = $mentor && $mentor->status === AlumniMentor::STATUS_APPROVED
            ? AlumniMentor::STATUS_APPROVED
            : AlumniMentor::STATUS_PENDING;

        $attributes = [
            'program_id' => $program?->id,
            'alumni_id' => $alumni->id,
            'account_id' => $account->id,
            'full_name' => $fullName,
            'email' => $email,
            'phone' => $phone,
            'photo_url' => $data['photo_url'] ?? $alumni->photo_url,
            'current_profession' => isset($data['current_profession']) && trim((string) $data['current_profession']) !== ''
                ? trim((string) $data['current_profession'])
                : ($defaultProfession ?: null),
            'expertise' => $expertise,
            'mentorship_areas' => $areas,
            'monthly_availability' => $data['monthly_availability'] ?? $data['availability'] ?? null,
            'preferred_mentee' => $preferredMentee,
            'communication_preference' => $communication,
            'languages' => $languages,
            'industry' => $industry ?? $professional?->industry,
            'bio' => $data['bio'] ?? $alumni->bio_about,
            'status' => $status,
        ];
        if ($status === AlumniMentor::STATUS_PENDING) {
            $attributes['approved_badge'] = false;
            $attributes['is_public'] = false;
            $attributes['reviewed_by'] = null;
            $attributes['reviewed_at'] = null;
            $attributes['review_note'] = null;
            $attributes['rejection_reason'] = null;
        }

        if ($mentor) {
            $mentor->update($attributes);
        } else {
            $mentor = AlumniMentor::create($attributes + ['tenant_id' => $tenantId]);
        }

        $this->alumniLogAudit($tenantId, $account, 'alumni_mentor_application_submitted', 'alumni_mentor', $mentor->id, null, [
            'program_id' => $mentor->program_id,
            'full_name' => $mentor->full_name,
            'status' => $mentor->status,
            'industry' => $mentor->industry,
        ]);

        return $this->mentorPayload($mentor->fresh()->load(['program', 'alumni', 'account']), true);
    }

    public function mentorProfile(AlumniAccount $account): array
    {
        $mentors = AlumniMentor::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($account) {
                $q->where('alumni_id', $account->alumni_id)->orWhere('account_id', $account->id);
            })
            ->with(['program', 'alumni', 'account'])
            ->orderByDesc('created_at')
            ->get();

        return [
            'alumni_id' => $account->alumni_id,
            'mentors' => $mentors->map(fn (AlumniMentor $mentor) => $this->mentorPayload($mentor, true))->values()->all(),
            'has_profile' => $mentors->isNotEmpty(),
        ];
    }

    public function mentorsIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniMentor::where('tenant_id', $tenantId)->with(['program', 'alumni', 'account']);
        if (! empty($filters['program_id'])) {
            $query->where('program_id', $filters['program_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['industry'])) {
            $query->where('industry', $filters['industry']);
        }
        if (! empty($filters['preferred_mentee'])) {
            $query->where('preferred_mentee', $filters['preferred_mentee']);
        }
        if (isset($filters['is_public']) && $filters['is_public'] !== '') {
            $query->where('is_public', $this->boolValue($filters['is_public']));
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'ilike', '%'.$search.'%')
                    ->orWhere('current_profession', 'ilike', '%'.$search.'%')
                    ->orWhere('expertise', 'ilike', '%'.$search.'%')
                    ->orWhere('email', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniMentor $mentor) => $this->mentorPayload($mentor, true));
    }

    public function mentorShow(string $tenantId, string $id): array
    {
        $mentor = $this->findMentor($tenantId, $id);
        $mentor->load(['program', 'alumni', 'account']);

        return $this->mentorPayload($mentor, true);
    }

    public function publicMentors(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniMentor::where('tenant_id', $tenantId)
            ->where('status', AlumniMentor::STATUS_APPROVED)
            ->where('approved_badge', true)
            ->where('is_public', true)
            ->with(['program']);
        if (! empty($filters['program_id'])) {
            $query->where('program_id', $filters['program_id']);
        }
        if (! empty($filters['industry'])) {
            $query->where('industry', $filters['industry']);
        }
        if (! empty($filters['preferred_mentee'])) {
            $query->where('preferred_mentee', $filters['preferred_mentee']);
        }
        if (! empty($filters['communication_preference'])) {
            $query->where('communication_preference', $filters['communication_preference']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('full_name', 'ilike', '%'.$search.'%')
                    ->orWhere('current_profession', 'ilike', '%'.$search.'%')
                    ->orWhere('expertise', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('reviewed_at')
            ->orderBy('full_name')
            ->paginate($perPage)
            ->through(fn (AlumniMentor $mentor) => $this->mentorPayload($mentor, false));
    }

    public function publicMentorShow(string $tenantId, string $identifier): array
    {
        $mentor = $this->findPublicMentor($tenantId, $identifier);
        $mentor->load(['program']);

        return $this->mentorPayload($mentor, false);
    }

    public function approveMentor(string $tenantId, string $id, array $data, User $actor): array
    {
        $mentor = $this->findMentor($tenantId, $id);
        $old = $mentor->only(['status', 'approved_badge', 'is_public', 'review_note', 'rejection_reason']);
        $note = isset($data['review_note']) && trim((string) $data['review_note']) !== '' ? trim((string) $data['review_note']) : null;
        $attributes = [
            'status' => AlumniMentor::STATUS_APPROVED,
            'approved_badge' => true,
            'is_public' => array_key_exists('is_public', $data) ? $this->boolValue($data['is_public']) : true,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_note' => $note,
            'rejection_reason' => null,
        ];
        $mentor->update($attributes);

        $this->notifyMentorStatus($mentor, AlumniMentor::STATUS_APPROVED, $note);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentor_approved', 'alumni_mentor', $mentor->id, $old, $mentor->fresh()->only(['status', 'approved_badge', 'is_public', 'review_note']));

        return $this->mentorPayload($mentor->fresh()->load(['program', 'alumni', 'account']), true);
    }

    public function rejectMentor(string $tenantId, string $id, array $data, User $actor): array
    {
        $mentor = $this->findMentor($tenantId, $id);
        $old = $mentor->only(['status', 'approved_badge', 'is_public', 'review_note', 'rejection_reason']);
        $reason = trim((string) ($data['rejection_reason'] ?? $data['reason'] ?? 'Application did not meet mentorship criteria.'));
        $note = isset($data['review_note']) && trim((string) $data['review_note']) !== '' ? trim((string) $data['review_note']) : $reason;
        $mentor->update([
            'status' => AlumniMentor::STATUS_REJECTED,
            'approved_badge' => false,
            'is_public' => false,
            'reviewed_by' => $actor->id,
            'reviewed_at' => now(),
            'review_note' => $note,
            'rejection_reason' => $reason,
        ]);

        $this->notifyMentorStatus($mentor, AlumniMentor::STATUS_REJECTED, $reason);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentor_rejected', 'alumni_mentor', $mentor->id, $old, $mentor->fresh()->only(['status', 'approved_badge', 'is_public', 'rejection_reason']));

        return $this->mentorPayload($mentor->fresh()->load(['program', 'alumni', 'account']), true);
    }

    protected function notifyMentorStatus(AlumniMentor $mentor, string $status, ?string $note): void
    {
        $tenant = Tenant::find($mentor->tenant_id);
        $schoolName = $tenant?->name_en ?: ($tenant?->name ?: config('app.name'));
        $label = AlumniMentor::STATUSES[$status] ?? $status;
        $variables = [
            'mentor_name' => $mentor->full_name,
            'mentor_status' => $label,
            'review_note' => (string) ($note ?? ''),
            'message' => 'Your mentor application status is now '.$label.'.',
            'school_name' => $schoolName,
            'date' => now()->toDateString(),
        ];
        if ($mentor->email) {
            $this->sendAlumniNotification($mentor->tenant_id, 'alumni.mentor_application_status', 'email', $variables, $mentor->email);
        }
        $account = $mentor->account_id
            ? AlumniAccount::where('tenant_id', $mentor->tenant_id)->find($mentor->account_id)
            : null;
        $this->notifyPortal(
            $account,
            'Mentor application '.$label,
            $note ?: 'Your mentor application status is now '.$label.'.',
            AlumniPortalNotification::TYPE_BADGE,
            'alumni.mentor_application_status',
            ['mentor_id' => $mentor->id, 'status' => $status],
            null,
            'alumni_mentor',
            $mentor->id
        );
    }

    // ===== Mentee Applications =====

    public function applicationsIndex(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniMenteeApplication::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($account) {
                $q->where('alumni_id', $account->alumni_id)->orWhere('account_id', $account->id);
            })
            ->with(['program', 'preferredMentor', 'matchedMentor']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniMenteeApplication $application) => $this->applicationPayload($application));
    }

    public function applicationsAdminIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniMenteeApplication::where('tenant_id', $tenantId)
            ->with(['program', 'preferredMentor', 'matchedMentor', 'alumni', 'account']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['program_id'])) {
            $query->where('program_id', $filters['program_id']);
        }
        if (! empty($filters['applicant_type'])) {
            $query->where('applicant_type', $filters['applicant_type']);
        }
        if (! empty($filters['preferred_mentor_industry'])) {
            $query->where('preferred_mentor_industry', $filters['preferred_mentor_industry']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('applicant_name', 'ilike', '%'.$search.'%')
                    ->orWhere('applicant_email', 'ilike', '%'.$search.'%')
                    ->orWhere('applicant_phone', 'ilike', '%'.$search.'%');
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniMenteeApplication $application) => $this->applicationPayload($application));
    }

    public function applicationShow(string $tenantId, string $id, ?AlumniAccount $account = null): array
    {
        $application = $this->findApplication($tenantId, $id);
        if ($account) {
            if ($application->account_id !== $account->id && $application->alumni_id !== $account->alumni_id) {
                $this->fail('You do not have permission to view this application.', 'application');
            }
        }
        $application->load(['program', 'preferredMentor', 'matchedMentor', 'alumni', 'account']);

        return [
            'application' => $this->applicationPayload($application),
            'suggestions' => $this->suggestMentors($application, 5),
        ];
    }

    public function submitApplication(AlumniAccount $account, array $data): array
    {
        $tenantId = $account->tenant_id;
        $alumni = $this->findAlumni($tenantId, $account->alumni_id);
        $alumni->loadMissing('contact');
        $program = null;
        if (! empty($data['program_id'])) {
            $program = $this->findProgram($tenantId, (string) $data['program_id']);
            if ($program->status !== AlumniMentorshipProgram::STATUS_ACTIVE) {
                $this->fail('This mentorship program is not accepting applications.', 'program_id');
            }
        }
        $applicantType = (string) ($data['applicant_type'] ?? AlumniMenteeApplication::APPLICANT_YOUNG_ALUMNI);
        if (! isset(AlumniMenteeApplication::APPLICANT_TYPES[$applicantType])) {
            $this->fail('Applicant type must be student or young alumni.', 'applicant_type');
        }
        $applicantName = trim((string) ($data['applicant_name'] ?? ($alumni->full_name_en ?: $alumni->full_name_bn ?: '')));
        if ($applicantName === '' || mb_strlen($applicantName) > 200) {
            $this->fail('Applicant name is required and must not exceed 200 characters.', 'applicant_name');
        }
        $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
        $email = $data['applicant_email'] ?? $account->email ?? $contact?->email_personal ?? $contact?->email_professional;
        $phone = $data['applicant_phone'] ?? $account->mobile ?? $contact?->mobile_primary;
        $mentorshipType = isset($data['mentorship_type']) && $data['mentorship_type'] !== ''
            ? (string) $data['mentorship_type']
            : $program?->program_type;
        if ($mentorshipType !== null && ! isset(AlumniMentorshipProgram::TYPES[$mentorshipType])) {
            $this->fail('Mentorship type is invalid.', 'mentorship_type');
        }
        $industry = isset($data['preferred_mentor_industry']) && $data['preferred_mentor_industry'] !== ''
            ? (string) $data['preferred_mentor_industry']
            : null;
        if ($industry !== null && ! isset(AlumniProfessionalProfile::INDUSTRIES[$industry])) {
            $this->fail('Preferred mentor industry is invalid.', 'preferred_mentor_industry');
        }
        $preferredMentor = null;
        if (! empty($data['preferred_mentor_id'])) {
            $preferredMentor = $this->findMentor($tenantId, (string) $data['preferred_mentor_id']);
            if ($preferredMentor->status !== AlumniMentor::STATUS_APPROVED) {
                $this->fail('Preferred mentor is not available.', 'preferred_mentor_id');
            }
        }

        $application = AlumniMenteeApplication::create([
            'tenant_id' => $tenantId,
            'program_id' => $program?->id,
            'applicant_type' => $applicantType,
            'alumni_id' => $alumni->id,
            'account_id' => $account->id,
            'applicant_name' => $applicantName,
            'applicant_email' => $email,
            'applicant_phone' => $phone,
            'current_class_or_year' => $data['current_class_or_year'] ?? ($alumni->last_class_name ?: null),
            'organization' => $data['organization'] ?? null,
            'mentorship_type' => $mentorshipType,
            'goals' => $data['goals'] ?? null,
            'preferred_mentor_industry' => $industry,
            'availability' => $data['availability'] ?? null,
            'preferred_mentor_id' => $preferredMentor?->id,
            'status' => AlumniMenteeApplication::STATUS_PENDING,
        ]);

        $this->alumniLogAudit($tenantId, $account, 'alumni_mentee_application_submitted', 'alumni_mentee_application', $application->id, null, [
            'program_id' => $application->program_id,
            'applicant_name' => $application->applicant_name,
            'mentorship_type' => $application->mentorship_type,
            'preferred_mentor_industry' => $application->preferred_mentor_industry,
        ]);

        $application->load(['program', 'preferredMentor', 'matchedMentor']);

        return [
            'application' => $this->applicationPayload($application),
            'suggestions' => $this->suggestMentors($application, 5),
        ];
    }

    public function suggestions(string $tenantId, string $applicationId, int $limit = 5): array
    {
        $application = $this->findApplication($tenantId, $applicationId);
        $application->load(['program', 'preferredMentor', 'matchedMentor']);

        return [
            'application' => $this->applicationPayload($application),
            'suggestions' => $this->suggestMentors($application, $limit),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function suggestMentors(AlumniMenteeApplication $application, int $limit = 5): array
    {
        $mentors = AlumniMentor::where('tenant_id', $application->tenant_id)
            ->where('status', AlumniMentor::STATUS_APPROVED)
            ->where('approved_badge', true)
            ->where('is_public', true)
            ->with(['program'])
            ->get();

        $ranked = $mentors->map(function (AlumniMentor $mentor) use ($application) {
            $match = $this->scoreMentor($application, $mentor);
            $payload = $this->mentorPayload($mentor, false);
            $payload['match_score'] = $match['score'];
            $payload['match_reasons'] = $match['reasons'];

            return $payload;
        })->sortByDesc('match_score')->values();

        return $ranked->take(max(1, $limit))->all();
    }

    public function mentorMatchScore(AlumniMenteeApplication $application, AlumniMentor $mentor): int
    {
        return $this->scoreMentor($application, $mentor)['score'];
    }

    /**
     * Pure matching score: preferred industry (40) + mentorship area (30) + preferred mentee (20).
     *
     * @return array{score: int, reasons: array<int, string>}
     */
    public function scoreMentor(AlumniMenteeApplication $application, AlumniMentor $mentor): array
    {
        $score = 0;
        $reasons = [];

        if ($application->preferred_mentor_industry && $mentor->industry === $application->preferred_mentor_industry) {
            $score += 40;
            $reasons[] = 'preferred_industry_match';
        }

        $requestedType = $application->mentorship_type
            ?: ($application->relationLoaded('program') ? $application->program?->program_type : null);
        $areas = is_array($mentor->mentorship_areas) ? $mentor->mentorship_areas : [];
        $mentorProgramType = $mentor->relationLoaded('program') ? $mentor->program?->program_type : null;
        if ($requestedType !== null && (
            in_array($requestedType, $areas, true)
            || ($mentorProgramType !== null && $mentorProgramType === $requestedType)
            || ($mentor->industry !== null && in_array($mentor->industry, $areas, true))
        )) {
            $score += 30;
            $reasons[] = 'mentorship_area_match';
        }

        $preferred = (string) $mentor->preferred_mentee;
        $preferredMatches = match ($application->applicant_type) {
            AlumniMenteeApplication::APPLICANT_STUDENT => in_array($preferred, [
                AlumniMentor::PREFERRED_CURRENT_STUDENTS,
                AlumniMentor::PREFERRED_ANY_ALUMNI,
            ], true),
            AlumniMenteeApplication::APPLICANT_YOUNG_ALUMNI => in_array($preferred, [
                AlumniMentor::PREFERRED_RECENT_GRADUATES,
                AlumniMentor::PREFERRED_ANY_ALUMNI,
            ], true),
            default => $preferred === AlumniMentor::PREFERRED_ANY_ALUMNI,
        };
        if ($preferredMatches) {
            $score += 20;
            $reasons[] = 'preferred_mentee_match';
        }

        return ['score' => $score, 'reasons' => $reasons];
    }

    public function selectMentor(AlumniAccount $account, string $applicationId, array $data): array
    {
        $tenantId = $account->tenant_id;
        $application = $this->findApplication($tenantId, $applicationId);
        if ($application->account_id !== $account->id && $application->alumni_id !== $account->alumni_id) {
            $this->fail('You do not have permission to update this application.', 'application');
        }
        if (! in_array($application->status, [
            AlumniMenteeApplication::STATUS_PENDING,
            AlumniMenteeApplication::STATUS_MATCHED,
            AlumniMenteeApplication::STATUS_MENTOR_DECLINED,
        ], true)) {
            $this->fail('A mentor cannot be selected for this application in its current status.', 'application');
        }
        $mentorId = (string) ($data['mentor_id'] ?? $data['preferred_mentor_id'] ?? '');
        if ($mentorId === '') {
            $this->fail('Mentor is required.', 'mentor_id');
        }
        $mentor = $this->findMentor($tenantId, $mentorId);
        if ($mentor->status !== AlumniMentor::STATUS_APPROVED) {
            $this->fail('Selected mentor is not approved.', 'mentor_id');
        }
        if ($application->alumni_id !== null && $mentor->alumni_id !== null && $application->alumni_id === $mentor->alumni_id) {
            $this->fail('You cannot select yourself as a mentor.', 'mentor_id');
        }
        $existing = AlumniMentorship::where('tenant_id', $tenantId)
            ->where('mentee_application_id', $application->id)
            ->where('mentor_id', $mentor->id)
            ->first();
        if ($existing) {
            $this->fail('You have already selected this mentor.', 'mentor_id');
        }

        $mentorship = AlumniMentorship::create([
            'tenant_id' => $tenantId,
            'program_id' => $application->program_id ?: $mentor->program_id,
            'mentor_id' => $mentor->id,
            'mentee_application_id' => $application->id,
            'mentee_alumni_id' => $application->alumni_id,
            'mentee_account_id' => $account->id,
            'status' => AlumniMentorship::STATUS_PENDING_MENTOR_APPROVAL,
            'requested_at' => now(),
        ]);

        $application->update([
            'status' => AlumniMenteeApplication::STATUS_MATCHED,
            'matched_mentor_id' => $mentor->id,
            'matched_at' => now(),
        ]);

        $menteeName = $application->applicant_name ?: ($this->findAlumni($tenantId, $account->alumni_id)->full_name_en ?: 'Alumni');
        $tenant = Tenant::find($tenantId);
        $schoolName = $tenant?->name_en ?: ($tenant?->name ?: config('app.name'));
        $type = $application->mentorship_type ?: ($mentor->program?->program_type ?? '');
        $variables = [
            'mentor_name' => $mentor->full_name,
            'mentee_name' => $menteeName,
            'mentorship_type' => AlumniMentorshipProgram::TYPES[$type] ?? (string) $type,
            'message' => $menteeName.' has requested you as a mentor.',
            'school_name' => $schoolName,
            'date' => now()->toDateString(),
        ];
        $mentorEmail = $mentor->email ?: ($mentor->account_id ? AlumniAccount::where('tenant_id', $tenantId)->find($mentor->account_id)?->email : null);
        if ($mentorEmail) {
            $this->sendAlumniNotification($tenantId, 'alumni.mentorship_request', 'email', $variables, $mentorEmail);
        }
        $this->notifyPortal(
            $account,
            'Mentor request submitted',
            'Your mentorship request has been sent to '.$mentor->full_name.'.',
            AlumniPortalNotification::TYPE_MESSAGE,
            'alumni.mentee_mentor_selected',
            ['mentorship_id' => $mentorship->id, 'mentor_id' => $mentor->id],
            null,
            'alumni_mentorship',
            $mentorship->id
        );

        $this->alumniLogAudit($tenantId, $account, 'alumni_mentee_mentor_selected', 'alumni_mentorship', $mentorship->id, null, [
            'application_id' => $application->id,
            'mentor_id' => $mentor->id,
            'status' => $mentorship->status,
        ]);

        $mentorship->load(['mentor.program', 'menteeApplication', 'menteeAlumni', 'program', 'mentor.account']);

        return [
            'mentorship' => $this->mentorshipPayload($mentorship, true),
            'application' => $this->applicationPayload($application->fresh()->load(['program', 'preferredMentor', 'matchedMentor'])),
        ];
    }

    // ===== Mentorships & Sessions =====

    public function mentorshipsIndex(AlumniAccount $account, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $mentorIds = AlumniMentor::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($account) {
                $q->where('alumni_id', $account->alumni_id)->orWhere('account_id', $account->id);
            })
            ->pluck('id')
            ->all();

        $query = AlumniMentorship::where('tenant_id', $account->tenant_id)
            ->where(function ($q) use ($account, $mentorIds) {
                $q->where('mentee_alumni_id', $account->alumni_id)
                    ->orWhere('mentee_account_id', $account->id);
                if ($mentorIds !== []) {
                    $q->orWhereIn('mentor_id', $mentorIds);
                }
            })
            ->with(['mentor.program', 'menteeApplication', 'menteeAlumni', 'program', 'sessions']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['program_id'])) {
            $query->where('program_id', $filters['program_id']);
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniMentorship $mentorship) => $this->mentorshipPayload($mentorship));
    }

    public function mentorshipsAdminIndex(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniMentorship::where('tenant_id', $tenantId)
            ->with(['mentor.program', 'menteeApplication', 'menteeAlumni', 'program', 'sessions']);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['program_id'])) {
            $query->where('program_id', $filters['program_id']);
        }
        if (! empty($filters['mentor_id'])) {
            $query->where('mentor_id', $filters['mentor_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->whereHas('mentor', fn ($mq) => $mq->where('full_name', 'ilike', '%'.$search.'%'))
                    ->orWhereHas('menteeApplication', fn ($aq) => $aq->where('applicant_name', 'ilike', '%'.$search.'%'));
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniMentorship $mentorship) => $this->mentorshipPayload($mentorship));
    }

    public function mentorshipShow(string $tenantId, string $id, ?AlumniAccount $account = null): array
    {
        $mentorship = $this->findMentorship($tenantId, $id);
        $mentorship->load(['mentor.program', 'mentor.alumni', 'mentor.account', 'menteeApplication', 'menteeAlumni', 'menteeAccount', 'program', 'sessions']);
        if ($account) {
            $mentor = $mentorship->mentor;
            $isMentee = $mentorship->mentee_alumni_id === $account->alumni_id || $mentorship->mentee_account_id === $account->id;
            $isMentor = $mentor && ($mentor->alumni_id === $account->alumni_id || $mentor->account_id === $account->id);
            if (! $isMentee && ! $isMentor) {
                $this->fail('You do not have permission to view this mentorship.', 'mentorship');
            }
        }

        return $this->mentorshipPayload($mentorship, true);
    }

    public function approveMentorship(string $tenantId, string $id, array $data = [], User|AlumniAccount|null $actor = null): array
    {
        $mentorship = $this->findMentorship($tenantId, $id);
        $this->assertMentorshipAccess($mentorship, $actor, true);
        if ($mentorship->status !== AlumniMentorship::STATUS_PENDING_MENTOR_APPROVAL) {
            $this->fail('Only pending mentor approval mentorships can be approved.', 'status');
        }
        $old = ['status' => $mentorship->status];
        $now = now();
        $mentorship->update([
            'status' => AlumniMentorship::STATUS_ACTIVE,
            'mentor_approved_at' => $now,
            'started_at' => $now,
            'decline_reason' => null,
        ]);

        if ($mentorship->menteeApplication) {
            $mentorship->menteeApplication->update([
                'status' => AlumniMenteeApplication::STATUS_ACTIVE,
                'matched_mentor_id' => $mentorship->mentor_id,
                'matched_at' => $mentorship->menteeApplication->matched_at ?? $now,
            ]);
        }

        $this->notifyMentorshipStatus($mentorship, AlumniMentorship::STATUS_ACTIVE, null, $actor);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentorship_approved', 'alumni_mentorship', $mentorship->id, $old, ['status' => $mentorship->status]);

        return $this->mentorshipShow($tenantId, $mentorship->id);
    }

    public function declineMentorship(string $tenantId, string $id, array $data = [], User|AlumniAccount|null $actor = null): array
    {
        $mentorship = $this->findMentorship($tenantId, $id);
        $this->assertMentorshipAccess($mentorship, $actor, true);
        if ($mentorship->status !== AlumniMentorship::STATUS_PENDING_MENTOR_APPROVAL) {
            $this->fail('Only pending mentor approval mentorships can be declined.', 'status');
        }
        $old = ['status' => $mentorship->status];
        $reason = trim((string) ($data['decline_reason'] ?? $data['reason'] ?? 'Mentor declined the request.'));
        $mentorship->update([
            'status' => AlumniMentorship::STATUS_DECLINED,
            'mentor_declined_at' => now(),
            'decline_reason' => $reason,
        ]);

        if ($mentorship->menteeApplication) {
            $mentorship->menteeApplication->update(['status' => AlumniMenteeApplication::STATUS_MENTOR_DECLINED]);
        }

        $this->notifyMentorshipStatus($mentorship, AlumniMentorship::STATUS_DECLINED, $reason, $actor);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentorship_declined', 'alumni_mentorship', $mentorship->id, $old, [
            'status' => $mentorship->status,
            'decline_reason' => $reason,
        ]);

        return $this->mentorshipShow($tenantId, $mentorship->id);
    }

    public function logSession(string $tenantId, string $mentorshipId, array $data, User|AlumniAccount|null $actor = null): array
    {
        $mentorship = $this->findMentorship($tenantId, $mentorshipId);
        $this->assertMentorshipAccess($mentorship, $actor);
        if ($mentorship->status !== AlumniMentorship::STATUS_ACTIVE) {
            $this->fail('Sessions can only be logged for active mentorships.', 'mentorship');
        }
        if (empty($data['session_date'])) {
            $this->fail('Session date is required.', 'session_date');
        }
        $sessionDate = Carbon::parse($data['session_date']);
        $duration = isset($data['duration_minutes']) && $data['duration_minutes'] !== '' ? (int) $data['duration_minutes'] : null;
        if ($duration !== null && ($duration < 0 || $duration > 1440)) {
            $this->fail('Duration must be between 0 and 1440 minutes.', 'duration_minutes');
        }
        $status = (string) ($data['status'] ?? AlumniMentorshipSession::STATUS_SCHEDULED);
        if (! isset(AlumniMentorshipSession::STATUSES[$status])) {
            $this->fail('Session status is invalid.', 'status');
        }
        $rating = isset($data['mentor_rating']) && $data['mentor_rating'] !== '' ? (int) $data['mentor_rating'] : null;
        if ($rating !== null && ($rating < 1 || $rating > 5)) {
            $this->fail('Mentor rating must be between 1 and 5.', 'mentor_rating');
        }

        $session = AlumniMentorshipSession::create([
            'tenant_id' => $tenantId,
            'mentorship_id' => $mentorship->id,
            'session_date' => $sessionDate->toDateString(),
            'duration_minutes' => $duration,
            'topics_discussed' => $data['topics_discussed'] ?? null,
            'next_steps' => $data['next_steps'] ?? null,
            'progress_notes' => $data['progress_notes'] ?? null,
            'mentor_feedback' => $data['mentor_feedback'] ?? null,
            'mentee_feedback' => $data['mentee_feedback'] ?? null,
            'mentor_rating' => $rating,
            'status' => $status,
            'completed_at' => $status === AlumniMentorshipSession::STATUS_COMPLETED ? now() : null,
            'logged_by' => $actor?->id,
            'logged_by_type' => $actor instanceof AlumniAccount ? 'alumni' : ($actor instanceof User ? 'user' : null),
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentorship_session_logged', 'alumni_mentorship_session', $session->id, null, [
            'mentorship_id' => $mentorship->id,
            'session_date' => $session->session_date?->toDateString(),
            'status' => $session->status,
        ]);

        return $this->sessionPayload($session->fresh());
    }

    public function completeSession(string $tenantId, string $mentorshipId, string $sessionId, array $data, User|AlumniAccount|null $actor = null): array
    {
        $mentorship = $this->findMentorship($tenantId, $mentorshipId);
        $this->assertMentorshipAccess($mentorship, $actor);
        $session = $this->findSession($tenantId, $sessionId, $mentorship->id);
        $old = ['status' => $session->status, 'completed_at' => $session->completed_at?->toIso8601String()];

        $attributes = [
            'status' => AlumniMentorshipSession::STATUS_COMPLETED,
            'completed_at' => ! empty($data['completed_at']) ? Carbon::parse($data['completed_at']) : ($session->completed_at ?? now()),
        ];
        foreach (['topics_discussed', 'next_steps', 'progress_notes', 'mentor_feedback', 'mentee_feedback'] as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $data[$field] === '' ? null : $data[$field];
            }
        }
        if (array_key_exists('duration_minutes', $data)) {
            $duration = $data['duration_minutes'] !== null && $data['duration_minutes'] !== '' ? (int) $data['duration_minutes'] : null;
            if ($duration !== null && ($duration < 0 || $duration > 1440)) {
                $this->fail('Duration must be between 0 and 1440 minutes.', 'duration_minutes');
            }
            $attributes['duration_minutes'] = $duration;
        }
        if (array_key_exists('mentor_rating', $data)) {
            $rating = $data['mentor_rating'] !== null && $data['mentor_rating'] !== '' ? (int) $data['mentor_rating'] : null;
            if ($rating !== null && ($rating < 1 || $rating > 5)) {
                $this->fail('Mentor rating must be between 1 and 5.', 'mentor_rating');
            }
            $attributes['mentor_rating'] = $rating;
        }
        $session->update($attributes);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentorship_session_completed', 'alumni_mentorship_session', $session->id, $old, [
            'mentorship_id' => $mentorship->id,
            'status' => $session->status,
            'completed_at' => $session->completed_at?->toIso8601String(),
        ]);

        return $this->sessionPayload($session->fresh());
    }

    public function sessionFeedback(AlumniAccount $account, string $sessionId, array $data): array
    {
        $session = $this->findSession($account->tenant_id, $sessionId);
        $mentorship = $session->mentorship ?: $this->findMentorship($account->tenant_id, $session->mentorship_id);
        $mentor = AlumniMentor::where('tenant_id', $account->tenant_id)->find($mentorship->mentor_id);
        $isMentee = $mentorship->mentee_alumni_id === $account->alumni_id || $mentorship->mentee_account_id === $account->id;
        $isMentor = $mentor && ($mentor->alumni_id === $account->alumni_id || $mentor->account_id === $account->id);
        if (! $isMentee && ! $isMentor) {
            $this->fail('You do not have permission to provide feedback for this session.', 'session');
        }

        $attributes = [];
        if ($isMentee) {
            if (array_key_exists('mentee_feedback', $data) || array_key_exists('feedback', $data)) {
                $feedback = $data['mentee_feedback'] ?? $data['feedback'] ?? null;
                $attributes['mentee_feedback'] = is_string($feedback) && trim($feedback) === '' ? null : $feedback;
            }
        }
        if ($isMentor) {
            if (array_key_exists('mentor_feedback', $data) || array_key_exists('feedback', $data)) {
                $feedback = $data['mentor_feedback'] ?? $data['feedback'] ?? null;
                $attributes['mentor_feedback'] = is_string($feedback) && trim($feedback) === '' ? null : $feedback;
            }
        }
        if (array_key_exists('mentor_rating', $data) || array_key_exists('rating', $data)) {
            $rating = $data['mentor_rating'] ?? $data['rating'] ?? null;
            if ($rating !== null && $rating !== '') {
                $value = (int) $rating;
                if ($value < 1 || $value > 5) {
                    $this->fail('Mentor rating must be between 1 and 5.', 'rating');
                }
                $attributes['mentor_rating'] = $value;
            }
        }
        if ($attributes === []) {
            $this->fail('Feedback or rating is required.', 'feedback');
        }
        $session->update($attributes);

        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_mentorship_session_feedback_submitted', 'alumni_mentorship_session', $session->id, null, [
            'role' => $isMentee ? 'mentee' : 'mentor',
            'mentor_rating' => $session->mentor_rating,
        ]);

        return $this->sessionPayload($session->fresh());
    }

    public function completeMentorship(string $tenantId, string $mentorshipId, array $data = [], User|AlumniAccount|null $actor = null): array
    {
        $mentorship = $this->findMentorship($tenantId, $mentorshipId);
        $this->assertMentorshipAccess($mentorship, $actor);
        if ($mentorship->status !== AlumniMentorship::STATUS_ACTIVE) {
            $this->fail('Only active mentorships can be completed.', 'status');
        }
        $old = ['status' => $mentorship->status];
        $now = now();
        $mentorship->update([
            'status' => AlumniMentorship::STATUS_COMPLETED,
            'completed_at' => ! empty($data['completed_at']) ? Carbon::parse($data['completed_at']) : $now,
        ]);
        if ($mentorship->menteeApplication) {
            $mentorship->menteeApplication->update(['status' => AlumniMenteeApplication::STATUS_COMPLETED]);
        }

        $this->notifyMentorshipStatus($mentorship, AlumniMentorship::STATUS_COMPLETED, null, $actor);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_mentorship_completed', 'alumni_mentorship', $mentorship->id, $old, ['status' => $mentorship->status]);

        return $this->mentorshipShow($tenantId, $mentorship->id);
    }

    public function rateMentorship(AlumniAccount $account, string $mentorshipId, array $data): array
    {
        $mentorship = $this->findMentorship($account->tenant_id, $mentorshipId);
        $isMentee = $mentorship->mentee_alumni_id === $account->alumni_id || $mentorship->mentee_account_id === $account->id;
        if (! $isMentee) {
            $this->fail('Only the mentee can rate this mentorship.', 'mentorship');
        }
        if (! in_array($mentorship->status, [AlumniMentorship::STATUS_ACTIVE, AlumniMentorship::STATUS_COMPLETED], true)) {
            $this->fail('Only active or completed mentorships can be rated.', 'status');
        }
        if (! isset($data['rating']) && ! isset($data['mentor_rating'])) {
            $this->fail('Rating is required.', 'rating');
        }
        $rating = (int) ($data['rating'] ?? $data['mentor_rating']);
        if ($rating < 1 || $rating > 5) {
            $this->fail('Rating must be between 1 and 5.', 'rating');
        }
        $comment = isset($data['rating_comment']) && trim((string) $data['rating_comment']) !== ''
            ? trim((string) $data['rating_comment'])
            : (isset($data['comment']) ? trim((string) $data['comment']) : null);
        $old = ['rating' => $mentorship->rating, 'rating_comment' => $mentorship->rating_comment];
        $mentorship->update(['rating' => $rating, 'rating_comment' => $comment]);

        $mentor = AlumniMentor::where('tenant_id', $account->tenant_id)->find($mentorship->mentor_id);
        if ($mentor) {
            $tenant = Tenant::find($account->tenant_id);
            $schoolName = $tenant?->name_en ?: ($tenant?->name ?: config('app.name'));
            $menteeName = $mentorship->menteeApplication?->applicant_name
                ?: ($mentorship->menteeAlumni?->full_name_en ?: 'Mentee');
            $type = $mentorship->menteeApplication?->mentorship_type ?: '';
            $variables = [
                'mentor_name' => $mentor->full_name,
                'mentee_name' => $menteeName,
                'mentorship_type' => AlumniMentorshipProgram::TYPES[$type] ?? (string) $type,
                'mentorship_status' => 'Rated '.$rating.'/5',
                'message' => $menteeName.' rated your mentorship '.$rating.'/5.',
                'school_name' => $schoolName,
                'date' => now()->toDateString(),
            ];
            $mentorEmail = $mentor->email ?: ($mentor->account_id ? AlumniAccount::where('tenant_id', $account->tenant_id)->find($mentor->account_id)?->email : null);
            if ($mentorEmail) {
                $this->sendAlumniNotification($account->tenant_id, 'alumni.mentorship_status', 'email', $variables, $mentorEmail);
            }
        }
        $this->alumniLogAudit($account->tenant_id, $account, 'alumni_mentorship_rated', 'alumni_mentorship', $mentorship->id, $old, [
            'rating' => $rating,
            'rating_comment' => $comment,
        ]);

        return $this->mentorshipShow($account->tenant_id, $mentorship->id, $account);
    }

    protected function assertMentorshipAccess(AlumniMentorship $mentorship, User|AlumniAccount|null $actor, bool $mentorOnly = false): void
    {
        if (! $actor instanceof AlumniAccount) {
            return;
        }

        $mentor = AlumniMentor::where('tenant_id', $mentorship->tenant_id)->find($mentorship->mentor_id);
        $isMentor = $mentor && (
            ($mentor->alumni_id !== null && $mentor->alumni_id === $actor->alumni_id)
            || ($mentor->account_id !== null && $mentor->account_id === $actor->id)
        );
        if ($mentorOnly) {
            if (! $isMentor) {
                $this->fail('Only the assigned mentor can perform this action.', 'mentorship');
            }

            return;
        }

        $isMentee = ($mentorship->mentee_alumni_id !== null && $mentorship->mentee_alumni_id === $actor->alumni_id)
            || ($mentorship->mentee_account_id !== null && $mentorship->mentee_account_id === $actor->id);
        if (! $isMentor && ! $isMentee) {
            $this->fail('You do not have permission to access this mentorship.', 'mentorship');
        }
    }

    protected function notifyMentorshipStatus(AlumniMentorship $mentorship, string $status, ?string $reason, User|AlumniAccount|null $actor = null): void
    {
        $mentorship->loadMissing(['mentor', 'menteeApplication', 'menteeAlumni', 'menteeAccount', 'program']);
        $mentor = $mentorship->mentor;
        $application = $mentorship->menteeApplication;
        $menteeName = $application?->applicant_name ?: ($mentorship->menteeAlumni?->full_name_en ?: 'Mentee');
        $mentorName = $mentor?->full_name ?: 'Mentor';
        $type = $application?->mentorship_type ?: ($mentorship->program?->program_type ?? '');
        $tenant = Tenant::find($mentorship->tenant_id);
        $schoolName = $tenant?->name_en ?: ($tenant?->name ?: config('app.name'));
        $label = AlumniMentorship::STATUSES[$status] ?? $status;
        $message = in_array($status, [AlumniMentorship::STATUS_DECLINED], true)
            ? 'Your mentorship request was declined.'.($reason ? ' Reason: '.$reason : '')
            : 'Your mentorship is now '.$label.'.';
        $variables = [
            'mentor_name' => $mentorName,
            'mentee_name' => $menteeName,
            'mentorship_type' => AlumniMentorshipProgram::TYPES[$type] ?? (string) $type,
            'mentorship_status' => $label,
            'message' => $message,
            'school_name' => $schoolName,
            'date' => now()->toDateString(),
        ];
        $email = $application?->applicant_email
            ?: $mentorship->menteeAccount?->email
            ?: ($mentorship->mentee_alumni_id ? AlumniContact::where('tenant_id', $mentorship->tenant_id)->where('alumni_id', $mentorship->mentee_alumni_id)->first()?->email_personal : null);
        if ($email) {
            $this->sendAlumniNotification($mentorship->tenant_id, 'alumni.mentorship_status', 'email', $variables, $email);
        }
        $account = $mentorship->menteeAccount;
        if (! $account && $mentorship->mentee_account_id) {
            $account = AlumniAccount::where('tenant_id', $mentorship->tenant_id)->find($mentorship->mentee_account_id);
        }
        $this->notifyPortal(
            $account,
            'Mentorship '.$label,
            $message,
            AlumniPortalNotification::TYPE_MESSAGE,
            'alumni.mentorship_status',
            ['mentorship_id' => $mentorship->id, 'status' => $status],
            null,
            'alumni_mentorship',
            $mentorship->id
        );
    }

    // ===== Dashboard / Analytics =====

    public function dashboard(string $tenantId): array
    {
        $metrics = $this->analytics($tenantId);

        return [
            'metrics' => $metrics,
            'recent_mentorships' => AlumniMentorship::where('tenant_id', $tenantId)
                ->with(['mentor', 'menteeApplication', 'program'])
                ->orderByDesc('created_at')
                ->limit(10)
                ->get()
                ->map(fn (AlumniMentorship $mentorship) => $this->mentorshipPayload($mentorship))
                ->values()
                ->all(),
            'pending_mentors' => AlumniMentor::where('tenant_id', $tenantId)
                ->where('status', AlumniMentor::STATUS_PENDING)
                ->with(['program', 'alumni', 'account'])
                ->orderByDesc('created_at')
                ->limit(10)
                ->get()
                ->map(fn (AlumniMentor $mentor) => $this->mentorPayload($mentor, true))
                ->values()
                ->all(),
        ];
    }

    public function analytics(string $tenantId): array
    {
        $mentorships = AlumniMentorship::where('tenant_id', $tenantId);
        $totalMentorships = (clone $mentorships)->count();
        $activeMentorships = (clone $mentorships)->where('status', AlumniMentorship::STATUS_ACTIVE)->count();
        $completedMentorships = (clone $mentorships)->where('status', AlumniMentorship::STATUS_COMPLETED)->count();
        $pendingMentorships = (clone $mentorships)->where('status', AlumniMentorship::STATUS_PENDING_MENTOR_APPROVAL)->count();

        $sessionsCompleted = AlumniMentorshipSession::where('tenant_id', $tenantId)
            ->where('status', AlumniMentorshipSession::STATUS_COMPLETED)
            ->count();
        $sessionsScheduled = AlumniMentorshipSession::where('tenant_id', $tenantId)
            ->where('status', AlumniMentorshipSession::STATUS_SCHEDULED)
            ->count();
        $ratingAvg = AlumniMentorship::where('tenant_id', $tenantId)
            ->whereNotNull('rating')
            ->avg('rating');
        if ($ratingAvg === null) {
            $ratingAvg = AlumniMentorshipSession::where('tenant_id', $tenantId)
                ->whereNotNull('mentor_rating')
                ->avg('mentor_rating');
        }

        $industryRows = AlumniMenteeApplication::where('tenant_id', $tenantId)
            ->whereNotNull('preferred_mentor_industry')
            ->where('preferred_mentor_industry', '!=', '')
            ->selectRaw('preferred_mentor_industry as industry, COUNT(*) as total')
            ->groupBy('preferred_mentor_industry')
            ->orderByDesc('total')
            ->get();
        $mostRequestedIndustries = [];
        foreach ($industryRows as $row) {
            $key = (string) $row->industry;
            $mostRequestedIndustries[] = [
                'industry' => $key,
                'industry_label' => AlumniProfessionalProfile::INDUSTRIES[$key] ?? $key,
                'count' => (int) $row->total,
            ];
        }

        $statusRows = AlumniMentorship::where('tenant_id', $tenantId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->get();
        $statusBreakdown = [];
        foreach ($statusRows as $row) {
            $key = (string) $row->status;
            $statusBreakdown[] = [
                'status' => $key,
                'status_label' => AlumniMentorship::STATUSES[$key] ?? $key,
                'count' => (int) $row->total,
            ];
        }

        $programs = AlumniMentorshipProgram::where('tenant_id', $tenantId)
            ->orderBy('title')
            ->get()
            ->map(function (AlumniMentorshipProgram $program) {
                return [
                    'id' => $program->id,
                    'title' => $program->title,
                    'program_type' => $program->program_type,
                    'status' => $program->status,
                    'mentors' => AlumniMentor::where('tenant_id', $program->tenant_id)->where('program_id', $program->id)->count(),
                    'approved_mentors' => AlumniMentor::where('tenant_id', $program->tenant_id)->where('program_id', $program->id)->where('status', AlumniMentor::STATUS_APPROVED)->count(),
                    'applications' => AlumniMenteeApplication::where('tenant_id', $program->tenant_id)->where('program_id', $program->id)->count(),
                    'active_mentorships' => AlumniMentorship::where('tenant_id', $program->tenant_id)->where('program_id', $program->id)->where('status', AlumniMentorship::STATUS_ACTIVE)->count(),
                ];
            })
            ->values()
            ->all();

        return [
            'total_programs' => AlumniMentorshipProgram::where('tenant_id', $tenantId)->count(),
            'active_programs' => AlumniMentorshipProgram::where('tenant_id', $tenantId)->where('status', AlumniMentorshipProgram::STATUS_ACTIVE)->count(),
            'total_mentors' => AlumniMentor::where('tenant_id', $tenantId)->count(),
            'approved_mentors' => AlumniMentor::where('tenant_id', $tenantId)->where('status', AlumniMentor::STATUS_APPROVED)->count(),
            'pending_mentor_applications' => AlumniMentor::where('tenant_id', $tenantId)->where('status', AlumniMentor::STATUS_PENDING)->count(),
            'total_applications' => AlumniMenteeApplication::where('tenant_id', $tenantId)->count(),
            'pending_applications' => AlumniMenteeApplication::where('tenant_id', $tenantId)->where('status', AlumniMenteeApplication::STATUS_PENDING)->count(),
            'total_mentorships' => $totalMentorships,
            'active_mentorships' => $activeMentorships,
            'pending_mentorships' => $pendingMentorships,
            'completed_mentorships' => $completedMentorships,
            'sessions_completed' => $sessionsCompleted,
            'sessions_scheduled' => $sessionsScheduled,
            'mentor_rating_average' => $ratingAvg !== null ? round((float) $ratingAvg, 2) : 0.0,
            'most_requested_industries' => $mostRequestedIndustries,
            'mentorship_status_breakdown' => $statusBreakdown,
            'programs' => $programs,
        ];
    }

    // ===== Finders =====

    public function findProgram(string $tenantId, string $id): AlumniMentorshipProgram
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $program = AlumniMentorshipProgram::where('tenant_id', $tenantId)->find($id);
        if (! $program) {
            abort(404);
        }

        return $program;
    }

    public function findMentor(string $tenantId, string $id): AlumniMentor
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $mentor = AlumniMentor::where('tenant_id', $tenantId)->find($id);
        if (! $mentor) {
            abort(404);
        }

        return $mentor;
    }

    public function findPublicMentor(string $tenantId, string $identifier): AlumniMentor
    {
        if (! Str::isUuid($identifier)) {
            abort(404);
        }
        $mentor = AlumniMentor::where('tenant_id', $tenantId)
            ->where('id', $identifier)
            ->where('status', AlumniMentor::STATUS_APPROVED)
            ->where('approved_badge', true)
            ->where('is_public', true)
            ->first();
        if (! $mentor) {
            abort(404);
        }

        return $mentor;
    }

    public function findApplication(string $tenantId, string $id): AlumniMenteeApplication
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $application = AlumniMenteeApplication::where('tenant_id', $tenantId)->find($id);
        if (! $application) {
            abort(404);
        }

        return $application;
    }

    public function findMentorship(string $tenantId, string $id): AlumniMentorship
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $mentorship = AlumniMentorship::where('tenant_id', $tenantId)->find($id);
        if (! $mentorship) {
            abort(404);
        }

        return $mentorship;
    }

    public function findSession(string $tenantId, string $id, ?string $mentorshipId = null): AlumniMentorshipSession
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $query = AlumniMentorshipSession::where('tenant_id', $tenantId);
        if ($mentorshipId !== null) {
            $query->where('mentorship_id', $mentorshipId);
        }
        $session = $query->find($id);
        if (! $session) {
            abort(404);
        }

        return $session;
    }

    // ===== Payloads =====

    protected function createProgram(string $tenantId, array $data, User $actor): AlumniMentorshipProgram
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 200) {
            $this->fail('Program title is required and must not exceed 200 characters.', 'title');
        }
        $type = (string) ($data['program_type'] ?? '');
        if (! isset(AlumniMentorshipProgram::TYPES[$type])) {
            $this->fail('Program type is invalid.', 'program_type');
        }
        $status = (string) ($data['status'] ?? AlumniMentorshipProgram::STATUS_DRAFT);
        if (! isset(AlumniMentorshipProgram::STATUSES[$status])) {
            $this->fail('Program status is invalid.', 'status');
        }
        $start = ! empty($data['start_date']) ? Carbon::parse($data['start_date'])->toDateString() : null;
        $end = ! empty($data['end_date']) ? Carbon::parse($data['end_date'])->toDateString() : null;
        if ($start && $end && Carbon::parse($end)->lt(Carbon::parse($start))) {
            $this->fail('Program end date must be after or equal to start date.', 'end_date');
        }
        $maxMentors = isset($data['max_mentors']) && $data['max_mentors'] !== '' ? (int) $data['max_mentors'] : null;
        $maxMentees = isset($data['max_mentees']) && $data['max_mentees'] !== '' ? (int) $data['max_mentees'] : null;
        if ($maxMentors !== null && $maxMentors < 1) {
            $this->fail('Maximum mentors must be at least 1.', 'max_mentors');
        }
        if ($maxMentees !== null && $maxMentees < 1) {
            $this->fail('Maximum mentees must be at least 1.', 'max_mentees');
        }

        return AlumniMentorshipProgram::create([
            'tenant_id' => $tenantId,
            'title' => $title,
            'program_type' => $type,
            'description' => $data['description'] ?? null,
            'objectives' => $data['objectives'] ?? null,
            'status' => $status,
            'start_date' => $start,
            'end_date' => $end,
            'max_mentors' => $maxMentors,
            'max_mentees' => $maxMentees,
            'settings' => is_array($data['settings'] ?? null) ? $data['settings'] : null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);
    }

    protected function programPayload(AlumniMentorshipProgram $program, bool $withStats = false): array
    {
        $payload = [
            'id' => $program->id,
            'tenant_id' => $program->tenant_id,
            'title' => $program->title,
            'program_type' => $program->program_type,
            'program_type_label' => AlumniMentorshipProgram::TYPES[$program->program_type] ?? $program->program_type,
            'description' => $program->description,
            'objectives' => $program->objectives,
            'status' => $program->status,
            'status_label' => AlumniMentorshipProgram::STATUSES[$program->status] ?? $program->status,
            'start_date' => $program->start_date?->toDateString(),
            'end_date' => $program->end_date?->toDateString(),
            'max_mentors' => $program->max_mentors,
            'max_mentees' => $program->max_mentees,
            'settings' => $program->settings,
            'created_at' => $program->created_at?->toIso8601String(),
        ];
        if ($withStats) {
            $payload['stats'] = [
                'mentors' => AlumniMentor::where('tenant_id', $program->tenant_id)->where('program_id', $program->id)->count(),
                'approved_mentors' => AlumniMentor::where('tenant_id', $program->tenant_id)->where('program_id', $program->id)->where('status', AlumniMentor::STATUS_APPROVED)->count(),
                'applications' => AlumniMenteeApplication::where('tenant_id', $program->tenant_id)->where('program_id', $program->id)->count(),
                'mentorships' => AlumniMentorship::where('tenant_id', $program->tenant_id)->where('program_id', $program->id)->count(),
                'active_mentorships' => AlumniMentorship::where('tenant_id', $program->tenant_id)->where('program_id', $program->id)->where('status', AlumniMentorship::STATUS_ACTIVE)->count(),
            ];
            $payload['created_by'] = $program->created_by;
            $payload['updated_by'] = $program->updated_by;
        }

        return $payload;
    }

    protected function programSummary(?AlumniMentorshipProgram $program): ?array
    {
        if (! $program) {
            return null;
        }

        return [
            'id' => $program->id,
            'title' => $program->title,
            'program_type' => $program->program_type,
            'status' => $program->status,
        ];
    }

    protected function mentorPayload(AlumniMentor $mentor, bool $admin = false): array
    {
        $alumni = $mentor->relationLoaded('alumni') ? $mentor->alumni : null;
        $program = $mentor->relationLoaded('program') ? $mentor->program : null;
        $payload = [
            'id' => $mentor->id,
            'tenant_id' => $mentor->tenant_id,
            'program_id' => $mentor->program_id,
            'program' => $this->programSummary($program),
            'full_name' => $mentor->full_name,
            'photo_url' => $mentor->photo_url,
            'current_profession' => $mentor->current_profession,
            'expertise' => $mentor->expertise,
            'mentorship_areas' => $mentor->mentorship_areas ?? [],
            'monthly_availability' => $mentor->monthly_availability,
            'preferred_mentee' => $mentor->preferred_mentee,
            'preferred_mentee_label' => AlumniMentor::PREFERRED_MENTEES[$mentor->preferred_mentee] ?? $mentor->preferred_mentee,
            'communication_preference' => $mentor->communication_preference,
            'communication_preference_label' => AlumniMentor::COMMUNICATION_PREFERENCES[$mentor->communication_preference] ?? $mentor->communication_preference,
            'languages' => $mentor->languages ?? [],
            'industry' => $mentor->industry,
            'industry_label' => $mentor->industry ? (AlumniProfessionalProfile::INDUSTRIES[$mentor->industry] ?? $mentor->industry) : null,
            'bio' => $mentor->bio,
            'status' => $mentor->status,
            'status_label' => AlumniMentor::STATUSES[$mentor->status] ?? $mentor->status,
            'approved_badge' => (bool) $mentor->approved_badge,
            'is_public' => (bool) $mentor->is_public,
            'reviewed_at' => $mentor->reviewed_at?->toIso8601String(),
            'created_at' => $mentor->created_at?->toIso8601String(),
        ];
        if ($admin) {
            $payload['alumni_id'] = $mentor->alumni_id;
            $payload['account_id'] = $mentor->account_id;
            $payload['email'] = $mentor->email;
            $payload['phone'] = $mentor->phone;
            $payload['review_note'] = $mentor->review_note;
            $payload['rejection_reason'] = $mentor->rejection_reason;
            $payload['reviewed_by'] = $mentor->reviewed_by;
            $payload['alumni_name'] = $alumni ? ($alumni->full_name_en ?: $alumni->full_name_bn) : null;
            $payload['stats'] = [
                'mentorships' => AlumniMentorship::where('tenant_id', $mentor->tenant_id)->where('mentor_id', $mentor->id)->count(),
                'active_mentorships' => AlumniMentorship::where('tenant_id', $mentor->tenant_id)->where('mentor_id', $mentor->id)->where('status', AlumniMentorship::STATUS_ACTIVE)->count(),
                'completed_mentorships' => AlumniMentorship::where('tenant_id', $mentor->tenant_id)->where('mentor_id', $mentor->id)->where('status', AlumniMentorship::STATUS_COMPLETED)->count(),
            ];
        }

        return $payload;
    }

    protected function mentorSummary(?AlumniMentor $mentor): ?array
    {
        if (! $mentor) {
            return null;
        }

        return [
            'id' => $mentor->id,
            'program_id' => $mentor->program_id,
            'full_name' => $mentor->full_name,
            'photo_url' => $mentor->photo_url,
            'current_profession' => $mentor->current_profession,
            'industry' => $mentor->industry,
            'mentorship_areas' => $mentor->mentorship_areas ?? [],
            'preferred_mentee' => $mentor->preferred_mentee,
            'approved_badge' => (bool) $mentor->approved_badge,
        ];
    }

    protected function applicationPayload(AlumniMenteeApplication $application): array
    {
        $program = $application->relationLoaded('program') ? $application->program : null;
        $matched = $application->relationLoaded('matchedMentor') ? $application->matchedMentor : null;
        $preferred = $application->relationLoaded('preferredMentor') ? $application->preferredMentor : null;

        return [
            'id' => $application->id,
            'tenant_id' => $application->tenant_id,
            'program_id' => $application->program_id,
            'program' => $this->programSummary($program),
            'applicant_type' => $application->applicant_type,
            'applicant_type_label' => AlumniMenteeApplication::APPLICANT_TYPES[$application->applicant_type] ?? $application->applicant_type,
            'alumni_id' => $application->alumni_id,
            'account_id' => $application->account_id,
            'applicant_name' => $application->applicant_name,
            'applicant_email' => $application->applicant_email,
            'applicant_phone' => $application->applicant_phone,
            'current_class_or_year' => $application->current_class_or_year,
            'organization' => $application->organization,
            'mentorship_type' => $application->mentorship_type,
            'mentorship_type_label' => $application->mentorship_type
                ? (AlumniMentorshipProgram::TYPES[$application->mentorship_type] ?? $application->mentorship_type)
                : null,
            'goals' => $application->goals,
            'preferred_mentor_industry' => $application->preferred_mentor_industry,
            'preferred_mentor_industry_label' => $application->preferred_mentor_industry
                ? (AlumniProfessionalProfile::INDUSTRIES[$application->preferred_mentor_industry] ?? $application->preferred_mentor_industry)
                : null,
            'availability' => $application->availability,
            'preferred_mentor_id' => $application->preferred_mentor_id,
            'preferred_mentor' => $this->mentorSummary($preferred),
            'status' => $application->status,
            'status_label' => AlumniMenteeApplication::STATUSES[$application->status] ?? $application->status,
            'matched_mentor_id' => $application->matched_mentor_id,
            'matched_mentor' => $this->mentorSummary($matched),
            'matched_at' => $application->matched_at?->toIso8601String(),
            'created_at' => $application->created_at?->toIso8601String(),
        ];
    }

    protected function mentorshipPayload(AlumniMentorship $mentorship, bool $withDetails = false): array
    {
        $mentor = $mentorship->relationLoaded('mentor') ? $mentorship->mentor : null;
        $application = $mentorship->relationLoaded('menteeApplication') ? $mentorship->menteeApplication : null;
        $program = $mentorship->relationLoaded('program') ? $mentorship->program : null;
        $menteeAlumni = $mentorship->relationLoaded('menteeAlumni') ? $mentorship->menteeAlumni : null;
        $sessionsCount = $mentorship->relationLoaded('sessions')
            ? $mentorship->sessions->count()
            : AlumniMentorshipSession::where('tenant_id', $mentorship->tenant_id)->where('mentorship_id', $mentorship->id)->count();
        $completedSessions = $mentorship->relationLoaded('sessions')
            ? $mentorship->sessions->where('status', AlumniMentorshipSession::STATUS_COMPLETED)->count()
            : AlumniMentorshipSession::where('tenant_id', $mentorship->tenant_id)->where('mentorship_id', $mentorship->id)->where('status', AlumniMentorshipSession::STATUS_COMPLETED)->count();

        $payload = [
            'id' => $mentorship->id,
            'tenant_id' => $mentorship->tenant_id,
            'program_id' => $mentorship->program_id,
            'program' => $this->programSummary($program),
            'mentor_id' => $mentorship->mentor_id,
            'mentor' => $this->mentorSummary($mentor),
            'mentee_application_id' => $mentorship->mentee_application_id,
            'mentee_alumni_id' => $mentorship->mentee_alumni_id,
            'mentee_account_id' => $mentorship->mentee_account_id,
            'mentee_name' => $application?->applicant_name ?: ($menteeAlumni ? ($menteeAlumni->full_name_en ?: $menteeAlumni->full_name_bn) : null),
            'mentorship_type' => $application?->mentorship_type ?: ($program?->program_type),
            'mentorship_type_label' => ($type = $application?->mentorship_type ?: $program?->program_type)
                ? (AlumniMentorshipProgram::TYPES[$type] ?? $type)
                : null,
            'status' => $mentorship->status,
            'status_label' => AlumniMentorship::STATUSES[$mentorship->status] ?? $mentorship->status,
            'requested_at' => $mentorship->requested_at?->toIso8601String(),
            'mentor_approved_at' => $mentorship->mentor_approved_at?->toIso8601String(),
            'mentor_declined_at' => $mentorship->mentor_declined_at?->toIso8601String(),
            'decline_reason' => $mentorship->decline_reason,
            'started_at' => $mentorship->started_at?->toIso8601String(),
            'completed_at' => $mentorship->completed_at?->toIso8601String(),
            'rating' => $mentorship->rating,
            'rating_comment' => $mentorship->rating_comment,
            'sessions_count' => $sessionsCount,
            'completed_sessions_count' => $completedSessions,
            'created_at' => $mentorship->created_at?->toIso8601String(),
        ];
        if ($withDetails) {
            $sessions = $mentorship->relationLoaded('sessions')
                ? $mentorship->sessions->sortByDesc('session_date')->values()
                : AlumniMentorshipSession::where('tenant_id', $mentorship->tenant_id)
                    ->where('mentorship_id', $mentorship->id)
                    ->orderByDesc('session_date')
                    ->get();
            $payload['sessions'] = $sessions
                ->map(fn (AlumniMentorshipSession $session) => $this->sessionPayload($session))
                ->values()
                ->all();
            $payload['mentee_application'] = $application ? $this->applicationPayload($application) : null;
        }

        return $payload;
    }

    protected function sessionPayload(AlumniMentorshipSession $session): array
    {
        return [
            'id' => $session->id,
            'tenant_id' => $session->tenant_id,
            'mentorship_id' => $session->mentorship_id,
            'session_date' => $session->session_date?->toDateString(),
            'duration_minutes' => $session->duration_minutes,
            'topics_discussed' => $session->topics_discussed,
            'next_steps' => $session->next_steps,
            'progress_notes' => $session->progress_notes,
            'mentor_feedback' => $session->mentor_feedback,
            'mentee_feedback' => $session->mentee_feedback,
            'mentor_rating' => $session->mentor_rating,
            'status' => $session->status,
            'status_label' => AlumniMentorshipSession::STATUSES[$session->status] ?? $session->status,
            'completed_at' => $session->completed_at?->toIso8601String(),
            'logged_by' => $session->logged_by,
            'logged_by_type' => $session->logged_by_type,
            'created_at' => $session->created_at?->toIso8601String(),
        ];
    }

    protected function listValue(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_array($value)) {
            return array_values(array_unique(array_filter(array_map(fn ($item) => trim((string) $item), $value), fn ($item) => $item !== '')));
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $this->listValue($decoded);
            }

            return array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), fn ($item) => $item !== '')));
        }

        return [];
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
