<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingAssetAudit extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_asset_audits';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const TYPE_PHYSICAL = 'physical';

    public const TYPE_ANNUAL = 'annual_verification';

    public const TYPES = [self::TYPE_PHYSICAL, self::TYPE_ANNUAL];

    protected $fillable = [
        'tenant_id',
        'audit_number',
        'title',
        'audit_type',
        'audit_date',
        'status',
        'conducted_by',
        'completed_at',
        'completed_by',
        'notes',
        'report',
    ];

    protected function casts(): array
    {
        return [
            'audit_date' => 'date:Y-m-d',
            'completed_at' => 'datetime',
            'report' => 'array',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(AccountingAssetAuditItem::class, 'audit_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(AccountingFixedAsset::class, 'asset_id');
    }
}
