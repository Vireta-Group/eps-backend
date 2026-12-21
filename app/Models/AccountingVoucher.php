<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AccountingVoucher extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_vouchers';

    public const TYPE_RECEIPT = 'receipt';

    public const TYPE_PAYMENT = 'payment';

    public const TYPE_JOURNAL = 'journal';

    public const TYPE_CONTRA = 'contra';

    public const TYPES = [
        self::TYPE_RECEIPT,
        self::TYPE_PAYMENT,
        self::TYPE_JOURNAL,
        self::TYPE_CONTRA,
    ];

    public const TYPE_PREFIXES = [
        self::TYPE_RECEIPT => 'RV',
        self::TYPE_PAYMENT => 'PV',
        self::TYPE_JOURNAL => 'JV',
        self::TYPE_CONTRA => 'CV',
    ];

    public const STATUS_POSTED = 'posted';

    public const STATUS_REVERSED = 'reversed';

    protected $fillable = [
        'tenant_id',
        'voucher_number',
        'voucher_type',
        'voucher_date',
        'narration',
        'module',
        'reference_type',
        'reference_id',
        'reference_action',
        'status',
        'total_debit',
        'total_credit',
        'supporting_document_path',
        'prepared_by',
        'approved_by',
        'approved_at',
        'reversal_of_id',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'voucher_date' => 'date:Y-m-d',
            'total_debit' => 'decimal:2',
            'total_credit' => 'decimal:2',
            'approved_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function entries(): HasMany
    {
        return $this->hasMany(AccountingVoucherEntry::class, 'voucher_id');
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    public function reversal(): HasOne
    {
        return $this->hasOne(self::class, 'reversal_of_id');
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
