<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingSetting extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_settings';

    /** Default code ranges per account group (docs: 1000-1999 Asset, 2000-2999 Liability, ...). */
    public const DEFAULT_CODE_RANGES = [
        'asset' => ['start' => 1000, 'end' => 1999],
        'liability' => ['start' => 2000, 'end' => 2999],
        'equity' => ['start' => 3000, 'end' => 3999],
        'income' => ['start' => 4000, 'end' => 4999],
        'expense' => ['start' => 5000, 'end' => 5999],
    ];

    protected $fillable = [
        'tenant_id',
        'code_ranges',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'code_ranges' => 'array',
        ];
    }

    public static function forTenant(string $tenantId): self
    {
        return self::firstOrCreate(
            ['tenant_id' => $tenantId],
            ['code_ranges' => self::DEFAULT_CODE_RANGES]
        );
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
