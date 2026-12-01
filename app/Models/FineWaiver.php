<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FineWaiver extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'fine_waivers';

    public const TYPE_FULL = 'full';

    public const TYPE_PARTIAL = 'partial';

    public const TYPE_DATE_RANGE = 'date_range';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'bill_id',
        'waive_type',
        'amount',
        'from_date',
        'to_date',
        'reason',
        'approved_by',
        'is_bulk',
        'is_demo',
        'created_by',
    ];

    protected $hidden = [
        'created_by',
        'is_demo',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'from_date' => 'date:Y-m-d',
            'to_date' => 'date:Y-m-d',
            'is_bulk' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(StudentFeeBill::class, 'bill_id');
    }
}
