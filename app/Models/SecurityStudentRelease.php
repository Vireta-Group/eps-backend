<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SecurityStudentRelease extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'security_student_releases';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'gate_log_id',
        'gate_pass_id',
        'gate_id',
        'released_at',
        'released_to_name',
        'relation',
        'id_type',
        'id_number',
        'id_verified',
        'verified_by',
        'reason',
        'parent_contact',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'released_at' => 'datetime',
            'id_verified' => 'boolean',
        ];
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function gatePass(): BelongsTo
    {
        return $this->belongsTo(SecurityGatePass::class, 'gate_pass_id');
    }
}
