<?php

namespace App\Services\Fee;

use App\Models\AcademicYear;
use App\Models\BillItem;
use App\Models\FeeHead;
use App\Models\FeeNotification;
use App\Models\FeeSetting;
use App\Models\FeeStructure;
use App\Models\FeeWaiver;
use App\Models\Student;
use App\Models\StudentDiscount;
use App\Models\StudentFeeBill;
use App\Models\StudentFeeProfile;
use App\Models\StudentScholarship;
use App\Models\TransferCertificate;
use App\Services\Notifications\NotificationEngine;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BillGenerationService
{
    public function __construct(protected NotificationEngine $notifications) {}
    /**
     * Preview bills for a month without saving (generation-এর আগে Preview).
     *
     * @return array{count: int, bills: Collection, failures: array}
     */
    public function previewBills(string $tenantId, int $year, int $month): array
    {
        $computed = $this->computeForTenant($tenantId, $year, $month, preview: true);

        return [
            'count' => $computed['bills']->count(),
            'bills' => $computed['bills'],
            'failures' => $computed['failures'],
        ];
    }

    /**
     * Generate bills for a month (Auto/Manual Generate).
     *
     * @param  array<string>|null  $studentIds  Optional subset of students.
     * @return array{generated: int, failed: array, bill_ids: array}
     */
    public function generateBills(string $tenantId, int $year, int $month, string $userId, ?array $studentIds = null): array
    {
        $computed = $this->computeForTenant($tenantId, $year, $month, preview: false, studentIds: $studentIds);

        $generated = 0;
        $billIds = [];

        DB::transaction(function () use ($computed, $year, $month, $userId, &$generated, &$billIds) {
            foreach ($computed['bills'] as $studentId => $data) {
                $bill = $this->persistBill($computed['tenant_id'], $studentId, $data, $year, $month, $userId);
                $billIds[] = $bill->id;
                $generated++;

                // Bill notification (SMS template per requirements)
                $this->recordNotification($bill, FeeNotification::TYPE_BILL_GENERATED);
            }
        });

        if ($generated > 0) {
            $this->notifyBillsGenerated($tenantId, $billIds, $year, $month);
        }

        return [
            'generated' => $generated,
            'failed' => $computed['failures'],
            'bill_ids' => $billIds,
        ];
    }

    /**
     * Central Notification Hub — 'fee.bill.generated' event (Bill Generate → Parent)।
     * Transaction commit হওয়ার পরে call হয়; controller ও scheduled command দুটো থেকেই চলে।
     *
     * @param  array<int, string>  $billIds
     */
    protected function notifyBillsGenerated(string $tenantId, array $billIds, int $year, int $month): void
    {
        $monthName = Carbon::create($year, $month, 1)->format('F');

        $bills = StudentFeeBill::with('student')
            ->whereIn('id', $billIds)
            ->get();

        foreach ($bills as $bill) {
            $this->notifications->trigger($tenantId, 'fee.bill.generated', [
                'student_name' => $bill->student?->name_bn ?? $bill->student?->name_en,
                'month' => $monthName,
                'amount' => number_format((float) $bill->total_amount, 2),
                'due_date' => optional($bill->due_date)->format('d-m-Y'),
            ], [
                'student_ids' => [$bill->student_id],
            ]);
        }
    }

    /**
     * Compute bill data for all eligible active students of the tenant.
     *
     * @return array{tenant_id: string, academic_year: AcademicYear, settings: FeeSetting, bills: Collection<int, array>, failures: array}
     */
    protected function computeForTenant(string $tenantId, int $year, int $month, bool $preview, ?array $studentIds = null): array
    {
        $academicYear = AcademicYear::where('tenant_id', $tenantId)
            ->where('is_current', true)
            ->first();

        if (! $academicYear) {
            return ['tenant_id' => $tenantId, 'academic_year' => null, 'settings' => null, 'bills' => collect(), 'failures' => [[
                'reason' => 'No current academic year found.',
            ]]];
        }

        $settings = $this->getSettings($tenantId);

        $structure = FeeStructure::where('tenant_id', $tenantId)
            ->where('academic_year_id', $academicYear->id)
            ->where('status', FeeStructure::STATUS_PUBLISHED)
            ->first();

        if (! $structure) {
            return ['tenant_id' => $tenantId, 'academic_year' => $academicYear, 'settings' => $settings, 'bills' => collect(), 'failures' => [[
                'reason' => 'No published fee structure for the current academic year.',
            ]]];
        }

        $items = FeeStructureService::resolveItems($tenantId, $structure->id, $year, $month);

        $students = Student::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->when($studentIds, fn ($q) => $q->whereIn('id', $studentIds))
            ->with(['currentAcademic.schoolClass', 'currentAcademic.schoolSection'])
            ->get();

        $existing = StudentFeeBill::where('tenant_id', $tenantId)
            ->where('academic_year_id', $academicYear->id)
            ->where('bill_year', $year)
            ->where('bill_month', $month)
            ->pluck('student_id');

        $bills = collect();
        $failures = [];

        foreach ($students as $student) {
            if ($existing->contains($student->id)) {
                $failures[] = ['student_id' => $student->id, 'student_id_no' => $student->student_id, 'reason' => 'Bill already exists for this month.'];

                continue;
            }

            $academic = $student->currentAcademic;

            if (! $academic || ! $academic->schoolClass) {
                $failures[] = ['student_id' => $student->id, 'student_id_no' => $student->student_id, 'reason' => 'No current class/section assignment.'];

                continue;
            }

            $bills->put($student->id, $this->computeBillForStudent(
                $student,
                $academicYear,
                $settings,
                $items,
                $year,
                $month
            ));
        }

        return [
            'tenant_id' => $tenantId,
            'academic_year' => $academicYear,
            'settings' => $settings,
            'bills' => $bills,
            'failures' => $failures,
        ];
    }

    /**
     * Compute a single student's bill: fee items, discounts, proration, carry forward.
     */
    public function computeBillForStudent(
        Student $student,
        AcademicYear $academicYear,
        FeeSetting $settings,
        Collection $items,
        int $year,
        int $month
    ): array {
        $academic = $student->currentAcademic;
        $section = $academic->schoolSection;
        $shift = $section?->shift;
        $classId = $academic->school_class_id;
        $sectionId = $academic->school_section_id;

        $profile = StudentFeeProfile::where('student_id', $student->id)->first();

        // Class-scoped heads (tuition, lab, custom): one rate per head — most specific match
        $scopeResolved = FeeStructureService::resolveApplicable($items, $classId, $sectionId, $shift);

        $applicable = collect();

        foreach ($scopeResolved as $item) {
            $head = $item['head'];

            if ($head->head_type === FeeHead::TYPE_TUITION) {
                if ($item['frequency'] === FeeHead::FREQUENCY_MONTHLY) {
                    $applicable->push($item);
                }

                continue;
            }

            if (in_array($head->head_type, [FeeHead::TYPE_TRANSPORT, FeeHead::TYPE_RESIDENTIAL, FeeHead::TYPE_MEAL])) {
                continue; // handled below via student fee profile
            }

            if ($item['frequency'] === FeeHead::FREQUENCY_MONTHLY || $item['frequency'] === FeeHead::FREQUENCY_YEARLY) {
                $applicable->push($item);
            }
        }

        // Transport fee: auto-added when student opted in (Monthly Bill এ স্বয়ংক্রিয়ভাবে যোগ হবে)
        if ($profile?->transport_opt_in) {
            $transportItems = $items->filter(fn ($item) => $item['head_type'] === FeeHead::TYPE_TRANSPORT);

            if ($profile->transport_fee_head_id) {
                $transportItems = $transportItems->filter(fn ($item) => $item['head_id'] === $profile->transport_fee_head_id);
            }

            foreach ($transportItems as $item) {
                if ($profile->transport_fee_override !== null && $profile->transport_fee_override !== '') {
                    $item['amount'] = (float) $profile->transport_fee_override;
                }
                $applicable->push($item);
            }
        }

        // Residential fee: applies when student is residential (Room Allocate হলে Fee Bill এ যোগ হবে)
        if ($profile && $profile->residential_status === StudentFeeProfile::RESIDENTIAL_RESIDENTIAL) {
            $residential = $items->filter(fn ($item) => $item['head_type'] === FeeHead::TYPE_RESIDENTIAL);

            // Room-type specific rates take precedence over generic rates (per head)
            $residential = $this->pickSpecificOverGeneric($residential, 'room_type', $profile->room_type);

            foreach ($residential as $item) {
                $applicable->push($item);
            }
        }

        // Meal fee: applies per student meal plan
        if ($profile && $profile->meal_plan !== StudentFeeProfile::MEAL_NO_MEAL) {
            $meals = $items->filter(fn ($item) => $item['head_type'] === FeeHead::TYPE_MEAL);

            // Plan-specific rates take precedence over generic rates (per head)
            $meals = $this->pickSpecificOverGeneric($meals, 'meal_plan', $profile->meal_plan);

            foreach ($meals as $item) {
                $applicable->push($item);
            }
        }

        $applicable = $applicable->values();

        $billItems = [];
        $subtotal = 0.0;

        foreach ($applicable as $item) {
            $amount = (float) $item['amount'];
            $isProrated = false;
            $prorationNote = null;

            if ($item['frequency'] === FeeHead::FREQUENCY_MONTHLY) {
                $proration = $this->calculateProration($student, $settings, $year, $month);

                if ($proration !== null && $proration['factor'] < 1.0) {
                    $isProrated = true;
                    $prorationNote = $proration['note'];
                    $amount = round($amount * $proration['factor'], 2);
                }
            }

            $description = $item['head']->head_name.($item['section_id'] ? ' ('.$item['section_name'].')' : '');
            $billItems[] = [
                'fee_head_id' => $item['head']->id,
                'description' => $description,
                'item_type' => BillItem::TYPE_FEE,
                'amount' => $amount,
                'discount_amount' => 0.0,
                'fine_amount' => 0.0,
                'is_prorated' => $isProrated,
                'proration_note' => $prorationNote,
            ];
            $subtotal += $amount;
        }

        // Discounts: scholarships + discounts + approved temporary waivers
        $appliedWaiverIds = [];
        $discountAmount = $this->calculateDiscounts($student, $billItems, $year, $month, $settings, $subtotal, $appliedWaiverIds);

        // Carry forward previous unpaid bills
        $carryForward = 0.0;
        if ($settings->carry_forward_enabled) {
            $carryForward = (float) StudentFeeBill::where('student_id', $student->id)
                ->where('status', '!=', StudentFeeBill::STATUS_PAID)
                ->where('status', '!=', StudentFeeBill::STATUS_CANCELLED)
                ->where(function ($q) use ($year, $month) {
                    $q->where('bill_year', '<', $year)
                        ->orWhere(function ($q2) use ($year, $month) {
                            $q2->where('bill_year', $year)->where('bill_month', '<', $month);
                        });
                })
                ->sum('due_amount');
        }

        $fineAmount = 0.0; // calculated by LateFineService
        $total = round($subtotal - $discountAmount + $carryForward, 2);

        return [
            'student' => $student,
            'academic_year_id' => $academicYear->id,
            'school_class_id' => $classId,
            'school_section_id' => $sectionId,
            'bill_items' => $billItems,
            'subtotal' => round($subtotal, 2),
            'discount_amount' => round($discountAmount, 2),
            'fine_amount' => $fineAmount,
            'carry_forward_amount' => $carryForward,
            'total_amount' => $total,
            'due_amount' => $total,
            'paid_amount' => 0.0,
            'is_prorated' => collect($billItems)->contains(fn ($i) => $i['is_prorated']),
            'due_date' => $this->resolveDueDate($year, $month, $settings),
            'applied_waiver_ids' => $appliedWaiverIds,
        ];
    }

    /**
     * Proration for mid-month admission or mid-month TC (মাসের মাঝখানে ভর্তি/TC হলে).
     *
     * @return array{factor: float, note: string}|null
     */
    protected function calculateProration(Student $student, FeeSetting $settings, int $year, int $month): ?array
    {
        $monthStart = Carbon::create($year, $month, 1)->startOfDay();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $today = Carbon::today();

        $chargeFrom = null;
        $chargeTo = null;

        // Mid-month admission → charge from admission date
        if ($student->admission_date && $student->admission_date->gte($monthStart) && $student->admission_date->lte($monthEnd)) {
            $chargeFrom = $student->admission_date->copy();
        }

        // Mid-month TC → charge up to TC date (remaining দিনের Fee নেওয়া হবে না)
        $tc = TransferCertificate::where('student_id', $student->id)
            ->whereDate('issue_date', '>=', $monthStart)
            ->whereDate('issue_date', '<=', $monthEnd)
            ->orderByDesc('issue_date')
            ->first();

        if ($tc) {
            $chargeTo = $tc->issue_date->copy();
        }

        if ($chargeFrom === null && $chargeTo === null) {
            return null; // full month
        }

        $from = $chargeFrom ?? $monthStart;
        $to = min($chargeTo ?? $monthEnd, $monthEnd, $today->gt($monthEnd) ? $monthEnd : $today);

        if ($to->lt($from)) {
            $to = $from;
        }

        if ($settings->proration_basis === FeeSetting::PRORATION_WORKING_DAYS) {
            $totalDays = $this->countWorkingDays($monthStart, $monthEnd);
            $chargeDays = $this->countWorkingDays($from, $to);
        } else {
            $totalDays = $monthStart->diffInDays($monthEnd) + 1;
            $chargeDays = $from->diffInDays($to) + 1;
        }

        $totalDays = max($totalDays, 1);
        $factor = round($chargeDays / $totalDays, 4);

        $notes = [];
        if ($chargeFrom) {
            $notes[] = 'Admission on '.$chargeFrom->toDateString();
        }
        if ($chargeTo) {
            $notes[] = 'TC issued on '.$chargeTo->toDateString();
        }

        return [
            'factor' => $factor,
            'note' => 'Prorated ('.$chargeDays.'/'.$totalDays.' days): '.implode('; ', $notes),
        ];
    }

    protected function countWorkingDays(CarbonInterface $from, CarbonInterface $to): int
    {
        $days = 0;
        $cursor = $from->copy();

        while ($cursor->lte($to)) {
            if (! $cursor->isWeekend()) {
                $days++;
            }
            $cursor->addDay();
        }

        return $days;
    }

    /**
     * Apply scholarships, discounts and approved waivers; enforce the max total discount cap.
     *
     * @param  array<string>  $appliedWaiverIds  Output: waiver IDs consumed by this bill.
     */
    protected function calculateDiscounts(Student $student, array &$billItems, int $year, int $month, FeeSetting $settings, float $subtotal, array &$appliedWaiverIds): float
    {
        $today = Carbon::today()->toDateString();

        $scholarshipIds = StudentScholarship::where('student_id', $student->id)
            ->where('status', StudentScholarship::STATUS_ACTIVE)
            ->whereDate('start_date', '<=', $today)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $today))
            ->pluck('scholarship_id');

        $scholarships = \App\Models\Scholarship::whereIn('id', $scholarshipIds)
            ->where('is_active', true)
            ->get();

        $discounts = StudentDiscount::where('student_id', $student->id)
            ->where('status', StudentDiscount::STATUS_ACTIVE)
            ->whereDate('start_date', '<=', $today)
            ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $today))
            ->get();

        // Approved temporary waiver for this month / unapplied full-partial waivers
        $waivers = FeeWaiver::where('student_id', $student->id)
            ->where('status', FeeWaiver::STATUS_APPROVED)
            ->where(function ($q) use ($year, $month) {
                $q->whereJsonContains('waiver_months', sprintf('%04d-%02d', $year, $month))
                    ->orWhereNull('applied_bill_id');
            })
            ->get();

        $totalDiscount = 0.0;
        $modifiers = collect();

        foreach ($scholarships as $s) {
            $modifiers->push(['type' => $s->discount_type, 'value' => (float) $s->discount_value, 'heads' => $s->applicable_heads]);
        }

        foreach ($discounts as $d) {
            $modifiers->push(['type' => $d->discount_type, 'value' => (float) $d->discount_value, 'heads' => $d->applicable_heads]);
        }

        foreach ($waivers as $w) {
            $heads = null;
            $type = $w->waiver_type === FeeWaiver::TYPE_FULL ? 'full_waiver' : ($w->waiver_percentage !== null ? 'percentage' : 'fixed_amount');
            $value = $w->waiver_percentage !== null ? (float) $w->waiver_percentage : (float) ($w->waiver_amount ?? 0);
            $modifiers->push(['type' => $type, 'value' => $value, 'heads' => $heads]);
            $appliedWaiverIds[] = $w->id;
        }

        foreach ($billItems as $index => $item) {
            $itemDiscount = 0.0;
            $amount = (float) $item['amount'];

            foreach ($modifiers as $m) {
                if ($m['heads'] !== null && ! in_array($item['fee_head_id'], $m['heads'])) {
                    continue; // head not applicable
                }

                if ($amount <= 0) {
                    continue;
                }

                switch ($m['type']) {
                    case 'full_waiver':
                        $itemDiscount = $amount;

                        break 2;
                    case 'percentage':
                        $itemDiscount += $amount * ($m['value'] / 100);

                        break;
                    case 'fixed_amount':
                        $itemDiscount += min($m['value'], $amount);

                        break;
                }
            }

            $itemDiscount = min($itemDiscount, $amount);
            $billItems[$index]['discount_amount'] = round($itemDiscount, 2);
            $totalDiscount += $itemDiscount;
        }

        // Maximum total discount limit (একজন Student এর Maximum Total Discount)
        $cap = (float) ($settings->max_total_discount_percentage ?? 100);
        if ($cap < 100 && $subtotal > 0 && $totalDiscount > $subtotal * ($cap / 100)) {
            $ratio = ($subtotal * ($cap / 100)) / $totalDiscount;
            $totalDiscount = 0.0;

            foreach ($billItems as $index => $item) {
                $capped = round((float) $item['discount_amount'] * $ratio, 2);
                $billItems[$index]['discount_amount'] = $capped;
                $totalDiscount += $capped;
            }
        }

        return round(min($totalDiscount, $subtotal), 2);
    }

    /**
     * For per-head rates with an optional dimension (room_type / meal_plan):
     * when a rate matching the student's dimension exists, generic (dimension-less) rates are skipped.
     *
     * @param  Collection<int, array>  $items
     */
    protected function pickSpecificOverGeneric(Collection $items, string $dimension, ?string $value): Collection
    {
        return $items
            ->filter(function ($item) use ($dimension, $value) {
                // Non-matching specific rates are excluded
                if ($item[$dimension] !== null && $value !== null && $item[$dimension] !== $value) {
                    return false;
                }

                return true;
            })
            ->groupBy('head_id')
            ->map(function ($group) use ($dimension, $value) {
                $specific = $group->filter(fn ($i) => $i[$dimension] !== null && $value !== null && $i[$dimension] === $value);

                return $specific->isNotEmpty() ? $specific : $group->filter(fn ($i) => $i[$dimension] === null);
            })
            ->flatten()
            ->values();
    }

    protected function resolveDueDate(int $year, int $month, FeeSetting $settings): Carbon
    {
        $dueDay = min(max((int) $settings->due_day, 1), 31);
        $due = Carbon::create($year, $month, 1)->setDay(min($dueDay, Carbon::create($year, $month, 1)->daysInMonth));

        return $due;
    }

    /**
     * Persist a computed bill and its items.
     */
    protected function persistBill(string $tenantId, string $studentId, array $data, int $year, int $month, string $userId): StudentFeeBill
    {
        $bill = StudentFeeBill::create([
            'tenant_id' => $tenantId,
            'bill_number' => $this->nextBillNumber($tenantId, $year, $month),
            'student_id' => $studentId,
            'academic_year_id' => $data['academic_year_id'],
            'bill_month' => $month,
            'bill_year' => $year,
            'school_class_id' => $data['school_class_id'],
            'school_section_id' => $data['school_section_id'],
            'subtotal' => $data['subtotal'],
            'discount_amount' => $data['discount_amount'],
            'fine_amount' => $data['fine_amount'],
            'carry_forward_amount' => $data['carry_forward_amount'],
            'total_amount' => $data['total_amount'],
            'paid_amount' => $data['paid_amount'],
            'due_amount' => $data['due_amount'],
            'due_date' => $data['due_date']->toDateString(),
            'status' => StudentFeeBill::STATUS_ISSUED,
            'is_prorated' => $data['is_prorated'],
            'generated_by' => $userId,
            'created_by' => $userId,
        ]);

        foreach ($data['bill_items'] as $item) {
            BillItem::create([
                'tenant_id' => $tenantId,
                'bill_id' => $bill->id,
                'fee_head_id' => $item['fee_head_id'],
                'description' => $item['description'],
                'item_type' => $item['item_type'],
                'amount' => $item['amount'],
                'discount_amount' => $item['discount_amount'],
                'fine_amount' => $item['fine_amount'] ?? 0,
                'is_prorated' => $item['is_prorated'],
                'proration_note' => $item['proration_note'],
                'created_by' => $userId,
            ]);
        }

        // Carry forward shown as a separate bill item (নতুন Bill এ আলাদাভাবে দেখাবে)
        if ($data['carry_forward_amount'] > 0) {
            BillItem::create([
                'tenant_id' => $tenantId,
                'bill_id' => $bill->id,
                'description' => 'Carry forward (previous unpaid bills)',
                'item_type' => BillItem::TYPE_CARRY_FORWARD,
                'amount' => $data['carry_forward_amount'],
                'created_by' => $userId,
            ]);
        }

        // Mark consumed waivers as applied so they don't repeat on future bills
        if (! empty($data['applied_waiver_ids'])) {
            FeeWaiver::whereIn('id', $data['applied_waiver_ids'])
                ->whereNull('applied_bill_id')
                ->update(['applied_bill_id' => $bill->id]);
        }

        return $bill;
    }

    /**
     * Bill number: BILL-YYYYMM-#### (unique per tenant).
     */
    protected function nextBillNumber(string $tenantId, int $year, int $month): string
    {
        $prefix = 'BILL-'.$year.str_pad((string) $month, 2, '0', STR_PAD_LEFT).'-';
        $last = StudentFeeBill::where('tenant_id', $tenantId)
            ->where('bill_number', 'like', $prefix.'%')
            ->orderByDesc('bill_number')
            ->value('bill_number');

        $seq = $last ? ((int) substr($last, -4)) + 1 : 1;

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }

    protected function getSettings(string $tenantId): FeeSetting
    {
        return FeeSetting::firstOrCreate(
            ['tenant_id' => $tenantId],
            ['created_by' => null]
        );
    }

    /**
     * Record a bill notification (queued for SMS/push/email/WhatsApp dispatch).
     */
    public function recordNotification(StudentFeeBill $bill, string $type, ?string $content = null): void
    {
        if ($content === null && $type === FeeNotification::TYPE_BILL_GENERATED) {
            $studentName = $bill->student?->name_bn ?? $bill->student?->name_en ?? '';
            $content = "আপনার সন্তান {$studentName} এর ".$bill->bill_month.'/'.$bill->bill_year." মাসের ফি বিল: ৳".number_format((float) $bill->total_amount, 2).'. Due Date: '.$bill->due_date->format('d-m-Y').'.';
        }

        FeeNotification::create([
            'tenant_id' => $bill->tenant_id,
            'student_id' => $bill->student_id,
            'bill_id' => $bill->id,
            'notification_type' => $type,
            'channel' => FeeNotification::CHANNEL_SMS,
            'content' => $content,
            'status' => FeeNotification::STATUS_QUEUED,
        ]);
    }

}
