<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventVolunteerCertificate extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'event_volunteer_certificates';

    public const TYPE_APPRECIATION = 'appreciation';

    public const TYPE_VOLUNTEERING = 'volunteering';

    public const TYPES = [
        self::TYPE_APPRECIATION => 'Certificate of Appreciation',
        self::TYPE_VOLUNTEERING => 'Certificate of Volunteering',
    ];

    protected $fillable = [
        'tenant_id',
        'event_id',
        'volunteer_id',
        'assignment_id',
        'certificate_number',
        'certificate_type',
        'title',
        'volunteer_name',
        'role_position',
        'event_name',
        'event_date',
        'total_hours',
        'school_name',
        'school_logo',
        'recognition_text',
        'organizer_signature',
        'principal_signature',
        'verify_code',
        'issue_date',
        'issued_by',
        'email_sent_at',
        'downloaded_at',
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'issue_date' => 'date',
            'total_hours' => 'decimal:2',
            'email_sent_at' => 'datetime',
            'downloaded_at' => 'datetime',
        ];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event_id');
    }

    public function volunteer(): BelongsTo
    {
        return $this->belongsTo(EventVolunteer::class, 'volunteer_id');
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(EventVolunteerAssignment::class, 'assignment_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }
}
