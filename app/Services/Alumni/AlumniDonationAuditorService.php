<?php

namespace App\Services\Alumni;

use App\Models\AccountingAuditorAccess;
use App\Models\AlumniDonationAuditLog;
use App\Models\User;
use App\Services\Accounting\AccountingAuditorService;
use App\Services\Alumni\Concerns\AlumniHelpers;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class AlumniDonationAuditorService
{
    use AlumniHelpers;

    public const PERMISSIONS = [
        'donation_campaigns.view',
        'donations.view',
        'donation_receipts.view',
        'fund_reports.view',
        'donation_audit_trail.view',
    ];

    public function __construct(
        protected AccountingAuditorService $auditors,
        protected AlumniDonationCampaignService $campaigns,
        protected AlumniDonationService $donations,
        protected AlumniDonationFundService $funds
    ) {
    }

    public function meta(): array
    {
        return [
            'auditor_access_statuses' => [
                ['value' => AccountingAuditorAccess::STATUS_ACTIVE, 'label' => 'Active'],
                ['value' => AccountingAuditorAccess::STATUS_REVOKED, 'label' => 'Revoked'],
                ['value' => AccountingAuditorAccess::STATUS_EXPIRED, 'label' => 'Expired'],
            ],
            'permissions' => self::PERMISSIONS,
            'read_only' => true,
            'default_access_days' => 30,
            'note' => 'External auditors receive read-only access to donation campaigns, donations, receipts, transparency reports and the donation audit trail for the selected access period. Credentials are shown once on creation.',
        ];
    }

    // ===== Admin: external auditor access management =====

    public function accesses(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $filters['per_page'] = $perPage;
        $paginator = $this->auditors->listAccesses($tenantId, $filters);

        return $paginator->through(fn (AccountingAuditorAccess $access) => $this->accessPayload($access, false));
    }

    public function accessShow(string $tenantId, string $id): array
    {
        return $this->accessPayload($this->findAccess($tenantId, $id), true);
    }

    public function grantAccess(string $tenantId, array $data, User $actor): array
    {
        $result = $this->auditors->createAccess($tenantId, $data, $actor->id);
        $access = $result['access'];

        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_auditor_access_granted',
            'accounting_auditor_access',
            $access->id,
            null,
            [
                'access_code' => $access->access_code,
                'auditor_name' => $access->auditor_name,
                'organization' => $access->organization,
                'email' => $access->email,
                'phone' => $access->phone,
                'access_start' => $access->access_start?->toDateString(),
                'access_end' => $access->access_end?->toDateString(),
                'status' => $access->status,
                'read_only' => (bool) $access->read_only,
                'scope' => 'alumni_donations',
                'permissions' => self::PERMISSIONS,
            ],
            null,
            null,
            ['auditor_access_id' => $access->id, 'user_id' => $access->user_id]
        );

        return [
            'access' => $this->accessPayload($access, true),
            'credentials' => $result['credentials'],
        ];
    }

    public function revokeAccess(string $tenantId, string $id, array $data, User $actor): array
    {
        $access = $this->findAccess($tenantId, $id);
        $reason = trim((string) ($data['reason'] ?? $data['revoke_reason'] ?? ''));
        $old = [
            'status' => $access->status,
            'access_end' => $access->access_end?->toDateString(),
        ];
        $revoked = $this->auditors->revokeAccess($access, $actor->id, $reason !== '' ? $reason : null);

        $this->donationAuditLog(
            $tenantId,
            $actor,
            'alumni_donation_auditor_access_revoked',
            'accounting_auditor_access',
            $revoked->id,
            $old,
            [
                'status' => $revoked->status,
                'revoked_at' => $revoked->revoked_at?->toIso8601String(),
                'revoked_by' => $revoked->revoked_by,
                'revoke_reason' => $revoked->revoke_reason,
            ],
            null,
            null,
            ['auditor_access_id' => $revoked->id, 'access_code' => $revoked->access_code]
        );

        return $this->accessPayload($revoked, true);
    }

    public function accessPayload(AccountingAuditorAccess $access, bool $detailed = true): array
    {
        $statusLabels = [
            AccountingAuditorAccess::STATUS_ACTIVE => 'Active',
            AccountingAuditorAccess::STATUS_REVOKED => 'Revoked',
            AccountingAuditorAccess::STATUS_EXPIRED => 'Expired',
        ];
        $payload = [
            'id' => $access->id,
            'tenant_id' => $access->tenant_id,
            'access_code' => $access->access_code,
            'auditor_name' => $access->auditor_name,
            'organization' => $access->organization,
            'email' => $access->email,
            'phone' => $access->phone,
            'user_id' => $access->user_id,
            'access_start' => $access->access_start?->toDateString(),
            'access_end' => $access->access_end?->toDateString(),
            'status' => $access->status,
            'status_label' => $statusLabels[$access->status] ?? $access->status,
            'read_only' => (bool) $access->read_only,
            'last_access_at' => $access->last_access_at?->toIso8601String(),
            'revoked_at' => $access->revoked_at?->toIso8601String(),
            'revoked_by' => $access->revoked_by,
            'revoke_reason' => $access->revoke_reason,
            'created_by' => $access->created_by,
            'created_at' => $access->created_at?->toIso8601String(),
            'updated_at' => $access->updated_at?->toIso8601String(),
            'scope' => 'alumni_donations',
            'permissions' => self::PERMISSIONS,
        ];
        if ($detailed) {
            $payload['notes'] = $access->notes;
            $payload['auditor_user'] = $access->user ? [
                'id' => $access->user->id,
                'name_en' => $access->user->name_en,
                'phone' => $access->user->phone,
                'email' => $access->user->email,
                'status' => $access->user->status,
                'user_status' => $access->user->user_status,
                'last_login_at' => $access->user->last_login_at?->toIso8601String(),
            ] : null;
        }

        return $payload;
    }

    // ===== Admin: donation audit trail =====

    public function auditTrail(string $tenantId, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = AlumniDonationAuditLog::where('tenant_id', $tenantId)
            ->with([
                'campaign:id,title,status,slug',
                'donation:id,donation_number,donor_name,amount,status,campaign_id',
            ]);

        if (! empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }
        if (! empty($filters['entity_type'])) {
            $query->where('entity_type', $filters['entity_type']);
        }
        if (! empty($filters['actor_type'])) {
            $query->where('actor_type', $filters['actor_type']);
        }
        if (! empty($filters['campaign_id'])) {
            $query->where('campaign_id', $filters['campaign_id']);
        }
        if (! empty($filters['donation_id'])) {
            $query->where('donation_id', $filters['donation_id']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', Carbon::parse($filters['date_from'])->toDateString());
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', Carbon::parse($filters['date_to'])->toDateString());
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('action', 'ilike', '%'.$search.'%')
                    ->orWhere('entity_type', 'ilike', '%'.$search.'%')
                    ->orWhere('ip_address', 'ilike', '%'.$search.'%')
                    ->orWhere('user_agent', 'ilike', '%'.$search.'%')
                    ->orWhereHas('donation', function ($d) use ($search) {
                        $d->where('donation_number', 'ilike', '%'.$search.'%')
                            ->orWhere('donor_name', 'ilike', '%'.$search.'%');
                    })
                    ->orWhereHas('campaign', function ($c) use ($search) {
                        $c->where('title', 'ilike', '%'.$search.'%');
                    });
            });
        }

        return $query->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(fn (AlumniDonationAuditLog $log) => $this->auditLogPayload($log));
    }

    public function auditLogPayload(AlumniDonationAuditLog $log): array
    {
        $log->loadMissing(['campaign:id,title,status,slug', 'donation:id,donation_number,donor_name,amount,status,campaign_id']);

        return [
            'id' => $log->id,
            'tenant_id' => $log->tenant_id,
            'campaign_id' => $log->campaign_id,
            'campaign_title' => $log->campaign?->title,
            'donation_id' => $log->donation_id,
            'donation_number' => $log->donation?->donation_number,
            'donor_name' => $log->donation?->donor_name,
            'actor_id' => $log->actor_id,
            'actor_type' => $log->actor_type,
            'action' => $log->action,
            'action_label' => self::ACTION_LABELS[$log->action] ?? $log->action,
            'entity_type' => $log->entity_type,
            'entity_id' => $log->entity_id,
            'old_values' => $log->old_values,
            'new_values' => $log->new_values,
            'metadata' => $log->metadata,
            'ip_address' => $log->ip_address,
            'user_agent' => $log->user_agent,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }

    // ===== Auditor portal: read-only donation oversight =====

    public function requireActiveAccess(User $user): AccountingAuditorAccess
    {
        return $this->auditors->requireActiveAccess($user);
    }

    public function accessInfo(User $user, Request $request): array
    {
        $access = $this->auditors->requireActiveAccess($user);
        $this->recordAuditorView($access, $request, 'view_donation_access_profile', 'accounting_auditor_access', $access->id);

        return [
            'access' => $this->accessPayload($access, true),
            'permissions' => self::PERMISSIONS,
            'read_only' => true,
            'note' => 'You have read-only access to alumni donation records for the access period. Every view is logged in the audit trail.',
        ];
    }

    public function auditorCampaigns(User $user, Request $request, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $access = $this->auditors->requireActiveAccess($user);
        $page = $this->campaigns->index($access->tenant_id, $filters, $perPage);
        $this->recordAuditorView($access, $request, 'view_donation_campaigns', 'alumni_donation_campaign', null, [
            'filters' => array_filter($filters, fn ($value) => $value !== null && $value !== ''),
            'page' => $page->currentPage(),
        ]);

        return $page;
    }

    public function auditorCampaignShow(User $user, Request $request, string $id): array
    {
        $access = $this->auditors->requireActiveAccess($user);
        $campaign = $this->campaigns->findCampaign($access->tenant_id, $id);
        $campaign->load([
            'accountingFund',
            'updates' => fn ($q) => $q->orderByDesc('created_at')->limit(50),
            'milestones' => fn ($q) => $q->orderBy('milestone_percent'),
        ]);
        $payload = $this->campaigns->campaignPayload($campaign, true, true);
        $this->recordAuditorView($access, $request, 'view_donation_campaign', 'alumni_donation_campaign', $campaign->id, [
            'campaign_id' => $campaign->id,
        ]);

        return $payload;
    }

    public function auditorDonations(User $user, Request $request, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $access = $this->auditors->requireActiveAccess($user);
        $page = $this->donations->index($access->tenant_id, $filters, $perPage);
        $this->recordAuditorView($access, $request, 'view_donation_list', 'alumni_donation', null, [
            'filters' => array_filter($filters, fn ($value) => $value !== null && $value !== ''),
            'page' => $page->currentPage(),
        ]);

        return $page;
    }

    public function auditorDonationShow(User $user, Request $request, string $id): array
    {
        $access = $this->auditors->requireActiveAccess($user);
        $payload = $this->donations->show($access->tenant_id, $id);
        $this->recordAuditorView($access, $request, 'view_donation', 'alumni_donation', $id, [
            'donation_id' => $id,
            'campaign_id' => $payload['campaign_id'] ?? null,
        ]);

        return $payload;
    }

    public function auditorReceipts(User $user, Request $request, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $access = $this->auditors->requireActiveAccess($user);
        $page = $this->donations->receiptsIndex($access->tenant_id, $filters, $perPage);
        $this->recordAuditorView($access, $request, 'view_donation_receipts', 'alumni_donation_receipt', null, [
            'filters' => array_filter($filters, fn ($value) => $value !== null && $value !== ''),
            'page' => $page->currentPage(),
        ]);

        return $page;
    }

    public function auditorReceiptShow(User $user, Request $request, string $id): array
    {
        $access = $this->auditors->requireActiveAccess($user);
        $payload = $this->donations->receiptShow($access->tenant_id, $id);
        $this->recordAuditorView($access, $request, 'view_donation_receipt', 'alumni_donation_receipt', $id, [
            'receipt_id' => $id,
            'campaign_id' => $payload['campaign_id'] ?? null,
            'donation_id' => $payload['donation_id'] ?? null,
        ]);

        return $payload;
    }

    public function auditorFundReports(User $user, Request $request, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $access = $this->auditors->requireActiveAccess($user);
        $page = $this->funds->reportsIndex($access->tenant_id, $filters, $perPage, false);
        $this->recordAuditorView($access, $request, 'view_donation_fund_reports', 'alumni_donation_fund_report', null, [
            'filters' => array_filter($filters, fn ($value) => $value !== null && $value !== ''),
            'page' => $page->currentPage(),
        ]);

        return $page;
    }

    public function auditorFundReportShow(User $user, Request $request, string $id): array
    {
        $access = $this->auditors->requireActiveAccess($user);
        $payload = $this->funds->reportShow($access->tenant_id, $id, false);
        $this->recordAuditorView($access, $request, 'view_donation_fund_report', 'alumni_donation_fund_report', $id, [
            'fund_report_id' => $id,
            'campaign_id' => $payload['campaign_id'] ?? null,
        ]);

        return $payload;
    }

    public function auditorAuditTrail(User $user, Request $request, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $access = $this->auditors->requireActiveAccess($user);
        $page = $this->auditTrail($access->tenant_id, $filters, $perPage);
        $this->recordAuditorView($access, $request, 'view_donation_audit_trail', 'alumni_donation_audit_log', null, [
            'filters' => array_filter($filters, fn ($value) => $value !== null && $value !== ''),
            'page' => $page->currentPage(),
        ]);

        return $page;
    }

    protected function recordAuditorView(
        AccountingAuditorAccess $access,
        Request $request,
        string $accountingAction,
        ?string $entityType,
        ?string $entityId,
        array $metadata = []
    ): void {
        try {
            $this->auditors->logActivity($access, $request, $accountingAction, $entityType, $entityId, $metadata);
        } catch (\Throwable) {
            // Activity logging failures must never block a read-only view.
        }
        $actor = $request->user() instanceof User ? $request->user() : null;
        $this->donationAuditLog(
            $access->tenant_id,
            $actor,
            'alumni_donation_auditor_viewed',
            $entityType,
            $entityId,
            null,
            ['accounting_auditor_action' => $accountingAction],
            isset($metadata['campaign_id']) ? (string) $metadata['campaign_id'] : null,
            isset($metadata['donation_id']) ? (string) $metadata['donation_id'] : null,
            $metadata + [
                'auditor_access_id' => $access->id,
                'access_code' => $access->access_code,
            ]
        );
    }

    protected function findAccess(string $tenantId, string $id): AccountingAuditorAccess
    {
        if (! Str::isUuid($id)) {
            abort(404);
        }
        $access = AccountingAuditorAccess::where('tenant_id', $tenantId)->find($id);
        if (! $access) {
            abort(404);
        }

        return $access;
    }
}
