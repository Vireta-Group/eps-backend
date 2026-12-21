<?php

namespace App\Services\Library;

use App\Models\Employee;
use App\Models\LibraryLimitOverride;
use App\Models\LibraryMember;
use App\Models\LibraryMemberStatusHistory;
use App\Models\LibraryPolicy;
use App\Models\LibrarySetting;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentAcademicHistory;
use App\Models\Teacher;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class LibraryMemberService
{
    public function __construct(
        protected LibraryCardService $cards,
        protected NotificationEngine $notifications
    ) {}

    // ── Auto Member Sync (Student / Teacher / Employee enrollment) ──

    public function syncStudent(Student $student): ?LibraryMember
    {
        if (! $student->tenant_id) {
            return null;
        }

        $academic = StudentAcademicHistory::where('tenant_id', $student->tenant_id)
            ->where('student_id', $student->id)
            ->where('is_current', true)
            ->first();

        $userId = User::where('tenant_id', $student->tenant_id)
            ->where('profile_id', $student->id)
            ->value('id');

        $payload = [
            'name_bn' => $student->name_bn,
            'name_en' => $student->name_en,
            'photo_path' => $student->photo_url,
            'class_id' => $academic?->school_class_id,
            'section_id' => $academic?->school_section_id,
            'roll_number' => $academic?->roll_number !== null ? (string) $academic->roll_number : null,
            'department' => null,
            'designation' => null,
            'phone' => $student->mobile,
            'email' => $student->email,
            'user_id' => $userId,
        ];

        return $this->upsertMember(
            $student->tenant_id,
            LibraryMember::TYPE_STUDENT,
            ['student_id' => $student->id],
            $payload,
            $student->admission_date?->toDateString() ?: now()->toDateString()
        );
    }

    public function syncTeacher(Teacher $teacher): ?LibraryMember
    {
        if (! $teacher->tenant_id) {
            return null;
        }

        $user = $teacher->user;
        $payload = [
            'name_bn' => $user?->name_bn,
            'name_en' => $user?->name_en ?: $teacher->employee_id,
            'photo_path' => $user?->profile_photo_url,
            'class_id' => null,
            'section_id' => null,
            'roll_number' => null,
            'department' => $teacher->department,
            'designation' => $teacher->designation,
            'phone' => $user?->phone,
            'email' => $user?->email,
            'user_id' => $teacher->user_id,
        ];

        return $this->upsertMember(
            $teacher->tenant_id,
            LibraryMember::TYPE_TEACHER,
            ['teacher_id' => $teacher->id],
            $payload,
            $teacher->confirmation_date?->toDateString() ?: now()->toDateString()
        );
    }

    public function syncEmployee(Employee $employee): ?LibraryMember
    {
        if (! $employee->tenant_id) {
            return null;
        }

        $employee->loadMissing('user', 'department');
        $user = $employee->user;
        $payload = [
            'name_bn' => $user?->name_bn,
            'name_en' => $user?->name_en ?: $employee->employee_id,
            'photo_path' => $user?->profile_photo_url,
            'class_id' => null,
            'section_id' => null,
            'roll_number' => null,
            'department' => $employee->department?->name_en ?: $employee->department?->name_bn,
            'designation' => $employee->designation,
            'phone' => $user?->phone,
            'email' => $user?->email,
            'user_id' => $employee->user_id,
        ];

        return $this->upsertMember(
            $employee->tenant_id,
            LibraryMember::TYPE_STAFF,
            ['employee_id' => $employee->id],
            $payload,
            $employee->joining_date?->toDateString() ?: now()->toDateString()
        );
    }

    public function syncAcademicHistory(StudentAcademicHistory $history): ?LibraryMember
    {
        if (! $history->is_current || ! $history->student_id) {
            return null;
        }

        $member = LibraryMember::where('tenant_id', $history->tenant_id)
            ->where('student_id', $history->student_id)
            ->first();

        if (! $member) {
            $student = Student::find($history->student_id);

            return $student ? $this->syncStudent($student) : null;
        }

        $member->update([
            'class_id' => $history->school_class_id,
            'section_id' => $history->school_section_id,
            'roll_number' => $history->roll_number !== null ? (string) $history->roll_number : null,
        ]);

        return $member->fresh();
    }

    private function upsertMember(
        string $tenantId,
        string $memberType,
        array $link,
        array $payload,
        ?string $startDate = null
    ): LibraryMember {
        $member = LibraryMember::where('tenant_id', $tenantId)->where($link)->first();

        if ($member) {
            $member->update($payload);

            return $member;
        }

        $member = LibraryMember::create($payload + $link + [
            'tenant_id' => $tenantId,
            'member_id' => $this->generateMemberId($tenantId, $memberType),
            'member_type' => $memberType,
            'membership_start_date' => $startDate ?: now()->toDateString(),
            'status' => LibraryMember::STATUS_ACTIVE,
        ]);

        $this->cards->issue($member);

        return $member;
    }

    public function generateMemberId(string $tenantId, string $memberType): string
    {
        $prefix = match ($memberType) {
            LibraryMember::TYPE_STUDENT => 'STU',
            LibraryMember::TYPE_TEACHER => 'TCH',
            LibraryMember::TYPE_STAFF => 'STF',
            default => 'GST',
        };

        $sequence = LibraryMember::where('tenant_id', $tenantId)->count() + 1;
        do {
            $candidate = 'LIB-'.$prefix.'-'.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT);
            $exists = LibraryMember::where('tenant_id', $tenantId)->where('member_id', $candidate)->exists();
            $sequence++;
        } while ($exists);

        return $candidate;
    }

    // ── Manual Member Creation ──────────────────────────────────

    public function createManual(array $data, ?string $createdBy = null): LibraryMember
    {
        $tenantId = $data['tenant_id'];
        $memberType = $data['member_type'];

        $links = [];
        $profilePayload = [];

        if (! empty($data['student_id'])) {
            $student = Student::where('tenant_id', $tenantId)->find($data['student_id']);
            if (! $student) {
                throw new InvalidArgumentException('Student not found for this tenant.');
            }
            $this->assertNotLinked('student_id', $student->id, $tenantId);
            $links['student_id'] = $student->id;
            $profilePayload = [
                'name_bn' => $student->name_bn,
                'name_en' => $student->name_en,
                'photo_path' => $student->photo_url,
                'phone' => $student->mobile,
                'email' => $student->email,
            ];
        } elseif (! empty($data['teacher_id'])) {
            $teacher = Teacher::where('tenant_id', $tenantId)->with('user')->find($data['teacher_id']);
            if (! $teacher) {
                throw new InvalidArgumentException('Teacher not found for this tenant.');
            }
            $this->assertNotLinked('teacher_id', $teacher->id, $tenantId);
            $links['teacher_id'] = $teacher->id;
            $profilePayload = [
                'name_bn' => $teacher->user?->name_bn,
                'name_en' => $teacher->user?->name_en ?: $teacher->employee_id,
                'photo_path' => $teacher->user?->profile_photo_url,
                'department' => $teacher->department,
                'designation' => $teacher->designation,
                'phone' => $teacher->user?->phone,
                'email' => $teacher->user?->email,
                'user_id' => $teacher->user_id,
            ];
        } elseif (! empty($data['employee_id'])) {
            $employee = Employee::where('tenant_id', $tenantId)->with('user', 'department')->find($data['employee_id']);
            if (! $employee) {
                throw new InvalidArgumentException('Employee not found for this tenant.');
            }
            $this->assertNotLinked('employee_id', $employee->id, $tenantId);
            $links['employee_id'] = $employee->id;
            $profilePayload = [
                'name_bn' => $employee->user?->name_bn,
                'name_en' => $employee->user?->name_en ?: $employee->employee_id,
                'photo_path' => $employee->user?->profile_photo_url,
                'department' => $employee->department?->name_en ?: $employee->department?->name_bn,
                'designation' => $employee->designation,
                'phone' => $employee->user?->phone,
                'email' => $employee->user?->email,
                'user_id' => $employee->user_id,
            ];
        }

        $fillable = [
            'name_bn', 'name_en', 'photo_path', 'class_id', 'section_id', 'roll_number',
            'department', 'designation', 'phone', 'email', 'user_id',
            'membership_start_date', 'membership_expiry_date',
        ];

        $payload = [];
        foreach ($fillable as $field) {
            if (array_key_exists($field, $data) && $data[$field] !== null && $data[$field] !== '') {
                $payload[$field] = $data[$field];
            } elseif (array_key_exists($field, $profilePayload) && $profilePayload[$field] !== null && $profilePayload[$field] !== '') {
                $payload[$field] = $profilePayload[$field];
            }
        }

        if (empty($payload['name_en']) && empty($payload['name_bn'])) {
            throw new InvalidArgumentException('Member name (English or Bengali) is required.');
        }

        $payload['membership_start_date'] = $payload['membership_start_date'] ?? now()->toDateString();

        return DB::transaction(function () use ($tenantId, $memberType, $links, $payload, $createdBy) {
            $member = LibraryMember::create($payload + $links + [
                'tenant_id' => $tenantId,
                'member_id' => $this->generateMemberId($tenantId, $memberType),
                'member_type' => $memberType,
                'status' => LibraryMember::STATUS_ACTIVE,
                'created_by' => $createdBy,
            ]);

            $this->cards->issue($member, null, null, $createdBy);

            return $member->fresh();
        });
    }

    private function assertNotLinked(string $column, string $value, string $tenantId): void
    {
        if (LibraryMember::where('tenant_id', $tenantId)->where($column, $value)->exists()) {
            throw new InvalidArgumentException('This profile is already linked to a library member.');
        }
    }

    // ── Effective Policy & Limit Resolution ─────────────────────

    /**
     * Resolution order: active special override → class-specific policy →
     * member-type policy → built-in Doc 11 defaults (including class ranges).
     */
    public function resolvePolicy(LibraryMember $member, ?LibrarySetting $settings = null): array
    {
        $settings ??= LibrarySetting::forTenant($member->tenant_id);

        $classOrder = null;
        if ($member->class_id) {
            $classOrder = SchoolClass::where('id', $member->class_id)->value('numeric_order');
        }

        $limits = LibraryPolicy::defaultsFor($member->member_type, $classOrder !== null ? (int) $classOrder : null);
        $limits['max_digital_borrowings'] = (int) $settings->digital_max_borrowings;
        $source = 'default';
        $policyId = null;
        $overrideId = null;

        $policy = null;
        if ($member->member_type === LibraryMember::TYPE_STUDENT && $member->class_id) {
            $policy = LibraryPolicy::where('tenant_id', $member->tenant_id)
                ->where('is_active', true)
                ->where('member_type', LibraryMember::TYPE_STUDENT)
                ->where('class_id', $member->class_id)
                ->orderByDesc('created_at')
                ->first();
        }
        if (! $policy) {
            $policy = LibraryPolicy::where('tenant_id', $member->tenant_id)
                ->where('is_active', true)
                ->where('member_type', $member->member_type)
                ->whereNull('class_id')
                ->orderByDesc('created_at')
                ->first();
        }

        if ($policy) {
            $limits['max_books'] = (int) $policy->max_books;
            $limits['max_days'] = (int) $policy->max_days;
            $limits['max_renewals'] = (int) $policy->max_renewals;
            $limits['fine_per_day'] = (float) $policy->fine_per_day;
            $limits['max_reservations'] = (int) $policy->max_reservations;
            if ($policy->max_digital_borrowings !== null) {
                $limits['max_digital_borrowings'] = (int) $policy->max_digital_borrowings;
            }
            $source = 'policy';
            $policyId = $policy->id;
        }

        $override = LibraryLimitOverride::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', LibraryLimitOverride::STATUS_ACTIVE)
            ->where(function ($q) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->orderByDesc('created_at')
            ->first();

        if ($override) {
            $applied = false;
            foreach (['max_books', 'max_days', 'max_renewals', 'max_reservations', 'max_digital_borrowings'] as $field) {
                if ($override->{$field} !== null) {
                    $limits[$field] = (int) $override->{$field};
                    $applied = true;
                }
            }
            if ($applied) {
                $source = 'override';
                $overrideId = $override->id;
            }
        }

        return [
            'max_books' => (int) $limits['max_books'],
            'max_days' => (int) $limits['max_days'],
            'max_renewals' => (int) $limits['max_renewals'],
            'fine_per_day' => (float) $limits['fine_per_day'],
            'max_reservations' => (int) $limits['max_reservations'],
            'max_digital_borrowings' => (int) $limits['max_digital_borrowings'],
            'source' => $source,
            'policy_id' => $policyId,
            'override_id' => $overrideId,
        ];
    }

    /**
     * Real-time limit summary for member dashboard / identify screens.
     */
    public function limitsSummary(LibraryMember $member): array
    {
        $settings = LibrarySetting::forTenant($member->tenant_id);
        $policy = $this->resolvePolicy($member, $settings);

        $activeDigitalBorrowings = $member->digitalBorrowings()
            ->where('status', 'active')
            ->where('due_at', '>', now())
            ->count();

        $activeReservations = $member->digitalReservations()
            ->whereIn('status', ['waiting', 'available'])
            ->count();

        $activePhysicalBorrowings = \App\Models\LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', \App\Models\LibraryIssue::STATUS_ISSUED)
            ->count();

        $overdueBooks = \App\Models\LibraryIssue::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->where('status', \App\Models\LibraryIssue::STATUS_ISSUED)
            ->where('due_date', '<', now()->toDateString())
            ->count();

        $outstandingFine = round((float) \App\Models\LibraryFine::where('tenant_id', $member->tenant_id)
            ->where('member_id', $member->id)
            ->whereIn('status', [\App\Models\LibraryFine::STATUS_PENDING, \App\Models\LibraryFine::STATUS_PARTIAL])
            ->sum('balance_amount'), 2);

        $borrowingSuspended = $member->hasActiveBorrowingSuspension();

        $blockers = [];
        if (! $member->isActive()) {
            $blockers[] = 'Member status is '.$member->status.($member->status_reason ? ' ('.$member->status_reason.')' : '').'.';
        }
        if ($member->membership_expiry_date && $member->membership_expiry_date->copy()->endOfDay()->isPast()) {
            $blockers[] = 'Membership expired on '.$member->membership_expiry_date->toDateString().'.';
        }
        if ($borrowingSuspended) {
            $blockers[] = 'Borrowing privilege is suspended'.($member->borrowing_suspend_reason ? ': '.$member->borrowing_suspend_reason : '').'.';
        }
        if ($overdueBooks > 0) {
            $blockers[] = 'Member has '.$overdueBooks.' overdue book(s).';
        }
        if ($outstandingFine > 0.009) {
            $blockers[] = 'Member has outstanding fine of '.number_format($outstandingFine, 2).'.';
        }

        return [
            'policy' => $policy,
            'active_digital_borrowings' => $activeDigitalBorrowings,
            'remaining_digital_borrowings' => max(0, $policy['max_digital_borrowings'] - $activeDigitalBorrowings),
            'active_reservations' => $activeReservations,
            'remaining_reservations' => max(0, $policy['max_reservations'] - $activeReservations),
            'active_physical_borrowings' => $activePhysicalBorrowings,
            'remaining_physical_borrowings' => max(0, $policy['max_books'] - $activePhysicalBorrowings),
            'overdue_books' => $overdueBooks,
            'outstanding_fine' => $outstandingFine,
            'borrowing_suspended' => $borrowingSuspended,
            'blockers' => $blockers,
        ];
    }

    // ── Member Status Management ────────────────────────────────

    public function changeStatus(
        LibraryMember $member,
        string $toStatus,
        ?string $reason,
        ?string $changedBy = null
    ): LibraryMember {
        if (! in_array($toStatus, LibraryMember::STATUSES, true)) {
            throw new InvalidArgumentException('Invalid member status.');
        }

        if ($toStatus === $member->status) {
            throw new InvalidArgumentException('Member is already in this status.');
        }

        if (in_array($toStatus, [
            LibraryMember::STATUS_INACTIVE,
            LibraryMember::STATUS_SUSPENDED,
            LibraryMember::STATUS_BLOCKED,
        ], true) && trim((string) $reason) === '') {
            throw new InvalidArgumentException('A reason is required for this status change.');
        }

        // Doc: Inactive requires all borrowed items returned and fines cleared first.
        if ($toStatus === LibraryMember::STATUS_INACTIVE) {
            $activeBorrowings = $member->digitalBorrowings()
                ->where('status', 'active')
                ->where('due_at', '>', now())
                ->count();

            $activePhysicalBorrowings = \App\Models\LibraryIssue::where('tenant_id', $member->tenant_id)
                ->where('member_id', $member->id)
                ->where('status', \App\Models\LibraryIssue::STATUS_ISSUED)
                ->count();

            if ($activeBorrowings > 0 || $activePhysicalBorrowings > 0) {
                throw new InvalidArgumentException('Member has '.($activeBorrowings + $activePhysicalBorrowings).' active borrowed item(s). Return all borrowed items and clear dues before making the member inactive.');
            }

            $outstandingFine = (float) \App\Models\LibraryFine::where('tenant_id', $member->tenant_id)
                ->where('member_id', $member->id)
                ->whereIn('status', [\App\Models\LibraryFine::STATUS_PENDING, \App\Models\LibraryFine::STATUS_PARTIAL])
                ->sum('balance_amount');
            if ($outstandingFine > 0.009) {
                throw new InvalidArgumentException('Member has outstanding fine of '.number_format($outstandingFine, 2).'. Clear dues before making the member inactive.');
            }
        }

        return DB::transaction(function () use ($member, $toStatus, $reason, $changedBy) {
            $from = $member->status;
            $member->update([
                'status' => $toStatus,
                'status_reason' => $reason,
            ]);

            LibraryMemberStatusHistory::create([
                'tenant_id' => $member->tenant_id,
                'member_id' => $member->id,
                'from_status' => $from,
                'to_status' => $toStatus,
                'reason' => $reason,
                'changed_by' => $changedBy,
            ]);

            return $member->fresh();
        });
    }

    // ── Special Permission (Limit Overrides) ────────────────────

    public function grantOverride(LibraryMember $member, array $data, ?string $grantedBy = null): LibraryLimitOverride
    {
        $fields = ['max_books', 'max_days', 'max_renewals', 'max_reservations', 'max_digital_borrowings'];
        $values = [];
        foreach ($fields as $field) {
            if (isset($data[$field]) && $data[$field] !== null) {
                $values[$field] = (int) $data[$field];
            }
        }

        if ($values === []) {
            throw new InvalidArgumentException('At least one limit value is required for an override.');
        }

        return DB::transaction(function () use ($member, $values, $data, $grantedBy) {
            LibraryLimitOverride::where('tenant_id', $member->tenant_id)
                ->where('member_id', $member->id)
                ->where('status', LibraryLimitOverride::STATUS_ACTIVE)
                ->update([
                    'status' => LibraryLimitOverride::STATUS_REVOKED,
                    'revoked_at' => now(),
                    'revoked_by' => $grantedBy,
                    'revoke_reason' => 'Superseded by a new override.',
                ]);

            return LibraryLimitOverride::create($values + [
                'tenant_id' => $member->tenant_id,
                'member_id' => $member->id,
                'reason' => $data['reason'] ?? null,
                'status' => LibraryLimitOverride::STATUS_ACTIVE,
                'granted_by' => $grantedBy,
                'starts_at' => $data['starts_at'] ?? now(),
                'expires_at' => $data['expires_at'] ?? null,
            ]);
        });
    }

    public function revokeOverride(LibraryLimitOverride $override, ?string $reason, ?string $revokedBy = null): LibraryLimitOverride
    {
        if ($override->status === LibraryLimitOverride::STATUS_ACTIVE) {
            $override->update([
                'status' => LibraryLimitOverride::STATUS_REVOKED,
                'revoked_at' => now(),
                'revoked_by' => $revokedBy,
                'revoke_reason' => $reason,
            ]);
        }

        return $override->fresh();
    }

    // ── Member Resolution (authenticated user → member) ─────────

    public function canActOnBehalf(User $user): bool
    {
        if (in_array($user->user_type, ['super_admin', 'tenant_admin', 'admin', 'staff'], true)) {
            return true;
        }

        try {
            return $user->roles()->whereIn('slug', ['super_admin', 'school_admin', 'principal', 'vice_principal', 'admin', 'librarian'])->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    public function findByIdentifier(string $tenantId, string $identifier): ?LibraryMember
    {
        return LibraryMember::where('tenant_id', $tenantId)
            ->where(function ($q) use ($identifier) {
                $q->where('id', $identifier)->orWhere('member_id', $identifier);
            })
            ->first();
    }

    public function resolveMemberForUser(User $user, ?string $identifier = null, bool $allowArbitrary = false): ?LibraryMember
    {
        $tenantId = $user->tenant_id;

        if ($identifier) {
            $member = $this->findByIdentifier($tenantId, $identifier);
            if (! $member) {
                return null;
            }
            if ($allowArbitrary || $this->memberBelongsToUser($member, $user)) {
                return $member;
            }

            return null;
        }

        $member = LibraryMember::where('tenant_id', $tenantId)
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id);
                if ($user->profile_id) {
                    $q->orWhere('student_id', $user->profile_id)
                        ->orWhere('teacher_id', $user->profile_id)
                        ->orWhere('employee_id', $user->profile_id);
                }
            })
            ->first();

        if ($member) {
            return $member;
        }

        if ($user->profile_id) {
            $profileType = strtolower((string) $user->profile_type);
            if (str_contains($profileType, 'student')) {
                $student = Student::where('tenant_id', $tenantId)
                    ->where(function ($q) use ($user) {
                        $q->where('id', $user->profile_id)->orWhere('student_id', $user->profile_id);
                    })
                    ->first();
                if ($student) {
                    $member = LibraryMember::where('tenant_id', $tenantId)
                        ->where('student_id', $student->id)
                        ->first();
                }
            } elseif (str_contains($profileType, 'teacher')) {
                $member = LibraryMember::where('tenant_id', $tenantId)
                    ->where('teacher_id', $user->profile_id)
                    ->first();
            } elseif (str_contains($profileType, 'employee') || str_contains($profileType, 'staff')) {
                $member = LibraryMember::where('tenant_id', $tenantId)
                    ->where('employee_id', $user->profile_id)
                    ->first();
            }
        }

        return $member;
    }

    private function memberBelongsToUser(LibraryMember $member, User $user): bool
    {
        return $member->user_id === $user->id;
    }

    // ── Notifications ───────────────────────────────────────────

    public function resolveUserId(LibraryMember $member): ?string
    {
        if ($member->user_id) {
            return $member->user_id;
        }

        if ($member->student_id) {
            $userId = User::where('tenant_id', $member->tenant_id)
                ->where('profile_id', $member->student_id)
                ->value('id');
            if ($userId) {
                return $userId;
            }
        }

        return null;
    }

    public function notifyMember(LibraryMember $member, string $eventKey, array $variables = []): void
    {
        $userId = $this->resolveUserId($member);
        if (! $userId) {
            return;
        }

        $variables += [
            'member_name' => $member->displayName(),
            'member_id' => $member->member_id,
        ];

        $this->notifications->trigger($member->tenant_id, $eventKey, $variables, [
            'user_ids' => [$userId],
        ]);
    }
}
