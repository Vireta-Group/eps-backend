<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingAssetDisposal extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_asset_disposals';

    public const TYPE_SALE = 'sale';

    public const TYPE_WRITE_OFF = 'write_off';

    public const TYPE_DONATION = 'donation';

    public const TYPE_EXCHANGE = 'exchange';

    public const TYPE_THEFT_LOSS = 'theft_loss';

    public const TYPES = [
        self::TYPE_SALE,
        self::TYPE_WRITE_OFF,
        self::TYPE_DONATION,
        self::TYPE_EXCHANGE,
        self::TYPE_THEFT_LOSS,
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        'tenant_id',
        'disposal_number',
        'asset_id',
        'disposal_type',
        'disposal_date',
        'sale_amount',
        'payment_method',
        'book_value',
        'accumulated_depreciation',
        'gain_amount',
        'loss_amount',
        'buyer_name',
        'reason',
        'document_path',
        'status',
        'requested_by',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'voucher_id',
    ];

    protected function casts(): array
    {
        return [
            'disposal_date' => 'date:Y-m-d',
            'sale_amount' => 'decimal:2',
            'book_value' => 'decimal:2',
            'accumulated_depreciation' => 'decimal:2',
            'gain_amount' => 'decimal:2',
            'loss_amount' => 'decimal:2',
            'approved_at' => 'datetime',
        ];
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(AccountingFixedAsset::class, 'asset_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(AccountingVoucher::class);
    }
}
