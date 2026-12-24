<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventVendor extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_vendors';

    public const CATEGORIES = [
        'sound_light' => 'Sound & Light Vendor',
        'catering' => 'Catering Vendor',
        'decoration' => 'Decoration Vendor',
        'photography' => 'Photography Vendor',
        'printing' => 'Printing Vendor',
        'transport' => 'Transport Vendor',
        'custom' => 'Custom Vendor',
    ];

    public const PAYMENT_TERMS = [
        'advance_balance' => 'Advance Payment (%) + Balance Payment (Event Day)',
        'advance' => 'Advance Payment (%)',
        'full_upfront' => 'Full Upfront Payment',
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'name',
        'category',
        'contact_person',
        'phone',
        'email',
        'address',
        'agreement_path',
        'payment_terms',
        'advance_percent',
        'contract_amount',
        'paid_amount',
        'rating',
        'is_blacklisted',
        'blacklist_reason',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'advance_percent' => 'decimal:2',
            'contract_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'rating' => 'decimal:2',
            'is_blacklisted' => 'boolean',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(EventVendorPayment::class, 'vendor_id')->orderByDesc('created_at');
    }

    public function disputes(): HasMany
    {
        return $this->hasMany(EventVendorDispute::class, 'vendor_id')->orderByDesc('created_at');
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(EventExpense::class, 'vendor_id');
    }
}
