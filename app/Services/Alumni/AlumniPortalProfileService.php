<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniAuthToken;
use App\Models\AlumniBadge;
use App\Models\AlumniEducation;
use App\Models\AlumniProfessionalProfile;
use App\Models\Tenant;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Illuminate\Support\Str;

class AlumniPortalProfileService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniProfileService $profiles,
        protected AlumniContactService $contacts,
        protected AlumniLocationService $locations,
        protected AlumniPrivacyService $privacy
    ) {
    }

    public function meta(AlumniAccount $account): array
    {
        return [
            'feature' => 'Alumni Portal Profile',
            'sections' => [
                'personal_information', 'contact_information', 'professional_information',
                'skills', 'career_history', 'education_history', 'location', 'bio_interests', 'privacy',
            ],
            'privacy' => $this->privacy->meta(),
            'employment_statuses' => $this->keyOptions(AlumniProfessionalProfile::EMPLOYMENT_STATUSES),
            'industries' => $this->keyOptions(AlumniProfessionalProfile::INDUSTRIES),
            'name_change_requires_reason' => true,
            'dob_change_requires_verification' => true,
            'photo_crop_fields' => ['x', 'y', 'width', 'height', 'zoom', 'aspect_ratio'],
            'profile_completion' => $this->completionPayload($account->alumni()->firstOrFail()),
        ];
    }

    public function profile(AlumniAccount $account): array
    {
        $alumni = $this->accountAlumni($account);
        $alumni->loadMissing(['batch', 'contact', 'professionalProfile']);
        $completion = $this->completionPayload($alumni);
        $privacySettings = $this->privacy->settings($alumni);
        $badges = AlumniBadge::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->where('status', AlumniBadge::STATUS_ACTIVE)
            ->orderByDesc('awarded_at')
            ->get();

        return [
            'account' => [
                'id' => $account->id,
                'email' => $account->email,
                'mobile' => $account->mobile,
                'account_status' => $account->account_status,
                'account_status_label' => AlumniAccount::STATUSES[$account->account_status] ?? $account->account_status,
                'email_verified' => $account->email_verified_at !== null,
                'mobile_verified' => $account->mobile_verified_at !== null,
                'two_factor_enabled' => (bool) $account->two_factor_enabled,
            ],
            'alumni_id' => $alumni->id,
            'alumni_code' => $alumni->alumni_id,
            'school_student_id' => $alumni->school_student_id,
            'batch' => $alumni->batch ? [
                'id' => $alumni->batch->id,
                'name' => $alumni->batch->name,
                'graduation_year' => $alumni->batch->graduation_year,
            ] : null,
            'personal' => $this->personalPayload($alumni),
            'photo_crop' => $alumni->photo_crop,
            'contact' => $this->profiles->contactPayload($alumni, $alumni->contact),
            'professional' => $this->profiles->professionalPayload($alumni->professionalProfile),
            'skills' => $this->skillsPayload($alumni),
            'career' => $alumni->professionalProfile ? $this->profiles->careerIndex($alumni->tenant_id, $alumni->id) : [
                'entries' => [], 'timeline' => [], 'current_position' => null,
                'total_entries' => 0, 'total_experience_months' => 0, 'total_experience_years' => 0,
            ],
            'education' => $this->educationIndex($account),
            'location' => $this->locations->show($alumni->tenant_id, $alumni->id, 'admin'),
            'location_privacy' => $alumni->location_privacy,
            'bio' => [
                'bio_about' => $alumni->bio_about,
                'interests_hobbies' => $alumni->interests_hobbies ?? [],
            ],
            'default_privacy' => $privacySettings['default_privacy'],
            'privacy_settings' => $privacySettings,
            'profile_completion' => $completion,
            'badges' => $badges->map(fn (AlumniBadge $badge) => [
                'id' => $badge->id,
                'badge_type' => $badge->badge_type,
                'badge_name' => $badge->badge_name,
                'badge_description' => $badge->badge_description,
                'badge_icon' => $badge->badge_icon,
                'awarded_at' => $badge->awarded_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    public function updatePersonal(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $allowed = ['full_name_en', 'full_name_bn', 'gender', 'blood_group', 'religion'];
        $old = [];
        $new = [];
        $update = [];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $data)) {
                $old[$field] = $alumni->getAttribute($field);
                $new[$field] = $data[$field];
                $update[$field] = $data[$field];
            }
        }

        $nameChanged = (array_key_exists('full_name_en', $new) && trim((string) $new['full_name_en']) !== trim((string) $old['full_name_en']))
            || (array_key_exists('full_name_bn', $new) && trim((string) $new['full_name_bn']) !== trim((string) $old['full_name_bn']));
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($nameChanged && $reason === '') {
            $this->fail('A reason is required when changing your name.', 'reason');
        }
        if (isset($new['full_name_en']) && trim((string) $new['full_name_en']) === '') {
            $this->fail('English full name is required.', 'full_name_en');
        }

        if ($update !== []) {
            $update['updated_by'] = $account->id;
            $alumni->update($update);
        }

        $this->recordHistory($alumni, 'profile', $old, $new, $account, 'portal', $nameChanged ? 'Name change reason: '.$reason : null);
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_personal_updated', 'alumni', $alumni->id, $old, $new + ($nameChanged ? ['reason' => $reason] : []));

        return [
            'personal' => $this->personalPayload($alumni->fresh()),
            'profile_completion' => $this->completionPayload($alumni->fresh()),
        ];
    }

    public function updatePhoto(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $old = [
            'photo_url' => $alumni->photo_url,
            'photo_crop' => $alumni->photo_crop,
        ];
        $new = [];
        if (array_key_exists('photo_url', $data)) {
            $new['photo_url'] = $data['photo_url'];
        }
        if (array_key_exists('photo_crop', $data)) {
            $crop = null;
            if (is_array($data['photo_crop'])) {
                $crop = [];
                foreach (['x', 'y', 'width', 'height', 'zoom', 'aspect_ratio'] as $key) {
                    if (array_key_exists($key, $data['photo_crop']) && is_numeric($data['photo_crop'][$key])) {
                        $crop[$key] = round((float) $data['photo_crop'][$key], 2);
                    }
                }
                $crop = $crop !== [] ? $crop : null;
            }
            $new['photo_crop'] = $crop;
        }
        if ($new !== []) {
            $alumni->update($new + ['updated_by' => $account->id]);
        }

        $this->recordHistory($alumni, 'profile', $old, $new, $account, 'portal', 'Profile photo updated.');
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_personal_updated', 'alumni', $alumni->id, $old, $new + ['photo_updated' => true]);

        return [
            'photo_url' => $alumni->photo_url,
            'photo_crop' => $alumni->photo_crop,
            'profile_completion' => $this->completionPayload($alumni->fresh()),
        ];
    }

    public function updateBio(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $old = [
            'bio_about' => $alumni->bio_about,
            'interests_hobbies' => $alumni->interests_hobbies ?? [],
        ];
        $new = [];
        if (array_key_exists('bio_about', $data)) {
            $new['bio_about'] = $data['bio_about'];
        }
        if (array_key_exists('interests_hobbies', $data)) {
            $new['interests_hobbies'] = $this->normalizeTags($data['interests_hobbies']);
        }
        if ($new !== []) {
            $alumni->update($new + ['updated_by' => $account->id]);
        }

        $this->recordHistory($alumni, 'bio', $old, $new, $account, 'portal');
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_bio_updated', 'alumni', $alumni->id, $old, $new);

        return [
            'bio_about' => $alumni->bio_about,
            'interests_hobbies' => $alumni->interests_hobbies ?? [],
            'profile_completion' => $this->completionPayload($alumni->fresh()),
        ];
    }

    public function requestDobVerification(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $newDob = (string) ($data['date_of_birth'] ?? '');
        if ($newDob === '' || strtotime($newDob) === false) {
            $this->fail('A valid date of birth is required.', 'date_of_birth');
        }
        $newDob = date('Y-m-d', strtotime($newDob));
        if (strtotime($newDob) > strtotime(now()->toDateString())) {
            $this->fail('Date of birth cannot be in the future.', 'date_of_birth');
        }
        if ($alumni->date_of_birth !== null && $alumni->date_of_birth->toDateString() === $newDob) {
            $this->fail('The new date of birth is the same as the current date of birth.', 'date_of_birth');
        }

        if (filled($account->email)) {
            $channel = AlumniAuthToken::CHANNEL_EMAIL;
            $target = (string) $account->email;
        } elseif (filled($account->mobile)) {
            $channel = AlumniAuthToken::CHANNEL_MOBILE;
            $target = (string) $account->mobile;
        } else {
            $this->fail('No email or mobile number is available to send the verification code.', 'email');
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $tokenPlain = Str::random(64);
        $expiresMinutes = 30;
        $row = $this->issueAlumniAuthToken(
            $account,
            AlumniAuthToken::PURPOSE_DOB_VERIFICATION,
            $channel,
            $target,
            $expiresMinutes,
            $tokenPlain,
            $code,
            ['requested_dob' => $newDob]
        );

        $tenant = Tenant::find($alumni->tenant_id);
        $baseUrl = rtrim((string) config('app.url'), '/');
        $variables = [
            'alumni_name' => $alumni->full_name_en,
            'alumni_id' => $alumni->alumni_id,
            'otp_code' => $code,
            'expiry_minutes' => (string) $expiresMinutes,
            'expiry_date' => $row->expires_at?->toDateTimeString(),
            'profile_url' => $baseUrl.'/alumni/portal/profile',
            'message' => 'Use this code to confirm your date of birth change in the alumni portal.',
            'school_name' => $tenant?->name ?: config('app.name'),
            'date' => now()->toDateString(),
        ];
        if ($channel === AlumniAuthToken::CHANNEL_EMAIL) {
            $this->sendAlumniNotification($alumni->tenant_id, 'alumni.dob_verification', 'email', $variables, $target);
        } else {
            $this->sendAlumniNotification($alumni->tenant_id, 'alumni.dob_verification', 'sms', $variables, null, $target);
        }

        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_dob_verification_requested', 'alumni', $alumni->id, [
            'date_of_birth' => $alumni->date_of_birth?->toDateString(),
        ], [
            'requested_date_of_birth' => $newDob,
            'channel' => $channel,
        ]);

        return [
            'requested_date_of_birth' => $newDob,
            'channel' => $channel,
            'masked_target' => $this->maskContactTarget($target, $channel),
            'expires_at' => $row->expires_at?->toIso8601String(),
            'expiry_minutes' => $expiresMinutes,
            'message' => 'A verification code has been sent. Submit the code to verify your date of birth.',
        ];
    }

    public function verifyDob(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $otpPlain = trim((string) ($data['otp'] ?? $data['code'] ?? ''));
        $tokenPlain = trim((string) ($data['token'] ?? ''));
        if ($otpPlain === '' && $tokenPlain === '') {
            $this->fail('Verification code is required.', 'otp');
        }

        $rows = AlumniAuthToken::where('tenant_id', $account->tenant_id)
            ->where('account_id', $account->id)
            ->where('purpose', AlumniAuthToken::PURPOSE_DOB_VERIFICATION)
            ->where('status', AlumniAuthToken::STATUS_PENDING)
            ->orderByDesc('created_at')
            ->get();
        if ($rows->isEmpty()) {
            $this->fail('Invalid or expired verification code.', 'otp');
        }

        $matched = null;
        foreach ($rows as $row) {
            if ($row->expires_at && now()->greaterThan($row->expires_at)) {
                $row->forceFill(['status' => AlumniAuthToken::STATUS_EXPIRED])->save();
                continue;
            }
            if ((int) $row->attempts >= (int) $row->max_attempts) {
                $row->forceFill(['status' => AlumniAuthToken::STATUS_FAILED])->save();
                continue;
            }
            $validOtp = $otpPlain !== '' && filled($row->code_hash) && hash_equals((string) $row->code_hash, hash('sha256', $otpPlain));
            $validToken = $tokenPlain !== '' && filled($row->token_hash) && hash_equals((string) $row->token_hash, hash('sha256', $tokenPlain));
            if ($validOtp || $validToken) {
                $matched = $row;
                break;
            }
        }

        if (! $matched) {
            foreach ($rows as $row) {
                if ($row->status !== AlumniAuthToken::STATUS_PENDING) {
                    continue;
                }
                if ($row->expires_at && now()->greaterThan($row->expires_at)) {
                    $row->forceFill(['status' => AlumniAuthToken::STATUS_EXPIRED])->save();
                    continue;
                }
                $attempts = (int) $row->attempts + 1;
                $row->forceFill([
                    'attempts' => $attempts,
                    'status' => $attempts >= (int) $row->max_attempts ? AlumniAuthToken::STATUS_FAILED : AlumniAuthToken::STATUS_PENDING,
                ])->save();
            }
            $this->fail('Invalid or expired verification code.', 'otp');
        }

        $requestedDob = $matched->metadata['requested_dob'] ?? null;
        if (! is_string($requestedDob) || strtotime($requestedDob) === false) {
            $matched->forceFill(['status' => AlumniAuthToken::STATUS_FAILED])->save();
            $this->fail('The verification request is invalid. Please request a new code.', 'otp');
        }

        $old = ['date_of_birth' => $alumni->date_of_birth?->toDateString()];
        $alumni->update([
            'date_of_birth' => date('Y-m-d', strtotime($requestedDob)),
            'updated_by' => $account->id,
        ]);
        $matched->forceFill([
            'status' => AlumniAuthToken::STATUS_USED,
            'used_at' => now(),
            'attempts' => (int) $matched->attempts + 1,
        ])->save();

        $new = ['date_of_birth' => $alumni->date_of_birth?->toDateString()];
        $this->recordHistory($alumni, 'profile', $old, $new, $account, 'portal', 'Date of birth verified via OTP.');
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_dob_verified', 'alumni', $alumni->id, $old, $new);
        $this->notifyPortal(
            $account,
            'Date of Birth Verified',
            'Your date of birth has been updated and verified.',
            \App\Models\AlumniPortalNotification::TYPE_ACCOUNT,
            'alumni.dob_verified',
            ['date_of_birth' => $new['date_of_birth']],
            '/alumni/portal/profile'
        );

        return [
            'date_of_birth' => $new['date_of_birth'],
            'verified' => true,
            'profile_completion' => $this->completionPayload($alumni->fresh()),
        ];
    }

    public function updateContact(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $result = $this->contacts->update($alumni->tenant_id, $alumni->id, $data, $account, 'portal');
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_contact_updated', 'alumni', $alumni->id, null, $data);

        $alumni->refresh();

        return [
            'contact' => $result['contact'] ?? $this->profiles->contactPayload($alumni, $alumni->contact),
            'profile_completion' => $this->completionPayload($alumni->fresh()),
        ];
    }

    public function updateProfessional(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $this->profiles->updateProfessional($alumni->tenant_id, $alumni->id, $data, $account, 'portal');
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_professional_updated', 'alumni', $alumni->id, null, $data);

        $alumni->refresh();

        return [
            'professional' => $this->profiles->professionalPayload($alumni->professionalProfile()->first()),
            'skills' => $this->skillsPayload($alumni),
            'profile_completion' => $this->completionPayload($alumni->fresh()),
        ];
    }

    public function updateSkills(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $skillFields = ['professional_skills', 'expertise_areas', 'languages_known', 'certifications', 'publications', 'patents'];
        $payload = [];
        foreach ($skillFields as $field) {
            if (array_key_exists($field, $data)) {
                $payload[$field] = $data[$field];
            }
        }
        if ($payload === []) {
            $this->fail('At least one skills field is required.', 'professional_skills');
        }

        $this->profiles->updateProfessional($alumni->tenant_id, $alumni->id, $payload, $account, 'portal');
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_skills_updated', 'alumni', $alumni->id, null, $payload);

        $alumni->refresh();

        return [
            'skills' => $this->skillsPayload($alumni),
            'profile_completion' => $this->completionPayload($alumni->fresh()),
        ];
    }

    public function careerIndex(AlumniAccount $account): array
    {
        $alumni = $this->accountAlumni($account);

        return $this->profiles->careerIndex($alumni->tenant_id, $alumni->id);
    }

    public function careerStore(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $result = $this->profiles->careerStore($alumni->tenant_id, $alumni->id, $data, $account, 'portal');
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_career_added', 'alumni_career', $result['entry']['id'] ?? null, null, $result['entry'] ?? $data);

        return $result;
    }

    public function careerUpdate(AlumniAccount $account, string $careerId, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $result = $this->profiles->careerUpdate($alumni->tenant_id, $alumni->id, $careerId, $data, $account, 'portal');
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_career_updated', 'alumni_career', $careerId, null, $result['entry'] ?? $data);

        return $result;
    }

    public function careerDelete(AlumniAccount $account, string $careerId): array
    {
        $alumni = $this->accountAlumni($account);
        $result = $this->profiles->careerDelete($alumni->tenant_id, $alumni->id, $careerId, $account, 'portal');
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_career_deleted', 'alumni_career', $careerId);

        return $result;
    }

    public function educationIndex(AlumniAccount $account): array
    {
        $alumni = $this->accountAlumni($account);
        $rows = AlumniEducation::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->orderBy('display_order')
            ->orderByDesc('end_year')
            ->orderByDesc('start_year')
            ->get();

        return [
            'entries' => $rows->map(fn (AlumniEducation $entry) => $this->educationPayload($entry))->values()->all(),
            'total_entries' => $rows->count(),
        ];
    }

    public function educationStore(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $fields = ['institution', 'degree', 'field_of_study', 'start_year', 'end_year', 'is_current', 'grade', 'location', 'description', 'display_order'];
        $attributes = ['tenant_id' => $alumni->tenant_id, 'alumni_id' => $alumni->id, 'created_by' => $account->id, 'updated_by' => $account->id];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $field === 'is_current' ? (bool) $data[$field] : $data[$field];
            }
        }
        if (empty($attributes['display_order'])) {
            $attributes['display_order'] = (int) AlumniEducation::where('tenant_id', $alumni->tenant_id)
                ->where('alumni_id', $alumni->id)
                ->max('display_order') + 1;
        }
        if (empty($attributes['institution'])) {
            $this->fail('Institution is required.', 'institution');
        }

        $entry = AlumniEducation::create($attributes);
        $payload = $this->educationPayload($entry);
        $this->recordHistory($alumni, 'education', [], $payload, $account, 'portal');
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_education_updated', 'alumni_education', $entry->id, null, $payload);

        return ['entry' => $payload] + $this->educationIndex($account);
    }

    public function educationUpdate(AlumniAccount $account, string $educationId, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $entry = $this->findEducation($alumni, $educationId);
        $old = $this->educationPayload($entry);
        $fields = ['institution', 'degree', 'field_of_study', 'start_year', 'end_year', 'is_current', 'grade', 'location', 'description', 'display_order'];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $field === 'is_current' ? (bool) $data[$field] : $data[$field];
            }
        }
        if (array_key_exists('institution', $update) && trim((string) $update['institution']) === '') {
            $this->fail('Institution is required.', 'institution');
        }
        if ($update !== []) {
            $update['updated_by'] = $account->id;
            $entry->update($update);
        }
        $new = $this->educationPayload($entry->fresh());
        $this->recordHistory($alumni, 'education', $old, $new, $account, 'portal');
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_education_updated', 'alumni_education', $entry->id, $old, $new);

        return ['entry' => $new] + $this->educationIndex($account);
    }

    public function educationDelete(AlumniAccount $account, string $educationId): array
    {
        $alumni = $this->accountAlumni($account);
        $entry = $this->findEducation($alumni, $educationId);
        $old = $this->educationPayload($entry);
        $entry->delete();
        $this->recordHistory($alumni, 'education', $old, [], $account, 'portal');
        $this->recalcProfileCompletion($alumni);
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_education_updated', 'alumni_education', $educationId, $old, null);

        return $this->educationIndex($account);
    }

    public function updateLocation(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);
        $result = $this->locations->update($alumni->tenant_id, $alumni->id, $data, $account, 'portal');
        $this->alumniLogAudit($alumni->tenant_id, $account, 'alumni_portal_location_updated', 'alumni', $alumni->id, null, $data);
        $alumni->refresh();

        return [
            'location' => $result,
            'profile_completion' => $this->completionPayload($alumni->fresh()),
        ];
    }

    public function privacySettings(AlumniAccount $account): array
    {
        $alumni = $this->accountAlumni($account);

        return $this->privacy->settings($alumni);
    }

    public function updatePrivacy(AlumniAccount $account, array $data): array
    {
        $alumni = $this->accountAlumni($account);

        return $this->privacy->updateSettings($alumni, $data, $account);
    }

    protected function accountAlumni(AlumniAccount $account): Alumni
    {
        return $this->findAlumni($account->tenant_id, $account->alumni_id);
    }

    protected function personalPayload(Alumni $alumni): array
    {
        return [
            'full_name_en' => $alumni->full_name_en,
            'full_name_bn' => $alumni->full_name_bn,
            'date_of_birth' => $alumni->date_of_birth?->toDateString(),
            'date_of_birth_verified' => $alumni->date_of_birth !== null,
            'gender' => $alumni->gender,
            'blood_group' => $alumni->blood_group,
            'religion' => $alumni->religion,
            'photo_url' => $alumni->photo_url,
            'photo_crop' => $alumni->photo_crop,
            'bio_about' => $alumni->bio_about,
            'interests_hobbies' => $alumni->interests_hobbies ?? [],
            'admission_year' => $alumni->admission_year,
            'graduation_year' => $alumni->graduation_year,
            'last_class_name' => $alumni->last_class_name,
            'last_section_name' => $alumni->last_section_name,
            'final_gpa' => $alumni->final_gpa,
            'final_grade' => $alumni->final_grade,
            'awards_achievements' => $alumni->awards_achievements,
            'co_curricular_activities' => $alumni->co_curricular_activities,
        ];
    }

    protected function skillsPayload(Alumni $alumni): array
    {
        $profile = $alumni->professionalProfile()->first();

        return [
            'professional_skills' => $profile?->professional_skills ?? [],
            'expertise_areas' => $profile?->expertise_areas ?? [],
            'languages_known' => $profile?->languages_known ?? [],
            'certifications' => $profile?->certifications ?? [],
            'publications' => $profile?->publications ?? [],
            'patents' => $profile?->patents ?? [],
        ];
    }

    protected function educationPayload(AlumniEducation $entry): array
    {
        return [
            'id' => $entry->id,
            'institution' => $entry->institution,
            'degree' => $entry->degree,
            'field_of_study' => $entry->field_of_study,
            'start_year' => $entry->start_year,
            'end_year' => $entry->end_year,
            'is_current' => (bool) $entry->is_current,
            'grade' => $entry->grade,
            'location' => $entry->location,
            'description' => $entry->description,
            'display_order' => (int) $entry->display_order,
            'created_at' => $entry->created_at?->toIso8601String(),
            'updated_at' => $entry->updated_at?->toIso8601String(),
        ];
    }

    protected function findEducation(Alumni $alumni, string $id): AlumniEducation
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $entry = AlumniEducation::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->find($id);
        if (! $entry) {
            abort(404);
        }

        return $entry;
    }

    protected function completionPayload(Alumni $alumni): array
    {
        $calc = $this->completionBreakdown($alumni);

        return [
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
}
