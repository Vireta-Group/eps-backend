<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingCashbookSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_cashbook_settings';

    protected $fillable = [
        'tenant_id',
        'minimum_balance',
        'alert_enabled',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'minimum_balance' => 'decimal:2',
            'alert_enabled' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
