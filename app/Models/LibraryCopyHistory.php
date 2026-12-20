<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryCopyHistory extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_copy_histories';

    public const ACTION_ISSUED = 'issued';

    public const ACTION_RETURNED = 'returned';

    public const ACTION_RENEWED = 'renewed';

    public const ACTION_STATUS_CHANGE = 'status_change';

    public const ACTION_LOCATION_CHANGE = 'location_change';

    public const ACTION_CREATED = 'created';

    protected $fillable = [
        'tenant_id',
        'copy_id',
        'borrower_id',
        'borrower_name',
        'action',
        'issued_at',
        'returned_at',
        'from_status',
        'to_status',
        'from_shelf_id',
        'to_shelf_id',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
            'returned_at' => 'datetime',
        ];
    }

    public function copy(): BelongsTo
    {
        return $this->belongsTo(LibraryBookCopy::class, 'copy_id');
    }
}
