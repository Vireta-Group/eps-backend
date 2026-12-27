<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateDistribution extends Model
{
    use HasFactory, HasUuids;

    public const TYPES = [
        'zip_download' => 'ZIP Download (Print-Ready HTML Files)',
        'single_pdf' => 'Single PDF (Combined Print HTML)',
        'email' => 'Email Distribution',
        'app_notification' => 'App Notification',
    ];

    public const STATUSES = [
        'pending' => 'Pending',
        'completed' => 'Completed',
        'partial' => 'Partially Completed',
        'failed' => 'Failed',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'batch_id',
        'distribution_type',
        'recipient_type',
        'recipient_id',
        'recipient_name',
        'recipient_email',
        'recipient_phone',
        'recipient_user_id',
        'status',
        'total_count',
        'delivered_count',
        'failed_count',
        'payload',
        'error_message',
        'distributed_by',
        'distributed_at',
    ];

    protected function casts(): array
    {
        return [
            'total_count' => 'integer',
            'delivered_count' => 'integer',
            'failed_count' => 'integer',
            'payload' => 'array',
            'distributed_at' => 'datetime',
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

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CertificateIssueBatch::class, 'batch_id');
    }

    public function distributor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'distributed_by');
    }

    public function recipientUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }
}
