<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetMaintenanceUpdate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_maintenance_updates';

    public const TYPE_STATUS_CHANGE = 'status_change';

    public const TYPE_COMMENT = 'comment';

    public const TYPE_PROGRESS_PHOTO = 'photo_progress';

    public const TYPES = [
        self::TYPE_STATUS_CHANGE => 'Status Change',
        self::TYPE_COMMENT => 'Comment',
        self::TYPE_PROGRESS_PHOTO => 'Progress Photo',
    ];

    protected $fillable = [
        'tenant_id',
        'request_id',
        'update_type',
        'from_status',
        'to_status',
        'comment',
        'photos',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'photos' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(AssetMaintenanceRequest::class, 'request_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
