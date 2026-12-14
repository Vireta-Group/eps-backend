<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HostelViolation extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_violations';

    public const SEVERITIES = ['minor', 'moderate', 'serious', 'critical'];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'rule_id',
        'violation_date',
        'violation_time',
        'location',
        'description',
        'witness',
        'evidence_path',
        'severity',
        'action_taken',
        'recorded_by',
        'student_informed',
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
            'violation_date' => 'date:Y-m-d',
            'student_informed' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(HostelRule::class, 'rule_id');
    }

    public function warnings(): HasMany
    {
        return $this->hasMany(HostelWarning::class, 'violation_id');
    }

    public function disciplinaryActions(): HasMany
    {
        return $this->hasMany(HostelDisciplinaryAction::class, 'violation_id');
    }
}
