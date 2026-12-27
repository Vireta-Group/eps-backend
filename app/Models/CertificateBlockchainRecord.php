<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateBlockchainRecord extends Model
{
    use HasUuids;

    protected $table = 'certificate_blockchain_records';

    public const STATUSES = [
        'pending' => 'Pending',
        'confirmed' => 'Confirmed',
        'failed' => 'Failed',
    ];

    protected $fillable = [
        'tenant_id',
        'certificate_issuance_id',
        'certificate_number',
        'certificate_hash',
        'hash_algorithm',
        'network',
        'provider',
        'chain_id',
        'contract_address',
        'transaction_hash',
        'block_number',
        'block_timestamp',
        'confirmations',
        'status',
        'verification_url',
        'proof',
        'metadata',
        'anchored_at',
        'anchored_by',
    ];

    protected function casts(): array
    {
        return [
            'block_number' => 'integer',
            'block_timestamp' => 'datetime',
            'confirmations' => 'integer',
            'proof' => 'array',
            'metadata' => 'array',
            'anchored_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function issuance(): BelongsTo
    {
        return $this->belongsTo(CertificateIssuance::class, 'certificate_issuance_id');
    }

    public function anchorer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anchored_by');
    }
}
