<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlumniNewsletterSubscription extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni_newsletter_subscriptions';

    protected $fillable = [
        'tenant_id',
        'alumni_id',
        'account_id',
        'email',
        'is_subscribed',
        'unsubscribed_at',
        'unsubscribe_reason',
    ];

    protected function casts(): array
    {
        return [
            'is_subscribed' => 'boolean',
            'unsubscribed_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function alumni(): BelongsTo
    {
        return $this->belongsTo(Alumni::class, 'alumni_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(AlumniAccount::class, 'account_id');
    }
}
