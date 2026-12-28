<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniMessage extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_messages';

    protected $fillable = [
        'tenant_id',
        'thread_id',
        'sender_alumni_id',
        'body',
        'attachment_url',
        'attachment_name',
        'attachment_type',
        'attachment_size',
        'edited_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'attachment_size' => 'integer',
            'edited_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(AlumniMessageThread::class, 'thread_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'sender_alumni_id');
    }
}
