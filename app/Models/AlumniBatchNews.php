<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniBatchNews extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_batch_news';

    protected $fillable = [
        'tenant_id',
        'batch_id',
        'coordinator_id',
        'created_by_alumni_id',
        'created_by_user_id',
        'title',
        'content',
        'image_url',
        'is_published',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'is_published' => 'boolean',
            'published_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AlumniBatch::class, 'batch_id');
    }

    public function coordinator(): BelongsTo
    {
        return $this->belongsTo(AlumniReunionCoordinator::class, 'coordinator_id');
    }

    public function createdByAlumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'created_by_alumni_id');
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
