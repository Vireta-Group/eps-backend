<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibrarySearchHistory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_search_histories';

    protected $fillable = [
        'tenant_id',
        'member_id',
        'user_id',
        'query',
        'search_type',
        'filters',
        'result_count',
        'source',
    ];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'result_count' => 'integer',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'member_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
