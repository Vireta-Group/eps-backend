<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventOtherIncome extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_other_incomes';

    public const TYPES = [
        'stall_rent' => 'Stall Rent',
        'sponsorship' => 'Sponsorship',
        'donation' => 'Donation',
        'school_fund' => 'School Fund Contribution',
        'other' => 'Other Income',
    ];

    public const PAYMENT_METHODS = ['cash', 'bank_transfer', 'bkash_nagad', 'cheque', 'credit_card'];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'income_number',
        'income_type',
        'source_name',
        'description',
        'amount',
        'received_date',
        'payment_method',
        'reference_number',
        'receipt_path',
        'notes',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'received_date' => 'date',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
