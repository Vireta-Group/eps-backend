<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniBatch;
use App\Models\AlumniCareerHistory;
use App\Models\AlumniContact;
use App\Models\AlumniLocation;
use App\Models\AlumniProfessionalProfile;
use App\Models\AlumniUpdateHistory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;

class AlumniProfileService
{
    use AlumniHelpers;

    public function meta(string $tenantId): array
    {
        $base = Alumni::where('tenant_id', $tenantId);

        return [
            'feature' => 'Alumni Database',
            'statuses' => $this->keyOptions(Alumni::STATUSES),
            'sources' => $this->keyOptions(Alumni::SOURCES),
            'completion_labels' => $this->keyOptions(Alumni::COMPLETION_LABELS),
            'completion_ranges' => [
                ['label' => 'Incomplete', 'min' => 0, 'max' => 30],
                ['label' => 'Partially Complete', 'min' => 31, 'max' => 70],
                ['label' => 'Complete', 'min' => 71, 'max' => 100],
            ],
            'privacy_options' => $this->keyOptions(Alumni::PRIVACY_OPTIONS),
            'employment_statuses' => $this->keyOptions(AlumniProfessionalProfile::EMPLOYMENT_STATUSES),
            'industries' => $this->keyOptions(AlumniProfessionalProfile::INDUSTRIES),
            'stats' => [
                'total_alumni' => (clone $base)->count(),
                'active' => (clone $base)->where('status', Alumni::STATUS_ACTIVE)->count(),
                'inactive' => (clone $base)->where('status', Alumni::STATUS_INACTIVE)->count(),
                'lost_contact' => (clone $base)->where('status', Alumni::STATUS_LOST_CONTACT)->count(),
                'deceased' => (clone $base)->where('status', Alumni::STATUS_DECEASED)->count(),
                'unknown' => (clone $base)->where('status', Alumni::STATUS_UNKNOWN)->count(),
                'incomplete_profile' => (clone $base)->where('profile_completion_label', Alumni::COMPLETION_INCOMPLETE)->count(),
                'partially_complete_profile' => (clone $base)->where('profile_completion_label', Alumni::COMPLETION_PARTIALLY_COMPLETE)->count(),
                'complete_profile' => (clone $base)->where('profile_completion_label', Alumni::COMPLETION_COMPLETE)->count(),
                'badge_awarded' => (clone $base)->where('badge_awarded', true)->count(),
                'verified_contact' => (clone $base)->whereNotNull('contact_verified_at')->count(),
                'total_batches' => AlumniBatch::where('tenant_id', $tenantId)->count(),
            ],
        ];
    }

    public function index(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = Alumni::where('tenant_id', $tenantId)
            ->with(['batch:id,name,graduation_year', 'contact', 'professionalProfile']);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('alumni_id', 'ilike', "%{$search}%")
                    ->orWhere('school_student_id', 'ilike', "%{$search}%")
                    ->orWhere('full_name_en', 'ilike', "%{$search}%")
                    ->orWhere('full_name_bn', 'ilike', "%{$search}%")
                    ->orWhereHas('contact', function ($cq) use ($search) {
                        $cq->where('mobile_primary', 'ilike', "%{$search}%")
                            ->orWhere('email_personal', 'ilike', "%{$search}%")
                            ->orWhere('email_professional', 'ilike', "%{$search}%");
                    });
            });
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['graduation_year'])) {
            $query->where('graduation_year', (int) $filters['graduation_year']);
        }
        if (! empty($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }
        if (! empty($filters['profile_completion_label'])) {
            $query->where('profile_completion_label', $filters['profile_completion_label']);
        }
        if (isset($filters['is_profile_complete'])) {
            $query->where('is_profile_complete', filter_var($filters['is_profile_complete'], FILTER_VALIDATE_BOOLEAN));
        }
        if (isset($filters['badge_awarded'])) {
            $query->where('badge_awarded', filter_var($filters['badge_awarded'], FILTER_VALIDATE_BOOLEAN));
        }
        if (isset($filters['contact_verified'])) {
            $verified = filter_var($filters['contact_verified'], FILTER_VALIDATE_BOOLEAN);
            $verified ? $query->whereNotNull('contact_verified_at') : $query->whereNull('contact_verified_at');
        }
        if (! empty($filters['location_privacy'])) {
            $query->where('location_privacy', $filters['location_privacy']);
        }
        if (! empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }
        if (! empty($filters['employment_status'])) {
            $query->whereHas('professionalProfile', fn ($q) => $q->where('employment_status', $filters['employment_status']));
        }
        if (! empty($filters['industry'])) {
            $query->whereHas('professionalProfile', fn ($q) => $q->where('industry', $filters['industry']));
        }

        return $query->orderByDesc('created_at')
            ->orderBy('full_name_en')
            ->paginate($perPage)
            ->through(fn (Alumni $alumni) => $this->alumniPayload($alumni, false));
    }

    public function show(string $tenantId, string $id, string $viewerScope = 'admin'): array
    {
        $alumni = $this->findAlumni($tenantId, $id);

        return $this->alumniPayload($alumni, true, $viewerScope);
    }

    public function completion(string $tenantId, string $id): array
    {
        $alumni = $this->findAlumni($tenantId, $id);
        $calc = $this->completionBreakdown($alumni);

        return [
            'alumni_id' => $alumni->id,
            'alumni_code' => $alumni->alumni_id,
            'profile_completion_percent' => (int) $alumni->profile_completion_percent,
            'profile_completion_label' => $alumni->profile_completion_label,
            'profile_completion_label_text' => Alumni::COMPLETION_LABELS[$alumni->profile_completion_label] ?? $alumni->profile_completion_label,
            'is_profile_complete' => (bool) $alumni->is_profile_complete,
            'badge_awarded' => (bool) $alumni->badge_awarded,
            'badge_awarded_at' => $alumni->badge_awarded_at?->toIso8601String(),
            'calculated_percent' => $calc['percent'],
            'calculated_label' => $calc['label'],
            'breakdown' => $calc['breakdown'],
        ];
    }

    public function alumniPayload(Alumni $alumni, bool $detail = false, string $viewerScope = 'admin'): array
    {
        $alumni->loadMissing(['batch', 'contact', 'professionalProfile']);
        $contact = $alumni->contact;

        $payload = [
            'id' => $alumni->id,
            'tenant_id' => $alumni->tenant_id,
            'alumni_id' => $alumni->alumni_id,
            'school_student_id' => $alumni->school_student_id,
            'student_id' => $alumni->student_id,
            'batch_id' => $alumni->batch_id,
            'batch' => $alumni->batch ? [
                'id' => $alumni->batch->id,
                'name' => $alumni->batch->name,
                'graduation_year' => $alumni->batch->graduation_year,
            ] : null,
            'full_name_en' => $alumni->full_name_en,
            'full_name_bn' => $alumni->full_name_bn,
            'date_of_birth' => $alumni->date_of_birth?->toDateString(),
            'gender' => $alumni->gender,
            'blood_group' => $alumni->blood_group,
            'photo_url' => $alumni->photo_url,
            'admission_year' => $alumni->admission_year,
            'graduation_year' => $alumni->graduation_year,
            'last_class_id' => $alumni->last_class_id,
            'last_class_name' => $alumni->last_class_name,
            'last_section_id' => $alumni->last_section_id,
            'last_section_name' => $alumni->last_section_name,
            'final_gpa' => $alumni->final_gpa,
            'final_grade' => $alumni->final_grade,
            'result_summary' => $alumni->result_summary,
            'awards_achievements' => $alumni->awards_achievements,
            'co_curricular_activities' => $alumni->co_curricular_activities,
            'source' => $alumni->source,
            'source_label' => Alumni::SOURCES[$alumni->source] ?? $alumni->source,
            'status' => $alumni->status,
            'status_label' => Alumni::STATUSES[$alumni->status] ?? $alumni->status,
            'deceased_at' => $alumni->deceased_at?->toDateString(),
            'deceased_remarks' => $alumni->deceased_remarks,
            'location_privacy' => $alumni->location_privacy,
            'profile_completion_percent' => (int) $alumni->profile_completion_percent,
            'profile_completion_label' => $alumni->profile_completion_label,
            'profile_completion_label_text' => Alumni::COMPLETION_LABELS[$alumni->profile_completion_label] ?? $alumni->profile_completion_label,
            'is_profile_complete' => (bool) $alumni->is_profile_complete,
            'badge_awarded' => (bool) $alumni->badge_awarded,
            'badge_awarded_at' => $alumni->badge_awarded_at?->toIso8601String(),
            'email_verified_at' => $alumni->email_verified_at?->toIso8601String(),
            'mobile_verified_at' => $alumni->mobile_verified_at?->toIso8601String(),
            'contact_verified' => $alumni->contact_verified_at !== null,
            'contact_verified_at' => $alumni->contact_verified_at?->toIso8601String(),
            'contact_available' => $contact !== null && (filled($contact->mobile_primary) || filled($contact->email_personal) || filled($contact->email_professional)),
            'contact_warning' => $alumni->contact_verified_at === null ? 'Unverified contact information' : null,
            'last_verification_at' => $alumni->last_verification_at?->toIso8601String(),
            'annual_verification_year' => $alumni->annual_verification_year,
            'profile_reminder_sent_at' => $alumni->profile_reminder_sent_at?->toIso8601String(),
            'profile_reminder_count' => (int) $alumni->profile_reminder_count,
            'created_at' => $alumni->created_at?->toIso8601String(),
            'updated_at' => $alumni->updated_at?->toIso8601String(),
        ];

        if (! $detail) {
            $payload['primary_mobile'] = $contact?->mobile_primary;
            $payload['primary_email'] = $contact?->email_personal ?: $contact?->email_professional;
            $payload['current_organization'] = $alumni->professionalProfile?->current_organization;
            $payload['current_designation'] = $alumni->professionalProfile?->current_designation;
            $payload['employment_status'] = $alumni->professionalProfile?->employment_status;
            $payload['industry'] = $alumni->professionalProfile?->industry;

            return $payload;
        }

        $payload['school_record'] = $alumni->school_record;
        $payload['parent_reference'] = $alumni->parent_reference;
        $payload['professional'] = $this->professionalPayload($alumni->professionalProfile);
        $payload['skills'] = [
            'professional_skills' => $alumni->professionalProfile?->professional_skills ?? [],
            'expertise_areas' => $alumni->professionalProfile?->expertise_areas ?? [],
            'languages_known' => $alumni->professionalProfile?->languages_known ?? [],
            'certifications' => $alumni->professionalProfile?->certifications ?? [],
            'publications' => $alumni->professionalProfile?->publications ?? [],
            'patents' => $alumni->professionalProfile?->patents ?? [],
        ];
        $payload['career_history'] = $this->careerEntriesPayload($alumni);
        $payload['locations'] = $this->locationPayloads($alumni, $viewerScope);
        $payload['contact'] = $this->contactPayload($alumni, $contact);
        $payload['profile_completion'] = $this->completionBreakdown($alumni);
        $payload['update_history'] = AlumniUpdateHistory::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(fn (AlumniUpdateHistory $history) => [
                'id' => $history->id,
                'update_type' => $history->update_type,
                'source' => $history->source,
                'changed_by' => $history->changed_by,
                'changed_by_name' => $history->changed_by_name,
                'changed_fields' => $history->changed_fields ?? [],
                'old_values' => $history->old_values,
                'new_values' => $history->new_values,
                'notes' => $history->notes,
                'created_at' => $history->created_at?->toIso8601String(),
            ])->values()->all();

        return $payload;
    }

    public function professionalPayload(?AlumniProfessionalProfile $profile): array
    {
        if (! $profile) {
            return [
                'employment_status' => null,
                'employment_status_label' => null,
                'industry' => null,
                'industry_label' => null,
                'current_organization' => null,
                'current_designation' => null,
            ];
        }

        return [
            'id' => $profile->id,
            'employment_status' => $profile->employment_status,
            'employment_status_label' => AlumniProfessionalProfile::EMPLOYMENT_STATUSES[$profile->employment_status] ?? $profile->employment_status,
            'current_organization' => $profile->current_organization,
            'current_designation' => $profile->current_designation,
            'industry' => $profile->industry,
            'industry_label' => AlumniProfessionalProfile::INDUSTRIES[$profile->industry] ?? $profile->industry,
            'industry_custom' => $profile->industry_custom,
            'department_division' => $profile->department_division,
            'job_start_date' => $profile->job_start_date?->toDateString(),
            'work_city' => $profile->work_city,
            'work_country' => $profile->work_country,
            'work_email' => $profile->work_email,
            'linkedin_url' => $profile->linkedin_url,
            'higher_ed_institution' => $profile->higher_ed_institution,
            'higher_ed_program' => $profile->higher_ed_program,
            'higher_ed_degree' => $profile->higher_ed_degree,
            'higher_ed_expected_graduation_year' => $profile->higher_ed_expected_graduation_year,
            'higher_ed_location' => $profile->higher_ed_location,
            'mentor_available' => (bool) $profile->mentor_available,
        ];
    }

    public function contactPayload(Alumni $alumni, ?AlumniContact $contact): array
    {
        $contact ??= $alumni->contact;

        return [
            'id' => $contact?->id,
            'mobile_primary' => $contact?->mobile_primary,
            'mobile_secondary' => $contact?->mobile_secondary,
            'email_personal' => $contact?->email_personal,
            'email_professional' => $contact?->email_professional,
            'whatsapp_number' => $contact?->whatsapp_number,
            'facebook_url' => $contact?->facebook_url,
            'linkedin_url' => $contact?->linkedin_url,
            'twitter_url' => $contact?->twitter_url,
            'instagram_handle' => $contact?->instagram_handle,
            'website_url' => $contact?->website_url,
            'emergency_contact_name' => $contact?->emergency_contact_name,
            'emergency_contact_relationship' => $contact?->emergency_contact_relationship,
            'emergency_contact_mobile' => $contact?->emergency_contact_mobile,
            'emergency_contact_email' => $contact?->emergency_contact_email,
            'mobile_verified' => (bool) ($contact?->mobile_verified ?? false),
            'email_verified' => (bool) ($contact?->email_verified ?? false),
            'mobile_verified_at' => $contact?->mobile_verified_at?->toIso8601String(),
            'email_verified_at' => $contact?->email_verified_at?->toIso8601String(),
            'last_verified_at' => $contact?->last_verified_at?->toIso8601String(),
            'verified_mark' => (bool) ($alumni->contact_verified_at !== null),
            'unverified_warning' => $alumni->contact_verified_at === null ? 'Unverified contact information' : null,
        ];
    }

    public function update(string $tenantId, string $id, array $data, User|AlumniAccount $actor, string $source = 'admin'): array
    {
        $alumni = $this->findAlumni($tenantId, $id);

        if (isset($data['location_privacy']) && ! array_key_exists($data['location_privacy'], Alumni::PRIVACY_OPTIONS)) {
            $this->fail('Invalid location privacy setting.', 'location_privacy');
        }

        $fields = [
            'full_name_en', 'full_name_bn', 'date_of_birth', 'gender', 'blood_group', 'photo_url',
            'admission_year', 'graduation_year', 'last_class_id', 'last_class_name',
            'last_section_id', 'last_section_name', 'final_gpa', 'final_grade', 'result_summary',
            'awards_achievements', 'co_curricular_activities', 'location_privacy', 'deceased_remarks',
        ];

        $old = [];
        $new = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $old[$field] = $alumni->getAttribute($field);
                $new[$field] = $data[$field];
            }
        }

        $update = $new;
        if (array_key_exists('graduation_year', $data) && $data['graduation_year'] !== null) {
            $year = (int) $data['graduation_year'];
            $batch = AlumniBatch::where('tenant_id', $tenantId)->where('graduation_year', $year)->first();
            if (! $batch) {
                $batch = AlumniBatch::create([
                    'tenant_id' => $tenantId,
                    'graduation_year' => $year,
                    'name' => 'Class of '.$year,
                    'name_format' => AlumniBatch::FORMAT_CLASS_OF,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
            }
            $update['batch_id'] = $batch->id;
            $old['batch_id'] = $alumni->batch_id;
            $new['batch_id'] = $batch->id;
        }
        $update['updated_by'] = $actor->id;

        $alumni->update($update);
        $this->recordHistory($alumni, 'profile', $old, $new, $actor, $source);
        $this->recalcProfileCompletion($alumni);
        $this->mirrorAccountContact($alumni);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_updated', 'alumni', $alumni->id, $old, $new);

        return $this->show($tenantId, $alumni->id);
    }

    public function mirrorAccountContact(Alumni $alumni): void
    {
        try {
            $account = AlumniAccount::where('tenant_id', $alumni->tenant_id)->where('alumni_id', $alumni->id)->first();
            if (! $account) {
                return;
            }
            $contact = AlumniContact::where('tenant_id', $alumni->tenant_id)->where('alumni_id', $alumni->id)->first();
            $email = $contact?->email_personal ?: $contact?->email_professional;
            $mobile = $contact?->mobile_primary;
            if (filled($email) && $email !== $account->email) {
                $account->email = $email;
            }
            if (filled($mobile) && $mobile !== $account->mobile) {
                $account->mobile = $mobile;
            }
            if ($account->isDirty()) {
                $account->save();
            }
        } catch (\Throwable) {
            // Account mirroring must not block profile updates.
        }
    }

    public function updateStatus(string $tenantId, string $id, array $data, User|AlumniAccount $actor): array
    {
        $alumni = $this->findAlumni($tenantId, $id);
        $status = $data['status'] ?? null;
        if (! $status || ! array_key_exists($status, Alumni::STATUSES)) {
            $this->fail('Invalid alumni status.', 'status');
        }

        $old = ['status' => $alumni->status, 'deceased_at' => $alumni->deceased_at?->toDateString(), 'deceased_remarks' => $alumni->deceased_remarks];
        $isDeceased = $status === Alumni::STATUS_DECEASED;
        $update = [
            'status' => $status,
            'deceased_at' => $isDeceased ? ($data['deceased_at'] ?? now()->toDateString()) : null,
            'deceased_remarks' => $isDeceased ? ($data['deceased_remarks'] ?? $alumni->deceased_remarks) : null,
            'updated_by' => $actor->id,
        ];
        $alumni->update($update);
        $new = ['status' => $alumni->status, 'deceased_at' => $alumni->deceased_at?->toDateString(), 'deceased_remarks' => $alumni->deceased_remarks];

        $this->recordHistory($alumni, 'status', $old, $new, $actor, 'admin', $data['notes'] ?? null);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_status_changed', 'alumni', $alumni->id, $old, $new);

        return $this->show($tenantId, $alumni->id);
    }

    public function updateProfessional(string $tenantId, string $id, array $data, User|AlumniAccount $actor, string $source = 'admin'): array
    {
        $alumni = $this->findAlumni($tenantId, $id);
        $profile = AlumniProfessionalProfile::firstOrCreate(
            ['tenant_id' => $tenantId, 'alumni_id' => $alumni->id],
            ['created_by' => $actor->id, 'updated_by' => $actor->id]
        );

        if (isset($data['employment_status']) && $data['employment_status'] !== null && ! array_key_exists($data['employment_status'], AlumniProfessionalProfile::EMPLOYMENT_STATUSES)) {
            $this->fail('Invalid employment status.', 'employment_status');
        }
        if (isset($data['industry']) && $data['industry'] !== null && ! array_key_exists($data['industry'], AlumniProfessionalProfile::INDUSTRIES)) {
            $this->fail('Invalid industry/sector.', 'industry');
        }

        $basicFields = [
            'employment_status', 'current_organization', 'current_designation', 'industry', 'industry_custom',
            'department_division', 'job_start_date', 'work_city', 'work_country', 'work_email', 'linkedin_url',
            'higher_ed_institution', 'higher_ed_program', 'higher_ed_degree',
            'higher_ed_expected_graduation_year', 'higher_ed_location', 'mentor_available',
        ];
        $skillFields = ['professional_skills', 'expertise_areas', 'languages_known', 'certifications', 'publications', 'patents'];

        $old = [];
        $new = [];
        $update = [];
        foreach ($basicFields as $field) {
            if (array_key_exists($field, $data)) {
                $value = $field === 'mentor_available' ? (bool) $data[$field] : $data[$field];
                $old[$field] = $field === 'mentor_available' ? (bool) $profile->getAttribute($field) : $profile->getAttribute($field);
                $new[$field] = $value;
                $update[$field] = $value;
            }
        }
        $skillChanged = false;
        foreach ($skillFields as $field) {
            if (array_key_exists($field, $data)) {
                $value = $this->normalizeTags($data[$field]);
                $old[$field] = $profile->getAttribute($field);
                $new[$field] = $value;
                $update[$field] = $value;
                $skillChanged = true;
            }
        }

        if ($update !== []) {
            $update['updated_by'] = $actor->id;
            $profile->update($update);
        }

        $type = ($skillChanged && count(array_diff(array_keys($new), $skillFields)) === 0) ? 'skills' : 'professional';
        $this->recordHistory($alumni, $type, $old, $new, $actor, $source);
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_professional_updated', 'alumni', $alumni->id, $old, $new);

        return $this->show($tenantId, $alumni->id);
    }

    public function careerIndex(string $tenantId, string $id): array
    {
        $alumni = $this->findAlumni($tenantId, $id);
        $entries = AlumniCareerHistory::where('tenant_id', $tenantId)
            ->where('alumni_id', $alumni->id)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->orderBy('display_order')
            ->get();

        $timeline = $entries->sortBy(fn (AlumniCareerHistory $entry) => $entry->start_date?->toDateString() ?? '9999-12-31')->values();
        $totalMonths = 0;
        foreach ($entries as $entry) {
            if (! $entry->start_date) {
                continue;
            }
            $end = $entry->is_current || ! $entry->end_date ? now() : $entry->end_date;
            if ($end && $end->greaterThan($entry->start_date)) {
                $totalMonths += (int) $entry->start_date->diffInMonths($end);
            }
        }

        return [
            'entries' => $entries->map(fn (AlumniCareerHistory $entry) => $this->careerPayload($entry))->values()->all(),
            'timeline' => $timeline->map(function (AlumniCareerHistory $entry, int $index) {
                return $this->careerPayload($entry) + ['sequence' => $index + 1];
            })->values()->all(),
            'current_position' => $entries->firstWhere('is_current', true)
                ? $this->careerPayload($entries->firstWhere('is_current', true))
                : null,
            'total_entries' => $entries->count(),
            'total_experience_months' => $totalMonths,
            'total_experience_years' => round($totalMonths / 12, 1),
        ];
    }

    public function careerStore(string $tenantId, string $id, array $data, User|AlumniAccount $actor, string $source = 'admin'): array
    {
        $alumni = $this->findAlumni($tenantId, $id);

        if (isset($data['start_date']) && isset($data['end_date']) && strtotime((string) $data['end_date']) < strtotime((string) $data['start_date'])) {
            $this->fail('Career end date must be after the start date.', 'end_date');
        }

        $isCurrent = (bool) ($data['is_current'] ?? false);
        if ($isCurrent) {
            AlumniCareerHistory::where('tenant_id', $tenantId)
                ->where('alumni_id', $alumni->id)
                ->update(['is_current' => false]);
        }

        $nextOrder = (int) AlumniCareerHistory::where('tenant_id', $tenantId)
            ->where('alumni_id', $alumni->id)
            ->max('display_order') + 1;

        $entry = AlumniCareerHistory::create([
            'tenant_id' => $tenantId,
            'alumni_id' => $alumni->id,
            'organization' => $data['organization'],
            'designation' => $data['designation'],
            'start_date' => $data['start_date'] ?? null,
            'end_date' => $data['end_date'] ?? null,
            'is_current' => $isCurrent,
            'location' => $data['location'] ?? null,
            'description' => $data['description'] ?? null,
            'display_order' => $data['display_order'] ?? $nextOrder,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->recordHistory($alumni, 'career', [], $this->careerPayload($entry), $actor, $source);
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_career_added', 'alumni_career', $entry->id, null, $this->careerPayload($entry));

        return ['entry' => $this->careerPayload($entry)] + $this->careerIndex($tenantId, $id);
    }

    public function careerUpdate(string $tenantId, string $id, string $careerId, array $data, User|AlumniAccount $actor, string $source = 'admin'): array
    {
        $alumni = $this->findAlumni($tenantId, $id);
        if (! \Illuminate\Support\Str::isUuid($careerId)) {
            abort(404);
        }
        $entry = AlumniCareerHistory::where('tenant_id', $tenantId)
            ->where('alumni_id', $alumni->id)
            ->find($careerId);
        if (! $entry) {
            abort(404);
        }

        $old = $this->careerPayload($entry);
        $fields = ['organization', 'designation', 'start_date', 'end_date', 'is_current', 'location', 'description', 'display_order'];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        $start = $update['start_date'] ?? $old['start_date'];
        $end = $update['end_date'] ?? $old['end_date'];
        if ($start && $end && strtotime((string) $end) < strtotime((string) $start)) {
            $this->fail('Career end date must be after the start date.', 'end_date');
        }
        if (! empty($update['is_current'])) {
            AlumniCareerHistory::where('tenant_id', $tenantId)
                ->where('alumni_id', $alumni->id)
                ->where('id', '!=', $entry->id)
                ->update(['is_current' => false]);
        }
        $update['updated_by'] = $actor->id;
        $entry->update($update);
        $new = $this->careerPayload($entry->fresh());

        $this->recordHistory($alumni, 'career', $old, $new, $actor, $source);
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_career_updated', 'alumni_career', $entry->id, $old, $new);

        return ['entry' => $new] + $this->careerIndex($tenantId, $id);
    }

    public function careerDelete(string $tenantId, string $id, string $careerId, User|AlumniAccount $actor, string $source = 'admin'): array
    {
        $alumni = $this->findAlumni($tenantId, $id);
        if (! \Illuminate\Support\Str::isUuid($careerId)) {
            abort(404);
        }
        $entry = AlumniCareerHistory::where('tenant_id', $tenantId)
            ->where('alumni_id', $alumni->id)
            ->find($careerId);
        if (! $entry) {
            abort(404);
        }
        $old = $this->careerPayload($entry);
        $entry->delete();
        $this->recordHistory($alumni, 'career', $old, [], $actor, $source);
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_career_deleted', 'alumni_career', $entry->id, $old, null);

        return $this->careerIndex($tenantId, $id);
    }

    public function careerPayload(AlumniCareerHistory $entry): array
    {
        $duration = null;
        if ($entry->start_date) {
            $end = $entry->is_current || ! $entry->end_date ? now() : $entry->end_date;
            $duration = [
                'start_date' => $entry->start_date->toDateString(),
                'end_date' => $entry->end_date?->toDateString(),
                'is_current' => (bool) $entry->is_current,
                'months' => $end && $end->greaterThanOrEqualTo($entry->start_date) ? (int) $entry->start_date->diffInMonths($end) : 0,
            ];
        }

        return [
            'id' => $entry->id,
            'organization' => $entry->organization,
            'designation' => $entry->designation,
            'start_date' => $entry->start_date?->toDateString(),
            'end_date' => $entry->end_date?->toDateString(),
            'is_current' => (bool) $entry->is_current,
            'location' => $entry->location,
            'description' => $entry->description,
            'display_order' => (int) $entry->display_order,
            'duration' => $duration,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function careerEntriesPayload(Alumni $alumni): array
    {
        return AlumniCareerHistory::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->orderBy('display_order')
            ->get()
            ->map(fn (AlumniCareerHistory $entry) => $this->careerPayload($entry))
            ->values()
            ->all();
    }

    public function recalculate(string $tenantId, string $id, User|AlumniAccount $actor): array
    {
        $alumni = $this->findAlumni($tenantId, $id);
        $before = (bool) $alumni->badge_awarded;
        $completion = $this->recalcProfileCompletion($alumni);
        if ($completion['badge_awarded'] && ! $before) {
            $this->alumniLogAudit($tenantId, $actor, 'alumni_badge_awarded', 'alumni', $alumni->id, ['badge_awarded' => false], ['badge_awarded' => true, 'profile_completion_percent' => $completion['percent']]);
        }

        return $this->alumniPayload($alumni->fresh(), true);
    }

    /**
     * Send incomplete profile reminders to incomplete (0-30%) alumni, excluding deceased records.
     */
    public function sendProfileReminder(string $tenantId, array $filters, User|AlumniAccount $actor): array
    {
        $query = Alumni::where('tenant_id', $tenantId)
            ->where('status', '!=', Alumni::STATUS_DECEASED);

        if (! empty($filters['alumni_ids']) && is_array($filters['alumni_ids'])) {
            $query->whereIn('id', $filters['alumni_ids']);
        } else {
            $query->where('profile_completion_label', Alumni::COMPLETION_INCOMPLETE);
            if (! empty($filters['batch_id'])) {
                $query->where('batch_id', $filters['batch_id']);
            }
            if (! empty($filters['status'])) {
                $query->where('status', $filters['status']);
            }
        }

        $tenant = Tenant::find($tenantId);
        $schoolName = $tenant?->name ?? config('app.name');
        $targeted = 0;
        $sent = 0;
        $skipped = 0;
        $recipients = [];

        $query->orderBy('full_name_en')->chunkById(100, function ($alumni) use ($tenantId, $schoolName, $actor, &$targeted, &$sent, &$skipped, &$recipients) {
            foreach ($alumni as $record) {
                $targeted++;
                $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $record->id)->first();
                $email = $contact?->email_personal ?: $contact?->email_professional;
                $mobile = $contact?->mobile_primary;
                $channel = $email ? 'email' : ($mobile ? 'sms' : null);

                if ($channel === null) {
                    $skipped++;
                    $recipients[] = ['alumni_id' => $record->id, 'alumni_code' => $record->alumni_id, 'status' => 'skipped', 'reason' => 'No contact information'];
                    continue;
                }

                $missing = collect($this->completionBreakdown($record)['breakdown'])
                    ->where('completed', false)
                    ->pluck('label')
                    ->take(5)
                    ->implode(', ');

                $variables = [
                    'alumni_name' => $record->full_name_en,
                    'alumni_id' => $record->alumni_id,
                    'profile_completion_percent' => (string) $record->profile_completion_percent,
                    'profile_completion_label' => Alumni::COMPLETION_LABELS[$record->profile_completion_label] ?? $record->profile_completion_label,
                    'missing_fields' => $missing,
                    'message' => 'Please complete your alumni profile. Current completion: '.$record->profile_completion_percent.'%.',
                    'school_name' => $schoolName,
                    'date' => now()->toDateString(),
                ];

                $ok = $this->sendAlumniNotification($tenantId, 'alumni.profile_incomplete_reminder', $channel, $variables, $email, $mobile);
                if ($ok) {
                    $sent++;
                    $record->forceFill([
                        'profile_reminder_sent_at' => now(),
                        'profile_reminder_count' => (int) $record->profile_reminder_count + 1,
                    ])->save();
                    $this->recordHistory($record, 'reminder', ['profile_reminder_count' => $record->profile_reminder_count - 1], [
                        'profile_reminder_count' => $record->profile_reminder_count,
                        'channel' => $channel,
                        'target' => $channel === 'email' ? $email : $mobile,
                    ], $actor, 'system', 'Incomplete profile reminder sent.', true);
                    $recipients[] = ['alumni_id' => $record->id, 'alumni_code' => $record->alumni_id, 'status' => 'sent', 'channel' => $channel];
                } else {
                    $skipped++;
                    $recipients[] = ['alumni_id' => $record->id, 'alumni_code' => $record->alumni_id, 'status' => 'skipped', 'reason' => 'Notification could not be queued'];
                }
            }
        });

        $this->alumniLogAudit($tenantId, $actor, 'alumni_profile_reminder_sent', 'alumni', null, null, [
            'targeted' => $targeted,
            'sent' => $sent,
            'skipped' => $skipped,
        ]);

        return [
            'targeted' => $targeted,
            'sent' => $sent,
            'skipped' => $skipped,
            'recipients' => $recipients,
        ];
    }
}
