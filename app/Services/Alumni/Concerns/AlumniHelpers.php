<?php

namespace App\Services\Alumni\Concerns;

use App\Models\Alumni;
use App\Models\AlumniBatch;
use App\Models\AlumniCareerHistory;
use App\Models\AlumniContact;
use App\Models\AlumniLocation;
use App\Models\AlumniMassUpdateCampaign;
use App\Models\AlumniProfessionalProfile;
use App\Models\AlumniUpdateHistory;
use App\Models\AlumniVerificationCampaign;
use App\Models\AlumniVerificationRequest;
use App\Models\User;
use App\Services\Settings\AuditService;
use App\Services\Settings\NotificationDispatchService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait AlumniHelpers
{
    public const ACTION_LABELS = [
        'alumni_graduated' => 'Alumni Graduated',
        'alumni_registered' => 'Alumni Auto Registered',
        'alumni_updated' => 'Alumni Profile Updated',
        'alumni_status_changed' => 'Alumni Status Changed',
        'alumni_professional_updated' => 'Alumni Professional Info Updated',
        'alumni_career_added' => 'Alumni Career Entry Added',
        'alumni_career_updated' => 'Alumni Career Entry Updated',
        'alumni_career_deleted' => 'Alumni Career Entry Deleted',
        'alumni_location_updated' => 'Alumni Location Updated',
        'alumni_contact_updated' => 'Alumni Contact Updated',
        'alumni_verification_requested' => 'Alumni Verification Requested',
        'alumni_contact_verified' => 'Alumni Contact Verified',
        'alumni_profile_reminder_sent' => 'Alumni Profile Reminder Sent',
        'alumni_badge_awarded' => 'Alumni Complete Profile Badge Awarded',
        'alumni_batch_created' => 'Alumni Batch Created',
        'alumni_batch_updated' => 'Alumni Batch Updated',
        'alumni_batch_representative_assigned' => 'Alumni Batch Representative Assigned',
        'alumni_batch_communication_sent' => 'Alumni Batch Communication Sent',
        'alumni_campaign_created' => 'Alumni Mass Update Campaign Created',
        'alumni_campaign_updated' => 'Alumni Mass Update Campaign Updated',
        'alumni_campaign_sent' => 'Alumni Mass Update Campaign Sent',
        'alumni_campaign_cancelled' => 'Alumni Mass Update Campaign Cancelled',
        'alumni_verification_campaign_created' => 'Alumni Annual Verification Campaign Created',
        'alumni_verification_campaign_started' => 'Alumni Annual Verification Campaign Started',
        'alumni_verification_campaign_sent' => 'Alumni Annual Verification Campaign Sent',
        'alumni_verification_campaign_completed' => 'Alumni Annual Verification Campaign Completed',
    ];

    protected function fail(string $message, string $field = 'alumni'): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    protected function findAlumni(string $tenantId, string $id): Alumni
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $alumni = Alumni::where('tenant_id', $tenantId)->find($id);
        if (! $alumni) {
            abort(404);
        }

        return $alumni;
    }

    protected function findBatch(string $tenantId, string $id): AlumniBatch
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $batch = AlumniBatch::where('tenant_id', $tenantId)->find($id);
        if (! $batch) {
            abort(404);
        }

        return $batch;
    }

    protected function findVerificationRequest(string $tenantId, string $id): AlumniVerificationRequest
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $request = AlumniVerificationRequest::where('tenant_id', $tenantId)->find($id);
        if (! $request) {
            abort(404);
        }

        return $request;
    }

    protected function findVerificationCampaign(string $tenantId, string $id): AlumniVerificationCampaign
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $campaign = AlumniVerificationCampaign::where('tenant_id', $tenantId)->find($id);
        if (! $campaign) {
            abort(404);
        }

        return $campaign;
    }

    protected function findMassCampaign(string $tenantId, string $id): AlumniMassUpdateCampaign
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $campaign = AlumniMassUpdateCampaign::where('tenant_id', $tenantId)->find($id);
        if (! $campaign) {
            abort(404);
        }

        return $campaign;
    }

    protected function completionLabel(int $percent): string
    {
        if ($percent <= 30) {
            return Alumni::COMPLETION_INCOMPLETE;
        }
        if ($percent <= 70) {
            return Alumni::COMPLETION_PARTIALLY_COMPLETE;
        }

        return Alumni::COMPLETION_COMPLETE;
    }

    /**
     * Weighted profile completion checklist (sum of weights = 100):
     * school record 24 + professional 30 + expertise 16 + location 8 + contact 22.
     *
     * @return array{percent: int, label: string, is_complete: bool, breakdown: array<int, array<string, mixed>>}
     */
    protected function completionBreakdown(Alumni $alumni): array
    {
        $contact = AlumniContact::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->first();
        $professional = AlumniProfessionalProfile::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->first();
        $hasCareer = AlumniCareerHistory::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->exists();
        $residence = AlumniLocation::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->where('location_type', AlumniLocation::TYPE_RESIDENCE)
            ->first();

        $items = [
            ['key' => 'full_name_en', 'label' => 'English full name', 'weight' => 2, 'done' => filled($alumni->full_name_en)],
            ['key' => 'full_name_bn', 'label' => 'Bangla full name', 'weight' => 2, 'done' => filled($alumni->full_name_bn)],
            ['key' => 'date_of_birth', 'label' => 'Date of birth', 'weight' => 2, 'done' => $alumni->date_of_birth !== null],
            ['key' => 'gender', 'label' => 'Gender', 'weight' => 2, 'done' => filled($alumni->gender)],
            ['key' => 'blood_group', 'label' => 'Blood group', 'weight' => 2, 'done' => filled($alumni->blood_group)],
            ['key' => 'school_student_id', 'label' => 'Lifetime school ID', 'weight' => 2, 'done' => filled($alumni->school_student_id)],
            ['key' => 'admission_year', 'label' => 'Admission year', 'weight' => 2, 'done' => $alumni->admission_year !== null],
            ['key' => 'graduation_year', 'label' => 'Graduation year', 'weight' => 2, 'done' => $alumni->graduation_year !== null],
            ['key' => 'last_class_section', 'label' => 'Last class and section', 'weight' => 3, 'done' => filled($alumni->last_class_name) && filled($alumni->last_section_name)],
            ['key' => 'photo', 'label' => 'Photo', 'weight' => 3, 'done' => filled($alumni->photo_url)],
            ['key' => 'parent_reference', 'label' => 'Parent reference', 'weight' => 2, 'done' => ! empty($alumni->parent_reference)],
            ['key' => 'employment_status', 'label' => 'Employment status', 'weight' => 4, 'done' => filled($professional?->employment_status)],
            ['key' => 'current_job', 'label' => 'Current organization and designation', 'weight' => 8, 'done' => filled($professional?->current_organization) && filled($professional?->current_designation)],
            ['key' => 'industry', 'label' => 'Industry/sector', 'weight' => 3, 'done' => filled($professional?->industry)],
            ['key' => 'work_location', 'label' => 'Work city/country', 'weight' => 3, 'done' => filled($professional?->work_city) || filled($professional?->work_country)],
            ['key' => 'higher_education', 'label' => 'Higher education', 'weight' => 4, 'done' => filled($professional?->higher_ed_institution) && (filled($professional?->higher_ed_degree) || filled($professional?->higher_ed_program))],
            ['key' => 'career_history', 'label' => 'Career history entry', 'weight' => 4, 'done' => $hasCareer],
            ['key' => 'professional_skills', 'label' => 'Professional skills', 'weight' => 4, 'done' => ! empty($professional?->professional_skills)],
            ['key' => 'expertise_areas', 'label' => 'Areas of expertise', 'weight' => 4, 'done' => ! empty($professional?->expertise_areas)],
            ['key' => 'languages_known', 'label' => 'Languages known', 'weight' => 4, 'done' => ! empty($professional?->languages_known)],
            ['key' => 'certifications', 'label' => 'Certifications and licenses', 'weight' => 4, 'done' => ! empty($professional?->certifications)],
            ['key' => 'publications_patents', 'label' => 'Publications or patents', 'weight' => 4, 'done' => ! empty($professional?->publications) || ! empty($professional?->patents)],
            ['key' => 'residence_country', 'label' => 'Country', 'weight' => 3, 'done' => filled($residence?->country)],
            ['key' => 'residence_division', 'label' => 'Division/State', 'weight' => 2, 'done' => filled($residence?->division_state)],
            ['key' => 'residence_city', 'label' => 'City/District', 'weight' => 2, 'done' => filled($residence?->city_district)],
            ['key' => 'residence_area', 'label' => 'Area', 'weight' => 1, 'done' => filled($residence?->area)],
            ['key' => 'mobile_primary', 'label' => 'Primary mobile', 'weight' => 4, 'done' => filled($contact?->mobile_primary)],
            ['key' => 'email', 'label' => 'Personal or professional email', 'weight' => 4, 'done' => filled($contact?->email_personal) || filled($contact?->email_professional)],
            ['key' => 'whatsapp', 'label' => 'WhatsApp number', 'weight' => 2, 'done' => filled($contact?->whatsapp_number)],
            ['key' => 'social_profile', 'label' => 'Social profile or website', 'weight' => 3, 'done' => filled($contact?->facebook_url) || filled($contact?->linkedin_url) || filled($contact?->twitter_url) || filled($contact?->instagram_handle) || filled($contact?->website_url)],
            ['key' => 'emergency_contact', 'label' => 'Emergency contact', 'weight' => 4, 'done' => filled($contact?->emergency_contact_name) && filled($contact?->emergency_contact_mobile)],
            ['key' => 'verified_contact', 'label' => 'Verified contact', 'weight' => 5, 'done' => (bool) ($contact?->email_verified || $contact?->mobile_verified || $alumni->contact_verified_at)],
        ];

        $percent = 0;
        $totalWeight = 0;
        $breakdown = [];
        foreach ($items as $item) {
            $totalWeight += $item['weight'];
            if ($item['done']) {
                $percent += $item['weight'];
            }
            $breakdown[] = [
                'key' => $item['key'],
                'label' => $item['label'],
                'weight' => $item['weight'],
                'completed' => (bool) $item['done'],
            ];
        }

        $percent = $totalWeight > 0 ? (int) round($percent / $totalWeight * 100) : 0;
        $percent = max(0, min(100, $percent));
        $label = $this->completionLabel($percent);

        return [
            'percent' => $percent,
            'label' => $label,
            'is_complete' => $percent >= 71,
            'breakdown' => $breakdown,
        ];
    }

    /**
     * Recalculate and persist profile completion + complete-profile badge.
     *
     * @return array{percent: int, label: string, label_text: string, is_profile_complete: bool, badge_awarded: bool, badge_awarded_at: ?string, breakdown: array<int, array<string, mixed>>}
     */
    protected function recalcProfileCompletion(Alumni $alumni): array
    {
        $calc = $this->completionBreakdown($alumni);
        $complete = $calc['is_complete'];

        $attributes = [
            'profile_completion_percent' => $calc['percent'],
            'profile_completion_label' => $calc['label'],
            'is_profile_complete' => $complete,
            'badge_awarded' => $complete,
        ];

        if ($complete) {
            if (! $alumni->badge_awarded || $alumni->badge_awarded_at === null) {
                $attributes['badge_awarded_at'] = now();
            }
        } else {
            $attributes['badge_awarded_at'] = null;
        }

        $alumni->forceFill($attributes)->save();

        return [
            'percent' => $calc['percent'],
            'label' => $calc['label'],
            'label_text' => Alumni::COMPLETION_LABELS[$calc['label']] ?? $calc['label'],
            'is_profile_complete' => $complete,
            'badge_awarded' => (bool) $alumni->badge_awarded,
            'badge_awarded_at' => $alumni->badge_awarded_at?->toIso8601String(),
            'breakdown' => $calc['breakdown'],
        ];
    }

    /**
     * Record update history for any alumni profile/contact/status change.
     */
    protected function recordHistory(
        Alumni $alumni,
        string $updateType,
        array $oldValues,
        array $newValues,
        ?User $actor = null,
        string $source = 'admin',
        ?string $notes = null,
        bool $force = false
    ): ?AlumniUpdateHistory {
        $changed = [];
        $keys = array_values(array_unique(array_merge(array_keys($oldValues), array_keys($newValues))));
        foreach ($keys as $key) {
            $before = $oldValues[$key] ?? null;
            $after = $newValues[$key] ?? null;
            if ($this->historyValue($before) !== $this->historyValue($after)) {
                $changed[] = $key;
            }
        }

        if ($changed === [] && ! $force) {
            return null;
        }

        return AlumniUpdateHistory::create([
            'tenant_id' => $alumni->tenant_id,
            'alumni_id' => $alumni->id,
            'update_type' => $updateType,
            'source' => $source,
            'changed_by' => $actor?->id,
            'changed_by_name' => $actor ? ($actor->name_en ?: ($actor->name_bn ?: $actor->email)) : null,
            'old_values' => $oldValues ?: null,
            'new_values' => $newValues ?: null,
            'changed_fields' => $changed,
            'notes' => $notes,
        ]);
    }

    protected function historyValue(mixed $value): string
    {
        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE) ?: '';
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return $value === null ? '' : (string) $value;
    }

    protected function alumniLogAudit(
        string $tenantId,
        ?User $actor,
        string $action,
        ?string $entityType = 'alumni',
        ?string $entityId = null,
        ?array $oldValues = null,
        ?array $newValues = null,
        bool $success = true,
        ?string $errorMessage = null
    ): void {
        try {
            app(AuditService::class)->record(
                $tenantId,
                $actor?->id,
                $actor?->user_type,
                $action,
                'alumni',
                $entityType,
                $entityId,
                $oldValues,
                $newValues,
                request()?->ip(),
                request()?->userAgent(),
                $success,
                $errorMessage
            );
        } catch (\Throwable) {
            // Audit failures must never block alumni operations.
        }
    }

    /**
     * Queue a single alumni notification through the central template dispatcher.
     */
    protected function sendAlumniNotification(
        string $tenantId,
        string $eventKey,
        string $channel,
        array $variables,
        ?string $email = null,
        ?string $phone = null,
        ?string $recipientId = null,
        ?string $recipientType = null
    ): bool {
        try {
            $notification = app(NotificationDispatchService::class)->queue(
                $tenantId,
                $eventKey,
                $channel,
                $variables,
                $recipientId,
                $recipientType ?? 'alumni',
                $phone,
                $email
            );

            return $notification !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    protected function locationVisibleTo(string $privacy, string $viewerScope = 'admin'): bool
    {
        if ($viewerScope === 'admin') {
            return true;
        }
        if ($viewerScope === 'public') {
            return $privacy === Alumni::PRIVACY_PUBLIC;
        }
        if ($viewerScope === 'alumni') {
            return in_array($privacy, [Alumni::PRIVACY_PUBLIC, Alumni::PRIVACY_ALUMNI_ONLY], true);
        }

        return false;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function locationPayloads(Alumni $alumni, string $viewerScope = 'admin'): array
    {
        if (! $this->locationVisibleTo((string) $alumni->location_privacy, $viewerScope)) {
            return [];
        }

        return AlumniLocation::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->orderByDesc('is_primary')
            ->orderBy('display_order')
            ->get()
            ->map(fn (AlumniLocation $location) => $this->locationRowPayload($location))
            ->values()
            ->all();
    }

    protected function locationRowPayload(AlumniLocation $location): array
    {
        return [
            'id' => $location->id,
            'location_type' => $location->location_type,
            'location_type_label' => AlumniLocation::LOCATION_TYPES[$location->location_type] ?? $location->location_type,
            'country' => $location->country,
            'division_state' => $location->division_state,
            'city_district' => $location->city_district,
            'area' => $location->area,
            'residing_since' => $location->residing_since?->toDateString(),
            'is_primary' => (bool) $location->is_primary,
            'is_abroad' => (bool) $location->is_abroad,
        ];
    }

    protected function contactAvailable(Alumni $alumni): bool
    {
        $contact = AlumniContact::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->first();

        return $contact !== null && (filled($contact->mobile_primary) || filled($contact->email_personal) || filled($contact->email_professional));
    }

    protected function keyOptions(array $map): array
    {
        return collect($map)->map(fn ($label, $value) => ['value' => $value, 'label' => $label])->values()->all();
    }

    protected function normalizeTags(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_array($value)) {
            return array_values(array_filter(array_map(fn ($item) => is_string($item) ? trim($item) : $item, $value), fn ($item) => $item !== '' && $item !== null));
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $this->normalizeTags($decoded);
            }

            return array_values(array_filter(array_map('trim', explode(',', $value)), fn ($item) => $item !== ''));
        }

        return [];
    }

    /**
     * @param  Collection<int, Alumni>  $alumni
     */
    protected function idsFromAlumni(Collection $alumni): array
    {
        return $alumni->pluck('id')->values()->all();
    }
}
