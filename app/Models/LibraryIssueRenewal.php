<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LibraryIssueRenewal extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'library_issue_renewals';

    public const TYPE_NORMAL = 'normal';

    public const TYPE_SPECIAL = 'special';

    public const TYPES = [self::TYPE_NORMAL, self::TYPE_SPECIAL];

    protected $fillable = [
        'tenant_id',
        'issue_id',
        'member_id',
        'previous_due_date',
        'new_due_date',
        'renewal_type',
        'days',
        'renew_number',
        'was_overdue',
        'reason',
        'performed_by',
    ];

    protected function casts(): array
    {
        return [
            'previous_due_date' => 'date:Y-m-d',
            'new_due_date' => 'date:Y-m-d',
            'days' => 'integer',
            'renew_number' => 'integer',
            'was_overdue' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(LibraryIssue::class, 'issue_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(LibraryMember::class, 'member_id');
    }

    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by');
    }
}
