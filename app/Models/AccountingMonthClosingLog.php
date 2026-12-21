<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingMonthClosingLog extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_month_closing_logs';

    protected $fillable = [
        'tenant_id',
        'closing_id',
        'action',
        'reason',
        'user_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function closing(): BelongsTo
    {
        return $this->belongsTo(AccountingMonthClosing::class, 'closing_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
