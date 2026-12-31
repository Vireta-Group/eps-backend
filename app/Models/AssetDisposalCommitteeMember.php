<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssetDisposalCommitteeMember extends Model
{
    use HasFactory, HasUuids;

    protected $table = 'asset_disposal_committee_members';

    public const ROLE_CHAIRMAN = 'chairman';

    public const ROLE_MEMBER_SECRETARY = 'member_secretary';

    public const ROLE_MEMBER = 'member';

    public const ROLE_EXTERNAL_EXPERT = 'external_expert';

    public const ROLES = [
        self::ROLE_CHAIRMAN => 'Chairman',
        self::ROLE_MEMBER_SECRETARY => 'Member Secretary',
        self::ROLE_MEMBER => 'Member',
        self::ROLE_EXTERNAL_EXPERT => 'External Expert',
    ];

    public const ATTENDANCE_INVITED = 'invited';

    public const ATTENDANCE_PRESENT = 'present';

    public const ATTENDANCE_ABSENT = 'absent';

    public const ATTENDANCE_STATUSES = [
        self::ATTENDANCE_INVITED => 'Invited',
        self::ATTENDANCE_PRESENT => 'Present',
        self::ATTENDANCE_ABSENT => 'Absent',
    ];

    protected $fillable = [
        'tenant_id',
        'committee_id',
        'user_id',
        'member_name',
        'designation',
        'role_in_committee',
        'contact',
        'email',
        'is_voting',
        'attendance_status',
        'remarks',
    ];

    protected function casts(): array
    {
        return [
            'is_voting' => 'boolean',
        ];
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function committee(): BelongsTo
    {
        return $this->belongsTo(AssetDisposalCommittee::class, 'committee_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
