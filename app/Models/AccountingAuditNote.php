<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AccountingAuditNote extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'accounting_audit_notes';

    public const TYPES = ['general', 'finding', 'observation', 'question'];

    protected $fillable = [
        'tenant_id',
        'auditor_access_id',
        'user_id',
        'note_type',
        'title',
        'note',
        'entity_type',
        'entity_id',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function access(): BelongsTo
    {
        return $this->belongsTo(AccountingAuditorAccess::class, 'auditor_access_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
