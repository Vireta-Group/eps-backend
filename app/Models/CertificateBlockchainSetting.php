<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificateBlockchainSetting extends Model
{
    use HasUuids;

    protected $table = 'certificate_blockchain_settings';

    public const NETWORKS = [
        'ethereum' => 'Ethereum',
        'polygon' => 'Polygon (Ethereum Compatible)',
        'hyperledger_fabric' => 'Hyperledger Fabric',
        'local' => 'Local Ledger (Simulated)',
    ];

    public const PROVIDERS = [
        'simulated' => 'Simulated / Local Ledger (Integration Ready)',
        'ethereum_rpc' => 'Ethereum JSON-RPC',
        'hyperledger_gateway' => 'Hyperledger Fabric Gateway',
    ];

    public const HASH_ALGORITHMS = [
        'sha256' => 'SHA-256',
        'sha512' => 'SHA-512',
        'keccak256' => 'Keccak-256',
    ];

    protected $fillable = [
        'tenant_id',
        'enabled',
        'premium_enabled',
        'auto_anchor',
        'network',
        'provider',
        'chain_id',
        'contract_address',
        'rpc_endpoint',
        'explorer_base_url',
        'hash_algorithm',
        'metadata',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'premium_enabled' => 'boolean',
            'auto_anchor' => 'boolean',
            'metadata' => 'array',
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
