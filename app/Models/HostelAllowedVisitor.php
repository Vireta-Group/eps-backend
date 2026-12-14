<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelAllowedVisitor extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_allowed_visitors';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const PERMISSIONS = ['anytime', 'visiting_hours', 'weekend'];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'name',
        'relation',
        'nid_number',
        'phone',
        'photo_path',
        'permission',
        'parent_approved',
        'added_by',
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
            'parent_approved' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }
}
