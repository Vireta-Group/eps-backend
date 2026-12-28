<?php

namespace App\Services\Alumni;

use App\Models\Alumni;
use App\Models\AlumniAccount;
use App\Models\AlumniBatch;
use App\Models\AlumniContact;
use App\Models\AlumniVerificationCampaign;
use App\Models\AlumniVerificationRequest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Alumni\Concerns\AlumniHelpers;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AlumniContactService
{
    use AlumniHelpers;

    public function __construct(
        protected AlumniProfileService $profiles
    ) {
    }

    public function meta(string $tenantId): array
    {
        $requests = AlumniVerificationRequest::where('tenant_id', $tenantId);
        $campaigns = AlumniVerificationCampaign::where('tenant_id', $tenantId);

        return [
            'feature' => 'Alumni Contact & Verification',
            'channels' => $this->keyOptions(AlumniVerificationRequest::CHANNELS),
            'purposes' => $this->keyOptions(AlumniVerificationRequest::PURPOSES),
            'request_statuses' => $this->keyOptions(AlumniVerificationRequest::STATUSES),
            'campaign_types' => $this->keyOptions(AlumniVerificationCampaign::TYPES),
            'campaign_statuses' => $this->keyOptions(AlumniVerificationCampaign::STATUSES),
            'stats' => [
                'total_contacts' => AlumniContact::where('tenant_id', $tenantId)->count(),
                'verified_contacts' => Alumni::where('tenant_id', $tenantId)->whereNotNull('contact_verified_at')->count(),
                'unverified_contacts' => Alumni::where('tenant_id', $tenantId)->whereNull('contact_verified_at')->count(),
                'pending_requests' => (clone $requests)->where('status', AlumniVerificationRequest::STATUS_PENDING)->count(),
                'verified_requests' => (clone $requests)->where('status', AlumniVerificationRequest::STATUS_VERIFIED)->count(),
                'total_verification_campaigns' => (clone $campaigns)->count(),
                'active_verification_campaigns' => (clone $campaigns)->where('status', AlumniVerificationCampaign::STATUS_ACTIVE)->count(),
            ],
        ];
    }

    public function show(string $tenantId, string $alumniId): array
    {
        $alumni = $this->findAlumni($tenantId, $alumniId);
        $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();

        return [
            'alumni_id' => $alumni->id,
            'alumni_code' => $alumni->alumni_id,
            'alumni_name' => $alumni->full_name_en,
            'contact' => $this->profiles->contactPayload($alumni, $contact),
            'verification_warning' => $alumni->contact_verified_at === null ? 'Unverified contact information' : null,
            'requests' => $this->recentRequestsPayload($alumni, 25),
            'update_history' => $this->contactHistoryPayload($alumni),
        ];
    }

    public function update(string $tenantId, string $alumniId, array $data, User|AlumniAccount $actor, string $source = 'admin'): array
    {
        $alumni = $this->findAlumni($tenantId, $alumniId);
        $contact = AlumniContact::firstOrCreate(
            ['tenant_id' => $tenantId, 'alumni_id' => $alumni->id],
            ['created_by' => $actor->id, 'updated_by' => $actor->id]
        );

        $fields = [
            'mobile_primary', 'mobile_secondary', 'email_personal', 'email_professional', 'whatsapp_number',
            'facebook_url', 'linkedin_url', 'twitter_url', 'instagram_handle', 'website_url',
            'emergency_contact_name', 'emergency_contact_relationship', 'emergency_contact_mobile',
            'emergency_contact_email',
        ];

        $old = [];
        $new = [];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $old[$field] = $contact->getAttribute($field);
                $new[$field] = $data[$field];
                $update[$field] = $data[$field];
            }
        }

        $mobileChanged = array_key_exists('mobile_primary', $data) && (string) $contact->mobile_primary !== (string) $data['mobile_primary'];
        $emailChanged = array_key_exists('email_personal', $data) && (string) $contact->email_personal !== (string) $data['email_personal'];

        if ($mobileChanged) {
            $update['mobile_verified'] = false;
            $update['mobile_verified_at'] = null;
            $old['mobile_verified'] = (bool) $contact->mobile_verified;
            $new['mobile_verified'] = false;
        }
        if ($emailChanged) {
            $update['email_verified'] = false;
            $update['email_verified_at'] = null;
            $old['email_verified'] = (bool) $contact->email_verified;
            $new['email_verified'] = false;
        }
        $update['updated_by'] = $actor->id;
        $contact->update($update);
        $contact->refresh();

        $alumniUpdate = ['updated_by' => $actor->id];
        if ($emailChanged) {
            $alumniUpdate['email_verified_at'] = null;
        }
        if ($mobileChanged) {
            $alumniUpdate['mobile_verified_at'] = null;
        }
        $stillVerified = (bool) ($contact->email_verified || $contact->mobile_verified);
        if (! $stillVerified) {
            $alumniUpdate['contact_verified_at'] = null;
        }
        $alumni->update($alumniUpdate);

        $this->recordHistory($alumni, 'contact', $old, $new, $actor, $source);
        $this->recalcProfileCompletion($alumni);
        $this->profiles->mirrorAccountContact($alumni);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_contact_updated', 'alumni', $alumni->id, $old, $new);

        return $this->show($tenantId, $alumni->id);
    }

    public function requestVerification(string $tenantId, string $alumniId, array $data, User|AlumniAccount $actor): array
    {
        $alumni = $this->findAlumni($tenantId, $alumniId);

        if ($alumni->status === Alumni::STATUS_DECEASED) {
            $this->fail('Verification cannot be requested for a deceased alumni.');
        }

        $channel = $data['channel'] ?? null;
        if (! in_array($channel, [AlumniVerificationRequest::CHANNEL_EMAIL, AlumniVerificationRequest::CHANNEL_MOBILE], true)) {
            $this->fail('Invalid verification channel.', 'channel');
        }

        $purpose = $data['purpose'] ?? AlumniVerificationRequest::PURPOSE_CONTACT;
        if (! array_key_exists($purpose, AlumniVerificationRequest::PURPOSES)) {
            $this->fail('Invalid verification purpose.', 'purpose');
        }

        $campaign = null;
        if (! empty($data['campaign_id'])) {
            $campaign = $this->findVerificationCampaign($tenantId, $data['campaign_id']);
        }

        $contact = AlumniContact::firstOrCreate(
            ['tenant_id' => $tenantId, 'alumni_id' => $alumni->id],
            ['created_by' => $actor->id, 'updated_by' => $actor->id]
        );

        $target = $data['target'] ?? null;
        if (! filled($target)) {
            $target = $channel === AlumniVerificationRequest::CHANNEL_EMAIL
                ? ($contact->email_personal ?: $contact->email_professional)
                : $contact->mobile_primary;
        }
        if (! filled($target)) {
            $this->fail($channel === AlumniVerificationRequest::CHANNEL_EMAIL ? 'No email address is available for verification.' : 'No mobile number is available for verification.', 'target');
        }

        $request = $this->createVerificationRequest($alumni, $channel, $purpose, (string) $target, $campaign, $actor, 'admin');

        return $this->requestPayload($request);
    }

    public function verifyRequest(string $tenantId, string $requestId, array $data, User|AlumniAccount|null $actor = null, ?string $alumniId = null): array
    {
        $request = $this->findVerificationRequest($tenantId, $requestId);
        if ($alumniId !== null && $request->alumni_id !== $alumniId) {
            abort(404);
        }

        return $this->verifyIncoming($request, $data, $actor, 'admin');
    }

    public function verifyEmailToken(string $token): array
    {
        $request = AlumniVerificationRequest::where('token', $token)
            ->where('channel', AlumniVerificationRequest::CHANNEL_EMAIL)
            ->first();
        if (! $request) {
            abort(404);
        }

        return $this->verifyIncoming($request, ['token' => $token], null, 'public');
    }

    protected function verifyIncoming(AlumniVerificationRequest $request, array $data, User|AlumniAccount|null $actor, string $source): array
    {
        if ($request->status === AlumniVerificationRequest::STATUS_VERIFIED) {
            return [
                'already_verified' => true,
                'request' => $this->requestPayload($request),
            ];
        }

        if ($request->status !== AlumniVerificationRequest::STATUS_PENDING) {
            $this->fail('This verification request is no longer pending.', 'status');
        }

        if ($request->expires_at && now()->greaterThan($request->expires_at)) {
            $request->update(['status' => AlumniVerificationRequest::STATUS_EXPIRED]);
            $this->fail('This verification request has expired.', 'status');
        }

        $attempts = (int) $request->attempts + 1;
        $request->attempts = $attempts;

        $providedToken = $data['token'] ?? null;
        $providedOtp = $data['otp'] ?? null;
        $valid = false;

        if ($request->channel === AlumniVerificationRequest::CHANNEL_EMAIL) {
            if (filled($providedToken) && hash_equals((string) $request->token, (string) $providedToken)) {
                $valid = true;
            }
        }
        if (! $valid && filled($providedOtp) && $request->otp_hash) {
            $valid = hash_equals((string) $request->otp_hash, hash('sha256', (string) $providedOtp));
        }

        if (! $valid) {
            if ($attempts >= (int) $request->max_attempts) {
                $request->status = AlumniVerificationRequest::STATUS_FAILED;
            }
            $request->save();
            $this->fail('Invalid verification code or link.', 'otp');
        }

        $payload = DB::transaction(function () use ($request, $actor, $source) {
            $request->forceFill([
                'status' => AlumniVerificationRequest::STATUS_VERIFIED,
                'verified_at' => now(),
                'verified_by' => $actor?->id,
            ])->save();

            $alumni = Alumni::where('tenant_id', $request->tenant_id)->find($request->alumni_id);
            if (! $alumni) {
                abort(404);
            }
            $contact = AlumniContact::firstOrCreate(
                ['tenant_id' => $alumni->tenant_id, 'alumni_id' => $alumni->id],
                ['created_by' => $actor?->id, 'updated_by' => $actor?->id]
            );

            $old = [
                'email_verified' => (bool) $contact->email_verified,
                'mobile_verified' => (bool) $contact->mobile_verified,
                'contact_verified_at' => $alumni->contact_verified_at?->toIso8601String(),
            ];

            $contactUpdate = ['last_verified_at' => now(), 'updated_by' => $actor?->id];
            $alumniUpdate = ['last_verification_at' => now(), 'contact_verified_at' => $alumni->contact_verified_at ?? now(), 'updated_by' => $actor?->id];

            if ($request->channel === AlumniVerificationRequest::CHANNEL_EMAIL) {
                $contactUpdate['email_verified'] = true;
                $contactUpdate['email_verified_at'] = now();
                $alumniUpdate['email_verified_at'] = now();
            } else {
                $contactUpdate['mobile_verified'] = true;
                $contactUpdate['mobile_verified_at'] = now();
                $alumniUpdate['mobile_verified_at'] = now();
            }
            $contact->update($contactUpdate);
            if ($request->purpose === AlumniVerificationRequest::PURPOSE_ANNUAL || $request->campaign_id) {
                $alumniUpdate['annual_verification_year'] = now()->year;
            }
            $alumni->update($alumniUpdate);

            if ($request->campaign_id) {
                $campaign = AlumniVerificationCampaign::where('tenant_id', $request->tenant_id)->find($request->campaign_id);
                if ($campaign) {
                    $verified = AlumniVerificationRequest::where('tenant_id', $request->tenant_id)
                        ->where('campaign_id', $campaign->id)
                        ->where('status', AlumniVerificationRequest::STATUS_VERIFIED)
                        ->count();
                    $campaign->update(['verified_count' => $verified]);
                }
            }

            $new = [
                'email_verified' => (bool) $contact->email_verified,
                'mobile_verified' => (bool) $contact->mobile_verified,
                'contact_verified_at' => now()->toIso8601String(),
                'channel' => $request->channel,
                'target' => $request->target,
                'request_id' => $request->id,
            ];

            $this->recordHistory($alumni, 'verification', $old, $new, $actor, $source, 'Contact verified via '.$request->channel.'.', true);
            $this->recalcProfileCompletion($alumni);

            return [
                'already_verified' => false,
                'request' => $this->requestPayload($request->fresh()),
                'contact' => $this->profiles->contactPayload($alumni->fresh(), $contact->fresh()),
            ];
        });

        $request->refresh();
        $alumni = $this->findAlumni($request->tenant_id, $request->alumni_id);
        $this->alumniLogAudit($request->tenant_id, $actor, 'alumni_contact_verified', 'alumni', $alumni->id, null, [
            'request_id' => $request->id,
            'channel' => $request->channel,
            'target' => $request->target,
            'verified_by' => $source,
        ]);

        try {
            app(NotificationEngine::class)->trigger($request->tenant_id, 'alumni.contact_verified', [
                'alumni_name' => $alumni->full_name_en,
                'alumni_id' => $alumni->alumni_id,
                'channel' => $request->channel,
                'target' => $request->target,
                'message' => 'Alumni contact verified: '.$alumni->full_name_en.' ('.$alumni->alumni_id.').',
            ]);
        } catch (\Throwable) {
            // Notification failure must not affect verification.
        }

        return $payload;
    }

    protected function createVerificationRequest(
        Alumni $alumni,
        string $channel,
        string $purpose,
        string $target,
        ?AlumniVerificationCampaign $campaign,
        User|AlumniAccount|null $actor,
        string $source
    ): AlumniVerificationRequest {
        $tenant = Tenant::find($alumni->tenant_id);
        $schoolName = $tenant?->name ?? config('app.name');

        if ($channel === AlumniVerificationRequest::CHANNEL_EMAIL) {
            $token = Str::random(64);
            $otpHash = null;
            $expiresAt = now()->addHours(48);
            $variables = [
                'alumni_name' => $alumni->full_name_en,
                'alumni_id' => $alumni->alumni_id,
                'target' => $target,
                'verification_url' => rtrim((string) config('app.url'), '/').'/api/v1/alumni/verify/email/'.$token,
                'expiry_date' => $expiresAt->toDateTimeString(),
                'message' => 'Please verify your alumni contact email.',
                'school_name' => $schoolName,
            ];
            $eventKey = $purpose === AlumniVerificationRequest::PURPOSE_ANNUAL
                ? 'alumni.annual_verification_request'
                : 'alumni.contact_verification';
            $this->sendAlumniNotification($alumni->tenant_id, $eventKey, 'email', $variables, $target, null);
        } else {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $token = null;
            $otpHash = hash('sha256', $code);
            $expiresAt = now()->addMinutes(15);
            $variables = [
                'alumni_name' => $alumni->full_name_en,
                'alumni_id' => $alumni->alumni_id,
                'target' => $target,
                'otp_code' => $code,
                'expiry_minutes' => '15',
                'expiry_date' => $expiresAt->toDateTimeString(),
                'message' => 'Your alumni contact verification OTP is '.$code.'.',
                'school_name' => $schoolName,
            ];
            $eventKey = $purpose === AlumniVerificationRequest::PURPOSE_ANNUAL
                ? 'alumni.annual_verification_request'
                : 'alumni.contact_verification';
            $this->sendAlumniNotification($alumni->tenant_id, $eventKey, 'sms', $variables, null, $target);
        }

        $request = AlumniVerificationRequest::create([
            'tenant_id' => $alumni->tenant_id,
            'alumni_id' => $alumni->id,
            'campaign_id' => $campaign?->id,
            'channel' => $channel,
            'purpose' => $purpose,
            'target' => $target,
            'token' => $token,
            'otp_hash' => $otpHash,
            'attempts' => 0,
            'max_attempts' => 5,
            'status' => AlumniVerificationRequest::STATUS_PENDING,
            'sent_at' => now(),
            'expires_at' => $expiresAt,
            'metadata' => [
                'masked_target' => $this->maskTarget($target, $channel),
                'opened_at' => now()->toIso8601String(),
            ],
            'created_by' => $actor?->id,
            'updated_by' => $actor?->id,
        ]);

        $this->recordHistory(
            $alumni,
            'verification',
            [],
            [
                'request_id' => $request->id,
                'channel' => $channel,
                'purpose' => $purpose,
                'target' => $target,
                'status' => AlumniVerificationRequest::STATUS_PENDING,
            ],
            $actor,
            $source,
            'Verification request sent via '.$channel.'.',
            true
        );
        $this->alumniLogAudit($alumni->tenant_id, $actor, 'alumni_verification_requested', 'alumni', $alumni->id, null, [
            'request_id' => $request->id,
            'channel' => $channel,
            'purpose' => $purpose,
            'target' => $target,
        ]);

        return $request;
    }

    public function requestPayload(AlumniVerificationRequest $request): array
    {
        $payload = [
            'id' => $request->id,
            'alumni_id' => $request->alumni_id,
            'campaign_id' => $request->campaign_id,
            'channel' => $request->channel,
            'channel_label' => AlumniVerificationRequest::CHANNELS[$request->channel] ?? $request->channel,
            'purpose' => $request->purpose,
            'purpose_label' => AlumniVerificationRequest::PURPOSES[$request->purpose] ?? $request->purpose,
            'target' => $request->target,
            'status' => $request->status,
            'status_label' => AlumniVerificationRequest::STATUSES[$request->status] ?? $request->status,
            'attempts' => (int) $request->attempts,
            'max_attempts' => (int) $request->max_attempts,
            'sent_at' => $request->sent_at?->toIso8601String(),
            'expires_at' => $request->expires_at?->toIso8601String(),
            'verified_at' => $request->verified_at?->toIso8601String(),
            'verified_by' => $request->verified_by,
            'metadata' => $request->metadata,
            'created_at' => $request->created_at?->toIso8601String(),
        ];
        if ($request->channel === AlumniVerificationRequest::CHANNEL_EMAIL && $request->token && $request->status === AlumniVerificationRequest::STATUS_PENDING) {
            $payload['verification_link'] = rtrim((string) config('app.url'), '/').'/api/v1/alumni/verify/email/'.$request->token;
        }

        return $payload;
    }

    protected function maskTarget(string $target, string $channel): string
    {
        if ($channel === AlumniVerificationRequest::CHANNEL_EMAIL) {
            [$name, $domain] = array_pad(explode('@', $target, 2), 2, '');
            $visible = substr($name, 0, 2);

            return $visible.str_repeat('*', max(1, strlen($name) - 2)).($domain !== '' ? '@'.$domain : '');
        }

        return strlen($target) > 4
            ? str_repeat('*', strlen($target) - 4).substr($target, -4)
            : str_repeat('*', strlen($target));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function recentRequestsPayload(Alumni $alumni, int $limit = 25): array
    {
        return AlumniVerificationRequest::where('tenant_id', $alumni->tenant_id)
            ->where('alumni_id', $alumni->id)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (AlumniVerificationRequest $request) => $this->requestPayload($request))
            ->values()
            ->all();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function contactHistoryPayload(Alumni $alumni): array
    {
        return $alumni->updateHistories()
            ->whereIn('update_type', ['contact', 'verification'])
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(fn ($history) => [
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
    }

    // ===== Annual Verification Campaigns =====

    public function annualCampaignIndex(string $tenantId, array $filters, int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniVerificationCampaign::where('tenant_id', $tenantId)->with('batch');

        if (! empty($filters['campaign_year'])) {
            $query->where('campaign_year', (int) $filters['campaign_year']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['batch_id'])) {
            $query->where('batch_id', $filters['batch_id']);
        }

        return $query->orderByDesc('campaign_year')->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniVerificationCampaign $campaign) => $this->annualCampaignPayload($campaign));
    }

    public function annualCampaignShow(string $tenantId, string $id): array
    {
        $campaign = $this->findVerificationCampaign($tenantId, $id);
        $payload = $this->annualCampaignPayload($campaign);
        $payload['requests'] = AlumniVerificationRequest::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(fn (AlumniVerificationRequest $request) => $this->requestPayload($request))
            ->values()->all();

        return $payload;
    }

    public function annualCampaignStore(string $tenantId, array $data, User $actor): array
    {
        $year = isset($data['campaign_year']) ? (int) $data['campaign_year'] : now()->year;
        $type = $data['campaign_type'] ?? AlumniVerificationCampaign::TYPE_ANNUAL;
        if (! array_key_exists($type, AlumniVerificationCampaign::TYPES)) {
            $this->fail('Invalid campaign type.', 'campaign_type');
        }
        $batchId = $data['batch_id'] ?? null;
        if ($batchId) {
            $batchId = $this->findBatch($tenantId, $batchId)->id;
        }

        $campaign = AlumniVerificationCampaign::create([
            'tenant_id' => $tenantId,
            'batch_id' => $batchId,
            'title' => $data['title'] ?? 'Annual Verification Campaign '.$year,
            'campaign_year' => $year,
            'campaign_type' => $type,
            'status' => AlumniVerificationCampaign::STATUS_DRAFT,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->alumniLogAudit($tenantId, $actor, 'alumni_verification_campaign_created', 'alumni_verification_campaign', $campaign->id, null, [
            'campaign_year' => $year,
            'campaign_type' => $type,
            'batch_id' => $batchId,
        ]);

        return $this->annualCampaignShow($tenantId, $campaign->id);
    }

    public function annualCampaignUpdate(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findVerificationCampaign($tenantId, $id);
        if ($campaign->status !== AlumniVerificationCampaign::STATUS_DRAFT) {
            $this->fail('Only draft verification campaigns can be updated.', 'status');
        }
        $update = [];
        foreach (['title', 'campaign_year', 'campaign_type', 'notes', 'batch_id'] as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        if (! empty($update['batch_id'])) {
            $update['batch_id'] = $this->findBatch($tenantId, $update['batch_id'])->id;
        }
        if (! empty($update['campaign_type']) && ! array_key_exists($update['campaign_type'], AlumniVerificationCampaign::TYPES)) {
            $this->fail('Invalid campaign type.', 'campaign_type');
        }
        $update['updated_by'] = $actor->id;
        $campaign->update($update);

        return $this->annualCampaignShow($tenantId, $campaign->id);
    }

    public function annualCampaignStart(string $tenantId, string $id, User $actor): array
    {
        $campaign = $this->findVerificationCampaign($tenantId, $id);
        if ($campaign->status !== AlumniVerificationCampaign::STATUS_DRAFT) {
            $this->fail('Only draft verification campaigns can be started.', 'status');
        }
        $targetCount = $this->annualCampaignTargetQuery($tenantId, $campaign)->count();
        $campaign->update([
            'status' => AlumniVerificationCampaign::STATUS_ACTIVE,
            'target_count' => $targetCount,
            'started_at' => now(),
            'updated_by' => $actor->id,
        ]);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_verification_campaign_started', 'alumni_verification_campaign', $campaign->id, ['status' => 'draft'], ['status' => 'active', 'target_count' => $targetCount]);

        return $this->annualCampaignShow($tenantId, $campaign->id);
    }

    public function annualCampaignSend(string $tenantId, string $id, array $data, User $actor): array
    {
        $campaign = $this->findVerificationCampaign($tenantId, $id);
        if ($campaign->status !== AlumniVerificationCampaign::STATUS_ACTIVE) {
            $this->fail('Verification campaign must be active before sending requests.', 'status');
        }
        $channelMode = $data['channel'] ?? 'auto';
        if (! in_array($channelMode, ['auto', 'email', 'mobile'], true)) {
            $this->fail('Invalid verification sending channel.', 'channel');
        }

        $sent = 0;
        $skipped = 0;
        $existingAlumniIds = AlumniVerificationRequest::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->whereIn('status', [AlumniVerificationRequest::STATUS_PENDING, AlumniVerificationRequest::STATUS_VERIFIED])
            ->pluck('alumni_id')
            ->all();

        $this->annualCampaignTargetQuery($tenantId, $campaign)
            ->orderBy('full_name_en')
            ->chunkById(100, function ($alumniList) use ($tenantId, $campaign, $actor, $channelMode, $existingAlumniIds, &$sent, &$skipped) {
                foreach ($alumniList as $alumni) {
                    if (in_array($alumni->id, $existingAlumniIds, true)) {
                        $skipped++;
                        continue;
                    }
                    $contact = AlumniContact::where('tenant_id', $tenantId)->where('alumni_id', $alumni->id)->first();
                    $email = $contact?->email_personal ?: $contact?->email_professional;
                    $mobile = $contact?->mobile_primary;

                    $channel = null;
                    $target = null;
                    if ($channelMode === 'email') {
                        $channel = filled($email) ? AlumniVerificationRequest::CHANNEL_EMAIL : null;
                        $target = $email;
                    } elseif ($channelMode === 'mobile') {
                        $channel = filled($mobile) ? AlumniVerificationRequest::CHANNEL_MOBILE : null;
                        $target = $mobile;
                    } elseif (filled($email)) {
                        $channel = AlumniVerificationRequest::CHANNEL_EMAIL;
                        $target = $email;
                    } elseif (filled($mobile)) {
                        $channel = AlumniVerificationRequest::CHANNEL_MOBILE;
                        $target = $mobile;
                    }

                    if (! $channel) {
                        $skipped++;
                        continue;
                    }
                    $this->createVerificationRequest(
                        $alumni,
                        $channel,
                        AlumniVerificationRequest::PURPOSE_ANNUAL,
                        (string) $target,
                        $campaign,
                        $actor,
                        'admin'
                    );
                    $sent++;
                }
            });

        $totalSent = AlumniVerificationRequest::where('tenant_id', $tenantId)->where('campaign_id', $campaign->id)->count();
        $campaign->update(['sent_count' => $totalSent, 'updated_by' => $actor->id]);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_verification_campaign_sent', 'alumni_verification_campaign', $campaign->id, ['sent_count' => $campaign->sent_count], ['sent_count' => $totalSent, 'new_requests' => $sent, 'skipped' => $skipped]);

        return [
            'campaign' => $this->annualCampaignShow($tenantId, $campaign->id),
            'new_requests' => $sent,
            'skipped' => $skipped,
        ];
    }

    public function annualCampaignComplete(string $tenantId, string $id, User $actor): array
    {
        $campaign = $this->findVerificationCampaign($tenantId, $id);
        if ($campaign->status !== AlumniVerificationCampaign::STATUS_ACTIVE) {
            $this->fail('Only active verification campaigns can be completed.', 'status');
        }
        $verifiedCount = AlumniVerificationRequest::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaign->id)
            ->where('status', AlumniVerificationRequest::STATUS_VERIFIED)
            ->count();
        $oldStatus = $campaign->status;
        $campaign->update([
            'status' => AlumniVerificationCampaign::STATUS_COMPLETED,
            'verified_count' => $verifiedCount,
            'completed_at' => now(),
            'updated_by' => $actor->id,
        ]);
        $this->alumniLogAudit($tenantId, $actor, 'alumni_verification_campaign_completed', 'alumni_verification_campaign', $campaign->id, ['status' => $oldStatus], ['status' => 'completed', 'verified_count' => $verifiedCount]);

        try {
            app(NotificationEngine::class)->trigger($tenantId, 'alumni.annual_verification_campaign_completed', [
                'campaign_title' => $campaign->title,
                'campaign_year' => (string) $campaign->campaign_year,
                'target_count' => (string) $campaign->target_count,
                'sent_count' => (string) $campaign->sent_count,
                'verified_count' => (string) $verifiedCount,
                'message' => 'Annual verification campaign completed: '.$campaign->title.'.',
            ]);
        } catch (\Throwable) {
            // Notification failure must not affect campaign completion.
        }

        return $this->annualCampaignShow($tenantId, $campaign->id);
    }

    public function annualCampaignCancel(string $tenantId, string $id, User $actor): array
    {
        $campaign = $this->findVerificationCampaign($tenantId, $id);
        if (! in_array($campaign->status, [AlumniVerificationCampaign::STATUS_DRAFT, AlumniVerificationCampaign::STATUS_ACTIVE], true)) {
            $this->fail('This verification campaign cannot be cancelled.', 'status');
        }
        $campaign->update(['status' => AlumniVerificationCampaign::STATUS_CANCELLED, 'updated_by' => $actor->id]);

        return $this->annualCampaignShow($tenantId, $campaign->id);
    }

    protected function annualCampaignTargetQuery(string $tenantId, AlumniVerificationCampaign $campaign)
    {
        $query = Alumni::where('tenant_id', $tenantId)
            ->where('status', '!=', Alumni::STATUS_DECEASED);
        if ($campaign->batch_id) {
            $query->where('batch_id', $campaign->batch_id);
        }

        return $query;
    }

    public function annualCampaignPayload(AlumniVerificationCampaign $campaign): array
    {
        $campaign->loadMissing('batch');

        return [
            'id' => $campaign->id,
            'tenant_id' => $campaign->tenant_id,
            'batch_id' => $campaign->batch_id,
            'batch' => $campaign->batch ? [
                'id' => $campaign->batch->id,
                'name' => $campaign->batch->name,
                'graduation_year' => $campaign->batch->graduation_year,
            ] : null,
            'title' => $campaign->title,
            'campaign_year' => $campaign->campaign_year,
            'campaign_type' => $campaign->campaign_type,
            'campaign_type_label' => AlumniVerificationCampaign::TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
            'status' => $campaign->status,
            'status_label' => AlumniVerificationCampaign::STATUSES[$campaign->status] ?? $campaign->status,
            'target_count' => (int) $campaign->target_count,
            'sent_count' => (int) $campaign->sent_count,
            'verified_count' => (int) $campaign->verified_count,
            'pending_count' => max(0, (int) $campaign->sent_count - (int) $campaign->verified_count),
            'verification_rate' => $campaign->sent_count > 0 ? round($campaign->verified_count / $campaign->sent_count * 100, 2) : 0,
            'notes' => $campaign->notes,
            'started_at' => $campaign->started_at?->toIso8601String(),
            'completed_at' => $campaign->completed_at?->toIso8601String(),
            'created_at' => $campaign->created_at?->toIso8601String(),
            'updated_at' => $campaign->updated_at?->toIso8601String(),
        ];
    }
}
