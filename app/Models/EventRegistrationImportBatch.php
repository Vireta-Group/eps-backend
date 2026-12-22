<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventRegistrationImportBatch extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_registration_import_batches';

    protected $fillable = [
        'tenant_id',
        'event_id',
        'filename',
        'total_rows',
        'imported',
        'waiting',
        'failed',
        'errors',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'imported' => 'integer',
            'waiting' => 'integer',
            'failed' => 'integer',
            'errors' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
