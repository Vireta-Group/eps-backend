<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Alumni extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'alumni';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_LOST_CONTACT = 'lost_contact';

    public const STATUS_DECEASED = 'deceased';

    public const STATUS_UNKNOWN = 'unknown';

    public const STATUSES = [
        self::STATUS_ACTIVE => 'Active',
        self::STATUS_INACTIVE => 'Inactive',
        self::STATUS_LOST_CONTACT => 'Lost Contact',
        self::STATUS_DECEASED => 'Deceased',
        self::STATUS_UNKNOWN => 'Unknown',
    ];

    public const SOURCE_TC = 'tc';

    public const SOURCE_GRADUATION = 'graduation';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCES = [
        self::SOURCE_TC => 'Transfer Certificate',
        self::SOURCE_GRADUATION => 'Graduation',
        self::SOURCE_MANUAL => 'Manual',
    ];

    public const COMPLETION_INCOMPLETE = 'incomplete';

    public const COMPLETION_PARTIALLY_COMPLETE = 'partially_complete';

    public const COMPLETION_COMPLETE = 'complete';

    public const COMPLETION_LABELS = [
        self::COMPLETION_INCOMPLETE => 'Incomplete',
        self::COMPLETION_PARTIALLY_COMPLETE => 'Partially Complete',
        self::COMPLETION_COMPLETE => 'Complete',
    ];

    public const PRIVACY_PUBLIC = 'public';

    public const PRIVACY_ALUMNI_ONLY = 'alumni_only';

    public const PRIVACY_PRIVATE = 'private';

    public const PRIVACY_BATCH_ONLY = 'batch_only';

    public const PRIVACY_OPTIONS = [
        self::PRIVACY_PUBLIC => 'Public',
        self::PRIVACY_ALUMNI_ONLY => 'Alumni Only',
        self::PRIVACY_PRIVATE => 'Private',
    ];

    public const PROFILE_PRIVACY_OPTIONS = [
        self::PRIVACY_PUBLIC => 'Public',
        self::PRIVACY_ALUMNI_ONLY => 'Alumni Network Only',
        self::PRIVACY_BATCH_ONLY => 'Batch Only',
        self::PRIVACY_PRIVATE => 'Private',
    ];

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'student_id',
        'batch_id',
        'transfer_certificate_id',
        'school_student_id',
        'alumni_id',
        'full_name_en',
        'full_name_bn',
        'date_of_birth',
        'gender',
        'blood_group',
        'religion',
        'bio_about',
        'interests_hobbies',
        'photo_url',
        'photo_crop',
        'default_privacy',
        'admission_year',
        'graduation_year',
        'last_class_id',
        'last_class_name',
        'last_section_id',
        'last_section_name',
        'final_gpa',
        'final_grade',
        'result_summary',
        'awards_achievements',
        'co_curricular_activities',
        'school_record',
        'parent_reference',
        'source',
        'status',
        'deceased_at',
        'deceased_remarks',
        'location_privacy',
        'profile_completion_percent',
        'profile_completion_label',
        'is_profile_complete',
        'badge_awarded',
        'badge_awarded_at',
        'profile_reminder_sent_at',
        'profile_reminder_count',
        'contact_verified_at',
        'email_verified_at',
        'mobile_verified_at',
        'last_verification_at',
        'annual_verification_year',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date:Y-m-d',
            'deceased_at' => 'date:Y-m-d',
            'interests_hobbies' => 'array',
            'photo_crop' => 'array',
            'admission_year' => 'integer',
            'graduation_year' => 'integer',
            'final_gpa' => 'decimal:2',
            'school_record' => 'array',
            'parent_reference' => 'array',
            'profile_completion_percent' => 'integer',
            'is_profile_complete' => 'boolean',
            'badge_awarded' => 'boolean',
            'badge_awarded_at' => 'datetime',
            'profile_reminder_sent_at' => 'datetime',
            'profile_reminder_count' => 'integer',
            'contact_verified_at' => 'datetime',
            'email_verified_at' => 'datetime',
            'mobile_verified_at' => 'datetime',
            'last_verification_at' => 'datetime',
            'annual_verification_year' => 'integer',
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

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AlumniBatch::class, 'batch_id');
    }

    public function transferCertificate(): BelongsTo
    {
        return $this->belongsTo(TransferCertificate::class, 'transfer_certificate_id');
    }

    public function professionalProfile(): HasOne
    {
        return $this->hasOne(AlumniProfessionalProfile::class, 'alumni_id');
    }

    public function careerHistories(): HasMany
    {
        return $this->hasMany(AlumniCareerHistory::class, 'alumni_id');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(AlumniLocation::class, 'alumni_id');
    }

    public function primaryResidence(): HasOne
    {
        return $this->hasOne(AlumniLocation::class, 'alumni_id')
            ->where('location_type', AlumniLocation::TYPE_RESIDENCE);
    }

    public function contact(): HasOne
    {
        return $this->hasOne(AlumniContact::class, 'alumni_id');
    }

    public function updateHistories(): HasMany
    {
        return $this->hasMany(AlumniUpdateHistory::class, 'alumni_id');
    }

    public function verificationRequests(): HasMany
    {
        return $this->hasMany(AlumniVerificationRequest::class, 'alumni_id');
    }

    public function campaignRecipients(): HasMany
    {
        return $this->hasMany(AlumniCampaignRecipient::class, 'alumni_id');
    }

    public function account(): HasOne
    {
        return $this->hasOne(AlumniAccount::class, 'alumni_id');
    }

    public function badges(): HasMany
    {
        return $this->hasMany(AlumniBadge::class, 'alumni_id');
    }

    public function educations(): HasMany
    {
        return $this->hasMany(AlumniEducation::class, 'alumni_id');
    }

    public function privacySettings(): HasMany
    {
        return $this->hasMany(AlumniPrivacySetting::class, 'alumni_id');
    }

    public function connectionsSent(): HasMany
    {
        return $this->hasMany(AlumniConnection::class, 'requester_alumni_id');
    }

    public function connectionsReceived(): HasMany
    {
        return $this->hasMany(AlumniConnection::class, 'addressee_alumni_id');
    }

    public function portalNotifications(): HasMany
    {
        return $this->hasMany(AlumniPortalNotification::class, 'alumni_id');
    }

    public function eventInvitees(): HasMany
    {
        return $this->hasMany(AlumniEventInvitee::class, 'alumni_id');
    }

    public function sentMessages(): HasMany
    {
        return $this->hasMany(AlumniMessage::class, 'sender_alumni_id');
    }
}
