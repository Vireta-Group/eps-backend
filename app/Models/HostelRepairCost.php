<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelRepairCost extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'hostel_repair_costs';

    public const PAID_BY = ['school', 'student'];

    protected $fillable = [
        'tenant_id',
        'repair_request_id',
        'room_id',
        'parts',
        'parts_cost',
        'labor_cost',
        'total_cost',
        'vendor',
        'invoice_path',
        'payment_method',
        'paid_by',
        'student_id',
        'student_billed',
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
            'parts' => 'array',
            'parts_cost' => 'decimal:2',
            'labor_cost' => 'decimal:2',
            'total_cost' => 'decimal:2',
            'student_billed' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function repairRequest(): BelongsTo
    {
        return $this->belongsTo(HostelRepairRequest::class, 'repair_request_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'room_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }
}
