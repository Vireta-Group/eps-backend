<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\CanteenMealController;
use App\Models\CanteenMealBill;
use App\Models\CanteenMealSetting;
use App\Models\HostelAllocation;
use App\Models\Student;
use App\Models\Tenant;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Module 10 (Canteen §6) — মাসের শেষে প্রতিটি Resident Student এর Meal Bill Calculate:
 * "মাসের শেষে প্রতিটি Resident Student এর Meal Bill Calculate হবে।"
 * আগের মাসের bill generate করে (auto monthly)।
 */
class CanteenGenerateMealBills extends Command
{
    protected $signature = 'canteen:generate-meal-bills';

    protected $description = 'Canteen: monthly resident meal bill generation (previous month, draft status)';

    public function handle(): int
    {
        $summary = ['generated' => 0, 'skipped' => 0];

        // আগের মাস
        $monthStart = now()->subMonth()->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();

        foreach (Tenant::all() as $tenant) {
            $settings = CanteenMealController::mealSettings($tenant->id);

            // Resident students (active hostel allocation)
            $residents = HostelAllocation::where('tenant_id', $tenant->id)
                ->where('status', HostelAllocation::STATUS_ACTIVE)
                ->with('student:id,student_id,name_bn,name_en')
                ->get();

            foreach ($residents as $allocation) {
                $student = $allocation->student;

                if (! $student) {
                    continue;
                }

                $exists = CanteenMealBill::where('student_id', $student->id)
                    ->whereDate('bill_month', $monthStart->toDateString())
                    ->exists();

                if ($exists) {
                    $summary['skipped']++;
                    continue;
                }

                // Reflection এর বদলে controller এর private logic একইভাবে এখানে
                $this->buildBill($tenant->id, $student, $monthStart, $monthEnd, $settings);

                $summary['generated']++;
            }

            if ($residents->isNotEmpty()) {
                $this->info("[" . ($tenant->name_bn ?? $tenant->name_en) . "] residents: {$residents->count()}, bills: " . ($summary['generated'] - $this->generatedBefore));
            }

            $this->generatedBefore = $summary['generated'];
        }

        $this->info('Total — generated: ' . $summary['generated'] . ', skipped: ' . $summary['skipped']);

        return self::SUCCESS;
    }

    private int $generatedBefore = 0;

    /**
     * Meal bill build (controller এর buildMealBill এর মতোই — draft status)।
     */
    private function buildBill(string $tenantId, Student $student, Carbon $monthStart, Carbon $monthEnd, CanteenMealSetting $settings): void
    {
        $attendances = \App\Models\CanteenMealAttendance::where('student_id', $student->id)
            ->whereBetween('meal_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->get();

        $mealsTaken = $attendances->where('status', 'present')->count();
        $mealsMissed = $attendances->where('status', 'absent')->where('on_leave', false)->count();
        $mealsAvailable = $monthStart->daysInMonth * 4;

        $fixedRate = (float) $settings->fixed_monthly_rate;
        $perMealRate = (float) $settings->per_meal_rate;

        $mealCharge = match ($settings->billing_method) {
            'fixed_monthly' => $fixedRate,
            'attendance_based' => round($mealsTaken * $perMealRate, 2),
            'hybrid' => $fixedRate,
            default => round($mealsTaken * $perMealRate, 2),
        };

        // Hybrid: plan এর বাইরে extra meal (available এর বেশি খাওয়া) — extra POS spend যোগ হবে
        $extraMealCharge = 0.0;

        if ($settings->billing_method === 'hybrid') {
            $extraMeals = \App\Models\CanteenPosSale::where('tenant_id', $tenantId)
                ->where('status', \App\Models\CanteenPosSale::STATUS_COMPLETED)
                ->whereHas('wallet', fn ($q) => $q->where('student_id', $student->id))
                ->whereBetween('created_at', [$monthStart->copy()->startOfDay(), $monthEnd->copy()->endOfDay()])
                ->sum('wallet_paid');
            $extraMealCharge = round((float) $extraMeals, 2);
        }

        $absenceDeduction = (! $settings->absence_chargeable && $settings->billing_method !== 'attendance_based')
            ? round($mealsMissed * (float) $settings->absence_deduction_per_meal, 2)
            : 0.0;

        $guestCharge = (float) \App\Models\CanteenGuestMeal::where('host_student_id', $student->id)
            ->where('payment_status', '!=', 'paid')
            ->whereBetween('meal_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->sum('total_amount');

        $total = max(0, round($mealCharge - $absenceDeduction + $extraMealCharge + $guestCharge, 2));

        $bill = CanteenMealBill::create([
            'tenant_id' => $tenantId,
            'student_id' => $student->id,
            'bill_month' => $monthStart->toDateString(),
            'bill_method' => $settings->billing_method,
            'meals_available' => $mealsAvailable,
            'meals_taken' => $mealsTaken,
            'meals_missed' => $mealsMissed,
            'fixed_rate' => $fixedRate,
            'per_meal_rate' => $perMealRate,
            'meal_charge' => $mealCharge,
            'absence_deduction' => $absenceDeduction,
            'extra_meal_charge' => $extraMealCharge,
            'guest_meal_charge' => $guestCharge,
            'total_amount' => $total,
            'status' => CanteenMealBill::STATUS_DRAFT,
        ]);

        foreach ($attendances as $attendance) {
            \App\Models\CanteenMealBillItem::create([
                'tenant_id' => $tenantId,
                'meal_bill_id' => $bill->id,
                'meal_date' => $attendance->meal_date->toDateString(),
                'meal_type' => $attendance->meal_type,
                'status' => $attendance->on_leave ? 'on_leave' : $attendance->status,
                'amount' => $attendance->status === 'present' ? $perMealRate : 0,
            ]);
        }
    }
}
