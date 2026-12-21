<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AccountingMonthClosing extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_month_closings';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_REOPENED = 'reopened';

    public const STATUSES = [self::STATUS_CLOSED, self::STATUS_REOPENED];

    protected $fillable = [
        'tenant_id',
        'period_month',
        'period_start',
        'period_end',
        'status',
        'checklist',
        'checklist_complete',
        'override_used',
        'override_reason',
        'override_by',
        'closed_at',
        'closed_by',
        'archive_path',
        'report_snapshot',
        'opening_balance_snapshot',
        'reopened_at',
        'reopened_by',
        'reopen_reason',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'period_start' => 'date:Y-m-d',
            'period_end' => 'date:Y-m-d',
            'checklist' => 'array',
            'checklist_complete' => 'boolean',
            'override_used' => 'boolean',
            'closed_at' => 'datetime',
            'report_snapshot' => 'array',
            'opening_balance_snapshot' => 'array',
            'reopened_at' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(AccountingMonthClosingLog::class, 'closing_id')->orderBy('created_at');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopenedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }

    public function overrideBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'override_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
