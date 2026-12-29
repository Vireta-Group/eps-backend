<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniReunionPhoto extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_reunion_photos';

    protected $fillable = [
        'tenant_id',
        'reunion_id',
        'uploaded_by_alumni_id',
        'uploaded_by_user_id',
        'title',
        'caption',
        'image_url',
        'media_type',
        'is_approved',
        'is_featured',
    ];

    protected function casts(): array
    {
        return [
            'is_approved' => 'boolean',
            'is_featured' => 'boolean',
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

    public function uploadedByAlumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'uploaded_by_alumni_id');
    }
}
