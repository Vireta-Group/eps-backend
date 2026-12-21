<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingBankStatement extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_bank_statements';

    public const STATUS_IMPORTED = 'imported';

    public const STATUS_PARTIALLY_MATCHED = 'partially_matched';

    public const STATUS_MATCHED = 'matched';

    public const STATUSES = [self::STATUS_IMPORTED, self::STATUS_PARTIALLY_MATCHED, self::STATUS_MATCHED];

    public const FORMATS = ['csv', 'pdf'];

    protected $fillable = [
        'tenant_id',
        'bank_account_id',
        'file_name',
        'file_path',
        'file_format',
        'period_from',
        'period_to',
        'opening_balance',
        'closing_balance',
        'total_lines',
        'matched_lines',
        'unmatched_lines',
        'status',
        'notes',
        'imported_by',
        'imported_at',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'period_from' => 'date:Y-m-d',
            'period_to' => 'date:Y-m-d',
            'opening_balance' => 'decimal:2',
            'closing_balance' => 'decimal:2',
            'total_lines' => 'integer',
            'matched_lines' => 'integer',
            'unmatched_lines' => 'integer',
            'imported_at' => 'datetime',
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

    public function lines(): HasMany
    {
        return $this->hasMany(AccountingBankStatementLine::class, 'bank_statement_id');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }
}
