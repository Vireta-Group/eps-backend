<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CertificateIssueBatch extends Model
{
    use HasFactory, HasUuids;

    public const STATUSES = [
        'confirmed' => 'Confirmed',
        'processing' => 'Processing',
        'completed' => 'Completed',
        'completed_with_errors' => 'Completed with Errors',
        'failed' => 'Failed',
        'cancelled' => 'Cancelled',
    ];

    public const SOURCE_TYPES = [
        'class_section' => 'Class / Section',
        'event_participants' => 'Event Participants',
        'excel_import' => 'Excel / CSV Import',
        'manual_select' => 'Manual Select',
        'custom_group' => 'Custom Group',
    ];

    protected $fillable = [
        'tenant_id',
        'batch_number',
        'certificate_type_id',
        'template_id',
        'template_version',
        'title',
        'source_type',
        'source_reference',
        'common_fields',
        'language',
        'date_format',
        'issue_date',
        'approval_required',
        'status',
        'total_items',
        'processed_items',
        'issued_items',
        'pending_approval_items',
        'scheduled_items',
        'failed_items',
        'started_at',
        'completed_at',
        'completed_by',
        'notification_sent_at',
        'confirmed_at',
        'confirmed_by',
        'notes',
        'metadata',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'template_version' => 'integer',
            'source_reference' => 'array',
            'common_fields' => 'array',
            'issue_date' => 'date:Y-m-d',
            'approval_required' => 'boolean',
            'total_items' => 'integer',
            'processed_items' => 'integer',
            'issued_items' => 'integer',
            'pending_approval_items' => 'integer',
            'scheduled_items' => 'integer',
            'failed_items' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'notification_sent_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function certificateType(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(CertificateTemplate::class, 'template_id');
    }

    public function confirmer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function completer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(CertificateIssueBatchItem::class, 'batch_id');
    }

    public function issuances(): HasMany
    {
        return $this->hasMany(CertificateIssuance::class, 'batch_id');
    }

    public function distributions(): HasMany
    {
        return $this->hasMany(CertificateDistribution::class, 'batch_id');
    }
}
