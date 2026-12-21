<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryPurchaseRequestItem extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_purchase_request_items';

    protected $fillable = [
        'tenant_id',
        'purchase_request_id',
        'book_id',
        'title',
        'author',
        'isbn',
        'subject',
        'quantity',
        'estimated_unit_cost',
        'estimated_total_cost',
        'received_quantity',
        'actual_unit_cost',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'estimated_unit_cost' => 'decimal:2',
            'estimated_total_cost' => 'decimal:2',
            'received_quantity' => 'integer',
            'actual_unit_cost' => 'decimal:2',
        ];
    }

    public function purchaseRequest(): BelongsTo
    {
        return $this->belongsTo(LibraryPurchaseRequest::class, 'purchase_request_id');
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }
}
