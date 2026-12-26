<?php

namespace App\Services\Health\Concerns;

use App\Models\HealthCampaign;
use App\Models\HealthCampaignCertificate;
use App\Models\HealthCampaignConsent;
use App\Models\HealthCampaignFollowup;
use App\Models\HealthCampaignParentCommunication;
use App\Models\HealthCampaignParticipant;
use App\Models\HealthCampaignResult;
use App\Models\Student;
use App\Models\StudentParent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;

trait HealthCampaignHelpers
{
    use HealthProfileHelpers;

    protected function findHealthCampaign(string $tenantId, string $id): HealthCampaign
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $campaign = HealthCampaign::where('tenant_id', $tenantId)->find($id);
        if (! $campaign) {
            abort(404);
        }

        return $campaign;
    }

    protected function findHealthCampaignParticipant(string $tenantId, string $campaignId, string $id): HealthCampaignParticipant
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $participant = HealthCampaignParticipant::where('tenant_id', $tenantId)
            ->where('campaign_id', $campaignId)
            ->find($id);
        if (! $participant) {
            abort(404);
        }

        return $participant;
    }

    protected function findHealthCampaignResult(string $tenantId, string $id): HealthCampaignResult
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $result = HealthCampaignResult::where('tenant_id', $tenantId)->find($id);
        if (! $result) {
            abort(404);
        }

        return $result;
    }

    protected function findHealthCampaignFollowup(string $tenantId, string $id): HealthCampaignFollowup
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $followup = HealthCampaignFollowup::where('tenant_id', $tenantId)->find($id);
        if (! $followup) {
            abort(404);
        }

        return $followup;
    }

    protected function findHealthCampaignCertificate(string $tenantId, string $id): HealthCampaignCertificate
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $certificate = HealthCampaignCertificate::where('tenant_id', $tenantId)->find($id);
        if (! $certificate) {
            abort(404);
        }

        return $certificate;
    }

    protected function findHealthCampaignParentCommunication(string $tenantId, string $id): HealthCampaignParentCommunication
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $communication = HealthCampaignParentCommunication::where('tenant_id', $tenantId)->find($id);
        if (! $communication) {
            abort(404);
        }

        return $communication;
    }

    protected function campaignPayload(HealthCampaign $campaign): array
    {
        $data = $campaign->toArray();
        $data['campaign_type_label'] = HealthCampaign::CAMPAIGN_TYPES[$campaign->campaign_type] ?? $campaign->campaign_type;
        $data['organizer_type_label'] = HealthCampaign::ORGANIZER_TYPES[$campaign->organizer_type] ?? $campaign->organizer_type;
        $data['target_group_label'] = HealthCampaign::TARGET_GROUPS[$campaign->target_group] ?? $campaign->target_group;
        $data['status_label'] = HealthCampaign::STATUSES[$campaign->status] ?? $campaign->status;
        $data['target_class_ids'] = array_values((array) ($campaign->target_class_ids ?? []));
        $data['required_equipment'] = array_values((array) ($campaign->required_equipment ?? []));
        $data['required_medicines'] = array_values((array) ($campaign->required_medicines ?? []));
        $data['can_be_edited'] = in_array($campaign->status, ['draft', 'rejected'], true);
        $data['can_be_submitted'] = in_array($campaign->status, ['draft', 'rejected'], true);
        $data['can_be_approved'] = $campaign->status === 'pending_approval';
        $data['can_be_announced'] = in_array($campaign->status, ['approved', 'ongoing'], true);
        $data['date_label'] = $campaign->campaign_date?->format('d M Y');
        $data['time_label'] = trim(($campaign->start_time ?? '').($campaign->start_time && $campaign->end_time ? ' - ' : '').($campaign->end_time ?? ''));

        return $data;
    }

    protected function campaignParticipantPayload(HealthCampaignParticipant $participant): array
    {
        $data = $participant->toArray();
        $data['participant_type_label'] = HealthCampaignParticipant::TYPES[$participant->participant_type] ?? $participant->participant_type;
        $data['consent_status_label'] = HealthCampaignParticipant::CONSENT_STATUSES[$participant->consent_status] ?? $participant->consent_status;
        $data['participation_status_label'] = HealthCampaignParticipant::PARTICIPATION_STATUSES[$participant->participation_status] ?? $participant->participation_status;
        $data['check_in_method_label'] = $participant->check_in_method
            ? (HealthCampaignParticipant::CHECK_IN_METHODS[$participant->check_in_method] ?? $participant->check_in_method)
            : null;

        return $data;
    }

    protected function campaignResultPayload(HealthCampaignResult $result): array
    {
        $data = $result->toArray();
        $data['service_type_label'] = $result->service_type
            ? (HealthCampaignResult::SERVICE_TYPES[$result->service_type] ?? $result->service_type)
            : null;
        $data['findings_status_label'] = HealthCampaignResult::FINDINGS_STATUSES[$result->findings_status] ?? $result->findings_status;
        $data['action_required_label'] = HealthCampaignResult::ACTION_REQUIRED[$result->action_required] ?? $result->action_required;

        return $data;
    }

    protected function campaignConsentPayload(HealthCampaignConsent $consent): array
    {
        $data = $consent->toArray();
        $data['consent_status_label'] = HealthCampaignConsent::CONSENT_STATUSES[$consent->consent_status] ?? $consent->consent_status;
        $data['consent_method_label'] = $consent->consent_method
            ? (HealthCampaignConsent::METHODS[$consent->consent_method] ?? $consent->consent_method)
            : null;
        $data['response_channel_label'] = $consent->response_channel
            ? (HealthCampaignConsent::CHANNELS[$consent->response_channel] ?? $consent->response_channel)
            : null;

        return $data;
    }

    protected function campaignFollowupPayload(HealthCampaignFollowup $followup): array
    {
        $data = $followup->toArray();
        $data['followup_type_label'] = HealthCampaignFollowup::FOLLOWUP_TYPES[$followup->followup_type] ?? $followup->followup_type;
        $data['priority_label'] = HealthCampaignFollowup::PRIORITIES[$followup->priority] ?? $followup->priority;
        $data['trigger_reason_label'] = HealthCampaignFollowup::TRIGGER_REASONS[$followup->trigger_reason] ?? $followup->trigger_reason;
        $data['status_label'] = HealthCampaignFollowup::STATUSES[$followup->status] ?? $followup->status;
        $data['campaign_name'] = $followup->relationLoaded('campaign') ? $followup->campaign?->name : null;
        $data['is_overdue'] = $followup->due_date !== null
            && $followup->due_date->copy()->startOfDay()->lt(now()->startOfDay())
            && ! in_array($followup->status, ['completed', 'not_possible'], true);
        $data['days_until_due'] = $followup->due_date
            ? (int) now()->startOfDay()->diffInDays($followup->due_date->copy()->startOfDay(), false)
            : null;

        return $data;
    }

    protected function campaignCertificatePayload(HealthCampaignCertificate $certificate): array
    {
        $data = $certificate->toArray();
        $data['campaign_type_label'] = $certificate->campaign_type
            ? (HealthCampaign::CAMPAIGN_TYPES[$certificate->campaign_type] ?? $certificate->campaign_type)
            : null;
        $data['findings_status_label'] = $certificate->findings_status
            ? (HealthCampaignResult::FINDINGS_STATUSES[$certificate->findings_status] ?? $certificate->findings_status)
            : null;
        $data['campaign_date_label'] = $certificate->campaign_date?->format('d M Y');

        return $data;
    }

    protected function campaignParentCommunicationPayload(HealthCampaignParentCommunication $communication): array
    {
        $data = $communication->toArray();
        $data['letter_type_label'] = HealthCampaignParentCommunication::LETTER_TYPES[$communication->letter_type] ?? $communication->letter_type;
        $data['response_status_label'] = HealthCampaignParentCommunication::RESPONSE_STATUSES[$communication->response_status] ?? $communication->response_status;
        $data['campaign_name'] = $communication->relationLoaded('campaign') ? $communication->campaign?->name : null;

        return $data;
    }

    protected function studentCampaignSnapshot(Student $student): array
    {
        $student->loadMissing(['currentAcademic.schoolClass', 'currentAcademic.schoolSection']);
        $guardian = $this->primaryGuardian($student);
        $academic = $student->currentAcademic;

        return [
            'participant_type' => 'student',
            'participant_id' => $student->id,
            'participant_code' => (string) $student->student_id,
            'participant_name' => (string) ($student->name_en ?: ($student->name_bn ?: $student->student_id)),
            'class_name' => $academic?->schoolClass?->class_name,
            'section_name' => $academic?->schoolSection?->section_name,
            'roll_number' => $academic?->roll_number !== null ? (string) $academic->roll_number : null,
            'gender' => $student->gender,
            'department' => null,
            'designation' => null,
            'mobile' => $student->mobile,
            'guardian_name' => $guardian?->name_en ?: $guardian?->name_bn,
            'guardian_mobile' => $guardian?->mobile,
        ];
    }

    protected function staffCampaignSnapshot(array $staff): array
    {
        return [
            'participant_type' => 'staff',
            'participant_id' => $staff['staff_id'] ?? null,
            'participant_code' => (string) ($staff['staff_code'] ?? $staff['staff_id'] ?? ''),
            'participant_name' => (string) ($staff['staff_name'] ?? ''),
            'class_name' => null,
            'section_name' => null,
            'roll_number' => null,
            'gender' => null,
            'department' => $staff['department'] ?? null,
            'designation' => $staff['designation'] ?? null,
            'mobile' => $staff['user']?->phone ?? null,
            'guardian_name' => null,
            'guardian_mobile' => null,
        ];
    }

    protected function campaignNotificationVariables(HealthCampaign $campaign, array $extra = []): array
    {
        return array_merge([
            'campaign_name' => $campaign->name,
            'campaign_code' => $campaign->campaign_code,
            'campaign_type' => $campaign->campaign_type,
            'campaign_type_label' => HealthCampaign::CAMPAIGN_TYPES[$campaign->campaign_type] ?? $campaign->campaign_type,
            'campaign_date' => $campaign->campaign_date?->format('d M Y') ?? '',
            'campaign_time' => trim(($campaign->start_time ?? '').($campaign->start_time && $campaign->end_time ? ' - ' : '').($campaign->end_time ?? '')),
            'venue' => (string) ($campaign->venue ?? ''),
            'organizer_name' => (string) ($campaign->organizer_name ?? ''),
            'organizer_type_label' => HealthCampaign::ORGANIZER_TYPES[$campaign->organizer_type] ?? $campaign->organizer_type,
            'doctor_name' => (string) ($campaign->doctor_name ?? ''),
            'health_worker_name' => (string) ($campaign->health_worker_name ?? ''),
            'service_organization' => (string) ($campaign->service_organization ?? ''),
            'consent_required' => $campaign->consent_required ? 'Yes' : 'No',
            'school_name' => $this->healthSchoolName($campaign->tenant_id),
            'date' => now()->format('d M Y'),
            'time' => now()->format('h:i A'),
            'message' => '',
        ], $extra);
    }

    protected function campaignParticipantVariables(HealthCampaignParticipant $participant, HealthCampaign $campaign, array $extra = []): array
    {
        return array_merge($this->campaignNotificationVariables($campaign), [
            'student_name' => $participant->participant_name,
            'student_code' => (string) ($participant->participant_code ?? ''),
            'participant_name' => $participant->participant_name,
            'participant_code' => (string) ($participant->participant_code ?? ''),
            'class' => (string) ($participant->class_name ?? ''),
            'section' => (string) ($participant->section_name ?? ''),
            'roll' => (string) ($participant->roll_number ?? ''),
            'guardian_name' => (string) ($participant->guardian_name ?? ''),
            'guardian_mobile' => (string) ($participant->guardian_mobile ?? ''),
            'token_number' => $participant->token_number !== null ? (string) $participant->token_number : '',
            'token_code' => (string) ($participant->token_code ?? ''),
            'batch_group' => (string) ($participant->batch_group ?? ''),
            'scheduled_time' => (string) ($participant->scheduled_time ?? ''),
            'consent_status_label' => HealthCampaignParticipant::CONSENT_STATUSES[$participant->consent_status] ?? $participant->consent_status,
            'participation_status_label' => HealthCampaignParticipant::PARTICIPATION_STATUSES[$participant->participation_status] ?? $participant->participation_status,
        ], $extra);
    }

    protected function resolveParticipantStudent(HealthCampaignParticipant $participant): ?Student
    {
        if ($participant->participant_type !== 'student' || ! $participant->participant_id || ! Str::isUuid($participant->participant_id)) {
            return null;
        }

        return Student::where('tenant_id', $participant->tenant_id)->find($participant->participant_id);
    }

    protected function notifyCampaignParent(
        HealthCampaignParticipant $participant,
        HealthCampaign $campaign,
        string $eventKey,
        array $variables,
        array $directChannels = ['sms']
    ): array {
        $student = $this->resolveParticipantStudent($participant);
        if ($student) {
            return $this->notifyStudentFamily($student, $eventKey, $variables, $directChannels);
        }

        $queued = 0;
        $phone = trim((string) ($participant->guardian_mobile ?: $participant->mobile));
        if ($phone !== '' && in_array('sms', $directChannels, true)) {
            try {
                $notification = $this->dispatcher->queue(
                    $participant->tenant_id,
                    $eventKey,
                    'sms',
                    $variables + ['campaign_name' => $campaign->name],
                    null,
                    'guardian',
                    $phone,
                    null
                );
                if ($notification !== null) {
                    $queued++;
                }
            } catch (\Throwable $e) {
                // Keep campaign operations running even if notification queueing fails.
            }
        }

        return [
            'parent_user_ids' => [],
            'engine' => $this->emptyNotificationResult(),
            'direct_queued' => $queued,
            'queued' => $queued,
        ];
    }

    protected function notifyCampaignStudentUsers(HealthCampaignParticipant $participant, string $eventKey, array $variables): array
    {
        if ($participant->participant_type !== 'student' || ! $participant->participant_id) {
            return $this->emptyNotificationResult();
        }

        try {
            return $this->engine->trigger($participant->tenant_id, $eventKey, $variables, [
                'student_ids' => [$participant->participant_id],
            ]);
        } catch (\Throwable $e) {
            return $this->emptyNotificationResult() + ['error' => $e->getMessage()];
        }
    }

    protected function participantParentUserIds(HealthCampaignParticipant $participant): array
    {
        $student = $this->resolveParticipantStudent($participant);
        if (! $student) {
            return [];
        }

        return $this->studentParentUserIds($student);
    }

    protected function campaignHealthRoleUserIds(string $tenantId): array
    {
        return $this->usersForRoles($tenantId, [
            'school_admin',
            'principal',
            'vice_principal',
            'school_nurse',
            'nurse',
            'medical_officer',
            'doctor',
            'first_aid_officer',
        ]);
    }

    protected function isParentLinkedToStudent(User $user, ?string $studentId): bool
    {
        if (! $studentId || ! Str::isUuid($studentId)) {
            return false;
        }

        return StudentParent::where('student_id', $studentId)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->exists();
    }

    protected function campaignDateLabel(?Carbon $date): ?string
    {
        return $date?->format('d M Y');
    }
}
