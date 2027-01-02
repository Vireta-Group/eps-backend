<?php

namespace App\Services\StudentPortal;

use App\Models\AdmitCard;
use App\Models\AttendancePeriod;
use App\Models\CanteenWallet;
use App\Models\ClassRoutine;
use App\Models\ExamSchedule;
use App\Models\ExamSeatingPlan;
use App\Models\FeeBlock;
use App\Models\Holiday;
use App\Models\HomeworkAssignment;
use App\Models\HomeworkSubmission;
use App\Models\LibraryFine;
use App\Models\LibraryMember;
use App\Models\Student;
use App\Models\StudentAttendance;
use App\Models\StudentFeeBill;
use App\Services\Exam\AdmitCardService;
use App\Services\Notifications\NotificationEngine;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentPortalService
{
    public const MIN_ATTENDANCE_PERCENT = 75.0;

    public const DAY_NAMES = [
        0 => 'Sunday',
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
    ];

    public const DAY_NAMES_BN = [
        0 => 'রবিবার',
        1 => 'সোমবার',
        2 => 'মঙ্গলবার',
        3 => 'বুধবার',
        4 => 'বৃহস্পতিবার',
        5 => 'শুক্রবার',
        6 => 'শনিবার',
    ];

    public const MOTIVATIONAL_QUOTES = [
        ['text' => 'শিক্ষাই জাতির মেরুদণ্ড — আজকের পরিশ্রমই আগামীকালের সাফল্য।', 'author' => 'শিক্ষা'],
        ['text' => 'Success is the sum of small efforts repeated day in and day out.', 'author' => 'Robert Collier'],
        ['text' => 'নিয়মিত অধ্যবসায়ই সফলতার চাবিকাঠি।', 'author' => 'প্রেরণা'],
        ['text' => 'Every expert was once a beginner. Keep learning.', 'author' => 'Inspiration'],
        ['text' => 'আগামীকালের স্বপ্ন আজকের পড়াশোনায় শুরু হয়।', 'author' => 'প্রেরণা'],
        ['text' => 'Believe you can and you are halfway there.', 'author' => 'Theodore Roosevelt'],
        ['text' => 'জ্ঞানই আলো, শিক্ষাই মুক্তির পথ।', 'author' => 'শিক্ষা'],
    ];

    public function __construct(
        protected AdmitCardService $admitCards,
        protected NotificationEngine $notifications
    ) {
    }

    public function meta(Student $student): array
    {
        $ctx = $this->context($student);
        $now = $this->now($student);

        return [
            'student' => $this->studentPayload($ctx['student'], $ctx),
            'academic' => $this->academicPayload($ctx),
            'today' => [
                'date' => $now->toDateString(),
                'day_name' => self::DAY_NAMES[$now->dayOfWeek] ?? '',
                'day_name_bn' => self::DAY_NAMES_BN[$now->dayOfWeek] ?? '',
                'time' => $now->format('H:i'),
                'timezone' => $ctx['tenant']?->timezone ?: config('app.timezone', 'UTC'),
            ],
            'portal_sections' => [
                ['key' => 'dashboard', 'label' => 'Academic Dashboard'],
                ['key' => 'routine', 'label' => 'Class Routine'],
                ['key' => 'attendance', 'label' => 'Attendance'],
                ['key' => 'exams', 'label' => 'Upcoming Exam'],
                ['key' => 'homework', 'label' => 'Homework Due'],
            ],
            'phase' => 1,
        ];
    }

    public function dashboard(Student $student): array
    {
        $ctx = $this->context($student);
        $now = $this->now($student);
        $today = $now->copy()->startOfDay();
        $routine = $this->todayRoutine($student, $today);
        $attendance = $this->attendanceSummary($student);
        $homeworkSummary = $this->homeworkSummary($student);
        $upcoming = $this->upcomingExams($student);
        $libraryFine = $this->libraryFineBalance($student);
        $walletBalance = $this->canteenWalletBalance($student);

        $upcomingExamDays = null;
        if (! empty($upcoming['upcoming_exams'])) {
            $upcomingExamDays = $upcoming['upcoming_exams'][0]['days_remaining'];
        }

        $pendingHomework = (int) ($homeworkSummary['pending_total'] ?? 0);

        return [
            'student' => $this->studentPayload($ctx['student'], $ctx),
            'academic' => $this->academicPayload($ctx),
            'welcome' => [
                'greeting' => $this->greeting($ctx['student'], $now),
                'greeting_en' => $this->greetingEnglish($ctx['student'], $now),
                'date' => $now->toDateString(),
                'date_label' => $now->format('l, F j, Y'),
                'day_name_bn' => self::DAY_NAMES_BN[$now->dayOfWeek] ?? '',
                'quote' => $this->dailyQuote($now),
                'weather' => null,
                'weather_note' => 'Optional weather integration is not configured.',
                'class_section' => $this->classSectionLabel($ctx),
                'academic_year' => $ctx['year']?->year_name,
            ],
            'quick_stats' => [
                'today_attendance_status' => $attendance['today']['status'],
                'today_attendance_label' => $attendance['today']['status_label'],
                'pending_homework_count' => $pendingHomework,
                'upcoming_exam_days' => $upcomingExamDays,
                'next_exam' => $upcoming['upcoming_exams'][0] ?? null,
                'library_fine' => $libraryFine,
                'canteen_wallet_balance' => $walletBalance,
            ],
            'today_schedule' => $routine,
            'attendance' => $attendance,
            'homework' => $homeworkSummary,
            'upcoming_exams' => $upcoming['upcoming_exams'],
            'exam_calendars' => $upcoming['exam_calendars'],
        ];
    }

    public function todayRoutine(Student $student, ?Carbon $date = null): array
    {
        $ctx = $this->context($student);
        $now = $this->now($student);
        $date = $date ? $date->copy() : $now->copy()->startOfDay();
        $day = $date->dayOfWeek;
        $holiday = $this->holidayForDate($ctx['tenantId'], $date);
        $entries = $this->routineEntries($ctx, $day);
        $periods = $entries->map(fn (ClassRoutine $entry) => $this->routinePayload($entry))->values()->all();

        $current = null;
        $next = null;
        $progress = 0.0;
        $currentStatus = 'upcoming';

        foreach ($entries as $entry) {
            $start = $this->dateTimeFor($date, $entry->start_time);
            $end = $this->dateTimeFor($date, $entry->end_time);
            if ($now->between($start, $end, true)) {
                $current = $entry;
                $currentStatus = $entry->is_break ? 'break' : 'live';
                $total = max(1, $start->diffInSeconds($end));
                $elapsed = max(0, min($total, $start->diffInSeconds($now)));
                $progress = round(($elapsed / $total) * 100, 2);
                break;
            }
            if ($now->lt($start)) {
                $next = $entry;
                break;
            }
        }

        if ($current === null && $next === null) {
            $currentStatus = $periods === [] ? 'no_schedule' : 'ended';
        }

        $changes = $entries->filter(fn (ClassRoutine $e) => $e->change_note !== null && $e->change_note !== '')
            ->map(fn (ClassRoutine $e) => $this->routineChangePayload($e))->values()->all();

        return [
            'date' => $date->toDateString(),
            'day_name' => self::DAY_NAMES[$day] ?? '',
            'day_name_bn' => self::DAY_NAMES_BN[$day] ?? '',
            'is_holiday' => $holiday !== null,
            'holiday' => $holiday ? $this->holidayPayload($holiday) : null,
            'periods' => $periods,
            'current_period' => $current ? $this->routinePayload($current) : null,
            'next_period' => $next ? $this->routinePayload($next) : null,
            'current_period_status' => $currentStatus,
            'current_period_progress_percent' => $progress,
            'join_button_available' => $current !== null && $current->is_online && ! $current->is_break && $current->online_class_url && $currentStatus === 'live',
            'substitute_note' => $current?->substitute_note,
            'changes' => $changes,
            'routine_url' => $current?->online_class_url,
            'online_platform' => $current?->online_platform,
            'timezone' => $ctx['tenant']?->timezone ?: config('app.timezone', 'UTC'),
        ];
    }

    public function weeklyRoutine(Student $student, ?string $weekStart = null): array
    {
        return $this->buildWeeklyRoutine($student, $weekStart);
    }

    public function routineChanges(Student $student, int $limit = 50): array
    {
        $ctx = $this->context($student);
        if (! $ctx['history']) {
            return ['changes' => [], 'total' => 0];
        }

        $query = $this->baseRoutineQuery($ctx)
            ->whereNotNull('change_note')
            ->where('change_note', '<>', '')
            ->orderByDesc('changed_at')
            ->orderByDesc('day_of_week')
            ->orderBy('period_no')
            ->limit(max(1, min(100, $limit)));

        $changes = $query->get()->map(fn (ClassRoutine $e) => $this->routineChangePayload($e))->values()->all();

        return ['changes' => $changes, 'total' => count($changes)];
    }

    public function routinePrintHtml(Student $student, ?string $weekStart = null): string
    {
        $weekly = $this->buildWeeklyRoutine($student, $weekStart);
        $columns = ['Day', 'Date', 'Period', 'Time', 'Subject', 'Teacher', 'Room', 'Note'];
        $rows = [];
        foreach ($weekly['days'] as $day) {
            if ($day['periods'] === []) {
                $rows[] = [$day['day_name'], $day['date'], '-', '-', $day['is_holiday'] ? 'Holiday' : 'No class', '-', '-', $day['holiday']['holiday_name'] ?? ($day['is_weekend'] ? 'Weekend' : '')];
                continue;
            }
            foreach ($day['periods'] as $period) {
                $rows[] = [
                    $day['day_name'],
                    $day['date'],
                    $period['period_name'] ?: ('Period '.$period['period_no']),
                    $period['start_time'].' - '.$period['end_time'],
                    $period['subject_name'] ?? ($period['is_break'] ? 'Break' : ($period['is_assembly'] ? 'Assembly' : '-')),
                    $period['teacher_name'] ?? ($period['substitute_teacher_name'] ? 'Sub: '.$period['substitute_teacher_name'] : '-'),
                    $period['room'] ?? '-',
                    $period['change_note'] ?? ($period['substitute_note'] ?? ''),
                ];
            }
        }

        return $this->printHtml(
            'Class Routine',
            $this->schoolName($student),
            [
                'Student' => $student->name_en,
                'Student ID' => $student->student_id,
                'Class' => $weekly['class_name'] ?? '',
                'Section' => $weekly['section_name'] ?? '',
                'Week' => $weekly['week_start'].' to '.$weekly['week_end'],
            ],
            $columns,
            $rows,
            ['Published routine may change; refer to routine changes section for updates.']
        );
    }

    public function attendanceSummary(Student $student, ?string $month = null): array
    {
        $ctx = $this->context($student);
        $now = $this->now($student);
        $monthStart = $this->parseMonth($month, $now)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $today = $now->copy()->startOfDay();

        $todayDaily = $this->dailyRecord($ctx['tenantId'], $student->id, $today);
        $todayPeriods = $this->todayPeriodAttendance($ctx, $today);
        $todayStatus = $todayDaily?->status;
        if ($todayStatus === null && $todayPeriods !== []) {
            $todayStatus = $this->deriveDayStatus($todayPeriods);
        }

        $monthData = $this->attendanceMonthSummary($ctx, $student, $monthStart, $monthEnd);
        $warning = $monthData['total_days'] > 0
            && $monthData['attendance_percent'] < self::MIN_ATTENDANCE_PERCENT;

        return [
            'month' => $monthStart->format('Y-m'),
            'today' => [
                'date' => $today->toDateString(),
                'status' => $todayStatus,
                'status_label' => $this->attendanceLabel($todayStatus),
                'entry_time' => $todayDaily?->arrival_time ? $this->timeLabel($todayDaily->arrival_time) : null,
                'departure_time' => $todayDaily?->departure_time ? $this->timeLabel($todayDaily->departure_time) : null,
                'periods' => $todayPeriods,
            ],
            'monthly' => $monthData,
            'warning' => [
                'is_below_threshold' => $warning,
                'threshold_percent' => self::MIN_ATTENDANCE_PERCENT,
                'message' => $warning ? 'উপস্থিতি ৭৫% এর নিচে — সতর্কতা' : null,
            ],
            'calendar' => $this->buildAttendanceCalendar($ctx, $student, $monthStart),
        ];
    }

    public function attendanceCalendar(Student $student, ?string $month = null): array
    {
        $ctx = $this->context($student);
        $monthStart = $this->parseMonth($month, $this->now($student))->startOfMonth();

        return $this->buildAttendanceCalendar($ctx, $student, $monthStart);
    }

    public function attendanceTrend(Student $student, int $months = 6): array
    {
        $ctx = $this->context($student);
        $now = $this->now($student);
        $months = max(1, min(24, $months));
        $trend = [];

        for ($i = $months - 1; $i >= 0; $i--) {
            $start = $now->copy()->startOfMonth()->subMonths($i);
            $end = $start->copy()->endOfMonth();
            $summary = $this->attendanceMonthSummary($ctx, $student, $start, $end);
            $trend[] = [
                'month' => $start->format('Y-m'),
                'label' => $start->format('M Y'),
                'attendance_percent' => $summary['attendance_percent'],
                'class_average_percent' => $summary['class_average_percent'],
                'total_days' => $summary['total_days'],
                'present_days' => $summary['present_days'],
                'absent_days' => $summary['absent_days'],
            ];
        }

        $withData = array_values(array_filter($trend, fn ($row) => $row['total_days'] > 0));
        $highest = null;
        $lowest = null;
        foreach ($withData as $row) {
            if ($highest === null || $row['attendance_percent'] > $highest['attendance_percent']) {
                $highest = $row;
            }
            if ($lowest === null || $row['attendance_percent'] < $lowest['attendance_percent']) {
                $lowest = $row;
            }
        }

        $current = $trend[count($trend) - 1] ?? null;
        $previous = count($trend) > 1 ? $trend[count($trend) - 2] : null;
        $direction = 'stable';
        if ($current && $previous && $current['total_days'] > 0 && $previous['total_days'] > 0) {
            if ($current['attendance_percent'] > $previous['attendance_percent']) {
                $direction = 'improving';
            } elseif ($current['attendance_percent'] < $previous['attendance_percent']) {
                $direction = 'declining';
            }
        }

        return [
            'months' => $months,
            'trend' => $trend,
            'highest_month' => $highest,
            'lowest_month' => $lowest,
            'direction' => $direction,
        ];
    }

    public function upcomingExams(Student $student): array
    {
        $ctx = $this->context($student);
        $today = $this->now($student)->startOfDay();
        $schedules = ExamSchedule::where('tenant_id', $ctx['tenantId'])
            ->whereDate('exam_date', '>=', $today->toDateString())
            ->with(['calendar', 'examType', 'subject', 'room'])
            ->orderBy('exam_date')
            ->orderBy('start_time')
            ->limit(100)
            ->get();

        $scheduleIds = $schedules->pluck('id')->all();
        $seats = ExamSeatingPlan::where('tenant_id', $ctx['tenantId'])
            ->where('student_id', $student->id)
            ->whereIn('exam_schedule_id', $scheduleIds)
            ->get()
            ->keyBy('exam_schedule_id');
        $cards = AdmitCard::where('tenant_id', $ctx['tenantId'])
            ->where('student_id', $student->id)
            ->whereIn('exam_schedule_id', $scheduleIds)
            ->get()
            ->keyBy('exam_schedule_id');
        $feeBlocked = $this->activeFeeBlockReasons($ctx['tenantId'], $student);

        $exams = [];
        $calendarDates = [];
        foreach ($schedules as $schedule) {
            $date = Carbon::parse($schedule->exam_date)->startOfDay();
            $days = (int) $today->diffInDays($date, false);
            $seat = $seats->get($schedule->id);
            $card = $cards->get($schedule->id);
            $item = $this->examPayload($schedule, $days, $seat, $card, $feeBlocked);
            $exams[] = $item;
            if ($schedule->calendar) {
                $key = $schedule->calendar->id;
                if (! isset($calendarDates[$key])) {
                    $calendarDates[$key] = [
                        'id' => $schedule->calendar->id,
                        'name' => $schedule->calendar->name,
                        'start_date' => optional($schedule->calendar->start_date)->toDateString(),
                        'end_date' => optional($schedule->calendar->end_date)->toDateString(),
                        'result_publish_date' => optional($schedule->calendar->result_publish_date)->toDateString(),
                        'days_remaining' => $days,
                        'exam_count' => 0,
                    ];
                }
                $calendarDates[$key]['days_remaining'] = min($calendarDates[$key]['days_remaining'], $days);
                $calendarDates[$key]['exam_count']++;
            }
        }

        $calendars = array_values($calendarDates);
        usort($calendars, fn ($a, $b) => $a['days_remaining'] <=> $b['days_remaining']);

        return [
            'upcoming_exams' => $exams,
            'exam_calendars' => $calendars,
            'next_exam' => $exams[0] ?? null,
            'days_to_next_exam' => $exams[0]['days_remaining'] ?? null,
            'fee_blocked' => $feeBlocked !== [],
            'fee_block_reasons' => $feeBlocked,
        ];
    }

    public function examCalendar(Student $student, ?string $month = null): array
    {
        $ctx = $this->context($student);
        $now = $this->now($student);
        $monthStart = $this->parseMonth($month, $now)->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();

        $schedules = ExamSchedule::where('tenant_id', $ctx['tenantId'])
            ->whereBetween('exam_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->with(['calendar', 'examType', 'subject', 'room'])
            ->orderBy('exam_date')
            ->orderBy('start_time')
            ->get()
            ->groupBy(fn (ExamSchedule $s) => Carbon::parse($s->exam_date)->toDateString());

        $holidays = $this->holidaysInRange($ctx['tenantId'], $monthStart, $monthEnd);
        $days = [];
        for ($day = $monthStart->copy(); $day->lte($monthEnd); $day->addDay()) {
            $dateKey = $day->toDateString();
            $items = $schedules->get($dateKey, collect())->map(fn (ExamSchedule $s) => $this->examPayload($s, 0, null, null, []))->values()->all();
            $holiday = $this->holidayFromList($holidays, $day);
            $days[] = [
                'date' => $dateKey,
                'day' => $day->day,
                'day_name' => self::DAY_NAMES[$day->dayOfWeek] ?? '',
                'is_weekend' => in_array($day->dayOfWeek, [5, 6], true),
                'is_holiday' => $holiday !== null,
                'holiday' => $holiday ? $this->holidayPayload($holiday) : null,
                'exams' => $items,
                'has_exam' => $items !== [],
            ];
        }

        return [
            'month' => $monthStart->format('Y-m'),
            'month_label' => $monthStart->format('F Y'),
            'prev_month' => $monthStart->copy()->subMonth()->format('Y-m'),
            'next_month' => $monthStart->copy()->addMonth()->format('Y-m'),
            'first_day_of_week' => $monthStart->copy()->startOfWeek(Carbon::SUNDAY)->dayOfWeek,
            'days' => $days,
            'exam_dates' => array_values(array_filter(array_map(fn ($d) => $d['has_exam'] ? $d['date'] : null, $days))),
        ];
    }

    public function admitCard(Student $student, string $scheduleId): array
    {
        $ctx = $this->context($student);
        $schedule = ExamSchedule::where('tenant_id', $ctx['tenantId'])
            ->where('id', $scheduleId)
            ->with(['calendar', 'examType', 'subject', 'room'])
            ->first();

        if (! $schedule) {
            $this->fail('schedule', 'Exam schedule not found.');
        }

        $feeReasons = $this->activeFeeBlockReasons($ctx['tenantId'], $student);
        $eligibility = $this->admitCards->checkEligibility($student, $schedule);
        $reasons = array_merge($eligibility['reasons'], $feeReasons);
        $attendance = $this->attendanceMonthSummary($ctx, $student, $this->now($student)->copy()->startOfMonth(), $this->now($student)->copy()->endOfMonth());
        if ($attendance['total_days'] > 0 && $attendance['attendance_percent'] < self::MIN_ATTENDANCE_PERCENT) {
            $reasons[] = 'Attendance is below the required '.self::MIN_ATTENDANCE_PERCENT.'%.';
        }
        $reasons = array_values(array_unique($reasons));

        $card = AdmitCard::where('tenant_id', $ctx['tenantId'])
            ->where('student_id', $student->id)
            ->where('exam_schedule_id', $schedule->id)
            ->first();
        $seat = ExamSeatingPlan::where('tenant_id', $ctx['tenantId'])
            ->where('student_id', $student->id)
            ->where('exam_schedule_id', $schedule->id)
            ->first();

        $blocked = $reasons !== [];
        $available = ! $blocked && $card && $card->status === 'issued';
        $payload = [
            'available' => (bool) $available,
            'blocked' => $blocked,
            'status' => $blocked ? 'blocked' : ($available ? 'available' : 'pending'),
            'reasons' => $reasons,
            'action_link' => $blocked ? '/student-portal/fees?student_id='.$student->id : null,
            'exam' => $this->examPayload($schedule, (int) $this->now($student)->startOfDay()->diffInDays(Carbon::parse($schedule->exam_date)->startOfDay(), false), $seat, $card, $feeReasons),
            'card' => $card ? [
                'id' => $card->id,
                'qr_code' => $card->qr_code,
                'is_issued' => (bool) $card->is_issued,
                'issued_at' => $card->issued_at?->toIso8601String(),
                'valid_from' => optional($card->valid_from)->toDateString(),
                'valid_to' => optional($card->valid_to)->toDateString(),
                'status' => $card->status,
            ] : null,
            'instructions' => [
                'Bring this admit card to the examination hall.',
                'Reach the examination centre at least 30 minutes before the exam starts.',
                'Follow the school examination rules and instructions from the invigilator.',
            ],
        ];
        $payload['print_html'] = $this->admitCardHtml($student, $schedule, $seat, $card, $payload);

        return $payload;
    }

    public function homeworkIndex(Student $student, array $filters = [], int $perPage = 25): array
    {
        $ctx = $this->context($student);
        $homeworks = $this->homeworkQuery($ctx);
        if ($homeworks === null) {
            return $this->emptyHomeworkPage($perPage);
        }

        $subjectId = $filters['subject_id'] ?? null;
        if ($subjectId) {
            $homeworks->where('subject_id', $subjectId);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $homeworks->where(function ($q) use ($search) {
                $q->where('title', 'ilike', '%'.$search.'%')
                    ->orWhere('description', 'ilike', '%'.$search.'%')
                    ->orWhere('instructions', 'ilike', '%'.$search.'%');
            });
        }
        if (! empty($filters['from_date'])) {
            $homeworks->whereDate('due_date', '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date'])) {
            $homeworks->whereDate('due_date', '<=', $filters['to_date']);
        }

        $sort = $filters['sort'] ?? 'due_date';
        $direction = strtolower((string) ($filters['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';
        if ($sort === 'subject') {
            $homeworks->leftJoin('subjects', function ($join) use ($ctx) {
                $join->on('subjects.id', '=', 'homework_assignments.subject_id')
                    ->where('subjects.tenant_id', '=', $ctx['tenantId']);
            })->select('homework_assignments.*')->orderBy('subjects.subject_name', $direction);
        } elseif ($sort === 'assigned_date') {
            $homeworks->orderBy('assigned_date', $direction);
        } else {
            $homeworks->orderBy('due_date', $direction)->orderBy('due_time', $direction);
        }

        $all = $this->attachSubmissionStatus($ctx, $homeworks->get());
        $statusFilter = $filters['status'] ?? null;
        if ($statusFilter !== null && $statusFilter !== '' && $statusFilter !== 'all') {
            $all = $all->filter(function (array $row) use ($statusFilter) {
                if ($statusFilter === 'pending') {
                    return in_array($row['status'], ['not_started', 'draft_saved', 'overdue'], true);
                }
                if ($statusFilter === 'due_today') {
                    return $row['is_due_today'] && in_array($row['status'], ['not_started', 'draft_saved', 'overdue'], true);
                }

                return $row['status'] === $statusFilter;
            })->values();
        }

        $page = max(1, (int) request()->query('page', 1));
        $total = $all->count();
        $items = $all->forPage($page, $perPage)->values()->all();
        $paginator = new LengthAwarePaginator(
            $items,
            $total,
            $perPage,
            $page,
            ['path' => request()->url(), 'query' => request()->query()]
        );

        return [
            'summary' => $this->homeworkSummary($student),
            'homeworks' => $paginator,
            'filters' => $filters,
        ];
    }

    public function homeworkCalendar(Student $student, ?string $month = null): array
    {
        $ctx = $this->context($student);
        $monthStart = $this->parseMonth($month, $this->now($student))->startOfMonth();
        $monthEnd = $monthStart->copy()->endOfMonth();
        $homeworks = $this->homeworkQuery($ctx);
        if ($homeworks === null) {
            return ['month' => $monthStart->format('Y-m'), 'days' => [], 'homework_dates' => []];
        }

        $items = $this->attachSubmissionStatus(
            $ctx,
            $homeworks->whereBetween('due_date', [$monthStart->toDateString(), $monthEnd->toDateString()])->get()
        )->groupBy('due_date');
        $days = [];
        for ($day = $monthStart->copy(); $day->lte($monthEnd); $day->addDay()) {
            $dateKey = $day->toDateString();
            $dayItems = $items->get($dateKey, collect())->map(fn ($row) => [
                'id' => $row['id'],
                'title' => $row['title'],
                'subject_id' => $row['subject']['id'] ?? null,
                'subject_name' => $row['subject']['name'] ?? null,
                'subject_color' => $row['subject_color'],
                'due_time' => $row['due_time'],
                'status' => $row['status'],
                'status_label' => $row['status_label'],
                'total_marks' => $row['total_marks'],
            ])->values()->all();
            $days[] = [
                'date' => $dateKey,
                'day' => $day->day,
                'day_name' => self::DAY_NAMES[$day->dayOfWeek] ?? '',
                'is_weekend' => in_array($day->dayOfWeek, [5, 6], true),
                'homeworks' => $dayItems,
                'has_homework' => $dayItems !== [],
            ];
        }

        return [
            'month' => $monthStart->format('Y-m'),
            'month_label' => $monthStart->format('F Y'),
            'prev_month' => $monthStart->copy()->subMonth()->format('Y-m'),
            'next_month' => $monthStart->copy()->addMonth()->format('Y-m'),
            'days' => $days,
            'homework_dates' => array_values(array_filter(array_map(fn ($d) => $d['has_homework'] ? $d['date'] : null, $days))),
        ];
    }

    public function homeworkShow(Student $student, string $homeworkId): array
    {
        $ctx = $this->context($student);
        $homework = $this->findHomework($ctx, $homeworkId);
        $submission = HomeworkSubmission::where('tenant_id', $ctx['tenantId'])
            ->where('homework_id', $homework->id)
            ->where('student_id', $student->id)
            ->first();
        $row = $this->homeworkPayload($homework, $submission, true);

        return [
            'homework' => $row,
            'submission' => $submission ? $this->submissionPayload($submission) : null,
            'submission_allowed' => $this->canSubmit($homework, $submission, $this->now($student)),
            'auto_save_interval_seconds' => 30,
        ];
    }

    public function saveHomeworkDraft(Student $student, string $homeworkId, array $data, int $actorId): array
    {
        $ctx = $this->context($student);
        $homework = $this->findHomework($ctx, $homeworkId);
        $now = $this->now($student);

        if ($homework->status !== HomeworkAssignment::STATUS_PUBLISHED) {
            $this->fail('homework', 'This homework is not open for submission.');
        }

        $existing = HomeworkSubmission::where('tenant_id', $ctx['tenantId'])
            ->where('homework_id', $homework->id)
            ->where('student_id', $student->id)
            ->first();

        if ($existing && in_array($existing->status, [HomeworkSubmission::STATUS_SUBMITTED, HomeworkSubmission::STATUS_LATE_SUBMITTED, HomeworkSubmission::STATUS_GRADED], true)) {
            if ($existing->status === HomeworkSubmission::STATUS_GRADED || ! $homework->allow_resubmit) {
                $this->fail('submission', 'This homework has already been submitted.');
            }
        }

        $payload = $this->validatedSubmissionInput($homework, $data, false);
        $submission = DB::transaction(function () use ($ctx, $homework, $student, $existing, $payload, $actorId) {
            $submission = $existing;
            if (! $submission) {
                $submission = new HomeworkSubmission([
                    'tenant_id' => $ctx['tenantId'],
                    'homework_id' => $homework->id,
                    'student_id' => $student->id,
                    'created_by' => $actorId,
                ]);
            }
            $submission->status = HomeworkSubmission::STATUS_DRAFT;
            $submission->submission_text = $payload['submission_text'];
            $submission->files = $payload['files'];
            $submission->updated_by = $actorId;
            $submission->save();

            return $submission;
        });

        return [
            'submission' => $this->submissionPayload($submission->fresh()),
            'homework' => $this->homeworkPayload($homework, $submission->fresh(), true),
            'saved_at' => $now->toIso8601String(),
            'message' => 'Draft saved successfully.',
        ];
    }

    public function submitHomework(Student $student, string $homeworkId, array $data, int $actorId): array
    {
        $ctx = $this->context($student);
        $homework = $this->findHomework($ctx, $homeworkId);
        $now = $this->now($student);

        if ($homework->status !== HomeworkAssignment::STATUS_PUBLISHED) {
            $this->fail('homework', 'This homework is not open for submission.');
        }

        $existing = HomeworkSubmission::where('tenant_id', $ctx['tenantId'])
            ->where('homework_id', $homework->id)
            ->where('student_id', $student->id)
            ->first();

        if ($existing && $existing->status === HomeworkSubmission::STATUS_GRADED) {
            $this->fail('submission', 'This homework has already been graded.');
        }
        if ($existing && in_array($existing->status, [HomeworkSubmission::STATUS_SUBMITTED, HomeworkSubmission::STATUS_LATE_SUBMITTED], true) && ! $homework->allow_resubmit) {
            $this->fail('submission', 'This homework has already been submitted.');
        }

        $payload = $this->validatedSubmissionInput($homework, $data, true);
        $dueAt = $this->homeworkDueAt($homework);
        $isLate = $now->gt($dueAt);
        if ($isLate && ! $homework->allow_late_submission) {
            $this->fail('deadline', 'Submission deadline has passed. Late submission is not allowed.');
        }

        $submission = DB::transaction(function () use ($ctx, $homework, $student, $existing, $payload, $actorId, $now, $isLate) {
            $locked = HomeworkSubmission::where('tenant_id', $ctx['tenantId'])
                ->where('homework_id', $homework->id)
                ->where('student_id', $student->id)
                ->lockForUpdate()
                ->first();
            $submission = $locked ?: $existing ?: new HomeworkSubmission([
                'tenant_id' => $ctx['tenantId'],
                'homework_id' => $homework->id,
                'student_id' => $student->id,
                'created_by' => $actorId,
            ]);
            $wasSubmitted = in_array($submission->status, [HomeworkSubmission::STATUS_SUBMITTED, HomeworkSubmission::STATUS_LATE_SUBMITTED], true);
            if ($wasSubmitted) {
                $submission->resubmit_count = (int) $submission->resubmit_count + 1;
            }
            $submission->status = $isLate ? HomeworkSubmission::STATUS_LATE_SUBMITTED : HomeworkSubmission::STATUS_SUBMITTED;
            $submission->submission_text = $payload['submission_text'];
            $submission->files = $payload['files'];
            $submission->submitted_at = $now;
            $submission->is_late = $isLate;
            $submission->updated_by = $actorId;
            $submission->save();

            return $submission;
        });

        $notification = ['triggered' => false, 'recipients' => 0, 'queued' => 0];
        try {
            $result = $this->notifications->trigger(
                $ctx['tenantId'],
                'homework.submitted',
                [
                    'student_name' => $student->name_en ?: $student->name_bn,
                    'student_id' => $student->student_id,
                    'homework_title' => $homework->title,
                    'subject_name' => $homework->subject?->subject_name ?? '',
                    'submitted_at' => $now->toDateTimeString(),
                    'is_late' => $isLate ? 'Yes' : 'No',
                ],
                [
                    'student_ids' => [$student->id],
                    'homework_id' => $homework->id,
                ]
            );
            $notification = [
                'triggered' => true,
                'recipients' => (int) ($result['recipients'] ?? 0),
                'queued' => (int) ($result['queued'] ?? 0),
            ];
        } catch (\Throwable $e) {
            $notification = [
                'triggered' => false,
                'recipients' => 0,
                'queued' => 0,
                'message' => 'Notification queue is currently unavailable.',
            ];
        }

        return [
            'submission' => $this->submissionPayload($submission->fresh()),
            'homework' => $this->homeworkPayload($homework, $submission->fresh(), true),
            'is_late' => $isLate,
            'late_penalty_percent' => $isLate ? (float) ($homework->late_penalty_percent ?? 0) : 0.0,
            'confirmation' => $isLate
                ? 'Homework submitted late. Your submission timestamp has been recorded.'
                : 'Homework submitted successfully. Your submission timestamp has been recorded.',
            'teacher_notification' => $notification,
        ];
    }

    protected function buildWeeklyRoutine(Student $student, ?string $weekStart = null): array
    {
        $ctx = $this->context($student);
        $now = $this->now($student);
        $start = $weekStart ? Carbon::parse($weekStart, $now->timezone)->startOfDay() : $now->copy()->startOfWeek(Carbon::SUNDAY);
        $end = $start->copy()->addDays(6);
        $startDay = $start->dayOfWeek;
        $entries = $ctx['history']
            ? $this->baseRoutineQuery($ctx)->whereBetween('day_of_week', [$startDay, $startDay + 6])->orderBy('day_of_week')->orderBy('period_no')->get()
            : collect();
        $entriesByDay = $entries->groupBy('day_of_week');
        $holidays = $this->holidaysInRange($ctx['tenantId'], $start, $end);
        $examSchedules = ExamSchedule::where('tenant_id', $ctx['tenantId'])
            ->whereBetween('exam_date', [$start->toDateString(), $end->toDateString()])
            ->with(['examType', 'subject'])
            ->get()
            ->groupBy(fn (ExamSchedule $s) => Carbon::parse($s->exam_date)->toDateString());

        $days = [];
        $changes = [];
        $cursor = $start->copy();
        for ($i = 0; $i < 7; $i++) {
            $cursor = $start->copy()->addDays($i);
            $dateKey = $cursor->toDateString();
            $day = $cursor->dayOfWeek;
            $dayEntries = $entriesByDay->get($day, collect());
            $holiday = $this->holidayFromList($holidays, $cursor);
            $exams = $examSchedules->get($dateKey, collect())->map(fn (ExamSchedule $s) => [
                'id' => $s->id,
                'calendar_id' => $s->exam_calendar_id,
                'exam_name' => $s->calendar?->name,
                'exam_type' => $s->examType?->name,
                'subject_name' => $s->subject?->subject_name,
                'start_time' => $s->start_time,
                'end_time' => $s->end_time,
            ])->values()->all();

            $periods = $dayEntries->map(fn (ClassRoutine $entry) => $this->routinePayload($entry))->values()->all();
            foreach ($dayEntries as $entry) {
                if ($entry->change_note) {
                    $changes[] = $this->routineChangePayload($entry);
                }
            }

            $days[] = [
                'date' => $dateKey,
                'day_of_week' => $day,
                'day_name' => self::DAY_NAMES[$day] ?? '',
                'day_name_bn' => self::DAY_NAMES_BN[$day] ?? '',
                'is_weekend' => in_array($day, [5, 6], true),
                'is_holiday' => $holiday !== null,
                'holiday' => $holiday ? $this->holidayPayload($holiday) : null,
                'exams' => $exams,
                'is_exam_day' => $exams !== [],
                'periods' => $periods,
                'period_count' => count($periods),
            ];
        }

        return [
            'week_start' => $start->toDateString(),
            'week_end' => $end->toDateString(),
            'prev_week' => $start->copy()->subWeek()->toDateString(),
            'next_week' => $start->copy()->addWeek()->toDateString(),
            'class_name' => $ctx['history']?->schoolClass?->class_name,
            'section_name' => $ctx['history']?->schoolSection?->section_name,
            'days' => $days,
            'changes' => $changes,
            'print_html' => $this->routinePrintHtml($student, $start->toDateString()),
        ];
    }

    protected function routineEntries(array $ctx, int $dayOfWeek): Collection
    {
        if (! $ctx['history']) {
            return collect();
        }

        return $this->baseRoutineQuery($ctx)
            ->where('day_of_week', $dayOfWeek)
            ->orderBy('period_no')
            ->orderBy('start_time')
            ->get();
    }

    protected function baseRoutineQuery(array $ctx)
    {
        $query = ClassRoutine::where('class_routines.tenant_id', $ctx['tenantId'])
            ->where('class_routines.is_published', true)
            ->where('class_routines.status', ClassRoutine::STATUS_ACTIVE)
            ->with(['subject', 'teacher.user', 'substituteTeacher.user'])
            ->where('class_routines.school_class_id', $ctx['history']->school_class_id);
        if ($ctx['history']->academic_year_id) {
            $query->where(function ($q) use ($ctx) {
                $q->where('class_routines.academic_year_id', $ctx['history']->academic_year_id)
                    ->orWhereNull('class_routines.academic_year_id');
            });
        }
        if ($ctx['history']->school_section_id) {
            $query->where(function ($q) use ($ctx) {
                $q->where('class_routines.school_section_id', $ctx['history']->school_section_id)
                    ->orWhereNull('class_routines.school_section_id');
            });
        }

        return $query;
    }

    protected function routinePayload(ClassRoutine $entry): array
    {
        $start = $this->timeLabel($entry->start_time);
        $end = $this->timeLabel($entry->end_time);

        return [
            'id' => $entry->id,
            'day_of_week' => (int) $entry->day_of_week,
            'day_name' => self::DAY_NAMES[(int) $entry->day_of_week] ?? '',
            'day_name_bn' => self::DAY_NAMES_BN[(int) $entry->day_of_week] ?? '',
            'period_no' => (int) $entry->period_no,
            'period_name' => $entry->period_name,
            'period_name_bn' => $entry->period_name_bn,
            'start_time' => $start,
            'end_time' => $end,
            'subject_id' => $entry->subject_id,
            'subject_name' => $entry->subject?->subject_name,
            'subject_code' => $entry->subject?->subject_code,
            'teacher_id' => $entry->teacher_id,
            'teacher_name' => $this->personName($entry->teacher?->user),
            'substitute_teacher_id' => $entry->substitute_teacher_id,
            'substitute_teacher_name' => $this->personName($entry->substituteTeacher?->user),
            'room' => $entry->room,
            'is_break' => (bool) $entry->is_break,
            'is_assembly' => (bool) $entry->is_assembly,
            'is_online' => (bool) $entry->is_online,
            'online_platform' => $entry->online_platform,
            'online_class_url' => $entry->online_class_url,
            'join_button_available' => $entry->is_online && (bool) $entry->online_class_url,
            'substitute_note' => $entry->substitute_note,
            'change_note' => $entry->change_note,
            'changed_at' => $entry->changed_at?->toIso8601String(),
            'is_changed' => $entry->change_note !== null && $entry->change_note !== '',
            'is_break_period' => (bool) $entry->is_break,
            'status' => $entry->status,
        ];
    }

    protected function routineChangePayload(ClassRoutine $entry): array
    {
        $payload = $this->routinePayload($entry);

        return [
            'id' => $entry->id,
            'day_of_week' => $payload['day_of_week'],
            'day_name' => $payload['day_name'],
            'period_no' => $payload['period_no'],
            'period_name' => $payload['period_name'],
            'subject_name' => $payload['subject_name'],
            'teacher_name' => $payload['teacher_name'],
            'substitute_teacher_name' => $payload['substitute_teacher_name'],
            'change_note' => $entry->change_note,
            'substitute_note' => $entry->substitute_note,
            'changed_at' => $entry->changed_at?->toIso8601String(),
            'period' => $payload,
        ];
    }

    protected function buildAttendanceCalendar(array $ctx, Student $student, Carbon $monthStart): array
    {
        $monthEnd = $monthStart->copy()->endOfMonth();
        $statusMap = $this->dailyStatusMap($ctx['tenantId'], $student->id, $monthStart, $monthEnd);
        $holidays = $this->holidaysInRange($ctx['tenantId'], $monthStart, $monthEnd);
        $examDates = ExamSchedule::where('tenant_id', $ctx['tenantId'])
            ->whereBetween('exam_date', [$monthStart->toDateString(), $monthEnd->toDateString()])
            ->pluck('exam_date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->unique()
            ->flip()
            ->all();

        $days = [];
        for ($day = $monthStart->copy(); $day->lte($monthEnd); $day->addDay()) {
            $dateKey = $day->toDateString();
            $status = $statusMap[$dateKey]['status'] ?? null;
            $holiday = $this->holidayFromList($holidays, $day);
            $isWeekend = in_array($day->dayOfWeek, [5, 6], true);
            $displayStatus = $status ?: ($holiday ? 'holiday' : ($isWeekend ? 'weekend' : 'not_marked'));
            $days[] = [
                'date' => $dateKey,
                'day' => $day->day,
                'day_name' => self::DAY_NAMES[$day->dayOfWeek] ?? '',
                'status' => $status,
                'display_status' => $displayStatus,
                'status_label' => $this->attendanceLabel($displayStatus),
                'is_weekend' => $isWeekend,
                'is_holiday' => $holiday !== null,
                'holiday_name' => $holiday?->holiday_name,
                'is_exam_day' => isset($examDates[$dateKey]),
                'entry_time' => $statusMap[$dateKey]['entry_time'] ?? null,
                'remarks' => $statusMap[$dateKey]['remarks'] ?? null,
            ];
        }

        return [
            'month' => $monthStart->format('Y-m'),
            'month_label' => $monthStart->format('F Y'),
            'year' => (int) $monthStart->year,
            'month_number' => (int) $monthStart->month,
            'first_day_of_week' => $monthStart->copy()->startOfWeek(Carbon::SUNDAY)->dayOfWeek,
            'prev_month' => $monthStart->copy()->subMonth()->format('Y-m'),
            'next_month' => $monthStart->copy()->addMonth()->format('Y-m'),
            'days' => $days,
        ];
    }

    protected function attendanceMonthSummary(array $ctx, Student $student, Carbon $start, Carbon $end): array
    {
        $map = $this->dailyStatusMap($ctx['tenantId'], $student->id, $start, $end);
        $counts = [
            'present' => 0,
            'absent' => 0,
            'late' => 0,
            'on_leave' => 0,
            'half_day' => 0,
            'excused' => 0,
            'suspended' => 0,
        ];
        foreach ($map as $row) {
            $status = $row['status'];
            if (isset($counts[$status])) {
                $counts[$status]++;
            }
        }
        $total = array_sum($counts);
        $attended = $counts['present'] + $counts['late'];
        $percent = $total > 0 ? round(($attended / $total) * 100, 2) : 0.0;
        $absentPercent = $total > 0 ? round(($counts['absent'] / $total) * 100, 2) : 0.0;

        return [
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'present_days' => $counts['present'],
            'absent_days' => $counts['absent'],
            'late_days' => $counts['late'],
            'leave_days' => $counts['on_leave'],
            'half_day_days' => $counts['half_day'],
            'total_days' => $total,
            'attendance_percent' => $percent,
            'absent_percent' => $absentPercent,
            'class_average_percent' => $this->classAveragePercent($ctx, $start, $end),
            'status_counts' => $counts,
        ];
    }

    protected function dailyRecord(string $tenantId, string $studentId, Carbon $date): ?StudentAttendance
    {
        return StudentAttendance::where('tenant_id', $tenantId)
            ->where('student_id', $studentId)
            ->whereNull('period_id')
            ->whereDate('attendance_date', $date->toDateString())
            ->orderByDesc('updated_at')
            ->first();
    }

    protected function todayPeriodAttendance(array $ctx, Carbon $date): array
    {
        if (! $ctx['history']) {
            return [];
        }
        $records = StudentAttendance::where('tenant_id', $ctx['tenantId'])
            ->where('student_id', $ctx['student']->id)
            ->whereNotNull('period_id')
            ->whereDate('attendance_date', $date->toDateString())
            ->orderBy('created_at')
            ->get();
        $periods = AttendancePeriod::where('tenant_id', $ctx['tenantId'])
            ->whereIn('id', $records->pluck('period_id')->filter()->unique()->values()->all())
            ->orderBy('display_order')
            ->orderBy('start_time')
            ->get()
            ->keyBy('id');

        return $records->map(function (StudentAttendance $record) use ($periods) {
            $period = $periods->get($record->period_id);

            return [
                'period_id' => $record->period_id,
                'period_name' => $period?->period_name,
                'period_name_bn' => $period?->period_name_bn,
                'start_time' => $period?->start_time ? $this->timeLabel($period->start_time) : null,
                'end_time' => $period?->end_time ? $this->timeLabel($period->end_time) : null,
                'status' => $record->status,
                'status_label' => $this->attendanceLabel($record->status),
                'remarks' => $record->remarks,
            ];
        })->values()->all();
    }

    protected function dailyStatusMap(string $tenantId, string $studentId, Carbon $start, Carbon $end): array
    {
        $records = StudentAttendance::where('tenant_id', $tenantId)
            ->where('student_id', $studentId)
            ->whereBetween('attendance_date', [$start->toDateString(), $end->toDateString()])
            ->orderBy('attendance_date')
            ->orderByRaw('CASE WHEN period_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('created_at')
            ->get()
            ->groupBy(fn (StudentAttendance $r) => Carbon::parse($r->attendance_date)->toDateString());

        $map = [];
        foreach ($records as $date => $dayRecords) {
            $daily = $dayRecords->firstWhere('period_id', null);
            $chosen = $daily ?: $dayRecords->first();
            if (! $chosen) {
                continue;
            }
            $status = $chosen->status;
            if (! $daily) {
                $statuses = $dayRecords->pluck('status')->all();
                $status = $this->deriveDayStatusFromStatuses($statuses);
            }
            $map[$date] = [
                'status' => $status,
                'entry_time' => $chosen->arrival_time ? $this->timeLabel($chosen->arrival_time) : null,
                'departure_time' => $chosen->departure_time ? $this->timeLabel($chosen->departure_time) : null,
                'remarks' => $chosen->remarks,
                'record_id' => $chosen->id,
            ];
        }

        return $map;
    }

    protected function deriveDayStatus(array $periods): ?string
    {
        $statuses = array_values(array_filter(array_map(fn ($p) => $p['status'] ?? null, $periods)));

        return $this->deriveDayStatusFromStatuses($statuses);
    }

    protected function deriveDayStatusFromStatuses(array $statuses): ?string
    {
        if ($statuses === []) {
            return null;
        }
        if (in_array(StudentAttendance::STATUS_ABSENT, $statuses, true)) {
            return StudentAttendance::STATUS_ABSENT;
        }
        if (in_array(StudentAttendance::STATUS_SUSPENDED, $statuses, true)) {
            return StudentAttendance::STATUS_SUSPENDED;
        }
        if (in_array(StudentAttendance::STATUS_ON_LEAVE, $statuses, true)) {
            return StudentAttendance::STATUS_ON_LEAVE;
        }
        if (in_array(StudentAttendance::STATUS_LATE, $statuses, true)) {
            return StudentAttendance::STATUS_LATE;
        }
        if (in_array(StudentAttendance::STATUS_HALF_DAY, $statuses, true)) {
            return StudentAttendance::STATUS_HALF_DAY;
        }

        return StudentAttendance::STATUS_PRESENT;
    }

    protected function classAveragePercent(array $ctx, Carbon $start, Carbon $end): ?float
    {
        if (! $ctx['history'] || ! $ctx['history']->school_section_id) {
            return null;
        }
        $rows = StudentAttendance::where('student_attendances.tenant_id', $ctx['tenantId'])
            ->where('student_attendances.academic_year_id', $ctx['history']->academic_year_id)
            ->where('student_attendances.school_class_id', $ctx['history']->school_class_id)
            ->where('student_attendances.school_section_id', $ctx['history']->school_section_id)
            ->whereNull('student_attendances.period_id')
            ->whereBetween('student_attendances.attendance_date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as attended', [
                StudentAttendance::STATUS_PRESENT,
                StudentAttendance::STATUS_LATE,
            ])
            ->first();
        $total = (int) ($rows->total ?? 0);
        if ($total === 0) {
            return null;
        }

        return round(((int) ($rows->attended ?? 0) / $total) * 100, 2);
    }

    protected function examPayload(ExamSchedule $schedule, int $daysRemaining, ?ExamSeatingPlan $seat, ?AdmitCard $card, array $feeReasons): array
    {
        $date = Carbon::parse($schedule->exam_date);
        $start = $this->timeLabel($schedule->start_time);
        $end = $this->timeLabel($schedule->end_time);
        $duration = $this->durationMinutes($schedule->start_time, $schedule->end_time);

        return [
            'id' => $schedule->id,
            'exam_calendar_id' => $schedule->exam_calendar_id,
            'exam_calendar_name' => $schedule->calendar?->name,
            'exam_type_id' => $schedule->exam_type_id,
            'exam_type_name' => $schedule->examType?->name,
            'exam_type_code' => $schedule->examType?->short_code,
            'subject_id' => $schedule->subject_id,
            'subject_name' => $schedule->subject?->subject_name,
            'subject_code' => $schedule->subject?->subject_code,
            'exam_date' => $date->toDateString(),
            'date' => $date->toDateString(),
            'day_name' => self::DAY_NAMES[$date->dayOfWeek] ?? '',
            'day_name_bn' => self::DAY_NAMES_BN[$date->dayOfWeek] ?? '',
            'start_time' => $start,
            'end_time' => $end,
            'time_label' => trim($start.' - '.$end, ' -'),
            'duration_minutes' => $duration,
            'total_marks' => (float) $schedule->total_marks,
            'room_id' => $schedule->room_id,
            'room_name' => $schedule->room?->name,
            'venue' => $schedule->room?->name,
            'seat_number' => $seat?->seat_number,
            'roll_number' => $seat?->roll_number,
            'days_remaining' => max(0, $daysRemaining),
            'is_today' => $daysRemaining === 0,
            'countdown_label' => $daysRemaining === 0 ? 'Today' : $daysRemaining.' day(s)',
            'admit_card' => [
                'available' => $card !== null && $card->status === 'issued' && $feeReasons === [],
                'issued' => $card !== null && $card->status === 'issued',
                'status' => $card?->status,
                'blocked' => $feeReasons !== [],
                'blocked_reasons' => $feeReasons,
            ],
        ];
    }

    protected function homeworkQuery(array $ctx)
    {
        if (! $ctx['history']) {
            return null;
        }
        $history = $ctx['history'];

        return HomeworkAssignment::where('homework_assignments.tenant_id', $ctx['tenantId'])
            ->where('homework_assignments.status', HomeworkAssignment::STATUS_PUBLISHED)
            ->where(function ($q) use ($history) {
                $q->whereNull('homework_assignments.academic_year_id')
                    ->orWhere('homework_assignments.academic_year_id', $history->academic_year_id);
            })
            ->where(function ($q) use ($history) {
                $q->whereNull('homework_assignments.school_class_id')
                    ->orWhere('homework_assignments.school_class_id', $history->school_class_id);
            })
            ->where(function ($q) use ($history) {
                $q->whereNull('homework_assignments.school_section_id');
                if ($history->school_section_id) {
                    $q->orWhere('homework_assignments.school_section_id', $history->school_section_id);
                }
            })
            ->with(['subject', 'teacher.user']);
    }

    protected function attachSubmissionStatus(array $ctx, Collection $homeworks): Collection
    {
        $submissions = HomeworkSubmission::where('tenant_id', $ctx['tenantId'])
            ->where('student_id', $ctx['student']->id)
            ->whereIn('homework_id', $homeworks->pluck('id')->all())
            ->get()
            ->keyBy('homework_id');

        return $homeworks->map(fn (HomeworkAssignment $hw) => $this->homeworkPayload($hw, $submissions->get($hw->id)))->values();
    }

    protected function homeworkPayload(HomeworkAssignment $homework, ?HomeworkSubmission $submission, bool $detail = false): array
    {
        $now = $this->nowForTenant($homework->tenant_id);
        $dueAt = $this->homeworkDueAt($homework);
        $status = $this->homeworkStatus($homework, $submission, $now, $dueAt);
        $subjectColor = $this->subjectColor($homework->subject_id);
        $remainingDays = (int) $now->copy()->startOfDay()->diffInDays($dueAt->copy()->startOfDay(), false);
        $overdueDays = $now->gt($dueAt) ? (int) $dueAt->copy()->startOfDay()->diffInDays($now->copy()->startOfDay()) : 0;

        $payload = [
            'id' => $homework->id,
            'title' => $homework->title,
            'description' => $homework->description,
            'homework_type' => $homework->homework_type,
            'homework_type_label' => ucfirst(str_replace('_', ' ', (string) $homework->homework_type)),
            'subject' => $homework->subject ? [
                'id' => $homework->subject->id,
                'name' => $homework->subject->subject_name,
                'code' => $homework->subject->subject_code,
            ] : null,
            'subject_color' => $subjectColor,
            'teacher' => $homework->teacher?->user ? [
                'id' => $homework->teacher->id,
                'name' => $this->personName($homework->teacher->user),
            ] : null,
            'assigned_date' => optional($homework->assigned_date)->toDateString(),
            'due_date' => optional($homework->due_date)->toDateString(),
            'due_time' => $homework->due_time ? $this->timeLabel($homework->due_time) : null,
            'due_at' => $dueAt->toIso8601String(),
            'total_marks' => $homework->total_marks !== null ? (float) $homework->total_marks : null,
            'submission_type' => $homework->submission_type,
            'submission_type_label' => ucfirst((string) $homework->submission_type),
            'attachment_files' => $homework->attachment_files ?? [],
            'status' => $status['status'],
            'status_label' => $status['label'],
            'is_due_today' => $dueAt->isSameDay($now),
            'is_overdue' => $status['status'] === 'overdue' || ($submission && $submission->is_late && $status['status'] === 'late_submitted'),
            'days_remaining' => $status['status'] === 'overdue' ? 0 : max(0, $remainingDays),
            'overdue_days' => $overdueDays,
            'due_countdown' => $status['due_countdown'],
            'submission' => $submission ? $this->submissionPayload($submission) : null,
            'allow_late_submission' => (bool) $homework->allow_late_submission,
            'late_penalty_percent' => $homework->late_penalty_percent !== null ? (float) $homework->late_penalty_percent : null,
            'allow_resubmit' => (bool) $homework->allow_resubmit,
            'submission_allowed' => $this->canSubmit($homework, $submission, $now),
        ];

        if ($detail) {
            $payload += [
                'instructions' => $homework->instructions,
                'rubric' => $homework->rubric ?? [],
                'allowed_file_types' => $homework->allowed_file_types ?? [],
                'max_file_size_kb' => $homework->max_file_size_kb,
                'late_submission_rules' => $homework->late_submission_rules,
                'max_resubmits' => 1,
                'rich_text_supported' => true,
                'image_embed_supported' => true,
                'draft_auto_save' => true,
            ];
        }

        return $payload;
    }

    protected function homeworkStatus(HomeworkAssignment $homework, ?HomeworkSubmission $submission, Carbon $now, Carbon $dueAt): array
    {
        if ($submission) {
            $map = [
                HomeworkSubmission::STATUS_DRAFT => 'Draft Saved',
                HomeworkSubmission::STATUS_SUBMITTED => 'Submitted',
                HomeworkSubmission::STATUS_LATE_SUBMITTED => 'Late Submitted',
                HomeworkSubmission::STATUS_GRADED => 'Graded',
            ];
            if ($submission->status === HomeworkSubmission::STATUS_DRAFT) {
                if ($now->gt($dueAt)) {
                    return ['status' => 'overdue', 'label' => 'Draft Saved (Overdue)', 'due_countdown' => 'Overdue'];
                }

                return ['status' => 'draft_saved', 'label' => $map[$submission->status], 'due_countdown' => $this->dueCountdown($dueAt, $now)];
            }

            return [
                'status' => $submission->status,
                'label' => $map[$submission->status] ?? ucfirst((string) $submission->status),
                'due_countdown' => $this->dueCountdown($dueAt, $now),
            ];
        }

        if ($now->gt($dueAt)) {
            return ['status' => 'overdue', 'label' => 'Overdue', 'due_countdown' => 'Overdue'];
        }

        return ['status' => 'not_started', 'label' => 'Not Started', 'due_countdown' => $this->dueCountdown($dueAt, $now)];
    }

    protected function dueCountdown(Carbon $dueAt, Carbon $now): string
    {
        if ($now->gt($dueAt)) {
            return 'Overdue';
        }
        if ($dueAt->isSameDay($now)) {
            $minutes = $now->diffInMinutes($dueAt, false);
            if ($minutes >= 60) {
                return intdiv((int) $minutes, 60).' hour(s) left';
            }

            return max(0, (int) $minutes).' minute(s) left';
        }

        return (int) $now->copy()->startOfDay()->diffInDays($dueAt->copy()->startOfDay(), false).' day(s) left';
    }

    protected function homeworkSummary(Student $student): array
    {
        $ctx = $this->context($student);
        $now = $this->now($student);
        $todayStart = $now->copy()->startOfDay();
        $weekEnd = $todayStart->copy()->endOfWeek(Carbon::SATURDAY);
        $homeworks = $this->homeworkQuery($ctx);
        if ($homeworks === null) {
            return [
                'due_today' => 0, 'due_this_week' => 0, 'overdue' => 0, 'pending_total' => 0,
                'submitted' => 0, 'graded' => 0, 'draft_saved' => 0, 'total' => 0,
            ];
        }
        $rows = $this->attachSubmissionStatus($ctx, $homeworks->get());
        $counts = [
            'due_today' => 0, 'due_this_week' => 0, 'overdue' => 0, 'pending_total' => 0,
            'submitted' => 0, 'graded' => 0, 'draft_saved' => 0, 'total' => $rows->count(),
        ];
        foreach ($rows as $row) {
            $hasSubmitted = in_array($row['status'], ['submitted', 'late_submitted', 'graded'], true);
            if (! $hasSubmitted) {
                $counts['pending_total']++;
            }
            if ($row['status'] === 'draft_saved') {
                $counts['draft_saved']++;
            }
            if (in_array($row['status'], ['submitted', 'late_submitted'], true)) {
                $counts['submitted']++;
            }
            if ($row['status'] === 'graded') {
                $counts['graded']++;
            }
            if (! $hasSubmitted && $row['is_due_today']) {
                $counts['due_today']++;
            }
            if (! $hasSubmitted && $row['due_date']) {
                $due = Carbon::parse($row['due_date'])->startOfDay();
                if ($due->gt($todayStart) && $due->lte($weekEnd)) {
                    $counts['due_this_week']++;
                }
            }
            if (! $hasSubmitted && $row['status'] === 'overdue') {
                $counts['overdue']++;
            }
        }

        return $counts;
    }

    protected function findHomework(array $ctx, string $homeworkId): HomeworkAssignment
    {
        $query = $this->homeworkQuery($ctx);
        $homework = $query ? $query->where('homework_assignments.id', $homeworkId)->first() : null;
        if (! $homework) {
            $this->fail('homework', 'Homework not found.');
        }

        return $homework;
    }

    protected function validatedSubmissionInput(HomeworkAssignment $homework, array $data, bool $requireContent): array
    {
        $text = isset($data['submission_text']) ? trim((string) $data['submission_text']) : null;
        if ($text === '') {
            $text = null;
        }
        $files = [];
        if (isset($data['files']) && is_array($data['files'])) {
            foreach (array_values($data['files']) as $file) {
                if (is_string($file) || is_numeric($file)) {
                    $clean = trim((string) $file);
                    if ($clean !== '') {
                        $files[] = $clean;
                    }
                }
            }
        }
        $files = array_values(array_unique($files));
        if (count($files) > 10) {
            $this->fail('files', 'A maximum of 10 files can be uploaded.');
        }

        $allowed = $homework->allowed_file_types ?? [];
        if ($allowed !== []) {
            $allowed = array_map(fn ($v) => strtolower(ltrim((string) $v, '.')), (array) $allowed);
            foreach ($files as $file) {
                $ext = strtolower(pathinfo(parse_url($file, PHP_URL_PATH) ?: $file, PATHINFO_EXTENSION));
                if ($ext !== '' && ! in_array($ext, $allowed, true)) {
                    $this->fail('files', 'File type .'.$ext.' is not allowed for this homework.');
                }
            }
        }

        $submissionType = (string) $homework->submission_type;
        if ($requireContent) {
            if ($submissionType === HomeworkAssignment::SUBMISSION_TEXT && $text === null) {
                $this->fail('submission_text', 'Text submission is required for this homework.');
            }
            if ($submissionType === HomeworkAssignment::SUBMISSION_FILE && $files === []) {
                $this->fail('files', 'At least one file is required for this homework.');
            }
            if ($submissionType === HomeworkAssignment::SUBMISSION_BOTH && $text === null && $files === []) {
                $this->fail('submission', 'Provide text or a file for this homework.');
            }
        }

        return [
            'submission_text' => $text,
            'files' => $files === [] ? null : $files,
        ];
    }

    protected function submissionPayload(HomeworkSubmission $submission): array
    {
        return [
            'id' => $submission->id,
            'homework_id' => $submission->homework_id,
            'student_id' => $submission->student_id,
            'status' => $submission->status,
            'status_label' => ucfirst(str_replace('_', ' ', (string) $submission->status)),
            'submission_text' => $submission->submission_text,
            'files' => $submission->files ?? [],
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'is_late' => (bool) $submission->is_late,
            'marks_obtained' => $submission->marks_obtained !== null ? (float) $submission->marks_obtained : null,
            'grade' => $submission->grade,
            'feedback' => $submission->feedback,
            'annotated_file' => $submission->annotated_file,
            'graded_at' => $submission->graded_at?->toIso8601String(),
            'resubmit_count' => (int) $submission->resubmit_count,
        ];
    }

    protected function canSubmit(HomeworkAssignment $homework, ?HomeworkSubmission $submission, Carbon $now): bool
    {
        if ($homework->status !== HomeworkAssignment::STATUS_PUBLISHED) {
            return false;
        }
        if ($submission && $submission->status === HomeworkSubmission::STATUS_GRADED) {
            return false;
        }
        if ($submission && in_array($submission->status, [HomeworkSubmission::STATUS_SUBMITTED, HomeworkSubmission::STATUS_LATE_SUBMITTED], true)) {
            return (bool) $homework->allow_resubmit;
        }
        if ($now->gt($this->homeworkDueAt($homework)) && ! $homework->allow_late_submission) {
            return false;
        }

        return true;
    }

    protected function homeworkDueAt(HomeworkAssignment $homework): Carbon
    {
        $tenantNow = $this->nowForTenant($homework->tenant_id);
        $tz = $tenantNow->timezone;
        $date = $homework->due_date ? $homework->due_date->toDateString() : $tenantNow->toDateString();
        $time = $homework->due_time ? $this->timeLabel($homework->due_time) : '23:59';
        if (strlen($time) === 5) {
            $time .= ':00';
        }

        return Carbon::parse($date.' '.$time, $tz);
    }

    protected function emptyHomeworkPage(int $perPage): array
    {
        return [
            'summary' => [
                'due_today' => 0, 'due_this_week' => 0, 'overdue' => 0, 'pending_total' => 0,
                'submitted' => 0, 'graded' => 0, 'draft_saved' => 0, 'total' => 0,
            ],
            'homeworks' => new LengthAwarePaginator([], 0, $perPage, 1, ['path' => request()->url()]),
            'filters' => [],
        ];
    }

    protected function activeFeeBlockReasons(string $tenantId, Student $student): array
    {
        $reasons = [];
        $blocks = FeeBlock::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->whereIn('block_type', [FeeBlock::TYPE_ADMIT_CARD, FeeBlock::TYPE_RESULT, FeeBlock::TYPE_REPORT_CARD])
            ->get();
        foreach ($blocks as $block) {
            if ($block->isEffectivelyBlocked()) {
                $reasons[] = $block->reason ?: 'Fee payment is due.';
            }
        }
        $overdue = StudentFeeBill::where('tenant_id', $tenantId)
            ->where('student_id', $student->id)
            ->whereIn('status', [StudentFeeBill::STATUS_ISSUED, StudentFeeBill::STATUS_PARTIALLY_PAID])
            ->where('due_amount', '>', 0)
            ->whereDate('due_date', '<', $this->nowForTenant($tenantId)->toDateString())
            ->sum('due_amount');
        if ((float) $overdue > 0) {
            $reasons[] = 'Overdue fee payment of '.number_format((float) $overdue, 2).' is pending.';
        }

        return array_values(array_unique($reasons));
    }

    protected function libraryFineBalance(Student $student): array
    {
        $member = LibraryMember::where('tenant_id', $student->tenant_id)
            ->where('student_id', $student->id)
            ->first();
        if (! $member) {
            return ['amount' => 0.0, 'currency' => $this->currency($student), 'member_id' => null];
        }
        $amount = (float) LibraryFine::where('tenant_id', $student->tenant_id)
            ->where('member_id', $member->id)
            ->whereIn('status', [LibraryFine::STATUS_PENDING, LibraryFine::STATUS_PARTIAL])
            ->sum('balance_amount');

        return ['amount' => round($amount, 2), 'currency' => $this->currency($student), 'member_id' => $member->id];
    }

    protected function canteenWalletBalance(Student $student): array
    {
        $wallet = CanteenWallet::where('tenant_id', $student->tenant_id)
            ->where('student_id', $student->id)
            ->first();

        return [
            'wallet_id' => $wallet?->wallet_id,
            'balance' => $wallet ? (float) $wallet->balance : 0.0,
            'currency' => $this->currency($student),
            'status' => $wallet?->status,
        ];
    }

    protected function studentPayload(Student $student, array $ctx): array
    {
        return [
            'id' => $student->id,
            'student_id' => $student->student_id,
            'name_en' => $student->name_en,
            'name_bn' => $student->name_bn,
            'name_ar' => $student->name_ar,
            'email' => $student->email,
            'mobile' => $student->mobile,
            'photo_url' => $student->photo_url ?? $ctx['student']->currentPhoto?->photo_url,
            'gender' => $student->gender,
            'date_of_birth' => optional($student->date_of_birth)->toDateString(),
            'blood_group' => $student->blood_group,
            'student_type' => $student->student_type,
            'is_active' => (bool) $student->is_active,
            'roll_number' => $ctx['history']?->roll_number,
        ];
    }

    protected function academicPayload(array $ctx): array
    {
        return [
            'academic_year_id' => $ctx['year']?->id,
            'academic_year' => $ctx['year']?->year_name,
            'academic_year_bn' => $ctx['year']?->year_name_bn,
            'class_id' => $ctx['class']?->id,
            'class_name' => $ctx['class']?->class_name,
            'class_name_bn' => $ctx['class']?->class_name_bn,
            'section_id' => $ctx['section']?->id,
            'section_name' => $ctx['section']?->section_name,
            'section_name_bn' => $ctx['section']?->section_name_bn,
            'roll_number' => $ctx['history']?->roll_number,
            'class_section' => $this->classSectionLabel($ctx),
        ];
    }

    protected function context(Student $student): array
    {
        $student->loadMissing([
            'tenant',
            'currentAcademic.academicYear',
            'currentAcademic.schoolClass',
            'currentAcademic.schoolSection',
            'currentPhoto',
        ]);

        return [
            'student' => $student,
            'tenantId' => $student->tenant_id,
            'tenant' => $student->tenant,
            'history' => $student->currentAcademic,
            'year' => $student->currentAcademic?->academicYear,
            'class' => $student->currentAcademic?->schoolClass,
            'section' => $student->currentAcademic?->schoolSection,
        ];
    }

    protected function classSectionLabel(array $ctx): string
    {
        $class = $ctx['class']?->class_name;
        $section = $ctx['section']?->section_name;
        if (! $class && ! $section) {
            return '';
        }

        return trim(($class ?: '').($section ? ' - '.$section : ''));
    }

    protected function greeting(Student $student, Carbon $now): string
    {
        $hour = (int) $now->format('G');
        $name = $student->name_bn ?: $student->name_en;
        if ($hour < 12) {
            $prefix = 'শুভ সকাল';
        } elseif ($hour < 17) {
            $prefix = 'শুভ অপরাহ্ণ';
        } elseif ($hour < 20) {
            $prefix = 'শুভ সন্ধ্যা';
        } else {
            $prefix = 'শুভ রাত্রি';
        }

        return $prefix.', '.$name.'!';
    }

    protected function greetingEnglish(Student $student, Carbon $now): string
    {
        $hour = (int) $now->format('G');
        $prefix = $hour < 12 ? 'Good Morning' : ($hour < 17 ? 'Good Afternoon' : ($hour < 20 ? 'Good Evening' : 'Good Night'));

        return $prefix.', '.($student->name_en ?: $student->name_bn).'!';
    }

    protected function dailyQuote(Carbon $now): array
    {
        $index = ($now->dayOfYear - 1) % count(self::MOTIVATIONAL_QUOTES);

        return self::MOTIVATIONAL_QUOTES[$index];
    }

    protected function now(Student $student): Carbon
    {
        return $this->nowForTenant($student->tenant_id);
    }

    protected function nowForTenant(string $tenantId): Carbon
    {
        $tenant = \App\Models\Tenant::where('id', $tenantId)->first();
        $tz = $tenant?->timezone ?: config('app.timezone', 'UTC');

        return Carbon::now($tz);
    }

    protected function parseMonth(?string $month, Carbon $fallback): Carbon
    {
        if ($month && preg_match('/^\d{4}-\d{2}$/', $month)) {
            return Carbon::createFromFormat('Y-m', $month, $fallback->timezone)->startOfMonth();
        }

        return $fallback->copy()->startOfMonth();
    }

    protected function dateTimeFor(Carbon $date, mixed $time): Carbon
    {
        $time = $this->timeLabel($time);
        if (strlen($time) === 5) {
            $time .= ':00';
        }

        return Carbon::parse($date->toDateString().' '.$time, $date->timezone);
    }

    protected function timeLabel(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('H:i');
        }

        return substr((string) $value, 0, 5);
    }

    protected function durationMinutes(mixed $start, mixed $end): ?int
    {
        if (! $start || ! $end) {
            return null;
        }
        $s = Carbon::parse($this->timeLabel($start));
        $e = Carbon::parse($this->timeLabel($end));

        return max(0, (int) $s->diffInMinutes($e));
    }

    protected function personName(mixed $user): ?string
    {
        if (! $user) {
            return null;
        }

        return $user->name_bn ?: $user->name_en ?: $user->name ?? null;
    }

    protected function attendanceLabel(?string $status): string
    {
        return match ($status) {
            StudentAttendance::STATUS_PRESENT => 'Present',
            StudentAttendance::STATUS_ABSENT => 'Absent',
            StudentAttendance::STATUS_LATE => 'Late',
            StudentAttendance::STATUS_ON_LEAVE => 'On Leave',
            StudentAttendance::STATUS_HALF_DAY => 'Half Day',
            StudentAttendance::STATUS_EXCUSED => 'Excused',
            StudentAttendance::STATUS_SUSPENDED => 'Suspended',
            'holiday' => 'Holiday',
            'weekend' => 'Weekend',
            'not_marked' => 'Not Marked',
            default => $status ? ucfirst(str_replace('_', ' ', $status)) : 'Not Marked',
        };
    }

    protected function holidayForDate(string $tenantId, Carbon $date): ?Holiday
    {
        return Holiday::where('tenant_id', $tenantId)
            ->whereDate('start_date', '<=', $date->toDateString())
            ->whereDate('end_date', '>=', $date->toDateString())
            ->orderBy('start_date')
            ->first();
    }

    protected function holidaysInRange(string $tenantId, Carbon $start, Carbon $end): Collection
    {
        return Holiday::where('tenant_id', $tenantId)
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->orderBy('start_date')
            ->get();
    }

    protected function holidayFromList(Collection $holidays, Carbon $date): ?Holiday
    {
        $day = $date->toDateString();
        foreach ($holidays as $holiday) {
            $start = Carbon::parse($holiday->start_date)->toDateString();
            $end = Carbon::parse($holiday->end_date)->toDateString();
            if ($day >= $start && $day <= $end) {
                return $holiday;
            }
        }

        return null;
    }

    protected function holidayPayload(Holiday $holiday): array
    {
        return [
            'id' => $holiday->id,
            'name' => $holiday->holiday_name,
            'name_bn' => $holiday->holiday_name_bn,
            'type' => $holiday->holiday_type,
            'start_date' => Carbon::parse($holiday->start_date)->toDateString(),
            'end_date' => Carbon::parse($holiday->end_date)->toDateString(),
            'description' => $holiday->description,
        ];
    }

    protected function subjectColor(?string $subjectId): string
    {
        $palette = ['#2563eb', '#16a34a', '#d97706', '#dc2626', '#7c3aed', '#0891b2', '#db2777', '#4f46e5', '#059669'];
        if (! $subjectId) {
            return $palette[0];
        }

        return $palette[abs(crc32($subjectId)) % count($palette)];
    }

    protected function admitCardHtml(Student $student, ExamSchedule $schedule, ?ExamSeatingPlan $seat, ?AdmitCard $card, array $payload): string
    {
        $school = $this->schoolName($student);
        $meta = [
            'Student Name' => $student->name_en,
            'Student ID' => $student->student_id,
            'Exam' => $schedule->calendar?->name,
            'Exam Type' => $schedule->examType?->name,
            'Subject' => $schedule->subject?->subject_name,
            'Date' => Carbon::parse($schedule->exam_date)->toDateString(),
            'Time' => $this->timeLabel($schedule->start_time).' - '.$this->timeLabel($schedule->end_time),
            'Room / Venue' => $schedule->room?->name,
            'Seat Number' => $seat?->seat_number,
            'Roll Number' => $seat?->roll_number,
            'QR Code' => $card?->qr_code,
            'Status' => $payload['status'],
        ];
        $html = $this->printHtml('Admit Card', $school, $meta, [], [], $payload['instructions']);
        if (! $payload['available'] && $payload['reasons'] !== []) {
            $html = str_replace('</body>', '<p><strong>Blocked:</strong> '.htmlspecialchars(implode('; ', $payload['reasons']), ENT_QUOTES, 'UTF-8').'</p></body>', $html);
        }

        return $html;
    }

    protected function printHtml(
        string $title,
        string $schoolName,
        array $meta = [],
        array $columns = [],
        array $rows = [],
        array $notes = []
    ): string {
        $esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$esc($title).'</title>';
        $html .= '<style>body{font-family:Arial,sans-serif;color:#111;margin:24px;}h1{font-size:20px;margin:0 0 4px;}h2{font-size:16px;margin:0 0 16px;font-weight:500;}table{width:100%;border-collapse:collapse;margin:12px 0;}th,td{border:1px solid #999;padding:6px 8px;font-size:12px;text-align:left;}th{background:#f1f5f9;}ul{margin:8px 0 0 18px;font-size:12px;}</style></head><body>';
        $html .= '<h1>'.$esc($title).'</h1><h2>'.$esc($schoolName).'</h2>';
        if ($meta !== []) {
            $html .= '<table><tbody>';
            foreach ($meta as $label => $value) {
                $html .= '<tr><th>'.$esc($label).'</th><td>'.$esc(is_scalar($value) || $value === null ? $value : json_encode($value)).'</td></tr>';
            }
            $html .= '</tbody></table>';
        }
        if ($columns !== []) {
            $html .= '<table><thead><tr>';
            foreach ($columns as $column) {
                $html .= '<th>'.$esc($column).'</th>';
            }
            $html .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach (array_values((array) $row) as $cell) {
                    $html .= '<td>'.$esc(is_scalar($cell) || $cell === null ? $cell : json_encode($cell)).'</td>';
                }
                $html .= '</tr>';
            }
            if ($rows === []) {
                $html .= '<tr><td colspan="'.count($columns).'">No records found.</td></tr>';
            }
            $html .= '</tbody></table>';
        }
        if ($notes !== []) {
            $html .= '<ul>';
            foreach ($notes as $note) {
                $html .= '<li>'.$esc($note).'</li>';
            }
            $html .= '</ul>';
        }
        $html .= '</body></html>';

        return $html;
    }

    protected function schoolName(Student $student): string
    {
        $tenant = $student->tenant ?: \App\Models\Tenant::where('id', $student->tenant_id)->first();

        return ($tenant?->name_en ?: $tenant?->name_bn) ?: 'School';
    }

    protected function currency(Student $student): string
    {
        $tenant = $student->tenant ?: \App\Models\Tenant::where('id', $student->tenant_id)->first();

        return $tenant?->currency ?: 'BDT';
    }

    protected function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
