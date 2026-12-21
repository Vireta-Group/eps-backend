<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverAttendance;
use App\Models\DriverPayslip;
use App\Models\DriverSalaryComponent;
use App\Models\TransportExpense;
use App\Models\TransportRoute;
use App\Models\TransportTrip;
use App\Models\User;
use App\Models\VehicleRouteAssignment;
use App\Services\Notifications\NotificationEngine;
use App\Services\Accounting\AccountingLedgerService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Transport Management', description: 'Vehicles, drivers, routes, trips, fuel, maintenance, and transport finance.', weight: 80)]
class TransportStaffController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    // ── Driver Attendance ─────────────────────────────────────────

    public function indexAttendance(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $records = DriverAttendance::where('tenant_id', $tenant->id)
            ->when($request->query('driver_id'), fn ($q, $id) => $q->where('driver_id', $id))
            ->when($request->query('date'), fn ($q, $date) => $q->whereDate('attendance_date', $date))
            ->when($request->query('from') && $request->query('to'), function ($q) use ($request) {
                $q->whereBetween('attendance_date', [$request->query('from'), $request->query('to')]);
            })
            ->with(['driver:id,name_en,name_bn,phone_primary', 'trip:id,trip_code', 'alternativeDriver:id,name_en,name_bn'])
            ->orderByDesc('attendance_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $records,
        ]);
    }

    /**
     * Manual attendance mark (fingerprint বা manual)।
     * Absent হলে Transport Manager ও Admin কে alert + alternative driver suggestion।
     */
    public function markAttendance(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'driver_id' => ['required', 'uuid'],
            'attendance_date' => ['required', 'date'],
            'shift' => ['required', Rule::in(DriverAttendance::SHIFTS)],
            'status' => ['required', Rule::in([DriverAttendance::STATUS_PRESENT, DriverAttendance::STATUS_ABSENT])],
            'method' => ['nullable', Rule::in(DriverAttendance::METHODS)],
        ]);

        $driver = Driver::where('tenant_id', $tenant->id)->where('id', $validated['driver_id'])->firstOrFail();

        $record = DriverAttendance::updateOrCreate(
            [
                'driver_id' => $driver->id,
                'attendance_date' => $validated['attendance_date'],
                'shift' => $validated['shift'],
            ],
            $validated + [
                'tenant_id' => $tenant->id,
                'method' => $validated['method'] ?? 'manual',
                'marked_by' => $request->user()->id,
            ]
        );

        $suggestions = [];

        if ($validated['status'] === DriverAttendance::STATUS_ABSENT) {
            // Driver Absent হলে Alert (Transport Manager ও Admin)
            $this->notifications->trigger($tenant->id, 'transport.driver.absent', [
                'driver_name' => $driver->name_bn ?? $driver->name_en,
                'date' => $validated['attendance_date'],
                'shift' => $validated['shift'],
            ], $this->managerUserIds($tenant->id));

            // Alternative Driver Available কিনা
            $suggestions = $this->alternativeDrivers($tenant->id, $validated['attendance_date'], $validated['shift'], $driver->id);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Driver attendance marked.',
            'alternative_drivers' => $suggestions,
            'data' => $record->fresh(['driver:id,name_en,name_bn']),
        ], 201);
    }

    /** Alternative driver assign (absent driver এর বদলে)। */
    public function assignAlternativeDriver(Request $request, DriverAttendance $attendance): JsonResponse
    {
        if ($attendance->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($attendance->status !== DriverAttendance::STATUS_ABSENT) {
            return response()->json([
                'status' => 'error',
                'message' => 'Alternative driver can only be assigned against an absent record.',
            ], 422);
        }

        $validated = $request->validate([
            'alternative_driver_id' => ['required', 'uuid'],
        ]);

        Driver::where('tenant_id', $attendance->tenant_id)->where('id', $validated['alternative_driver_id'])->firstOrFail();

        $attendance->update(['alternative_driver_id' => $validated['alternative_driver_id']]);

        return response()->json([
            'status' => 'success',
            'message' => 'Alternative driver assigned.',
            'data' => $attendance->fresh(['driver:id,name_en,name_bn', 'alternativeDriver:id,name_en,name_bn']),
        ]);
    }

    // ── Salary Components ─────────────────────────────────────────

    public function indexSalaryComponents(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $components = DriverSalaryComponent::where('tenant_id', $tenant->id)
            ->when($request->query('driver_id'), fn ($q, $id) => $q->where('driver_id', $id))
            ->with('driver:id,name_en,name_bn,phone_primary')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $components,
        ]);
    }

    public function storeSalaryComponent(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'driver_id' => ['required', 'uuid'],
            'basic_salary' => ['required', 'numeric', 'min:0'],
            'trip_allowance_per_trip' => ['nullable', 'numeric', 'min:0'],
            'fuel_allowance_monthly' => ['nullable', 'numeric', 'min:0'],
            'mobile_allowance_monthly' => ['nullable', 'numeric', 'min:0'],
            'overtime_rate_per_trip' => ['nullable', 'numeric', 'min:0'],
            'night_allowance_per_trip' => ['nullable', 'numeric', 'min:0'],
            'festival_bonus' => ['nullable', 'numeric', 'min:0'],
            'advance_recovery_monthly' => ['nullable', 'numeric', 'min:0'],
        ]);

        $driver = Driver::where('tenant_id', $tenant->id)->where('id', $validated['driver_id'])->firstOrFail();

        $component = DriverSalaryComponent::updateOrCreate(
            ['driver_id' => $driver->id],
            $validated + [
                'tenant_id' => $tenant->id,
                'created_by' => $request->user()->id,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Driver salary structure saved.',
            'data' => $component,
        ], 201);
    }

    // ── Monthly Payslip ───────────────────────────────────────────

    public function indexPayslips(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $payslips = DriverPayslip::where('tenant_id', $tenant->id)
            ->when($request->query('driver_id'), fn ($q, $id) => $q->where('driver_id', $id))
            ->when($request->query('year'), fn ($q, $year) => $q->where('payslip_year', $year))
            ->when($request->query('month'), fn ($q, $month) => $q->where('payslip_month', $month))
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with('driver:id,name_en,name_bn,phone_primary')
            ->orderByDesc('payslip_year')
            ->orderByDesc('payslip_month')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $payslips,
        ]);
    }

    /**
     * Monthly payslip generate — trip count, attendance deduction,
     * traffic fine deduction, advance recovery সহ।
     */
    public function generatePayslip(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'driver_id' => ['required', 'uuid'],
            'year' => ['required', 'integer', 'min:2020'],
            'month' => ['required', 'integer', 'between:1,12'],
            'extra_trips' => ['nullable', 'integer', 'min:0'],
        ]);

        $driver = Driver::where('tenant_id', $tenant->id)->where('id', $validated['driver_id'])->firstOrFail();

        $components = DriverSalaryComponent::where('driver_id', $driver->id)->first();

        if (! $components) {
            return response()->json([
                'status' => 'error',
                'message' => 'Driver has no salary structure. Save salary components first.',
            ], 422);
        }

        $exists = DriverPayslip::where('driver_id', $driver->id)
            ->where('payslip_year', $validated['year'])
            ->where('payslip_month', $validated['month'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'Payslip for this month already exists.',
            ], 422);
        }

        // Trip stats — সেই মাসের completed trips
        $monthStart = now()->setYear($validated['year'])->setMonth($validated['month'])->startOfMonth();

        $trips = TransportTrip::where('tenant_id', $tenant->id)
            ->where('driver_id', $driver->id)
            ->where('status', TransportTrip::STATUS_COMPLETED)
            ->whereYear('trip_date', $validated['year'])
            ->whereMonth('trip_date', $validated['month'])
            ->get();

        $tripsCompleted = $trips->count();
        $nightTrips = $trips->filter(fn ($t) => $t->started_at && $t->started_at->format('H') >= 18)->count();
        $extraTrips = (int) ($validated['extra_trips'] ?? 0);

        // Attendance — absent day count
        $absentDays = DriverAttendance::where('driver_id', $driver->id)
            ->where('status', DriverAttendance::STATUS_ABSENT)
            ->whereYear('attendance_date', $validated['year'])
            ->whereMonth('attendance_date', $validated['month'])
            ->count();

        $dailyRate = (float) $components->basic_salary / 30;
        $attendanceDeduction = round($absentDays * $dailyRate, 2);

        // Traffic fine deduction (driver এর ভুলে হলে)
        $fineDeduction = (float) TransportExpense::where('tenant_id', $tenant->id)
            ->where('driver_id', $driver->id)
            ->where('expense_type', 'traffic_fine')
            ->where('deduct_from_driver', true)
            ->whereYear('expense_date', $validated['year'])
            ->whereMonth('expense_date', $validated['month'])
            ->sum('amount');

        $tripAllowance = round($tripsCompleted * (float) $components->trip_allowance_per_trip, 2);
        $overtimePay = round($extraTrips * (float) $components->overtime_rate_per_trip, 2);
        $nightAllowance = round($nightTrips * (float) $components->night_allowance_per_trip, 2);

        $gross = round(
            (float) $components->basic_salary + $tripAllowance
            + (float) $components->fuel_allowance_monthly
            + (float) $components->mobile_allowance_monthly
            + $overtimePay + $nightAllowance
            + (float) $components->festival_bonus,
            2
        );

        $deductions = round($attendanceDeduction + $fineDeduction + (float) $components->advance_recovery_monthly, 2);
        $net = round($gross - $deductions, 2);

        $payslip = DriverPayslip::create([
            'tenant_id' => $tenant->id,
            'driver_id' => $driver->id,
            'payslip_number' => 'DPS-' . $validated['year'] . str_pad($validated['month'], 2, '0', STR_PAD_LEFT) . '-' . strtoupper(Str::random(3)),
            'payslip_year' => $validated['year'],
            'payslip_month' => $validated['month'],
            'trips_completed' => $tripsCompleted,
            'extra_trips' => $extraTrips,
            'night_trips' => $nightTrips,
            'basic_salary' => $components->basic_salary,
            'trip_allowance' => $tripAllowance,
            'fuel_allowance' => $components->fuel_allowance_monthly,
            'mobile_allowance' => $components->mobile_allowance_monthly,
            'overtime_pay' => $overtimePay,
            'night_allowance' => $nightAllowance,
            'festival_bonus' => $components->festival_bonus,
            'attendance_deduction' => $attendanceDeduction,
            'traffic_fine_deduction' => $fineDeduction,
            'advance_recovery' => $components->advance_recovery_monthly,
            'gross_salary' => $gross,
            'total_deductions' => $deductions,
            'net_salary' => $net,
            'status' => DriverPayslip::STATUS_GENERATED,
            'created_by' => $request->user()->id,
        ]);

        // Driver Salary স্বয়ংক্রিয়ভাবে Expense এ record
        TransportExpense::create([
            'tenant_id' => $tenant->id,
            'expense_type' => 'driver_salary',
            'driver_id' => $driver->id,
            'expense_date' => $monthStart->endOfMonth()->toDateString(),
            'amount' => $gross,
            'description' => "Driver salary (payslip {$payslip->payslip_number})",
            'source' => 'auto_payroll',
            'source_reference_id' => $payslip->id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Payslip generated. Salary expense auto-recorded.',
            'data' => $payslip,
        ], 201);
    }

    /** Payslip payment record। */
    public function payPayslip(Request $request, DriverPayslip $payslip): JsonResponse
    {
        if ($payslip->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($payslip->status !== DriverPayslip::STATUS_GENERATED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a generated payslip can be paid.',
            ], 422);
        }

        $validated = $request->validate([
            'payment_method' => ['required', Rule::in(['cash', 'bank_transfer', 'bkash'])],
            'payment_reference' => ['nullable', 'string', 'max:100'],
        ]);

        $payslip->update([
            'status' => DriverPayslip::STATUS_PAID,
            'paid_at' => now(),
            'paid_by' => $request->user()->id,
            'payment_method' => $validated['payment_method'],
            'payment_reference' => $validated['payment_reference'] ?? null,
        ]);

        $payslip->refresh();
        app(AccountingLedgerService::class)->safeRecordDriverPayslipPayment($payslip);

        return response()->json([
            'status' => 'success',
            'message' => 'Payslip paid.',
            'data' => $payslip->fresh(),
        ]);
    }

    // ── Internals ─────────────────────────────────────────────────

    private function managerUserIds(string $tenantId): array
    {
        return User::where('tenant_id', $tenantId)
            ->where('user_status', 'active')
            ->where(function ($q) {
                $q->where('user_type', 'tenant_admin')
                    ->orWhereHas('roles', fn ($r) => $r->where('slug', 'transport_manager'));
            })
            ->pluck('id')
            ->all();
    }

    /** Alternative available driver — ওই shift এ present + কোনো route এ conflict নেই। */
    private function alternativeDrivers(string $tenantId, string $date, string $shift, ?string $excludeDriverId): array
    {
        return Driver::where('tenant_id', $tenantId)
            ->where('status', Driver::STATUS_ACTIVE)
            ->when($excludeDriverId, fn ($q, $id) => $q->where('id', '!=', $id))
            ->whereDoesntHave('attendances', fn ($q) => $q
                ->whereDate('attendance_date', $date)
                ->whereIn('shift', $shift === 'full_day' ? DriverAttendance::SHIFTS : [$shift, 'full_day'])
                ->where('status', DriverAttendance::STATUS_ABSENT))
            ->whereDoesntHave('routeAssignments', fn ($q) => $q
                ->where('status', 'active'))
            ->get(['id', 'name_en', 'name_bn', 'phone_primary'])
            ->values()
            ->all();
    }
}
