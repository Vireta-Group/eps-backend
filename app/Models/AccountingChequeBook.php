<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingChequeBook extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_cheque_books';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_EXHAUSTED = 'exhausted';

    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [self::STATUS_ACTIVE, self::STATUS_EXHAUSTED, self::STATUS_EXPIRED];

    protected $fillable = [
        'tenant_id',
        'bank_account_id',
        'book_number',
        'start_cheque_number',
        'end_cheque_number',
        'total_cheques',
        'used_cheques',
        'remaining_cheques',
        'issue_date',
        'expiry_date',
        'status',
        'notes',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'total_cheques' => 'integer',
            'used_cheques' => 'integer',
            'remaining_cheques' => 'integer',
            'issue_date' => 'date:Y-m-d',
            'expiry_date' => 'date:Y-m-d',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(AccountingBankAccount::class, 'bank_account_id');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(AccountingChequeIssue::class, 'cheque_book_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
