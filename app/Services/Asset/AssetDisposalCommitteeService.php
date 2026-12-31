<?php

namespace App\Services\Asset;

use App\Models\AssetDisposal;
use App\Models\AssetDisposalCommittee;
use App\Models\AssetDisposalCommitteeMember;
use App\Models\User;
use App\Services\Asset\Concerns\AssetHelpers;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AssetDisposalCommitteeService
{
    use AssetHelpers;

    public function meta(string $tenantId): array
    {
        $base = AssetDisposalCommittee::where('tenant_id', $tenantId);
        $statusCounts = (clone $base)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'feature' => 'Asset Disposal Committees',
            'roles' => $this->keyOptions(AssetDisposalCommitteeMember::ROLES),
            'attendance_statuses' => $this->keyOptions(AssetDisposalCommitteeMember::ATTENDANCE_STATUSES),
            'statuses' => $this->keyOptions(AssetDisposalCommittee::STATUSES),
            'disposal_types' => $this->keyOptions(AssetDisposal::TYPES),
            'stats' => [
                'total_committees' => (int) (clone $base)->count(),
                'active_committees' => (int) (clone $base)->where('status', AssetDisposalCommittee::STATUS_ACTIVE)->count(),
                'completed_committees' => (int) (clone $base)->where('status', AssetDisposalCommittee::STATUS_COMPLETED)->count(),
                'meetings_scheduled' => (int) (clone $base)->whereNotNull('meeting_scheduled_at')->count(),
                'minutes_recorded' => (int) (clone $base)->whereNotNull('minutes_recorded_at')->count(),
                'reports_generated' => (int) (clone $base)->whereNotNull('report_generated_at')->count(),
                'official_approvals_generated' => (int) (clone $base)->whereNotNull('official_approval_generated_at')->count(),
                'status_counts' => $statusCounts,
            ],
        ];
    }

    public function index(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AssetDisposalCommittee::where('asset_disposal_committees.tenant_id', $tenantId)
            ->with([
                'disposal:id,disposal_number,asset_id,disposal_type,disposal_date,status,current_book_value,disposal_value',
                'disposal.asset:id,asset_code,name_en,status,category_id',
                'disposal.asset.category:id,name_en,code',
                'members',
            ])
            ->withCount('members');

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search, $tenantId) {
                $q->where('asset_disposal_committees.committee_number', 'ilike', "%{$search}%")
                    ->orWhere('asset_disposal_committees.name', 'ilike', "%{$search}%")
                    ->orWhere('asset_disposal_committees.purpose', 'ilike', "%{$search}%")
                    ->orWhereHas('members', fn ($mq) => $mq->where('tenant_id', $tenantId)->where('member_name', 'ilike', "%{$search}%"))
                    ->orWhereHas('disposal', fn ($dq) => $dq->where('tenant_id', $tenantId)->where('disposal_number', 'ilike', "%{$search}%"));
            });
        }
        if (! empty($filters['status'])) {
            $query->where('asset_disposal_committees.status', (string) $filters['status']);
        }
        if (! empty($filters['disposal_id'])) {
            $query->where('asset_disposal_committees.disposal_id', (string) $filters['disposal_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('asset_disposal_committees.meeting_scheduled_at', '>=', (string) $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('asset_disposal_committees.meeting_scheduled_at', '<=', (string) $filters['date_to']);
        }

        return $query->orderByDesc('asset_disposal_committees.created_at')
            ->orderByDesc('asset_disposal_committees.id')
            ->paginate($perPage)
            ->through(fn (AssetDisposalCommittee $committee) => $this->payload($committee, false));
    }

    public function show(string $tenantId, string $id): array
    {
        $committee = $this->findAssetDisposalCommittee($tenantId, $id);
        $committee->load([
            'disposal:id,disposal_number,asset_id,disposal_type,disposal_method,disposal_date,reason,status,current_book_value,disposal_value,gain_loss_type,gain_loss_amount,approval_level,remarks,related_documents',
            'disposal.asset:id,asset_code,name_en,status,category_id,location,department_id,purchase_date,purchase_price,accumulated_depreciation,current_book_value',
            'disposal.asset.category:id,name_en,code',
            'members.user:id,name_en,name_bn,username,email,user_type',
            'minutesRecordedBy:id,name_en,name_bn,username,email',
        ]);

        return $this->payload($committee, true);
    }

    public function create(string $tenantId, array $data, User $actor): array
    {
        $disposal = null;
        if (! empty($data['disposal_id'])) {
            $disposal = $this->findAssetDisposal($tenantId, (string) $data['disposal_id']);
        }
        $name = $this->assetCleanString($data['name'] ?? null);
        if ($name === null) {
            $this->fail('name', 'Committee name is required.');
        }
        $meetingScheduledAt = ! empty($data['meeting_scheduled_at'])
            ? Carbon::parse((string) $data['meeting_scheduled_at'])
            : null;
        $members = is_array($data['members'] ?? null) ? array_slice($data['members'], 0, 50) : [];

        $committee = DB::transaction(function () use ($tenantId, $disposal, $name, $meetingScheduledAt, $members, $data, $actor) {
            $this->lockTenant($tenantId);
            $committee = AssetDisposalCommittee::create([
                'tenant_id' => $tenantId,
                'disposal_id' => $disposal?->id,
                'committee_number' => $this->nextDisposalCommitteeNumber($tenantId),
                'name' => $name,
                'purpose' => $this->assetCleanString($data['purpose'] ?? null),
                'meeting_scheduled_at' => $meetingScheduledAt,
                'meeting_location' => $this->assetCleanString($data['meeting_location'] ?? null),
                'meeting_agenda' => $this->assetCleanString($data['meeting_agenda'] ?? null),
                'status' => AssetDisposalCommittee::STATUS_ACTIVE,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            foreach ($members as $member) {
                if (is_array($member)) {
                    $this->createMemberRecord($tenantId, $committee, $member);
                }
            }
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_committee_created', 'asset_disposal_committee', $committee->id, null, [
                'committee_id' => $committee->id,
                'committee_number' => $committee->committee_number,
                'committee_name' => $committee->name,
                'disposal_id' => $disposal?->id,
                'disposal_number' => $disposal?->disposal_number,
                'members_count' => count($members),
                'meeting_scheduled_at' => $meetingScheduledAt?->toIso8601String(),
            ]);

            return $committee;
        });

        return $this->show($tenantId, $committee->id);
    }

    public function update(string $tenantId, string $id, array $data, User $actor): array
    {
        $committee = $this->findAssetDisposalCommittee($tenantId, $id);
        $old = $committee->only(['name', 'purpose', 'meeting_scheduled_at', 'meeting_location', 'meeting_agenda', 'status']);
        if (array_key_exists('disposal_id', $data) && $data['disposal_id'] !== null && $data['disposal_id'] !== '') {
            $disposal = $this->findAssetDisposal($tenantId, (string) $data['disposal_id']);
            $committee->disposal_id = $disposal->id;
        } elseif (array_key_exists('disposal_id', $data) && $data['disposal_id'] === null) {
            $committee->disposal_id = null;
        }
        foreach (['name', 'purpose', 'meeting_location', 'meeting_agenda'] as $field) {
            if (array_key_exists($field, $data)) {
                $clean = $this->assetCleanString($data[$field]);
                if ($field === 'name' && $clean === null) {
                    $this->fail('name', 'Committee name is required.');
                }
                $committee->{$field} = $clean;
            }
        }
        if (array_key_exists('meeting_scheduled_at', $data)) {
            $committee->meeting_scheduled_at = ! empty($data['meeting_scheduled_at'])
                ? Carbon::parse((string) $data['meeting_scheduled_at'])
                : null;
        }
        if (array_key_exists('meeting_held_at', $data)) {
            $committee->meeting_held_at = ! empty($data['meeting_held_at'])
                ? Carbon::parse((string) $data['meeting_held_at'])
                : null;
        }
        if (array_key_exists('status', $data)) {
            if (! isset(AssetDisposalCommittee::STATUSES[(string) $data['status']])) {
                $this->fail('status', 'Invalid committee status.');
            }
            $committee->status = (string) $data['status'];
        }
        $committee->updated_by = $actor->id;

        DB::transaction(function () use ($tenantId, $committee, $old, $actor) {
            $this->lockTenant($tenantId);
            $committee->save();
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_committee_updated', 'asset_disposal_committee', $committee->id, $old, [
                'committee_number' => $committee->committee_number,
                'name' => $committee->name,
                'status' => $committee->status,
                'meeting_scheduled_at' => $committee->meeting_scheduled_at?->toIso8601String(),
                'meeting_location' => $committee->meeting_location,
            ]);
        });

        return $this->show($tenantId, $committee->id);
    }

    public function addMember(string $tenantId, string $committeeId, array $data, User $actor): array
    {
        $committee = $this->findAssetDisposalCommittee($tenantId, $committeeId);
        if ($committee->status === AssetDisposalCommittee::STATUS_CANCELLED) {
            $this->fail('status', 'Cannot add members to a cancelled committee.');
        }
        $member = DB::transaction(function () use ($tenantId, $committee, $data, $actor) {
            $this->lockTenant($tenantId);
            $member = $this->createMemberRecord($tenantId, $committee, $data);
            if ($member === null) {
                $this->fail('member_name', 'Member name or user is required.');
            }
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_committee_member_added', 'asset_disposal_committee_member', $member->id, null, [
                'committee_id' => $committee->id,
                'committee_number' => $committee->committee_number,
                'member_id' => $member->id,
                'member_name' => $member->member_name,
                'role_in_committee' => $member->role_in_committee,
                'user_id' => $member->user_id,
            ]);

            return $member;
        });

        return [
            'committee_id' => $committee->id,
            'committee_number' => $committee->committee_number,
            'member' => $this->memberPayload($member),
            'members_count' => AssetDisposalCommitteeMember::where('tenant_id', $tenantId)->where('committee_id', $committee->id)->count(),
        ];
    }

    public function updateMember(string $tenantId, string $committeeId, string $memberId, array $data, User $actor): array
    {
        $committee = $this->findAssetDisposalCommittee($tenantId, $committeeId);
        $member = $this->findAssetDisposalCommitteeMember($tenantId, $committee->id, $memberId);
        $old = $member->only(['member_name', 'designation', 'role_in_committee', 'contact', 'email', 'is_voting', 'attendance_status', 'remarks']);
        if (array_key_exists('user_id', $data)) {
            $member->user_id = $this->resolveCommitteeUser($tenantId, $data['user_id']);
        }
        foreach (['member_name', 'designation', 'contact', 'email', 'remarks'] as $field) {
            if (array_key_exists($field, $data)) {
                $member->{$field} = $this->assetCleanString($data[$field]);
            }
        }
        if (array_key_exists('role_in_committee', $data)) {
            $role = (string) $data['role_in_committee'];
            if (! isset(AssetDisposalCommitteeMember::ROLES[$role])) {
                $this->fail('role_in_committee', 'Invalid committee role.');
            }
            $member->role_in_committee = $role;
        }
        if (array_key_exists('attendance_status', $data)) {
            $attendance = (string) $data['attendance_status'];
            if (! isset(AssetDisposalCommitteeMember::ATTENDANCE_STATUSES[$attendance])) {
                $this->fail('attendance_status', 'Invalid attendance status.');
            }
            $member->attendance_status = $attendance;
        }
        if (array_key_exists('is_voting', $data)) {
            $member->is_voting = (bool) $data['is_voting'];
        }
        if ($member->member_name === null || $member->member_name === '') {
            $this->fail('member_name', 'Member name is required.');
        }

        DB::transaction(function () use ($tenantId, $committee, $member, $old, $actor) {
            $this->lockTenant($tenantId);
            $member->save();
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_committee_updated', 'asset_disposal_committee_member', $member->id, $old, [
                'committee_id' => $committee->id,
                'member_id' => $member->id,
                'member_name' => $member->member_name,
                'role_in_committee' => $member->role_in_committee,
                'attendance_status' => $member->attendance_status,
                'is_voting' => (bool) $member->is_voting,
            ]);
        });

        return [
            'committee_id' => $committee->id,
            'committee_number' => $committee->committee_number,
            'member' => $this->memberPayload($member),
        ];
    }

    public function removeMember(string $tenantId, string $committeeId, string $memberId, User $actor): array
    {
        $committee = $this->findAssetDisposalCommittee($tenantId, $committeeId);
        $member = $this->findAssetDisposalCommitteeMember($tenantId, $committee->id, $memberId);
        $snapshot = $this->memberPayload($member);

        DB::transaction(function () use ($tenantId, $committee, $member, $snapshot, $actor) {
            $this->lockTenant($tenantId);
            $member->delete();
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_committee_member_removed', 'asset_disposal_committee_member', $member->id, $snapshot, [
                'committee_id' => $committee->id,
                'committee_number' => $committee->committee_number,
                'removed' => true,
            ]);
        });

        return [
            'committee_id' => $committee->id,
            'committee_number' => $committee->committee_number,
            'removed_member_id' => $memberId,
            'removed_member_name' => $snapshot['member_name'],
            'members_count' => AssetDisposalCommitteeMember::where('tenant_id', $tenantId)->where('committee_id', $committee->id)->count(),
        ];
    }

    public function scheduleMeeting(string $tenantId, string $id, array $data, User $actor): array
    {
        $committee = $this->findAssetDisposalCommittee($tenantId, $id);
        if ($committee->status === AssetDisposalCommittee::STATUS_CANCELLED) {
            $this->fail('status', 'Cannot schedule a meeting for a cancelled committee.');
        }
        $scheduledAt = ! empty($data['meeting_scheduled_at'])
            ? Carbon::parse((string) $data['meeting_scheduled_at'])
            : null;
        if ($scheduledAt === null) {
            $this->fail('meeting_scheduled_at', 'Meeting date and time is required.');
        }
        $old = $committee->only(['meeting_scheduled_at', 'meeting_location', 'meeting_agenda']);
        $committee->meeting_scheduled_at = $scheduledAt;
        if (array_key_exists('meeting_location', $data)) {
            $committee->meeting_location = $this->assetCleanString($data['meeting_location']);
        }
        if (array_key_exists('meeting_agenda', $data)) {
            $committee->meeting_agenda = $this->assetCleanString($data['meeting_agenda']);
        }
        $committee->updated_by = $actor->id;

        DB::transaction(function () use ($tenantId, $committee, $old, $actor) {
            $this->lockTenant($tenantId);
            $committee->save();
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_committee_meeting_scheduled', 'asset_disposal_committee', $committee->id, $old, [
                'committee_id' => $committee->id,
                'committee_number' => $committee->committee_number,
                'committee_name' => $committee->name,
                'meeting_scheduled_at' => $committee->meeting_scheduled_at?->toIso8601String(),
                'meeting_location' => $committee->meeting_location,
                'meeting_agenda' => $committee->meeting_agenda,
            ]);
        });

        return $this->show($tenantId, $committee->id);
    }

    public function recordMinutes(string $tenantId, string $id, array $data, User $actor): array
    {
        $committee = $this->findAssetDisposalCommittee($tenantId, $id);
        if ($committee->status === AssetDisposalCommittee::STATUS_CANCELLED) {
            $this->fail('status', 'Cannot record minutes for a cancelled committee.');
        }
        $minutes = $this->assetCleanString($data['minutes'] ?? null);
        if ($minutes === null) {
            $this->fail('minutes', 'Committee minutes are required.');
        }
        $heldAt = ! empty($data['meeting_held_at'])
            ? Carbon::parse((string) $data['meeting_held_at'])
            : ($committee->meeting_held_at ?? now());
        $old = $committee->only(['minutes', 'meeting_held_at', 'minutes_recorded_at', 'minutes_recorded_by']);
        $committee->minutes = $minutes;
        $committee->meeting_held_at = $heldAt;
        $committee->minutes_recorded_at = now();
        $committee->minutes_recorded_by = $actor->id;
        if (array_key_exists('meeting_attendance', $data) && is_array($data['meeting_attendance'])) {
            foreach ($data['meeting_attendance'] as $attendance) {
                if (! is_array($attendance) || empty($attendance['member_id'])) {
                    continue;
                }
                $member = AssetDisposalCommitteeMember::where('tenant_id', $tenantId)
                    ->where('committee_id', $committee->id)
                    ->find($attendance['member_id']);
                $status = (string) ($attendance['attendance_status'] ?? AssetDisposalCommitteeMember::ATTENDANCE_INVITED);
                if ($member && isset(AssetDisposalCommitteeMember::ATTENDANCE_STATUSES[$status])) {
                    $member->update(['attendance_status' => $status, 'remarks' => $this->assetCleanString($attendance['remarks'] ?? null) ?? $member->remarks]);
                }
            }
        }
        $committee->updated_by = $actor->id;

        DB::transaction(function () use ($tenantId, $committee, $old, $actor) {
            $this->lockTenant($tenantId);
            $committee->save();
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_committee_minutes_recorded', 'asset_disposal_committee', $committee->id, $old, [
                'committee_id' => $committee->id,
                'committee_number' => $committee->committee_number,
                'meeting_held_at' => $committee->meeting_held_at?->toIso8601String(),
                'minutes_recorded_at' => $committee->minutes_recorded_at?->toIso8601String(),
                'minutes_recorded_by' => $actor->id,
            ]);
        });

        return $this->show($tenantId, $committee->id);
    }

    public function generateReport(string $tenantId, string $id, User $actor): array
    {
        $committee = $this->findAssetDisposalCommittee($tenantId, $id);
        $committee->load([
            'disposal.asset.category:id,name_en,code',
            'disposal.asset:id,asset_code,name_en,status,category_id,location,purchase_date,purchase_price,accumulated_depreciation,current_book_value',
            'members',
        ]);
        $disposal = $committee->disposal;
        $asset = $disposal?->asset;
        $memberRows = $committee->members->map(fn (AssetDisposalCommitteeMember $m) => [
            'member_name' => $m->member_name,
            'designation' => $m->designation ?? '',
            'role_in_committee' => AssetDisposalCommitteeMember::ROLES[$m->role_in_committee] ?? $m->role_in_committee,
            'attendance_status' => AssetDisposalCommitteeMember::ATTENDANCE_STATUSES[$m->attendance_status] ?? $m->attendance_status,
            'is_voting' => $m->is_voting ? 'Yes' : 'No',
        ])->values()->all();
        $meta = [
            'Committee Number' => $committee->committee_number,
            'Committee Name' => $committee->name,
            'Purpose' => $committee->purpose,
            'Disposal Number' => $disposal?->disposal_number,
            'Asset' => $asset ? ($asset->asset_code.' - '.$asset->name_en) : null,
            'Disposal Type' => $disposal ? (AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type) : null,
            'Disposal Method' => $disposal ? (AssetDisposal::METHODS[$disposal->disposal_method] ?? $disposal->disposal_method) : null,
            'Disposal Date' => $disposal?->disposal_date?->toDateString(),
            'Original Cost' => $disposal ? number_format((float) $disposal->original_cost, 2) : null,
            'Accumulated Depreciation' => $disposal ? number_format((float) $disposal->accumulated_depreciation, 2) : null,
            'Current Book Value' => $disposal ? number_format((float) $disposal->current_book_value, 2) : null,
            'Estimated Value' => $disposal && $disposal->estimated_value !== null ? number_format((float) $disposal->estimated_value, 2) : null,
            'Disposal Value' => $disposal ? number_format((float) $disposal->disposal_value, 2) : null,
            'Gain / Loss' => $disposal ? ((AssetDisposal::GAIN_LOSS_GAIN === $disposal->gain_loss_type ? 'Gain ' : (AssetDisposal::GAIN_LOSS_LOSS === $disposal->gain_loss_type ? 'Loss ' : '')).number_format((float) $disposal->gain_loss_amount, 2)) : null,
            'Meeting Held At' => $committee->meeting_held_at?->toDateTimeString(),
            'Meeting Location' => $committee->meeting_location,
        ];
        $notes = array_values(array_filter([
            $committee->meeting_agenda ? 'Agenda: '.$committee->meeting_agenda : null,
            $committee->minutes ? 'Minutes: '.$committee->minutes : null,
            'Committee recommendation is based on the recorded minutes and disposal request information.',
        ]));
        $printHtml = $this->assetPrintHtml(
            'Asset Disposal Committee Report',
            $this->schoolCodeForTenant($tenantId),
            $meta,
            ['Member Name', 'Designation', 'Role', 'Attendance', 'Voting'],
            $memberRows,
            $notes
        );
        $reportSummary = [
            'committee_number' => $committee->committee_number,
            'committee_name' => $committee->name,
            'purpose' => $committee->purpose,
            'disposal_id' => $disposal?->id,
            'disposal_number' => $disposal?->disposal_number,
            'asset_id' => $asset?->id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'disposal_type' => $disposal?->disposal_type,
            'current_book_value' => $disposal ? (float) $disposal->current_book_value : null,
            'estimated_value' => $disposal && $disposal->estimated_value !== null ? (float) $disposal->estimated_value : null,
            'disposal_value' => $disposal ? (float) $disposal->disposal_value : null,
            'gain_loss_type' => $disposal?->gain_loss_type,
            'gain_loss_amount' => $disposal ? (float) $disposal->gain_loss_amount : null,
            'meeting_held_at' => $committee->meeting_held_at?->toIso8601String(),
            'minutes' => $committee->minutes,
            'members' => $memberRows,
            'member_count' => count($memberRows),
            'voting_members' => $committee->members->where('is_voting', true)->count(),
            'generated_at' => now()->toIso8601String(),
        ];
        $old = $committee->only(['committee_report', 'report_generated_at']);
        $committee->committee_report = json_encode($reportSummary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $committee->report_generated_at = now();
        $committee->updated_by = $actor->id;

        DB::transaction(function () use ($tenantId, $committee, $old, $actor) {
            $this->lockTenant($tenantId);
            $committee->save();
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_committee_report_generated', 'asset_disposal_committee', $committee->id, $old, [
                'committee_id' => $committee->id,
                'committee_number' => $committee->committee_number,
                'report_generated_at' => $committee->report_generated_at?->toIso8601String(),
            ]);
        });

        return [
            'committee_id' => $committee->id,
            'committee_number' => $committee->committee_number,
            'committee_name' => $committee->name,
            'report' => $reportSummary,
            'report_generated_at' => $committee->report_generated_at?->toIso8601String(),
            'print_html' => $printHtml,
        ];
    }

    public function generateOfficialApproval(string $tenantId, string $id, array $data, User $actor): array
    {
        $committee = $this->findAssetDisposalCommittee($tenantId, $id);
        if ($committee->report_generated_at === null) {
            $this->fail('report', 'Generate the committee report before generating the official approval document.');
        }
        $committee->load(['disposal.asset', 'members']);
        $approvalNumber = $this->assetCleanString($data['official_approval_number'] ?? null)
            ?? 'OA-'.now()->year.'-'.str_pad((string) AssetDisposalCommittee::where('tenant_id', $tenantId)->whereNotNull('official_approval_number')->count() + 1, 4, '0', STR_PAD_LEFT);
        $decision = $this->assetCleanString($data['decision'] ?? null);
        if ($decision !== null && ! in_array($decision, ['approve', 'reject', 'defer', 'alternative'], true)) {
            $this->fail('decision', 'Decision must be approve, reject, defer or alternative.');
        }
        $remarks = $this->assetCleanString($data['remarks'] ?? null);
        $documentPath = $this->assetCleanString($data['official_approval_document_path'] ?? null);
        $disposal = $committee->disposal;
        $asset = $disposal?->asset;
        $meta = [
            'Official Approval Number' => $approvalNumber,
            'Committee Number' => $committee->committee_number,
            'Committee Name' => $committee->name,
            'Disposal Number' => $disposal?->disposal_number,
            'Asset' => $asset ? ($asset->asset_code.' - '.$asset->name_en) : null,
            'Committee Decision' => $decision ? (['approve' => 'Approved', 'reject' => 'Rejected', 'defer' => 'Deferred', 'alternative' => 'Alternative Recommended'][$decision] ?? $decision) : null,
            'Disposal Value' => $disposal ? number_format((float) $disposal->disposal_value, 2) : null,
            'Current Book Value' => $disposal ? number_format((float) $disposal->current_book_value, 2) : null,
            'Meeting Held At' => $committee->meeting_held_at?->toDateTimeString(),
            'Approved Date' => now()->toDateString(),
        ];
        $notes = array_values(array_filter([
            $remarks ? 'Remarks: '.$remarks : null,
            $committee->minutes ? 'Minutes: '.$committee->minutes : null,
            'This document confirms the decision of the Asset Disposal Committee.',
        ]));
        $printHtml = $this->assetPrintHtml(
            'Official Asset Disposal Approval',
            $this->schoolCodeForTenant($tenantId),
            $meta,
            ['Member Name', 'Role', 'Attendance', 'Voting'],
            $committee->members->map(fn (AssetDisposalCommitteeMember $m) => [
                $m->member_name,
                AssetDisposalCommitteeMember::ROLES[$m->role_in_committee] ?? $m->role_in_committee,
                AssetDisposalCommitteeMember::ATTENDANCE_STATUSES[$m->attendance_status] ?? $m->attendance_status,
                $m->is_voting ? 'Yes' : 'No',
            ])->values()->all(),
            $notes
        );
        $old = $committee->only(['official_approval_number', 'official_approval_document_path', 'official_approval_generated_at', 'status']);
        $committee->official_approval_number = $approvalNumber;
        $committee->official_approval_document_path = $documentPath;
        $committee->official_approval_generated_at = now();
        if ($decision !== null) {
            $committee->status = AssetDisposalCommittee::STATUS_COMPLETED;
        }
        $committee->updated_by = $actor->id;

        DB::transaction(function () use ($tenantId, $committee, $old, $decision, $remarks, $actor) {
            $this->lockTenant($tenantId);
            $committee->save();
            $this->assetLogAudit($tenantId, $actor, 'asset_disposal_official_approval_generated', 'asset_disposal_committee', $committee->id, $old, [
                'committee_id' => $committee->id,
                'committee_number' => $committee->committee_number,
                'official_approval_number' => $committee->official_approval_number,
                'official_approval_document_path' => $committee->official_approval_document_path,
                'official_approval_generated_at' => $committee->official_approval_generated_at?->toIso8601String(),
                'decision' => $decision,
                'remarks' => $remarks,
            ]);
        });

        return [
            'committee_id' => $committee->id,
            'committee_number' => $committee->committee_number,
            'committee_name' => $committee->name,
            'official_approval_number' => $committee->official_approval_number,
            'official_approval_document_path' => $committee->official_approval_document_path,
            'official_approval_generated_at' => $committee->official_approval_generated_at?->toIso8601String(),
            'decision' => $decision,
            'status' => $committee->status,
            'status_label' => AssetDisposalCommittee::STATUSES[$committee->status] ?? $committee->status,
            'remarks' => $remarks,
            'disposal' => $disposal ? [
                'id' => $disposal->id,
                'disposal_number' => $disposal->disposal_number,
                'asset_id' => $disposal->asset_id,
                'asset_code' => $asset?->asset_code,
                'asset_name' => $asset?->name_en,
                'disposal_type' => $disposal->disposal_type,
                'disposal_type_label' => AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type,
                'current_book_value' => (float) $disposal->current_book_value,
                'disposal_value' => (float) $disposal->disposal_value,
            ] : null,
            'print_html' => $printHtml,
        ];
    }

    protected function createMemberRecord(string $tenantId, AssetDisposalCommittee $committee, array $data): ?AssetDisposalCommitteeMember
    {
        $userId = $this->resolveCommitteeUser($tenantId, $data['user_id'] ?? null);
        $user = $userId ? User::where('tenant_id', $tenantId)->find($userId) : null;
        $memberName = $this->assetCleanString($data['member_name'] ?? null);
        if ($memberName === null && $user) {
            $memberName = $this->assetUserName($user);
        }
        if ($memberName === null) {
            return null;
        }
        $role = (string) ($data['role_in_committee'] ?? AssetDisposalCommitteeMember::ROLE_MEMBER);
        if (! isset(AssetDisposalCommitteeMember::ROLES[$role])) {
            $this->fail('role_in_committee', 'Invalid committee role.');
        }
        $attendance = (string) ($data['attendance_status'] ?? AssetDisposalCommitteeMember::ATTENDANCE_INVITED);
        if (! isset(AssetDisposalCommitteeMember::ATTENDANCE_STATUSES[$attendance])) {
            $attendance = AssetDisposalCommitteeMember::ATTENDANCE_INVITED;
        }

        return AssetDisposalCommitteeMember::create([
            'tenant_id' => $tenantId,
            'committee_id' => $committee->id,
            'user_id' => $userId,
            'member_name' => $memberName,
            'designation' => $this->assetCleanString($data['designation'] ?? null),
            'role_in_committee' => $role,
            'contact' => $this->assetCleanString($data['contact'] ?? null),
            'email' => $this->assetCleanString($data['email'] ?? null),
            'is_voting' => array_key_exists('is_voting', $data) ? (bool) $data['is_voting'] : true,
            'attendance_status' => $attendance,
            'remarks' => $this->assetCleanString($data['remarks'] ?? null),
        ]);
    }

    protected function resolveCommitteeUser(string $tenantId, mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        $id = (string) $id;
        if (! Str::isUuid($id) || ! User::where('tenant_id', $tenantId)->whereKey($id)->exists()) {
            $this->fail('user_id', 'Selected committee member user not found.');
        }

        return $id;
    }

    protected function payload(AssetDisposalCommittee $committee, bool $detail = false): array
    {
        $disposal = $committee->relationLoaded('disposal') ? $committee->disposal : null;
        $asset = $disposal && $disposal->relationLoaded('asset') ? $disposal->asset : null;
        $category = $asset && $asset->relationLoaded('category') ? $asset->category : null;
        $report = null;
        if ($committee->committee_report) {
            $decoded = json_decode((string) $committee->committee_report, true);
            $report = is_array($decoded) ? $decoded : ['text' => $committee->committee_report];
        }
        $members = $committee->relationLoaded('members')
            ? $committee->members->map(fn (AssetDisposalCommitteeMember $m) => $this->memberPayload($m))->values()->all()
            : [];

        $payload = [
            'id' => $committee->id,
            'committee_number' => $committee->committee_number,
            'name' => $committee->name,
            'purpose' => $committee->purpose,
            'disposal_id' => $committee->disposal_id,
            'disposal_number' => $disposal?->disposal_number,
            'asset_id' => $disposal?->asset_id,
            'asset_code' => $asset?->asset_code,
            'asset_name' => $asset?->name_en,
            'category_name' => $category?->name_en,
            'disposal_type' => $disposal?->disposal_type,
            'disposal_type_label' => $disposal ? (AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type) : null,
            'current_book_value' => $disposal ? (float) $disposal->current_book_value : null,
            'disposal_value' => $disposal ? (float) $disposal->disposal_value : null,
            'meeting_scheduled_at' => $committee->meeting_scheduled_at?->toIso8601String(),
            'meeting_held_at' => $committee->meeting_held_at?->toIso8601String(),
            'meeting_location' => $committee->meeting_location,
            'meeting_agenda' => $committee->meeting_agenda,
            'minutes' => $committee->minutes,
            'minutes_recorded_at' => $committee->minutes_recorded_at?->toIso8601String(),
            'minutes_recorded_by' => $committee->minutes_recorded_by,
            'minutes_recorded_by_name' => $committee->relationLoaded('minutesRecordedBy') && $committee->minutesRecordedBy
                ? $this->assetUserName($committee->minutesRecordedBy)
                : null,
            'has_report' => $committee->report_generated_at !== null,
            'report_generated_at' => $committee->report_generated_at?->toIso8601String(),
            'report' => $report,
            'official_approval_number' => $committee->official_approval_number,
            'official_approval_document_path' => $committee->official_approval_document_path,
            'official_approval_generated_at' => $committee->official_approval_generated_at?->toIso8601String(),
            'status' => $committee->status,
            'status_label' => AssetDisposalCommittee::STATUSES[$committee->status] ?? $committee->status,
            'members_count' => $detail ? count($members) : (int) ($committee->members_count ?? ($committee->relationLoaded('members') ? $committee->members->count() : 0)),
            'members' => $detail ? $members : [],
            'created_at' => $committee->created_at?->toIso8601String(),
            'updated_at' => $committee->updated_at?->toIso8601String(),
        ];

        if ($detail) {
            $payload['disposal'] = $disposal ? [
                'id' => $disposal->id,
                'disposal_number' => $disposal->disposal_number,
                'disposal_type' => $disposal->disposal_type,
                'disposal_type_label' => AssetDisposal::TYPES[$disposal->disposal_type] ?? $disposal->disposal_type,
                'disposal_method' => $disposal->disposal_method,
                'disposal_method_label' => AssetDisposal::METHODS[$disposal->disposal_method] ?? $disposal->disposal_method,
                'disposal_date' => $disposal->disposal_date?->toDateString(),
                'reason' => $disposal->reason,
                'reason_label' => AssetDisposal::REASONS[$disposal->reason] ?? $disposal->reason,
                'status' => $disposal->status,
                'status_label' => AssetDisposal::STATUSES[$disposal->status] ?? $disposal->status,
                'approval_level' => $disposal->approval_level,
                'approval_level_label' => $disposal->approval_level ? (AssetDisposal::APPROVAL_LEVELS[$disposal->approval_level] ?? $disposal->approval_level) : null,
                'current_book_value' => (float) $disposal->current_book_value,
                'disposal_value' => (float) $disposal->disposal_value,
                'gain_loss_type' => $disposal->gain_loss_type,
                'gain_loss_amount' => (float) $disposal->gain_loss_amount,
                'remarks' => $disposal->remarks,
                'asset' => $asset ? [
                    'id' => $asset->id,
                    'asset_code' => $asset->asset_code,
                    'name_en' => $asset->name_en,
                    'status' => $asset->status,
                    'category_name' => $category?->name_en,
                    'location' => $asset->location,
                    'purchase_date' => $asset->purchase_date?->toDateString(),
                    'purchase_price' => (float) $asset->purchase_price,
                    'accumulated_depreciation' => (float) $asset->accumulated_depreciation,
                    'current_book_value' => (float) $asset->current_book_value,
                ] : null,
            ] : null;
        }

        return $payload;
    }

    protected function memberPayload(AssetDisposalCommitteeMember $member): array
    {
        $user = $member->relationLoaded('user') ? $member->user : null;

        return [
            'id' => $member->id,
            'committee_id' => $member->committee_id,
            'user_id' => $member->user_id,
            'member_name' => $member->member_name,
            'designation' => $member->designation,
            'role_in_committee' => $member->role_in_committee,
            'role_in_committee_label' => AssetDisposalCommitteeMember::ROLES[$member->role_in_committee] ?? $member->role_in_committee,
            'contact' => $member->contact,
            'email' => $member->email,
            'is_voting' => (bool) $member->is_voting,
            'attendance_status' => $member->attendance_status,
            'attendance_status_label' => AssetDisposalCommitteeMember::ATTENDANCE_STATUSES[$member->attendance_status] ?? $member->attendance_status,
            'remarks' => $member->remarks,
            'user_name' => $user ? $this->assetUserName($user) : null,
        ];
    }
}
