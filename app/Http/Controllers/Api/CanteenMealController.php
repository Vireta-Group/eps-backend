<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Allergy;
use App\Models\BillItem;
use App\Models\CanteenDietChangeRequest;
use App\Models\CanteenDietProfile;
use App\Models\CanteenGuestMeal;
use App\Models\CanteenMealAttendance;
use App\Models\CanteenMealBill;
use App\Models\CanteenMealBillItem;
use App\Models\CanteenMealSetting;
use App\Models\CanteenPosSale;
use App\Models\CanteenWallet;
use App\Models\CanteenWalletTransaction;
use App\Models\HostelAllocation;
use App\Models\Student;
use App\Models\StudentFeeBill;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Canteen Management')]
class CanteenMealController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    private const MEAL_TYPES = ['breakfast', 'lunch', 'snacks', 'dinner'];

    /**
     * Consecutive meal miss count — Warden কে notification লাগবে।
     */
    private const CONSECUTIVE_MISS_THRESHOLD = 3;

    // ── ১. Meal Attendance ───────────────────────────────────────

    /**
     * Attendance নেওয়ার পদ্ধতি: QR Code Scan / Manual Mark / Fingerprint।
     * Present: খেয়েছে, Absent: খায়নি (কারণ নেওয়া যাবে)।
     */
    public function storeAttendance(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'meal_date' => ['required', 'date'],
            'meal_type' => ['required', Rule::in(self::MEAL_TYPES)],
            'attendance_method' => ['nullable', Rule::in(CanteenMealAttendance::METHODS)],
            'status' => ['required', Rule::in([CanteenMealAttendance::STATUS_PRESENT, CanteenMealAttendance::STATUS_ABSENT])],
            'absence_reason' => ['required_if:status,absent', 'nullable', 'string', 'max:255'],
            'on_leave' => ['nullable', 'boolean'],
            'special_diet_served' => ['nullable', 'boolean'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)
            ->where('id', $validated['student_id'])
            ->first();

        if (! $student) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student not found.',
            ], 422);
        }

        $exists = CanteenMealAttendance::where('student_id', $student->id)
            ->whereDate('meal_date', $validated['meal_date'])
            ->where('meal_type', $validated['meal_type'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'Attendance already recorded for this student + meal.',
            ], 422);
        }

        $attendance = CanteenMealAttendance::create([
            'tenant_id' => $tenant->id,
            'student_id' => $student->id,
            'meal_date' => $validated['meal_date'],
            'meal_type' => $validated['meal_type'],
            'attendance_method' => $validated['attendance_method'] ?? 'manual',
            'status' => $validated['status'],
            'absence_reason' => $validated['absence_reason'] ?? null,
            'on_leave' => $validated['on_leave'] ?? false,
            'marked_by' => $request->user()->id,
            'special_diet_served' => $validated['special_diet_served'] ?? false,
            'created_by' => $request->user()->id,
        ]);

        // Miss করলে Student কে Notification
        if ($validated['status'] === CanteenMealAttendance::STATUS_ABSENT && ! ($validated['on_leave'] ?? false)) {
            $this->notifications->trigger($tenant->id, 'canteen.meal.missed', [
                'student_name' => $student->name_bn ?? $student->name_en,
                'meal_type' => $this->mealLabel($validated['meal_type']),
                'meal_date' => Carbon::parse($validated['meal_date'])->format('d-m-Y'),
            ], ['student_ids' => [$student->id]]);

            // Special Meal Miss হলে Alert
            $dietProfile = CanteenDietProfile::where('student_id', $student->id)
                ->where('status', 'active')
                ->exists();

            if ($dietProfile) {
                $this->notifications->trigger($tenant->id, 'canteen.meal.special_missed', [
                    'student_name' => $student->name_bn ?? $student->name_en,
                    'meal_type' => $this->mealLabel($validated['meal_type']),
                    'meal_date' => Carbon::parse($validated['meal_date'])->format('d-m-Y'),
                ]);
            }

            // Consecutive Meal Miss → Warden কে Notification
            $consecutive = $this->consecutiveMissCount($student->id, $validated['meal_type'], Carbon::parse($validated['meal_date']));

            if ($consecutive >= self::CONSECUTIVE_MISS_THRESHOLD) {
                $this->notifications->trigger($tenant->id, 'canteen.meal.consecutive_missed', [
                    'student_name' => $student->name_bn ?? $student->name_en,
                    'meal_type' => $this->mealLabel($validated['meal_type']),
                    'consecutive_count' => $consecutive,
                ]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Meal attendance recorded.',
            'data' => $attendance,
        ], 201);
    }

    /**
     * Meal Count — প্রতিদিন কতজন কোন Meal নেবে (Kitchen কে Advance Notice)।
     */
    public function mealCountReport(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],
        ]);

        $from = $validated['from_date'] ?? today()->toDateString();
        $to = $validated['to_date'] ?? today()->toDateString();

        $counts = CanteenMealAttendance::where('tenant_id', $tenant->id)
            ->whereBetween('meal_date', [$from, $to])
            ->selectRaw("TO_CHAR(meal_date, 'YYYY-MM-DD') as day, meal_type, status, COUNT(*) as total")
            ->groupBy('day', 'meal_type', 'status')
            ->orderBy('day')
            ->get()
            ->groupBy('day')
            ->map(function ($dayGroup) {
                return $dayGroup->groupBy('meal_type')->map(function ($mealGroup) {
                    $present = (int) $mealGroup->where('status', CanteenMealAttendance::STATUS_PRESENT)->sum('total');
                    $absent = (int) $mealGroup->where('status', CanteenMealAttendance::STATUS_ABSENT)->sum('total');

                    return [
                        'present' => $present,
                        'absent' => $absent,
                        'total_marked' => $present + $absent,
                        'expected_meals' => $present, // Kitchen prepare count
                    ];
                });
            });

        return response()->json([
            'status' => 'success',
            'data' => [
                'from' => $from,
                'to' => $to,
                'days' => $counts,
            ],
        ]);
    }

    /**
     * আজকের meal attendance status (student self-view)।
     */
    public function studentMealStatus(Request $request, Student $student): JsonResponse
    {
        if ($student->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $date = $request->query('date', today()->toDateString());

        $attendances = CanteenMealAttendance::where('student_id', $student->id)
            ->whereDate('meal_date', $date)
            ->get(['meal_type', 'status', 'absence_reason', 'on_leave', 'special_diet_served']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'student' => $student->only(['id', 'student_id', 'name_bn', 'name_en']),
                'date' => $date,
                'meals' => collect(self::MEAL_TYPES)->map(function ($type) use ($attendances) {
                    $record = $attendances->firstWhere('meal_type', $type);

                    return [
                        'meal_type' => $type,
                        'recorded' => $record !== null,
                        'status' => $record?->status,
                        'absence_reason' => $record?->absence_reason,
                        'on_leave' => $record?->on_leave ?? false,
                    ];
                }),
            ],
        ]);
    }

    // ── ২. Special Diet ──────────────────────────────────────────

    /**
     * Diet Profile — Medical/Religious/Personal + Allergy থেকে Auto-link।
     */
    public function storeDietProfile(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'medical_restriction' => ['nullable', 'string', 'max:2000'], // Doctor Advised
            'religious_restriction' => ['nullable', Rule::in(CanteenDietProfile::RELIGIOUS_RESTRICTIONS)],
            'personal_preference' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'link_allergies' => ['nullable', 'boolean'], // Health Module auto-link
        ]);

        $student = Student::where('tenant_id', $tenant->id)
            ->where('id', $validated['student_id'])
            ->first();

        if (! $student) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student not found.',
            ], 422);
        }

        $exists = CanteenDietProfile::where('student_id', $student->id)->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'Diet profile already exists for this student — update it via change request.',
            ], 422);
        }

        // Allergy থেকে Auto-link (Health Module)
        $allergyLinked = false;
        $allergySummary = null;

        if ($validated['link_allergies'] ?? true) {
            $allergies = Allergy::where('student_id', $student->id)
                ->where('is_active', true)
                ->get();

            if ($allergies->isNotEmpty()) {
                $allergyLinked = true;
                $allergySummary = $allergies->map(fn ($a) => trim(($a->allergy_name ?? '') . ($a->severity ? " ({$a->severity})" : '')))
                    ->filter()
                    ->implode(', ');
            }
        }

        $profile = CanteenDietProfile::create([
            'tenant_id' => $tenant->id,
            'student_id' => $student->id,
            'medical_restriction' => $validated['medical_restriction'] ?? null,
            'religious_restriction' => $validated['religious_restriction'] ?? null,
            'personal_preference' => $validated['personal_preference'] ?? null,
            'allergy_linked' => $allergyLinked,
            'allergy_summary' => $allergySummary,
            'notes' => $validated['notes'] ?? null,
            'status' => 'active',
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Diet profile created.',
            'data' => $profile,
        ], 201);
    }

    /**
     * Kitchen Staff এর Dashboard এ Special Diet List — Student নাম + Room + Requirement।
     */
    public function kitchenDietList(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $date = $request->query('date', today()->toDateString());
        $mealType = $request->query('meal_type');

        $profiles = CanteenDietProfile::where('tenant_id', $tenant->id)
            ->where('status', 'active')
            ->whereHas('student', fn ($q) => $q->where('status', 'active'))
            ->with(['student:id,student_id,name_bn,name_en'])
            ->get();

        $list = $profiles->map(function ($profile) use ($date, $mealType) {
            // Hostel room number
            $allocation = HostelAllocation::where('student_id', $profile->student_id)
                ->where('status', HostelAllocation::STATUS_ACTIVE)
                ->with(['room:id,room_number', 'room.building:id,building_name'])
                ->first();

            $attendance = CanteenMealAttendance::where('student_id', $profile->student_id)
                ->when($mealType, fn ($q) => $q->where('meal_type', $mealType))
                ->whereDate('meal_date', $date)
                ->get();

            return [
                'student' => [
                    'name' => $profile->student?->name_bn ?? $profile->student?->name_en,
                    'student_id' => $profile->student?->student_id,
                    'room' => $allocation ? ($allocation->room?->building?->building_name . ' / Room ' . $allocation->room?->room_number) : null,
                ],
                'requirements' => [
                    'medical' => $profile->medical_restriction,
                    'religious' => $profile->religious_restriction,
                    'personal' => $profile->personal_preference,
                    'allergies' => $profile->allergy_linked ? $profile->allergy_summary : null,
                ],
                'meals_today' => $attendance->map(fn ($a) => [
                    'meal_type' => $a->meal_type,
                    'status' => $a->status,
                    'special_diet_served' => $a->special_diet_served,
                ]),
            ];
        })->values();

        return response()->json([
            'status' => 'success',
            'data' => [
                'date' => $date,
                'total_special_diet' => $list->count(),
                'list' => $list,
                'print_note' => 'Special Meal List Kitchen কে Print করে দেওয়া যাবে',
            ],
        ]);
    }

    /**
     * Special Meal Serve হলে Mark করা যাবে।
     */
    public function markSpecialServed(Request $request, CanteenMealAttendance $attendance): JsonResponse
    {
        if ($attendance->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $attendance->update(['special_diet_served' => true]);

        return response()->json([
            'status' => 'success',
            'message' => 'Special meal serve marked.',
            'data' => $attendance->fresh(),
        ]);
    }

    /**
     * Diet Change Request — Student/Parent করতে পারবে, Doctor Certificate প্রয়োজন হতে পারবে।
     */
    public function storeDietChangeRequest(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'requested_change' => ['required', 'string', 'max:2000'],
            'doctor_certificate_path' => ['nullable', 'string', 'max:255'],
            'effective_date' => ['required', 'date', 'after_or_equal:today'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)
            ->where('id', $validated['student_id'])
            ->first();

        if (! $student) {
            return response()->json([
                'status' => 'error',
                'message' => 'Student not found.',
            ], 422);
        }

        $profile = CanteenDietProfile::firstOrCreate(
            ['student_id' => $student->id],
            ['tenant_id' => $tenant->id, 'status' => 'active']
        );

        $pending = CanteenDietChangeRequest::where('student_id', $student->id)
            ->where('status', CanteenDietChangeRequest::STATUS_PENDING)
            ->exists();

        if ($pending) {
            return response()->json([
                'status' => 'error',
                'message' => 'A pending diet change request already exists for this student.',
            ], 422);
        }

        $changeRequest = CanteenDietChangeRequest::create([
            'tenant_id' => $tenant->id,
            'diet_profile_id' => $profile->id,
            'student_id' => $student->id,
            'requested_change' => $validated['requested_change'],
            'doctor_certificate_path' => $validated['doctor_certificate_path'] ?? null,
            'effective_date' => $validated['effective_date'],
            'status' => CanteenDietChangeRequest::STATUS_PENDING,
            'requested_by' => $request->user()->id,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Diet change request submitted for admin approval.',
            'data' => $changeRequest,
        ], 201);
    }

    /**
     * Admin Approve — Effective Date থেকে Apply হবে।
     */
    public function reviewDietChangeRequest(Request $request, CanteenDietChangeRequest $changeRequest): JsonResponse
    {
        if ($changeRequest->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject'])],
            'admin_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($changeRequest->status !== CanteenDietChangeRequest::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending requests can be reviewed.',
            ], 422);
        }

        if ($validated['action'] === 'reject') {
            $changeRequest->update([
                'status' => CanteenDietChangeRequest::STATUS_REJECTED,
                'admin_notes' => $validated['admin_notes'] ?? null,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Diet change request rejected.',
                'data' => $changeRequest->fresh(),
            ]);
        }

        DB::transaction(function () use ($changeRequest, $validated, $request) {
            $profile = $changeRequest->dietProfile;

            // Requested change apply — বর্তমান profile এ append + history record
            $profile->update([
                'personal_preference' => trim(($profile->personal_preference ? $profile->personal_preference . ' | ' : '') . $changeRequest->requested_change),
                'notes' => trim(($profile->notes ? $profile->notes . ' | ' : '') . 'Change applied from ' . now()->format('d-m-Y') . ' (effective ' . $changeRequest->effective_date->format('d-m-Y') . ')'),
            ]);

            $changeRequest->update([
                'status' => CanteenDietChangeRequest::STATUS_APPROVED,
                'admin_notes' => $validated['admin_notes'] ?? null,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Diet change approved — effective from ' . $changeRequest->effective_date->format('d-m-Y') . '.',
            'data' => $changeRequest->fresh()->load('dietProfile'),
        ]);
    }

    public function indexDietChangeRequests(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $requests = CanteenDietChangeRequest::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with(['student:id,student_id,name_bn,name_en'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $requests,
        ]);
    }

    // ── ৩. Guest Meal ────────────────────────────────────────────

    /**
     * Guest Meal — Pre-booking + Walk-in। Payment: Cash বা Host Student এর Wallet।
     */
    public function storeGuestMeal(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'guest_name' => ['required', 'string', 'max:150'],
            'host_student_id' => ['required', 'uuid'],
            'meal_type' => ['required', Rule::in(self::MEAL_TYPES)],
            'meal_date' => ['required', 'date'],
            'number_of_guests' => ['required', 'integer', 'min:1', 'max:20'],
            'special_requirement' => ['nullable', 'string', 'max:500'],
            'booking_type' => ['nullable', Rule::in(CanteenGuestMeal::BOOKING_TYPES)],
            'payment_method' => ['nullable', Rule::in(CanteenGuestMeal::PAYMENT_METHODS)],
            'pay_now' => ['nullable', 'boolean'], // walk-in হলে সাথে সাথে payment
        ]);

        $host = Student::where('tenant_id', $tenant->id)
            ->where('id', $validated['host_student_id'])
            ->first();

        if (! $host) {
            return response()->json([
                'status' => 'error',
                'message' => 'Host student not found.',
            ], 422);
        }

        $settings = $this->mealSettings($tenant->id);
        $perGuestPrice = (float) $settings->guest_meal_price;
        $total = round($perGuestPrice * $validated['number_of_guests'], 2);

        if ($perGuestPrice <= 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Guest meal price is not configured in meal settings.',
            ], 422);
        }

        $paymentMethod = $validated['payment_method'] ?? 'cash';
        $payNow = $validated['pay_now'] ?? (($validated['booking_type'] ?? 'pre_booked') === 'walk_in');

        $guestMeal = DB::transaction(function () use ($validated, $tenant, $request, $host, $perGuestPrice, $total, $paymentMethod, $payNow) {
            $wallet = null;
            $paid = false;
            $receiptNumber = null;

            if ($paymentMethod === 'host_wallet' && $payNow) {
                $wallet = CanteenWallet::where('student_id', $host->id)->first();

                if (! $wallet || (float) $wallet->balance < $total) {
                    abort(422, 'Host wallet not found or insufficient balance.');
                }

                CanteenWalletController::applyWalletDebit($wallet, $total, CanteenWalletTransaction::TXN_PURCHASE, 'wallet', 'GUEST-MEAL');
                $paid = true;
                $receiptNumber = 'GMR-' . now()->format('ymd') . '-' . strtoupper(Str::random(4));

                // Payment notification
                $this->notifications->trigger($tenant->id, 'canteen.pos.purchase', [
                    'amount' => number_format($total, 2),
                    'balance' => number_format((float) $wallet->fresh()->balance, 2),
                ], ['student_ids' => [$host->id]]);
            } elseif ($payNow) {
                $paid = true;
                $receiptNumber = 'GMR-' . now()->format('ymd') . '-' . strtoupper(Str::random(4));
            }

            return CanteenGuestMeal::create([
                'tenant_id' => $tenant->id,
                'guest_name' => $validated['guest_name'],
                'host_student_id' => $host->id,
                'meal_type' => $validated['meal_type'],
                'meal_date' => $validated['meal_date'],
                'number_of_guests' => $validated['number_of_guests'],
                'special_requirement' => $validated['special_requirement'] ?? null,
                'booking_type' => $validated['booking_type'] ?? 'pre_booked',
                'per_guest_price' => $perGuestPrice,
                'total_amount' => $total,
                'payment_method' => $paymentMethod,
                'wallet_id' => $wallet?->id,
                'payment_status' => $paid ? 'paid' : 'pending',
                'receipt_number' => $receiptNumber,
                'created_by' => $request->user()->id,
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => $guestMeal->payment_status === 'paid'
                ? 'Guest meal booked and paid — receipt generated.'
                : 'Guest meal booked — payment pending.',
            'data' => $guestMeal,
        ], 201);
    }

    public function indexGuestMeals(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $meals = CanteenGuestMeal::where('tenant_id', $tenant->id)
            ->when($request->query('meal_date'), fn ($q, $date) => $q->whereDate('meal_date', $date))
            ->when($request->query('payment_status'), fn ($q, $s) => $q->where('payment_status', $s))
            ->with(['hostStudent:id,student_id,name_bn,name_en'])
            ->orderByDesc('meal_date')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $meals,
        ]);
    }

    /**
     * Guest meal payment record (cash counter)।
     */
    public function payGuestMeal(Request $request, CanteenGuestMeal $guestMeal): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($guestMeal->tenant_id !== $tenant->id) {
            abort(404);
        }

        if ($guestMeal->payment_status === 'paid') {
            return response()->json([
                'status' => 'error',
                'message' => 'Guest meal is already paid.',
            ], 422);
        }

        $guestMeal = DB::transaction(function () use ($guestMeal, $tenant) {
            $receiptNumber = $guestMeal->receipt_number ?? ('GMR-' . now()->format('ymd') . '-' . strtoupper(Str::random(4)));
            $wallet = null;

            if ($guestMeal->payment_method === 'host_wallet') {
                $wallet = CanteenWallet::where('tenant_id', $tenant->id)
                    ->where('student_id', $guestMeal->host_student_id)
                    ->first();

                if (! $wallet || (float) $wallet->balance < (float) $guestMeal->total_amount) {
                    abort(422, 'Host wallet not found or insufficient balance.');
                }

                CanteenWalletController::applyWalletDebit(
                    $wallet,
                    (float) $guestMeal->total_amount,
                    CanteenWalletTransaction::TXN_PURCHASE,
                    'wallet',
                    'GUEST-MEAL'
                );

                $this->notifications->trigger($tenant->id, 'canteen.pos.purchase', [
                    'amount' => number_format((float) $guestMeal->total_amount, 2),
                    'balance' => number_format((float) $wallet->fresh()->balance, 2),
                ], ['student_ids' => [$guestMeal->host_student_id]]);
            }

            $guestMeal->update([
                'payment_status' => 'paid',
                'receipt_number' => $receiptNumber,
                'wallet_id' => $wallet?->id ?? $guestMeal->wallet_id,
            ]);

            return $guestMeal->fresh();
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Guest meal paid — receipt generated.',
            'data' => $guestMeal,
        ]);
    }

    // ── ৪. Monthly Meal Bill ─────────────────────────────────────

    /**
     * মাসের শেষে Meal Bill Calculate — Fixed / Attendance / Hybrid।
     * Bill Preview Student দেখতে পারবে।
     */
    public function generateMonthBills(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
            'student_ids' => ['nullable', 'array'], // specific হলে
            'student_ids.*' => ['uuid'],
        ]);

        $monthStart = Carbon::create($validated['year'], $validated['month'], 1)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $today = today();

        if ($monthEnd->greaterThan($today)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Cannot generate bills for a month that is not finished yet.',
            ], 422);
        }

        $settings = $this->mealSettings($tenant->id);

        // Resident students (active hostel allocation)
        $residents = HostelAllocation::where('tenant_id', $tenant->id)
            ->where('status', HostelAllocation::STATUS_ACTIVE)
            ->with(['student:id,student_id,name_bn,name_en'])
            ->get()
            ->when(! empty($validated['student_ids']), fn ($q) => $q->whereIn('student_id', $validated['student_ids']));

        $generated = 0;
        $skipped = 0;
        $results = [];

        foreach ($residents as $allocation) {
            $student = $allocation->student;

            if (! $student) {
                continue;
            }

            $exists = CanteenMealBill::where('student_id', $student->id)
                ->whereDate('bill_month', $monthStart->toDateString())
                ->exists();

            if ($exists) {
                $skipped++;
                continue;
            }

            $bill = $this->buildMealBill($tenant->id, $student, $monthStart, $monthEnd, $settings, $request->user()->id);

            if ($bill) {
                $generated++;
                $results[] = [
                    'student' => $student->name_bn ?? $student->name_en,
                    'meals_taken' => $bill->meals_taken,
                    'meals_missed' => $bill->meals_missed,
                    'total_amount' => $bill->total_amount,
                ];
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "{$generated} meal bill(s) generated, {$skipped} skipped (already exist).",
            'data' => [
                'bill_method' => $settings->billing_method,
                'generated' => $generated,
                'skipped' => $skipped,
                'bills' => $results,
            ],
        ], 201);
    }

    public function indexMealBills(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $bills = CanteenMealBill::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('bill_month'), fn ($q, $m) => $q->whereMonth('bill_month', Carbon::parse($m)->month)->whereYear('bill_month', Carbon::parse($m)->year))
            ->when($request->query('student_id'), fn ($q, $id) => $q->where('student_id', $id))
            ->with(['student:id,student_id,name_bn,name_en'])
            ->orderByDesc('bill_month')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $bills,
        ]);
    }

    /**
     * Bill Breakdown — প্রতিটি Meal এর Record (date, type, present/absent, amount)।
     */
    public function showMealBill(Request $request, CanteenMealBill $bill): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'bill' => $bill->load('student:id,student_id,name_bn,name_en'),
                'summary' => [
                    'meals_available' => $bill->meals_available,
                    'meals_taken' => $bill->meals_taken,
                    'meals_missed' => $bill->meals_missed,
                    'total_amount' => $bill->total_amount,
                ],
                'breakdown' => $bill->billItems()->orderBy('meal_date')->get(),
            ],
        ]);
    }

    /**
     * Bill Confirm হলে Fee Module এ Send হবে।
     */
    public function confirmMealBill(Request $request, CanteenMealBill $bill): JsonResponse
    {
        if ($bill->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($bill->status !== CanteenMealBill::STATUS_DRAFT) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only draft bills can be confirmed and sent to the Fee module.',
            ], 422);
        }

        if ((float) $bill->total_amount <= 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'Bill total is zero — nothing to send to Fee module.',
            ], 422);
        }

        $academicYear = AcademicYear::where('tenant_id', $bill->tenant_id)
            ->where('is_current', true)
            ->first();

        if (! $academicYear) {
            return response()->json([
                'status' => 'error',
                'message' => 'No current academic year is configured for this tenant.',
            ], 422);
        }

        $billMonth = (int) $bill->bill_month->format('n');
        $billYear = (int) $bill->bill_month->format('Y');

        $feeBillExists = StudentFeeBill::where('tenant_id', $bill->tenant_id)
            ->where('student_id', $bill->student_id)
            ->where('academic_year_id', $academicYear->id)
            ->where('bill_year', $billYear)
            ->where('bill_month', $billMonth)
            ->exists();

        if ($feeBillExists) {
            return response()->json([
                'status' => 'error',
                'message' => 'A fee bill already exists for this student and month.',
            ], 422);
        }

        $result = DB::transaction(function () use ($bill, $request, $academicYear, $billMonth, $billYear) {
            // Fee Module এ bill তৈরি
            $feeBill = StudentFeeBill::create([
                'tenant_id' => $bill->tenant_id,
                'bill_number' => 'ML-' . $bill->bill_month->format('ym') . '-' . strtoupper(Str::random(5)),
                'student_id' => $bill->student_id,
                'academic_year_id' => $academicYear->id,
                'bill_month' => $billMonth,
                'bill_year' => $billYear,
                'subtotal' => $bill->total_amount,
                'discount_amount' => 0,
                'fine_amount' => 0,
                'total_amount' => $bill->total_amount,
                'paid_amount' => 0,
                'due_amount' => $bill->total_amount,
                'due_date' => $bill->bill_month->copy()->addDays(15)->toDateString(),
                'status' => StudentFeeBill::STATUS_ISSUED,
                'generated_by' => $request->user()->id,
                'created_by' => $request->user()->id,
            ]);

            BillItem::create([
                'tenant_id' => $bill->tenant_id,
                'bill_id' => $feeBill->id,
                'fee_head_id' => null,
                'description' => 'Canteen Monthly Meal Bill (' . $bill->bill_month->format('F Y') . ') — ' . $bill->meals_taken . ' meals taken',
                'item_type' => 'meal',
                'amount' => $bill->total_amount,
                'created_by' => $request->user()->id,
            ]);

            $bill->update([
                'status' => CanteenMealBill::STATUS_SENT_TO_FEES,
                'confirmed_at' => now(),
                'confirmed_by' => $request->user()->id,
                'fee_bill_id' => $feeBill->bill_number,
            ]);

            return $feeBill;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Meal bill confirmed and sent to Fee Module.',
            'data' => [
                'meal_bill' => $bill->fresh(),
                'fee_bill_number' => $result->bill_number,
                'fee_bill_due_date' => $result->due_date->format('d-m-Y'),
            ],
        ]);
    }

    // ── ৫. Meal Settings ─────────────────────────────────────────

    public function showMealSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->mealSettings($tenant->id),
        ]);
    }

    /**
     * Admin Policy — কোন billing method, rate, absence rule, guest price।
     */
    public function updateMealSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'billing_method' => ['sometimes', 'required', Rule::in(CanteenMealSetting::BILLING_METHODS)],
            'fixed_monthly_rate' => ['sometimes', 'required', 'numeric', 'min:0'],
            'per_meal_rate' => ['sometimes', 'required', 'numeric', 'min:0'],
            'absence_deduction_per_meal' => ['sometimes', 'required', 'numeric', 'min:0'],
            'absence_chargeable' => ['sometimes', 'required', 'boolean'],
            'guest_meal_price' => ['sometimes', 'required', 'numeric', 'min:0'],
        ]);

        $settings = $this->mealSettings($tenant->id);
        $settings->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Meal settings updated.',
            'data' => $settings->fresh(),
        ]);
    }

    // ── shared static + helpers ──────────────────────────────────

    public static function mealSettings(string $tenantId): CanteenMealSetting
    {
        return CanteenMealSetting::firstOrCreate(['tenant_id' => $tenantId]);
    }

    private function buildMealBill(string $tenantId, Student $student, Carbon $monthStart, Carbon $monthEnd, CanteenMealSetting $settings, string $userId): ?CanteenMealBill
    {
        $attendances = CanteenMealAttendance::where('student_id', $student->id)
            ->whereBetween('meal_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->get();

        $mealsTaken = $attendances->where('status', CanteenMealAttendance::STATUS_PRESENT)->count();
        $mealsMissed = $attendances->where('status', CanteenMealAttendance::STATUS_ABSENT)
            ->where('on_leave', false)->count();

        // মাসের দিন × ৪ meal (available হিসেবে)
        $mealsAvailable = $monthStart->daysInMonth * count(self::MEAL_TYPES);

        $fixedRate = (float) $settings->fixed_monthly_rate;
        $perMealRate = (float) $settings->per_meal_rate;

        // Method অনুযায়ী charge
        $mealCharge = match ($settings->billing_method) {
            'fixed_monthly' => $fixedRate,
            'attendance_based' => round($mealsTaken * $perMealRate, 2),
            'hybrid' => $fixedRate, // fixed + extra meal charge আলাদা হিসাব
            default => round($mealsTaken * $perMealRate, 2),
        };

        // Hybrid: plan এর বাইরে extra meal (available এর বেশি খেলে হয় না — extra POS খরচ থেকে)
        $extraMealCharge = 0.0;

        if ($settings->billing_method === 'hybrid') {
            $extraMeals = CanteenPosSale::where('tenant_id', $tenantId)
                ->where('status', CanteenPosSale::STATUS_COMPLETED)
                ->whereHas('wallet', fn ($q) => $q->where('student_id', $student->id))
                ->whereBetween('created_at', [$monthStart->copy()->startOfDay(), $monthEnd->copy()->endOfDay()])
                ->sum('wallet_paid');
            $extraMealCharge = round((float) $extraMeals, 2);
        }

        // Guest Meal Addition (host হিসেবে, paid না হলে bill এ যাবে)
        $guestCharge = (float) CanteenGuestMeal::where('host_student_id', $student->id)
            ->where('payment_status', '!=', 'paid')
            ->whereBetween('meal_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->sum('total_amount');

        // Absence Deduction (নিয়ম থাকলে — miss করলে charge কম হবে)
        $absenceDeduction = 0.0;

        if (! $settings->absence_chargeable && $settings->billing_method !== 'attendance_based') {
            $absenceDeduction = round($mealsMissed * (float) $settings->absence_deduction_per_meal, 2);
        }

        $total = round($mealCharge - $absenceDeduction + $extraMealCharge + $guestCharge, 2);
        $total = max(0, $total);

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
            'created_by' => $userId,
        ]);

        // Bill Breakdown — প্রতিটি meal এর record
        foreach ($attendances as $attendance) {
            $amount = $attendance->status === CanteenMealAttendance::STATUS_PRESENT
                ? $perMealRate
                : 0;

            CanteenMealBillItem::create([
                'tenant_id' => $tenantId,
                'meal_bill_id' => $bill->id,
                'meal_date' => $attendance->meal_date->toDateString(),
                'meal_type' => $attendance->meal_type,
                'status' => $attendance->on_leave ? 'on_leave' : $attendance->status,
                'amount' => $amount,
                'created_by' => $userId,
            ]);
        }

        return $bill;
    }

    /**
     * Consecutive miss count (একই meal type, শেষ N দিন)।
     */
    private function consecutiveMissCount(string $studentId, string $mealType, Carbon $fromDate): int
    {
        $count = 0;

        for ($i = 0; $i < self::CONSECUTIVE_MISS_THRESHOLD + 1; $i++) {
            $date = $fromDate->copy()->subDays($i)->toDateString();

            $record = CanteenMealAttendance::where('student_id', $studentId)
                ->whereDate('meal_date', $date)
                ->where('meal_type', $mealType)
                ->first();

            if ($record && $record->status === CanteenMealAttendance::STATUS_ABSENT && ! $record->on_leave) {
                $count++;
            } else {
                break;
            }
        }

        return $count;
    }

    private function mealLabel(string $mealType): string
    {
        return match ($mealType) {
            'breakfast' => 'সকালের নাশতা',
            'lunch' => 'দুপুরের খাবার',
            'snacks' => 'বিকালের নাশতা',
            'dinner' => 'রাতের খাবার',
            default => $mealType,
        };
    }
}
