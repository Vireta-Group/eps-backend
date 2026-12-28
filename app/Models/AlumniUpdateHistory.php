<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniUpdateHistory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_update_histories';

    public const TYPE_CONTACT = 'contact';

    public const TYPE_PROFESSIONAL = 'professional';

    public const TYPE_CAREER = 'career';

    public const TYPE_LOCATION = 'location';

    public const TYPE_SKILLS = 'skills';

    public const TYPE_PROFILE = 'profile';

    public const TYPE_STATUS = 'status';

    public const TYPE_BATCH = 'batch';

    public const TYPE_VERIFICATION = 'verification';

    public const TYPE_REMINDER = 'reminder';

    protected $fillable = [
        'tenant_id',
        'alumni_id',
        'update_type',
        'source',
        'changed_by',
        'changed_by_name',
        'old_values',
        'new_values',
        'changed_fields',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'old_values' => 'array',
            'new_values' => 'array',
            'changed_fields' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
