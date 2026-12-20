<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CanteenDietProfile extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'canteen_diet_profiles';

    public const RELIGIOUS_RESTRICTIONS = ['halal_only', 'vegetarian'];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'medical_restriction',
        'religious_restriction',
        'personal_preference',
        'allergy_linked',
        'allergy_summary',
        'notes',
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
            'allergy_linked' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function changeRequests(): HasMany
    {
        return $this->hasMany(CanteenDietChangeRequest::class, 'diet_profile_id');
    }
}
