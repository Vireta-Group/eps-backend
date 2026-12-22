<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EventParticipant extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_participants';

    public const TYPES = [
        'student' => 'Student',
        'parent' => 'Parent',
        'alumni' => 'Alumni',
        'external_guest' => 'External Guest',
        'competitor' => 'Competitor',
        'staff' => 'Staff',
    ];

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_OFFERED = 'offered';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_CONFIRMED,
        self::STATUS_WAITING,
        self::STATUS_OFFERED,
        self::STATUS_CANCELLED,
    ];

    public const SOURCE_PUBLIC = 'public';

    public const SOURCE_INTERNAL = 'internal';

    public const SOURCE_ONE_CLICK = 'one_click';

    public const SOURCE_CLASS_BULK = 'class_bulk';

    public const SOURCE_ADMIN_MANUAL = 'admin_manual';

    public const SOURCE_IMPORT = 'import';

    public const SOURCES = [
        self::SOURCE_PUBLIC,
        self::SOURCE_INTERNAL,
        self::SOURCE_ONE_CLICK,
        self::SOURCE_CLASS_BULK,
        self::SOURCE_ADMIN_MANUAL,
        self::SOURCE_IMPORT,
    ];

    public const PAYMENT_NOT_REQUIRED = 'not_required';

    public const PAYMENT_UNPAID = 'unpaid';

    public const PAYMENT_PAID = 'paid';

    public const PAYMENT_WAIVED = 'waived';

    public const PAYMENT_REFUNDED = 'refunded';

    public const PAYMENT_STATUSES = [
        self::PAYMENT_NOT_REQUIRED,
        self::PAYMENT_UNPAID,
        self::PAYMENT_PAID,
        self::PAYMENT_WAIVED,
        self::PAYMENT_REFUNDED,
    ];

    public const ATTENDANCE_NOT_ATTENDED = 'not_attended';

    public const ATTENDANCE_CHECKED_IN = 'checked_in';

    public const ATTENDANCE_STATUSES = [
        self::ATTENDANCE_NOT_ATTENDED,
        self::ATTENDANCE_CHECKED_IN,
    ];

    public const FOOD_PREFERENCES = ['veg', 'non_veg'];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'form_id',
        'registration_number',
        'participant_type',
        'user_id',
        'student_id',
        'student_code',
        'name',
        'phone',
        'email',
        'photo_url',
        'school_class_id',
        'school_section_id',
        'class_name',
        'section_name',
        'age_group',
        'team_name',
        'event_category',
        'tshirt_size',
        'food_preference',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_relation',
        'custom_field_values',
        'consent_accepted',
        'consent_accepted_at',
        'source',
        'registered_by',
        'status',
        'waiting_list_position',
        'waiting_notified_at',
        'waiting_confirm_deadline',
        'offered_at',
        'promoted_at',
        'registered_at',
        'cancel_reason',
        'cancelled_at',
        'cancelled_by',
        'payment_status',
        'payment_amount',
        'payment_reference',
        'paid_at',
        'attendance_status',
        'checked_in_at',
        'check_in_gate_id',
        'seat_number',
        'pass_type',
        'confirmation_email_sent_at',
        'confirmation_sms_sent_at',
        'confirmation_push_sent_at',
        'notes',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'custom_field_values' => 'array',
            'consent_accepted' => 'boolean',
            'consent_accepted_at' => 'datetime',
            'waiting_list_position' => 'integer',
            'waiting_notified_at' => 'datetime',
            'waiting_confirm_deadline' => 'datetime',
            'offered_at' => 'datetime',
            'promoted_at' => 'datetime',
            'registered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'payment_amount' => 'decimal:2',
            'paid_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'confirmation_email_sent_at' => 'datetime',
            'confirmation_sms_sent_at' => 'datetime',
            'confirmation_push_sent_at' => 'datetime',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(EventRegistrationForm::class, 'form_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id');
    }

    public function schoolClass(): BelongsTo
    {
        return $this->belongsTo(SchoolClass::class, 'school_class_id');
    }

    public function schoolSection(): BelongsTo
    {
        return $this->belongsTo(SchoolSection::class, 'school_section_id');
    }

    public function registerer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function entryPass(): HasOne
    {
        return $this->hasOne(EventEntryPass::class, 'participant_id');
    }

    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(EventAttendanceLog::class, 'participant_id');
    }
}
