<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LibraryImportBatch extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_import_batches';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    protected $fillable = [
        'tenant_id',
        'type',
        'original_filename',
        'total_rows',
        'imported_rows',
        'failed_rows',
        'status',
        'summary',
        'error_report',
        'imported_book_ids',
        'created_by',
        'rolled_back_at',
    ];

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'imported_rows' => 'integer',
            'failed_rows' => 'integer',
            'summary' => 'array',
            'error_report' => 'array',
            'imported_book_ids' => 'array',
            'rolled_back_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function books(): HasMany
    {
        return $this->hasMany(LibraryBook::class, 'import_batch_id');
    }
}
