<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniReunionMemory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_reunion_memories';

    protected $fillable = [
        'tenant_id',
        'reunion_id',
        'alumni_id',
        'author_name',
        'title',
        'content',
        'image_url',
        'is_approved',
    ];

    protected function casts(): array
    {
        return [
            'is_approved' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function reunion(): BelongsTo
    {
        return $this->belongsTo(AlumniReunion::class, 'reunion_id');
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }
}
