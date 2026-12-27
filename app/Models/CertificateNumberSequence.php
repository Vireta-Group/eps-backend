<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateNumberSequence extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'tenant_id',
        'format_id',
        'certificate_type_id',
        'scope_key',
        'year',
        'last_number',
        'last_used_number',
        'last_used_at',
        'reset_count',
        'last_reset_at',
    ];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'last_number' => 'integer',
            'last_used_at' => 'datetime',
            'reset_count' => 'integer',
            'last_reset_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function format(): BelongsTo
    {
        return $this->belongsTo(CertificateNumberFormat::class, 'format_id');
    }

    public function certificateType(): BelongsTo
    {
        return $this->belongsTo(CertificateType::class, 'certificate_type_id');
    }
}
