<?php

namespace App\Services\Fee;

use App\Models\Employee;
use App\Models\FeeSetting;
use App\Models\Student;
use App\Models\StudentDiscount;
use App\Models\StudentParent;
use App\Models\Teacher;
use App\Models\TeacherSeparation;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class DiscountService
{
    /**
     * Sibling discount recalculation (একই Parent Account এ থাকলে Auto Detect).
     * Eldest gets no discount; 2nd/3rd/4th+ get configured percentages.
     * Sibling withdraw → discount recalculate.
     */
    public function recalculateSiblingDiscounts(string $tenantId): array
    {
        $settings = FeeSetting::firstOrCreate(['tenant_id' => $tenantId]);
        $rates = collect((array) ($settings->sibling_discounts ?? [
            ['position' => 2, 'percentage' => 10],
            ['position' => 3, 'percentage' => 20],
            ['position' => 4, 'percentage' => 30],
        ]));

        $today = Carbon::today()->toDateString();

        // Group active students by shared parent user
        $links = StudentParent::whereHas('student', fn ($q) => $q->where('tenant_id', $tenantId))
            ->get()
            ->groupBy('user_id');

        $created = 0;
        $updated = 0;
        $revoked = 0;

        foreach ($links as $parentId => $parentStudents) {
            $studentIds = $parentStudents->pluck('student_id')->unique()->values();

            $students = Student::whereIn('id', $studentIds)
                ->where('is_active', true)
                ->orderBy('date_of_birth')
                ->get(); // eldest (oldest DOB) first

            if ($students->count() < 2) {
                // Only child / withdrawn siblings → revoke existing sibling discounts
                foreach ($students as $student) {
                    $revoked += StudentDiscount::where('student_id', $student->id)
                        ->where('discount_category', StudentDiscount::CATEGORY_SIBLING)
                        ->where('status', '!=', StudentDiscount::STATUS_REVOKED)
                        ->update(['status' => StudentDiscount::STATUS_REVOKED]);
                }

                continue;
            }

            foreach ($students as $index => $student) {
                $position = $index + 1; // 1 = eldest

                $rate = $rates->firstWhere('position', min($position, 4));
                if ($position > 4) {
                    $rate = $rates->firstWhere('position', 4);
                }

                $existing = StudentDiscount::where('student_id', $student->id)
                    ->where('discount_category', StudentDiscount::CATEGORY_SIBLING)
                    ->where('status', '!=', StudentDiscount::STATUS_REVOKED)
                    ->first();

                if ($position === 1) {
                    // Eldest সন্তান Discount পাবে না
                    if ($existing) {
                        $existing->update(['status' => StudentDiscount::STATUS_REVOKED]);
                        $revoked++;
                    }

                    continue;
                }

                $percentage = $rate ? (float) $rate['percentage'] : 0;

                if ($percentage <= 0) {
                    continue;
                }

                if ($existing) {
                    if ((float) $existing->discount_value !== $percentage || $existing->sibling_position !== $position) {
                        $existing->update([
                            'discount_type' => StudentDiscount::DISCOUNT_PERCENTAGE,
                            'discount_value' => $percentage,
                            'sibling_position' => $position,
                            'status' => StudentDiscount::STATUS_ACTIVE,
                        ]);
                        $updated++;
                    }
                } else {
                    StudentDiscount::create([
                        'tenant_id' => $tenantId,
                        'student_id' => $student->id,
                        'discount_category' => StudentDiscount::CATEGORY_SIBLING,
                        'discount_type' => StudentDiscount::DISCOUNT_PERCENTAGE,
                        'discount_value' => $percentage,
                        'reason' => 'Sibling discount — position '.$position.' of '.$students->count(),
                        'start_date' => $today,
                        'sibling_position' => $position,
                        'status' => StudentDiscount::STATUS_ACTIVE,
                        'created_by' => null,
                    ]);
                    $created++;
                }
            }
        }

        return ['created' => $created, 'updated' => $updated, 'revoked' => $revoked];
    }

    /**
     * Staff-child discount recalculation.
     * Staff leaves job → discount expires after grace period (Grace Period নির্ধারণ).
     */
    public function recalculateStaffChildDiscounts(string $tenantId): array
    {
        $settings = FeeSetting::firstOrCreate(['tenant_id' => $tenantId]);
        $rates = collect((array) ($settings->staff_child_discounts ?? [
            ['staff_type' => 'teacher', 'percentage' => 50],
            ['staff_type' => 'admin_staff', 'percentage' => 30],
            ['staff_type' => 'support_staff', 'percentage' => 20],
        ]));

        $graceDays = (int) ($settings->staff_child_grace_days ?? 0);
        $today = Carbon::today();

        $discounts = StudentDiscount::where('tenant_id', $tenantId)
            ->where('discount_category', StudentDiscount::CATEGORY_STAFF_CHILD)
            ->where('status', '!=', StudentDiscount::STATUS_REVOKED)
            ->get();

        $expired = 0;
        $updated = 0;

        foreach ($discounts as $discount) {
            $isEmployed = true;
            $endDate = null;

            if ($discount->linked_staff_id) {
                if ($discount->linked_staff_type === 'teacher') {
                    $teacher = Teacher::find($discount->linked_staff_id);
                    $isEmployed = (bool) ($teacher?->is_active ?? false);

                    if (! $isEmployed) {
                        $separation = TeacherSeparation::where('teacher_id', $discount->linked_staff_id)
                            ->orderByDesc('created_at')
                            ->first();
                        $endDate = $separation?->last_working_date ?? null;
                    }
                } elseif ($discount->linked_staff_type === 'employee') {
                    $employee = Employee::find($discount->linked_staff_id);
                    $isEmployed = (bool) ($employee?->is_active ?? false);
                }
            }

            if ($isEmployed) {
                // still employed — ensure active
                if ($discount->status !== StudentDiscount::STATUS_ACTIVE) {
                    $discount->update(['status' => StudentDiscount::STATUS_ACTIVE]);
                    $updated++;
                }

                continue;
            }

            // Staff left: discount valid until end date + grace days
            $expireAt = $endDate ? Carbon::parse($endDate)->addDays($graceDays) : $today->copy();

            if ($today->gte($expireAt)) {
                $discount->update([
                    'status' => StudentDiscount::STATUS_EXPIRED,
                    'end_date' => $today->toDateString(),
                ]);
                $expired++;
            }
        }

        return ['expired' => $expired, 'updated' => $updated];
    }

    /**
     * Assign a staff-child discount to a student (Staff ও Student Link).
     */
    public function assignStaffChildDiscount(Student $student, string $staffType, string $staffId, string $userId): StudentDiscount
    {
        $settings = FeeSetting::firstOrCreate(['tenant_id' => $student->tenant_id]);
        $rates = collect((array) ($settings->staff_child_discounts ?? [
            ['staff_type' => 'teacher', 'percentage' => 50],
            ['staff_type' => 'admin_staff', 'percentage' => 30],
            ['staff_type' => 'support_staff', 'percentage' => 20],
        ]));

        $rate = $rates->firstWhere('staff_type', $staffType);
        $percentage = $rate ? (float) $rate['percentage'] : 0;

        return StudentDiscount::create([
            'tenant_id' => $student->tenant_id,
            'student_id' => $student->id,
            'discount_category' => StudentDiscount::CATEGORY_STAFF_CHILD,
            'discount_type' => StudentDiscount::DISCOUNT_PERCENTAGE,
            'discount_value' => $percentage,
            'reason' => 'Staff child discount ('.str_replace('_', ' ', $staffType).')',
            'start_date' => Carbon::today()->toDateString(),
            'linked_staff_id' => $staffId,
            'linked_staff_type' => $staffType === 'teacher' ? 'teacher' : 'employee',
            'grace_days' => (int) ($settings->staff_child_grace_days ?? 0),
            'status' => StudentDiscount::STATUS_ACTIVE,
            'approved_by' => $userId,
            'created_by' => $userId,
        ]);
    }
}
