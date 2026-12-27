<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateIssueBatchItem extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'pending' => 'Pending',
        'processing' => 'Processing',
        'issued' => 'Issued',
        'pending_approval' => 'Pending Approval',
        'scheduled' => 'Scheduled',
        'failed' => 'Failed',
        'skipped' => 'Skipped',
    ];

    protected $fillable = [
        'tenant_id',
        'batch_id',
        'row_number',
        'source_type',
        'source_id',
        'recipient_type',
        'recipient_id',
        'recipient_code',
        'recipient_name',
        'recipient_email',
        'recipient_mobile',
        'class_name',
        'section_name',
        'roll_number',
        'field_values',
        'status',
        'error_message',
        'retry_count',
        'certificate_issuance_id',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'row_number' => 'integer',
            'field_values' => 'array',
            'retry_count' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(CertificateIssueBatch::class, 'batch_id');
    }

    public function certificateIssuance(): BelongsTo
    {
        return $this->belongsTo(CertificateIssuance::class, 'certificate_issuance_id');
    }
}
