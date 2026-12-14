<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelWarning extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_warnings';

    public const TYPE_VERBAL = 'verbal';

    public const TYPE_WRITTEN = 'written';

    public const TYPE_FORMAL = 'formal';

    public const TYPE_FINAL = 'final';

    public const ESCALATION_ACTIONS = ['parent_meeting', 'suspension', 'expulsion'];

    protected $fillable = [
        'tenant_id',
        'student_id',
        'violation_id',
        'warning_type',
        'letter_path',
        'acknowledged',
        'acknowledged_at',
        'issued_by',
        'escalation_action',
        'notes',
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
            'acknowledged' => 'boolean',
            'acknowledged_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function violation(): BelongsTo
    {
        return $this->belongsTo(HostelViolation::class, 'violation_id');
    }
}
