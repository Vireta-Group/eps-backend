<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeeNotification extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'fee_notifications';

    public const TYPE_BILL_GENERATED = 'bill_generated';

    public const TYPE_REMINDER_7D = 'reminder_7d';

    public const TYPE_REMINDER_3D = 'reminder_3d';

    public const TYPE_REMINDER_DUE_DATE = 'reminder_due_date';

    public const TYPE_REMINDER_OVERDUE_WEEKLY = 'reminder_overdue_weekly';

    public const TYPE_PAYMENT_RECEIPT = 'payment_receipt';

    public const TYPE_FINE_CAP = 'fine_cap';

    public const TYPE_BLOCK = 'block';

    public const CHANNEL_SMS = 'sms';

    public const CHANNEL_APP_PUSH = 'app_push';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'student_id',
        'bill_id',
        'payment_id',
        'notification_type',
        'channel',
        'content',
        'status',
        'sent_at',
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
            'sent_at' => 'datetime',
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
