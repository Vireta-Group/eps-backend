<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class HostelVisitorBlacklist extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_visitor_blacklist';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REMOVED = 'removed';

    protected $fillable = [
        'tenant_id',
        'name_en',
        'name_bn',
        'nid_number',
        'phone',
        'reason',
        'added_by',
        'removed_at',
        'removal_reason',
        'status',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'removed_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }
}
