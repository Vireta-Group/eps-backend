<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateIssueApproval extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'pending' => 'Pending',
        'approved' => 'Approved',
        'rejected' => 'Rejected',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'step_order',
        'approver_roles',
        'approver_role',
        'status',
        'decided_by',
        'decided_by_name',
        'decision_reason',
        'decided_at',
        'notified_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'step_order' => 'integer',
            'approver_roles' => 'array',
            'decided_at' => 'datetime',
            'notified_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function issuance(): BelongsTo
    {
        return $this->belongsTo(CertificateIssuance::class, 'certificate_issuance_id');
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
