<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Model;

class Event extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'events';

    public const TYPES = [
        'annual_sports_day' => 'Annual Sports Day',
        'cultural_program' => 'Cultural Program',
        'science_fair' => 'Science Fair',
        'art_exhibition' => 'Art Exhibition',
        'prize_giving_ceremony' => 'Prize Giving Ceremony',
        'graduation_ceremony' => 'Graduation Ceremony',
        'parent_day' => 'Parent Day',
        'teachers_day' => 'Teachers Day',
        'eid_reunion' => 'Eid Reunion',
        'debate_competition' => 'Debate Competition',
        'math_olympiad' => 'Math Olympiad',
        'inter_school_competition' => 'Inter-school Competition',
        'workshop_seminar' => 'Workshop & Seminar',
        'fundraising_event' => 'Fundraising Event',
        'field_trip' => 'Field Trip',
        'custom_event' => 'Custom Event',
    ];

    public const CATEGORIES = [
        'academic' => 'Academic',
        'cultural' => 'Cultural',
        'sports' => 'Sports',
        'social' => 'Social',
        'religious' => 'Religious',
        'administrative' => 'Administrative',
    ];

    public const SCALES = [
        'internal' => 'Internal (School Only)',
        'inter_school' => 'Inter-school (Multiple Schools)',
        'community' => 'Community (Public)',
        'national' => 'National Level',
    ];

    public const VENUE_TYPES = [
        'school' => 'School Premises',
        'external' => 'External Venue',
        'online' => 'Online',
        'hybrid' => 'Hybrid',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PLANNING = 'planning';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUS_POSTPONED = 'postponed';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PLANNING,
        self::STATUS_APPROVED,
        self::STATUS_ACTIVE,
        self::STATUS_COMPLETED,
        self::STATUS_CANCELLED,
        self::STATUS_POSTPONED,
    ];

    public const APPROVAL_DRAFT = 'draft';

    public const APPROVAL_PENDING_REVIEW = 'pending_review';

    public const APPROVAL_DEPARTMENT_APPROVED = 'department_approved';

    public const APPROVAL_APPROVED = 'approved';

    public const APPROVAL_REJECTED = 'rejected';

    public const APPROVAL_STATUSES = [
        self::APPROVAL_DRAFT,
        self::APPROVAL_PENDING_REVIEW,
        self::APPROVAL_DEPARTMENT_APPROVED,
        self::APPROVAL_APPROVED,
        self::APPROVAL_REJECTED,
    ];

    public const VISIBILITIES = ['public', 'private'];

    protected $fillable = [
        'tenant_id',
        'name_en',
        'name_bn',
        'code',
        'event_type',
        'category',
        'scale',
        'description',
        'objectives',
        'expected_outcome',
        'start_at',
        'end_at',
        'is_multi_day',
        'venue_type',
        'venue_room',
        'venue_name',
        'venue_address',
        'online_platform',
        'online_link',
        'expected_attendees',
        'max_capacity',
        'organizer_id',
        'organizer_name',
        'status',
        'approval_status',
        'visibility',
        'cover_image',
        'banner_image',
        'banner_design',
        'submitted_by',
        'submitted_at',
        'department_head_id',
        'department_head_reviewed_by',
        'department_head_reviewed_at',
        'department_head_comments',
        'approved_by',
        'approved_at',
        'approval_comments',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
        'cancelled_reason',
        'postponed_reason',
        'postponed_to',
        'duplicated_from_id',
        'is_demo',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'start_at' => 'datetime',
            'end_at' => 'datetime',
            'is_multi_day' => 'boolean',
            'expected_attendees' => 'integer',
            'max_capacity' => 'integer',
            'banner_design' => 'array',
            'submitted_at' => 'datetime',
            'department_head_reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'postponed_to' => 'datetime',
            'is_demo' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function departmentHead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'department_head_id');
    }

    public function committeeMembers(): HasMany
    {
        return $this->hasMany(EventCommitteeMember::class, 'event_id');
    }

    public function approvalLogs(): HasMany
    {
        return $this->hasMany(EventApprovalLog::class, 'event_id')->orderByDesc('created_at');
    }

    public function budget(): HasOne
    {
        return $this->hasOne(EventBudget::class, 'event_id');
    }

    public function budgetItems(): HasMany
    {
        return $this->hasMany(EventBudgetItem::class, 'event_id')->orderBy('sort_order');
    }

    public function budgetRevisions(): HasMany
    {
        return $this->hasMany(EventBudgetRevision::class, 'event_id')->orderByDesc('revision_number');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(EventTask::class, 'event_id');
    }

    public function milestones(): HasMany
    {
        return $this->hasMany(EventMilestone::class, 'event_id')->orderBy('sequence');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(EventSchedule::class, 'event_id')
            ->orderBy('schedule_date')
            ->orderBy('sort_order')
            ->orderBy('start_time');
    }

    public function checklists(): HasMany
    {
        return $this->hasMany(EventChecklist::class, 'event_id');
    }

    public function volunteerRoles(): HasMany
    {
        return $this->hasMany(EventVolunteerRole::class, 'event_id')->orderBy('sort_order');
    }

    public function registrationForm(): HasOne
    {
        return $this->hasOne(EventRegistrationForm::class, 'event_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(EventParticipant::class, 'event_id')->orderBy('registered_at');
    }

    public function entryPasses(): HasMany
    {
        return $this->hasMany(EventEntryPass::class, 'event_id');
    }

    public function entryGates(): HasMany
    {
        return $this->hasMany(EventEntryGate::class, 'event_id')->orderBy('name');
    }

    public function attendanceLogs(): HasMany
    {
        return $this->hasMany(EventAttendanceLog::class, 'event_id')->orderByDesc('scanned_at');
    }

    public function communications(): HasMany
    {
        return $this->hasMany(EventCommunication::class, 'event_id')->orderByDesc('created_at');
    }

    // Phase 3: Ticket Management

    public function ticketTypes(): HasMany
    {
        return $this->hasMany(EventTicketType::class, 'event_id')->orderBy('sort_order');
    }

    public function promoCodes(): HasMany
    {
        return $this->hasMany(EventPromoCode::class, 'event_id');
    }

    public function ticketOrders(): HasMany
    {
        return $this->hasMany(EventTicketOrder::class, 'event_id')->orderByDesc('ordered_at');
    }

    public function issuedTickets(): HasMany
    {
        return $this->hasMany(EventIssuedTicket::class, 'event_id');
    }

    public function ticketScans(): HasMany
    {
        return $this->hasMany(EventTicketScan::class, 'event_id')->orderByDesc('scanned_at');
    }

    public function ticketRefunds(): HasMany
    {
        return $this->hasMany(EventTicketRefund::class, 'event_id');
    }

    // Phase 3: Volunteer Management

    public function volunteerRecruitment(): HasOne
    {
        return $this->hasOne(EventVolunteerRecruitment::class, 'event_id');
    }

    public function volunteerApplications(): HasMany
    {
        return $this->hasMany(EventVolunteerApplication::class, 'event_id');
    }

    public function volunteerShifts(): HasMany
    {
        return $this->hasMany(EventVolunteerShift::class, 'event_id')->orderBy('start_at');
    }

    public function volunteerAssignments(): HasMany
    {
        return $this->hasMany(EventVolunteerAssignment::class, 'event_id');
    }

    public function volunteerAttendances(): HasMany
    {
        return $this->hasMany(EventVolunteerAttendance::class, 'event_id');
    }

    public function volunteerRatings(): HasMany
    {
        return $this->hasMany(EventVolunteerRating::class, 'event_id');
    }

    public function volunteerBriefings(): HasMany
    {
        return $this->hasMany(EventVolunteerBriefing::class, 'event_id')->orderBy('scheduled_at');
    }

    public function volunteerCertificates(): HasMany
    {
        return $this->hasMany(EventVolunteerCertificate::class, 'event_id');
    }

    // Phase 4: Expense Management, Analytics, Reporting & Feedback

    public function expenses(): HasMany
    {
        return $this->hasMany(EventExpense::class, 'event_id')->orderByDesc('expense_date');
    }

    public function otherIncomes(): HasMany
    {
        return $this->hasMany(EventOtherIncome::class, 'event_id')->orderByDesc('received_date');
    }

    public function pettyCashes(): HasMany
    {
        return $this->hasMany(EventPettyCash::class, 'event_id')->orderByDesc('created_at');
    }

    public function vendors(): HasMany
    {
        return $this->hasMany(EventVendor::class, 'event_id')->orderBy('name');
    }

    public function vendorPayments(): HasMany
    {
        return $this->hasMany(EventVendorPayment::class, 'event_id')->orderByDesc('created_at');
    }

    public function vendorDisputes(): HasMany
    {
        return $this->hasMany(EventVendorDispute::class, 'event_id')->orderByDesc('created_at');
    }

    public function varianceAnalyses(): HasMany
    {
        return $this->hasMany(EventVarianceAnalysis::class, 'event_id')->orderBy('category');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(EventReport::class, 'event_id')->orderByDesc('created_at');
    }

    public function feedbackForm(): HasOne
    {
        return $this->hasOne(EventFeedbackForm::class, 'event_id');
    }

    public function feedbackResponses(): HasMany
    {
        return $this->hasMany(EventFeedbackResponse::class, 'event_id')->orderByDesc('submitted_at');
    }

    public function isApproved(): bool
    {
        return $this->approval_status === self::APPROVAL_APPROVED
            || in_array($this->status, [self::STATUS_APPROVED, self::STATUS_PLANNING, self::STATUS_ACTIVE, self::STATUS_COMPLETED], true);
    }

    public function isLocked(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED], true);
    }
}
