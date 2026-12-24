<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventParticipant;
use App\Models\EventRegistrationForm;
use App\Models\EventReport;
use App\Models\EventTask;
use App\Models\EventTicketOrder;
use App\Models\EventTicketRefund;
use App\Models\EventTicketType;
use App\Models\EventVolunteer;
use App\Models\EventVolunteerApplication;
use App\Models\EventVolunteerAssignment;
use App\Models\EventVolunteerAttendance;
use App\Models\EventVolunteerRating;
use App\Models\EventVolunteerRole;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class EventAnalyticsService
{
    public function __construct(
        protected EventExpenseService $expenses,
        protected EventFeedbackService $feedback
    ) {
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    private function round2(float $value): float
    {
        return round($value, 2);
    }

    private function nextNumber(string $modelClass, string $tenantId, string $column, string $prefix, int $pad = 4): string
    {
        $numbers = $modelClass::where('tenant_id', $tenantId)
            ->where($column, 'like', $prefix.'%')->pluck($column);
        $max = 0;
        foreach ($numbers as $number) {
            $suffix = substr((string) $number, strlen($prefix));
            $seq = (int) $suffix;
            if ($seq > $max) {
                $max = $seq;
            }
        }
        $candidate = $prefix.str_pad((string) ($max + 1), $pad, '0', STR_PAD_LEFT);
        while ($modelClass::where('tenant_id', $tenantId)->where($column, $candidate)->exists()) {
            $max++;
            $candidate = $prefix.str_pad((string) ($max + 1), $pad, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    // ===== Dashboard metrics =====

    public function dashboard(Event $event): array
    {
        return [
            'event' => $this->eventSummary($event),
            'pre_event' => $this->preEventMetrics($event),
            'post_event' => $this->postEventMetrics($event),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function preEvent(Event $event): array
    {
        return [
            'event' => $this->eventSummary($event),
            'pre_event' => $this->preEventMetrics($event),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function postEvent(Event $event, array $options = []): array
    {
        return [
            'event' => $this->eventSummary($event),
            'post_event' => $this->postEventMetrics($event, $options),
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function eventSummary(Event $event): array
    {
        return [
            'id' => $event->id,
            'name_en' => $event->name_en,
            'name_bn' => $event->name_bn,
            'code' => $event->code,
            'event_type' => $event->event_type,
            'category' => $event->category,
            'status' => $event->status,
            'start_at' => $event->start_at?->toIso8601String(),
            'end_at' => $event->end_at?->toIso8601String(),
            'expected_attendees' => $event->expected_attendees,
            'max_capacity' => $event->max_capacity,
            'venue_name' => $event->venue_name,
        ];
    }

    public function preEventMetrics(Event $event): array
    {
        $participants = EventParticipant::where('event_id', $event->id)->get();
        $registered = $participants->where('status', '!=', EventParticipant::STATUS_CANCELLED)->count();
        $confirmed = $participants->where('status', EventParticipant::STATUS_CONFIRMED)->count();
        $waiting = $participants->whereIn('status', [EventParticipant::STATUS_WAITING, EventParticipant::STATUS_OFFERED])->count();
        $cancelled = $participants->where('status', EventParticipant::STATUS_CANCELLED)->count();
        $formCapacity = (int) EventRegistrationForm::where('event_id', $event->id)->value('capacity_limit');
        $capacity = (int) ($event->max_capacity ?: $formCapacity ?: $event->expected_attendees ?: 0);

        $types = EventTicketType::where('event_id', $event->id)->get();
        $paidOrders = EventTicketOrder::where('event_id', $event->id)
            ->whereIn('payment_status', [EventTicketOrder::STATUS_PAID, EventTicketOrder::STATUS_PARTIALLY_REFUNDED, EventTicketOrder::STATUS_REFUNDED])
            ->get();
        $refunds = (float) EventTicketRefund::where('event_id', $event->id)
            ->where('status', EventTicketRefund::STATUS_PROCESSED)->sum('amount');
        $ticketCapacity = (int) $types->sum('total_quantity');
        $ticketsSold = (int) $types->sum('sold_quantity');
        $ticketsReserved = (int) $types->sum('reserved_quantity');
        $ticketRevenue = $this->round2((float) $paidOrders->sum('total_amount'));
        $potentialTicketRevenue = $this->round2((float) $types->sum(fn (EventTicketType $t) => (float) $t->price * (int) $t->total_quantity));

        $tasks = EventTask::where('event_id', $event->id)->get();
        $totalTasks = $tasks->count();
        $completedTasks = $tasks->where('status', EventTask::STATUS_COMPLETED)->count();
        $overdueTasks = $tasks->filter(fn (EventTask $t) => $t->due_at && $t->due_at->lt(now())
            && ! in_array($t->status, [EventTask::STATUS_COMPLETED, EventTask::STATUS_CANCELLED], true))->count();

        $applications = EventVolunteerApplication::where('event_id', $event->id)->get();
        $selectedVolunteers = $applications->where('status', EventVolunteerApplication::STATUS_SELECTED)->count();
        $activeAssignments = EventVolunteerAssignment::where('event_id', $event->id)
            ->whereIn('status', EventVolunteerAssignment::ACTIVE_STATUSES)->count();
        $rolesNeeded = (int) EventVolunteerRole::where('event_id', $event->id)->sum('number_needed');

        $budget = $this->expenses->budgetVsActual($event);
        $budgetTotals = $budget['totals'];

        $daysUntil = null;
        if ($event->start_at) {
            $daysUntil = (int) now()->startOfDay()->diffInDays($event->start_at->copy()->startOfDay(), false);
        }

        return [
            'registration' => [
                'registered' => $registered,
                'confirmed' => $confirmed,
                'waiting' => $waiting,
                'cancelled' => $cancelled,
                'capacity' => $capacity,
                'registration_rate_percent' => $capacity > 0 ? $this->round2(($registered / $capacity) * 100) : 0.0,
                'confirmation_rate_percent' => $registered > 0 ? $this->round2(($confirmed / $registered) * 100) : 0.0,
            ],
            'ticket_sales' => [
                'types_count' => $types->count(),
                'total_tickets_available' => $ticketCapacity,
                'tickets_sold' => $ticketsSold,
                'tickets_reserved' => $ticketsReserved,
                'tickets_remaining' => max(0, $ticketCapacity - $ticketsSold - $ticketsReserved),
                'sales_progress_percent' => $ticketCapacity > 0 ? $this->round2(($ticketsSold / $ticketCapacity) * 100) : 0.0,
                'paid_orders' => $paidOrders->count(),
                'ticket_revenue' => $ticketRevenue,
                'refunds_processed' => $this->round2($refunds),
                'net_ticket_revenue' => $this->round2($ticketRevenue - $refunds),
                'potential_revenue' => $potentialTicketRevenue,
            ],
            'budget_utilization' => [
                'has_budget' => (bool) $budget['has_budget'],
                'budget_amount' => $budgetTotals['budget_amount'],
                'actual_amount' => $budgetTotals['actual_amount'],
                'remaining' => $budgetTotals['remaining'],
                'percent_used' => $budgetTotals['percent_used'],
                'status' => $budgetTotals['status'],
                'by_category' => $budget['rows'],
                'color_legend' => $budget['color_legend'],
            ],
            'task_completion' => [
                'total' => $totalTasks,
                'completed' => $completedTasks,
                'in_progress' => $tasks->where('status', EventTask::STATUS_IN_PROGRESS)->count(),
                'not_started' => $tasks->where('status', EventTask::STATUS_NOT_STARTED)->count(),
                'blocked' => $tasks->where('status', EventTask::STATUS_BLOCKED)->count(),
                'overdue' => $overdueTasks,
                'completion_rate_percent' => $totalTasks > 0 ? $this->round2(($completedTasks / $totalTasks) * 100) : 0.0,
            ],
            'volunteer_enrollment' => [
                'applications' => $applications->count(),
                'selected' => $selectedVolunteers,
                'pending' => $applications->where('status', EventVolunteerApplication::STATUS_PENDING)->count(),
                'waitlisted' => $applications->where('status', EventVolunteerApplication::STATUS_WAITLISTED)->count(),
                'active_assignments' => $activeAssignments,
                'roles_needed' => $rolesNeeded,
                'enrollment_rate_percent' => $rolesNeeded > 0 ? $this->round2(($activeAssignments / $rolesNeeded) * 100) : 0.0,
            ],
            'days_until_event' => $daysUntil,
        ];
    }

    public function postEventMetrics(Event $event, array $options = []): array
    {
        $participants = EventParticipant::where('event_id', $event->id)->get();
        $registeredParticipants = $participants->where('status', '!=', EventParticipant::STATUS_CANCELLED);
        $registered = $registeredParticipants->count();
        $attended = $participants->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)->count();
        $expected = (int) ($event->expected_attendees ?: $event->max_capacity ?: $registered);
        $noShow = max(0, $registered - $attended);
        $byType = [];
        foreach (EventParticipant::TYPES as $type => $label) {
            $byType[] = [
                'participant_type' => $type,
                'label' => $label,
                'registered' => $registeredParticipants->where('participant_type', $type)->count(),
                'attended' => $participants->where('participant_type', $type)
                    ->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)->count(),
            ];
        }

        $pnl = $this->expenses->pnl($event);
        $financial = $pnl['financial_summary'];
        $budget = $this->expenses->budgetVsActual($event);
        $budgetTotal = (float) $budget['totals']['budget_amount'];
        $expenseTotal = (float) $financial['total_investment_expense'];
        $expenseUsage = $budgetTotal > 0 ? $this->round2(($expenseTotal / $budgetTotal) * 100) : ($expenseTotal > 0 ? 100.0 : 0.0);
        $expenseStatus = $expenseTotal > $budgetTotal
            ? ['key' => 'over_budget', 'label' => 'Over Budget', 'color' => EventExpenseService::STATUS_COLORS['over_budget']]
            : ($budgetTotal > 0 ? $this->budgetStatusFor($expenseUsage) : ['key' => 'no_budget', 'label' => 'No Budget', 'color' => '#64748b']);

        $revenueTarget = $options['revenue_target'] ?? $this->latestReportValue($event, 'financial_targets.revenue_target');
        if ($revenueTarget === null || $revenueTarget === '') {
            $revenueTarget = $this->defaultRevenueTarget($event);
        }
        $revenueTarget = (float) $revenueTarget;
        $totalIncome = (float) $financial['total_revenue_income'];

        $volunteers = $this->volunteerReport($event);
        $feedback = $this->feedback->analytics($event);
        $socialEngagement = $options['social_media_engagement']
            ?? $this->latestReportValue($event, 'social_media_engagement')
            ?? 0;

        return [
            'attendance' => [
                'total_registered' => $registered,
                'total_attended' => $attended,
                'expected_attendees' => $expected,
                'no_show' => $noShow,
                'no_show_rate_percent' => $registered > 0 ? $this->round2(($noShow / $registered) * 100) : 0.0,
                'attendance_rate_percent' => $expected > 0 ? $this->round2(($attended / $expected) * 100) : 0.0,
                'show_rate_of_registered_percent' => $registered > 0 ? $this->round2(($attended / $registered) * 100) : 0.0,
                'category_breakdown' => $byType,
            ],
            'revenue_vs_target' => [
                'total_revenue' => $this->round2($totalIncome),
                'revenue_target' => $this->round2($revenueTarget),
                'variance' => $this->round2($totalIncome - $revenueTarget),
                'achievement_percent' => $revenueTarget > 0 ? $this->round2(($totalIncome / $revenueTarget) * 100) : null,
                'target_met' => $revenueTarget > 0 ? $totalIncome >= $revenueTarget : null,
            ],
            'expense_vs_budget' => [
                'budget_amount' => $this->round2($budgetTotal),
                'expense_amount' => $this->round2($expenseTotal),
                'variance' => $this->round2($budgetTotal - $expenseTotal),
                'utilization_percent' => $expenseUsage,
                'status' => $expenseStatus,
                'has_budget' => (bool) $budget['has_budget'],
            ],
            'volunteer_performance' => [
                'total_volunteers' => $volunteers['summary']['total_volunteers'],
                'total_hours' => $volunteers['summary']['total_hours'],
                'average_rating' => $volunteers['summary']['average_rating'],
                'ratings_count' => $volunteers['summary']['ratings_count'],
                'attendance_records' => $volunteers['summary']['attendance_records'],
                'assignments_completed' => $volunteers['summary']['assignments_completed'],
                'assignment_completion_rate_percent' => $volunteers['summary']['assignment_completion_rate_percent'],
                'top_performers' => $volunteers['top_performers'],
            ],
            'satisfaction' => [
                'average_rating' => $feedback['summary']['average_rating'],
                'total_responses' => $feedback['summary']['total_responses'],
                'positive_percent' => $feedback['summary']['positive_percent'],
                'negative_percent' => $feedback['summary']['negative_percent'],
                'neutral_percent' => $feedback['summary']['neutral_percent'],
                'response_rate_percent' => $feedback['response_rate']['response_rate_percent'],
                'would_attend_next_year' => $feedback['summary']['would_attend_next_year'],
            ],
            'social_media_engagement' => [
                'count' => (int) $socialEngagement,
                'source' => array_key_exists('social_media_engagement', $options) ? 'manual' : 'report_snapshot',
            ],
            'financial_summary' => $financial,
        ];
    }

    private function budgetStatusFor(float $percent): array
    {
        if ($percent >= 100) {
            return ['key' => 'over_budget', 'label' => 'Over Budget', 'color' => EventExpenseService::STATUS_COLORS['over_budget']];
        }
        if ($percent > 90) {
            return ['key' => 'warning', 'label' => 'Warning', 'color' => EventExpenseService::STATUS_COLORS['warning']];
        }
        if ($percent > 70) {
            return ['key' => 'caution', 'label' => 'Caution', 'color' => EventExpenseService::STATUS_COLORS['caution']];
        }

        return ['key' => 'safe', 'label' => 'Safe', 'color' => EventExpenseService::STATUS_COLORS['safe']];
    }

    private function defaultRevenueTarget(Event $event): float
    {
        $types = EventTicketType::where('event_id', $event->id)->get();

        return $this->round2((float) $types->sum(fn (EventTicketType $t) => (float) $t->price * (int) $t->total_quantity));
    }

    private function latestReportValue(Event $event, string $path): mixed
    {
        $report = EventReport::where('event_id', $event->id)->orderByDesc('created_at')->first();
        if (! $report || ! is_array($report->snapshot)) {
            return null;
        }

        return data_get($report->snapshot, $path);
    }

    public function volunteerReport(Event $event): array
    {
        $applications = EventVolunteerApplication::where('event_id', $event->id)->get();
        $selectedVolunteerIds = $applications->where('status', EventVolunteerApplication::STATUS_SELECTED)
            ->pluck('volunteer_id')->unique()->values();
        $totalVolunteers = $selectedVolunteerIds->count();
        if ($totalVolunteers === 0) {
            $totalVolunteers = EventVolunteerAssignment::where('event_id', $event->id)
                ->where('status', '!=', EventVolunteerAssignment::STATUS_CANCELLED)
                ->distinct('volunteer_id')->count('volunteer_id');
        }

        $attendances = EventVolunteerAttendance::where('event_id', $event->id)->get();
        $totalHours = $this->round2((float) $attendances->sum('worked_hours'));
        $assignments = EventVolunteerAssignment::where('event_id', $event->id)->get();
        $considered = $assignments->where('status', '!=', EventVolunteerAssignment::STATUS_CANCELLED);
        $completed = $assignments->where('status', EventVolunteerAssignment::STATUS_COMPLETED)->count();
        $roles = EventVolunteerRole::where('event_id', $event->id)->orderBy('sort_order')->get();
        $roleRows = [];
        foreach ($roles as $role) {
            $roleAssignments = $assignments->where('role_id', $role->id);
            $volunteerIds = $roleAssignments->pluck('volunteer_id')->unique();
            $roleHours = $this->round2((float) $attendances->whereIn('volunteer_id', $volunteerIds)->sum('worked_hours'));
            $roleRows[] = [
                'role_id' => $role->id,
                'role_name' => $role->name,
                'number_needed' => (int) $role->number_needed,
                'assigned' => $volunteerIds->count(),
                'completed_assignments' => $roleAssignments->where('status', EventVolunteerAssignment::STATUS_COMPLETED)->count(),
                'total_hours' => $roleHours,
            ];
        }

        $ratings = EventVolunteerRating::where('event_id', $event->id)->with('volunteer:id,volunteer_code,name')->get();
        $avgRating = $ratings->count() > 0 ? $this->round2((float) $ratings->avg('overall')) : 0.0;
        $topPerformers = $ratings->groupBy('volunteer_id')->map(function ($rows, $volunteerId) {
            $first = $rows->first();

            return [
                'volunteer_id' => $volunteerId,
                'volunteer_code' => $first->volunteer?->volunteer_code,
                'volunteer_name' => $first->volunteer?->name,
                'ratings_count' => $rows->count(),
                'average_rating' => $this->round2((float) $rows->avg('overall')),
            ];
        })->sortByDesc('average_rating')->take(5)->values()->all();

        return [
            'summary' => [
                'total_volunteers' => $totalVolunteers,
                'applications' => $applications->count(),
                'selected' => $applications->where('status', EventVolunteerApplication::STATUS_SELECTED)->count(),
                'total_hours' => $totalHours,
                'attendance_records' => $attendances->count(),
                'assignments_total' => $considered->count(),
                'assignments_completed' => $completed,
                'assignment_completion_rate_percent' => $considered->count() > 0 ? $this->round2(($completed / $considered->count()) * 100) : 0.0,
                'average_rating' => $avgRating,
                'ratings_count' => $ratings->count(),
            ],
            'role_wise_breakdown' => $roleRows,
            'top_performers' => $topPerformers,
        ];
    }

    // ===== Comprehensive report =====

    public function buildReport(Event $event, array $options = []): array
    {
        $event->refresh();
        $pre = $this->preEventMetrics($event);
        $post = $this->postEventMetrics($event, $options);
        $pnl = $this->expenses->pnl($event);
        $variance = $this->expenses->varianceReport($event);
        $volunteers = $this->volunteerReport($event);
        $feedback = $this->feedback->analytics($event);

        $whatWentWell = $this->normalizeList($options['what_went_well'] ?? null);
        if (empty($whatWentWell)) {
            $whatWentWell = $this->defaultWhatWentWell($post, $pnl, $feedback, $variance);
        }
        $couldImprove = $this->normalizeList($options['what_could_improve'] ?? null);
        if (empty($couldImprove)) {
            $couldImprove = $this->defaultWhatCouldImprove($post, $feedback, $variance);
        }
        $recommendations = $this->normalizeList($options['recommendations'] ?? null);
        if (empty($recommendations)) {
            $recommendations = $this->defaultRecommendations($post, $feedback, $variance, $volunteers);
        }

        $executiveSummary = trim((string) ($options['executive_summary'] ?? ''));
        if ($executiveSummary === '') {
            $executiveSummary = $this->defaultExecutiveSummary($event, $post, $pnl, $feedback);
        }

        $feedbackSummary = [
            'overall_rating' => $feedback['summary']['average_rating'],
            'total_responses' => $feedback['summary']['total_responses'],
            'response_rate_percent' => $feedback['response_rate']['response_rate_percent'],
            'category_ratings' => $feedback['category_ratings'],
            'sentiment' => $feedback['sentiment'],
            'would_attend_next_year' => $feedback['summary']['would_attend_next_year'],
            'key_comments' => $feedback['key_comments'],
            'word_cloud' => $feedback['word_cloud'],
        ];

        return [
            'event' => $this->eventSummary($event),
            'generated_at' => now()->toIso8601String(),
            'executive_summary' => $executiveSummary,
            'pre_event_metrics' => $pre,
            'attendance_report' => $post['attendance'],
            'financial_report' => [
                'revenue_summary' => $pnl['income'],
                'expense_summary' => $pnl['expenses'],
                'pnl_statement' => $pnl['statement'],
                'financial_summary' => $pnl['financial_summary'],
                'budget_variance' => $variance,
                'revenue_vs_target' => $post['revenue_vs_target'],
                'expense_vs_budget' => $post['expense_vs_budget'],
            ],
            'volunteer_report' => $volunteers,
            'feedback_summary' => $feedbackSummary,
            'lessons_learned' => [
                'what_went_well' => $whatWentWell,
                'what_could_improve' => $couldImprove,
                'recommendations_for_next_time' => $recommendations,
            ],
            'photo_gallery' => $options['photo_gallery'] ?? [],
            'financial_targets' => [
                'revenue_target' => $post['revenue_vs_target']['revenue_target'],
            ],
            'social_media_engagement' => $post['social_media_engagement']['count'],
        ];
    }

    private function normalizeList(mixed $value): array
    {
        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? [] : [$trimmed];
        }
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $value), fn ($v) => $v !== null && $v !== ''));
    }

    private function defaultExecutiveSummary(Event $event, array $post, array $pnl, array $feedback): string
    {
        $attendance = $post['attendance'];
        $financial = $pnl['financial_summary'];

        return sprintf(
            '%s (%s) was held on %s. %d participant(s) registered and %d attended (%.2f%% attendance rate against expected %d). Total revenue was %s BDT against total expense of %s BDT, resulting in a net %s of %s BDT (P&L margin %.2f%%). Feedback average rating was %.2f/5 from %d response(s) with %.2f%% positive sentiment.',
            $event->name_en,
            $event->code,
            $event->start_at?->format('d M Y') ?? 'N/A',
            $attendance['total_registered'],
            $attendance['total_attended'],
            $attendance['attendance_rate_percent'],
            $attendance['expected_attendees'],
            number_format((float) $financial['total_revenue_income'], 2),
            number_format((float) $financial['total_investment_expense'], 2),
            $financial['net_surplus_deficit'] >= 0 ? 'surplus' : 'deficit',
            number_format(abs((float) $financial['net_surplus_deficit']), 2),
            (float) $financial['pl_margin_percent'],
            $feedback['summary']['average_rating'],
            $feedback['summary']['total_responses'],
            $feedback['summary']['positive_percent']
        );
    }

    private function defaultWhatWentWell(array $post, array $pnl, array $feedback, array $variance): array
    {
        $items = [];
        $financial = $pnl['financial_summary'];
        if ($financial['net_surplus_deficit'] >= 0) {
            $items[] = 'Event finished with a net surplus of '.number_format((float) $financial['net_surplus_deficit'], 2).' BDT (P&L margin '.(float) $financial['pl_margin_percent'].'%).';
        }
        if ($post['attendance']['attendance_rate_percent'] >= 75) {
            $items[] = 'Strong attendance: '.(float) $post['attendance']['attendance_rate_percent'].'% of expected attendees participated.';
        }
        if ($feedback['summary']['total_responses'] > 0 && $feedback['summary']['average_rating'] >= 4) {
            $items[] = 'Participants rated the event '.(float) $feedback['summary']['average_rating'].'/5 across '.$feedback['summary']['total_responses'].' response(s).';
        }
        $underBudget = collect($variance['rows'] ?? [])->where('variance_type', 'under_budget')->take(2);
        foreach ($underBudget as $row) {
            $items[] = ($row['label'] ?? $row['category']).' stayed under budget by '.number_format((float) abs($row['variance_amount']), 2).' BDT.';
        }
        if (empty($items)) {
            $items[] = 'Event was successfully executed as planned with all major milestones completed.';
        }

        return array_values(array_unique($items));
    }

    private function defaultWhatCouldImprove(array $post, array $feedback, array $variance): array
    {
        $items = [];
        $overBudget = collect($variance['rows'] ?? [])->where('variance_type', 'over_budget');
        foreach ($overBudget as $row) {
            $items[] = ($row['label'] ?? $row['category']).' exceeded budget by '.number_format((float) abs($row['variance_amount']), 2).' BDT.';
        }
        if ($post['attendance']['no_show_rate_percent'] > 20) {
            $items[] = 'No-show rate was '.(float) $post['attendance']['no_show_rate_percent'].'%; consider confirmation reminders before event day.';
        }
        foreach ($feedback['key_comments'] ?? [] as $comment) {
            if (! empty($comment['improvements']) && count($items) < 5) {
                $items[] = trim((string) $comment['improvements']);
            }
        }
        if (empty($items)) {
            $items[] = 'No significant issues identified; continue monitoring operational details.';
        }

        return array_values(array_unique(array_slice($items, 0, 6)));
    }

    private function defaultRecommendations(array $post, array $feedback, array $variance, array $volunteers): array
    {
        $items = [];
        if ($post['expense_vs_budget']['status']['key'] === 'over_budget') {
            $items[] = 'Review over-budget categories and tighten approval controls for the next event.';
        }
        foreach ($feedback['key_comments'] ?? [] as $comment) {
            if (! empty($comment['suggestions']) && count($items) < 5) {
                $items[] = trim((string) $comment['suggestions']);
            }
        }
        if ($volunteers['summary']['assignment_completion_rate_percent'] < 80 && $volunteers['summary']['assignments_total'] > 0) {
            $items[] = 'Strengthen volunteer briefing and backup coverage to improve assignment completion.';
        }
        if ($post['satisfaction']['total_responses'] === 0) {
            $items[] = 'Collect attendee feedback via QR/SMS/email to measure satisfaction for future improvements.';
        }
        if (empty($items)) {
            $items[] = 'Reuse the approved budget structure, volunteer plan and schedule as a baseline for the next event.';
        }

        return array_values(array_unique(array_slice($items, 0, 6)));
    }

    // ===== Report CRUD & distribution =====

    public function listReports(Event $event, array $filters = [], int $perPage = 20): LengthAwarePaginator
    {
        $query = EventReport::where('event_id', $event->id)
            ->with('generator:id,name_en,name_bn')
            ->orderByDesc('created_at');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['report_type'])) {
            $query->where('report_type', $filters['report_type']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', '%'.$search.'%')
                    ->orWhere('report_number', 'like', '%'.$search.'%')
                    ->orWhere('executive_summary', 'like', '%'.$search.'%');
            });
        }
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventReport $r) => $this->reportPayload($r, false));

        return $paginator;
    }

    public function reportPayload(EventReport $report, bool $detailed = true): array
    {
        $report->loadMissing('generator:id,name_en,name_bn');
        $payload = [
            'id' => $report->id,
            'event_id' => $report->event_id,
            'report_number' => $report->report_number,
            'title' => $report->title,
            'report_type' => $report->report_type,
            'report_type_label' => EventReport::TYPES[$report->report_type] ?? $report->report_type,
            'executive_summary' => $report->executive_summary,
            'what_went_well' => $report->what_went_well ?? [],
            'what_could_improve' => $report->what_could_improve ?? [],
            'recommendations' => $report->recommendations ?? [],
            'photo_gallery' => $report->photo_gallery ?? [],
            'status' => $report->status,
            'generated_by' => $report->generated_by,
            'generator_name' => $report->generator?->name_en ?? $report->generator?->name_bn,
            'generated_at' => $report->generated_at?->toIso8601String(),
            'emailed_at' => $report->emailed_at?->toIso8601String(),
            'email_recipients' => $report->email_recipients ?? [],
            'shared_to' => $report->shared_to ?? [],
            'shared_at' => $report->shared_at?->toIso8601String(),
            'archived_at' => $report->archived_at?->toIso8601String(),
            'notes' => $report->notes,
            'created_at' => $report->created_at?->toIso8601String(),
            'updated_at' => $report->updated_at?->toIso8601String(),
        ];
        if ($detailed) {
            $payload['snapshot'] = $report->snapshot;
            $payload['financial_summary'] = data_get($report->snapshot, 'financial_report.financial_summary');
            $payload['attendance_report'] = data_get($report->snapshot, 'attendance_report');
            $payload['feedback_summary'] = data_get($report->snapshot, 'feedback_summary');
            $payload['volunteer_report'] = data_get($report->snapshot, 'volunteer_report');
        } else {
            $payload['financial_summary'] = data_get($report->snapshot, 'financial_report.financial_summary');
        }

        return $payload;
    }

    public function findReport(Event $event, string $id): EventReport
    {
        $report = EventReport::where('event_id', $event->id)->find($id);
        if (! $report) {
            $this->fail('report', 'Event report not found.');
        }

        return $report;
    }

    public function createReport(Event $event, array $data, User $actor): EventReport
    {
        $reportType = $data['report_type'] ?? 'comprehensive';
        if (! array_key_exists($reportType, EventReport::TYPES)) {
            $this->fail('report_type', 'Invalid report type.');
        }
        $snapshot = $this->buildReport($event, $data);
        $lessons = $snapshot['lessons_learned'];

        $report = EventReport::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'report_number' => $this->nextNumber(EventReport::class, $event->tenant_id, 'report_number', 'RPT-'.now()->format('Y').'-'),
            'title' => $data['title'] ?? ($event->name_en.' - Comprehensive Report'),
            'report_type' => $reportType,
            'executive_summary' => $snapshot['executive_summary'],
            'what_went_well' => $data['what_went_well'] ?? $lessons['what_went_well'],
            'what_could_improve' => $data['what_could_improve'] ?? $lessons['what_could_improve'],
            'recommendations' => $data['recommendations'] ?? $lessons['recommendations_for_next_time'],
            'photo_gallery' => $data['photo_gallery'] ?? [],
            'snapshot' => $snapshot,
            'status' => EventReport::STATUS_DRAFT,
            'generated_by' => $actor->id,
            'generated_at' => now(),
            'notes' => $data['notes'] ?? null,
        ]);

        return $report->fresh();
    }

    public function updateReport(EventReport $report, array $data): EventReport
    {
        if ($report->status === EventReport::STATUS_ARCHIVED) {
            $this->fail('report', 'Archived reports cannot be edited.');
        }
        $update = [];
        foreach (['title', 'executive_summary', 'what_went_well', 'what_could_improve', 'recommendations', 'photo_gallery', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        if ($report->snapshot) {
            $snapshot = $report->snapshot;
            if (array_key_exists('revenue_target', $data)) {
                $snapshot['financial_targets']['revenue_target'] = $this->round2((float) $data['revenue_target']);
            }
            if (array_key_exists('social_media_engagement', $data)) {
                $snapshot['social_media_engagement'] = (int) $data['social_media_engagement'];
            }
            $update['snapshot'] = $snapshot;
        }
        $report->update($update);

        return $report->fresh();
    }

    public function regenerateReport(Event $event, EventReport $report, array $data, User $actor): EventReport
    {
        if ($report->status === EventReport::STATUS_ARCHIVED) {
            $this->fail('report', 'Archived reports cannot be regenerated.');
        }
        $options = $data;
        if (! array_key_exists('revenue_target', $options)) {
            $existing = data_get($report->snapshot, 'financial_targets.revenue_target');
            if ($existing !== null) {
                $options['revenue_target'] = $existing;
            }
        }
        if (! array_key_exists('social_media_engagement', $options)) {
            $existing = data_get($report->snapshot, 'social_media_engagement');
            if ($existing !== null) {
                $options['social_media_engagement'] = $existing;
            }
        }
        if (! array_key_exists('what_went_well', $options) && ! empty($data['regenerate_lessons'])) {
            $options['what_went_well'] = null;
        }
        $snapshot = $this->buildReport($event, $options);
        $lessons = $snapshot['lessons_learned'];
        $report->update([
            'executive_summary' => $data['executive_summary'] ?? $snapshot['executive_summary'],
            'what_went_well' => $data['what_went_well'] ?? $lessons['what_went_well'],
            'what_could_improve' => $data['what_could_improve'] ?? $lessons['what_could_improve'],
            'recommendations' => $data['recommendations'] ?? $lessons['recommendations_for_next_time'],
            'photo_gallery' => $data['photo_gallery'] ?? $report->photo_gallery ?? [],
            'snapshot' => $snapshot,
            'generated_by' => $actor->id,
            'generated_at' => now(),
        ]);

        return $report->fresh();
    }

    public function finalizeReport(EventReport $report): EventReport
    {
        if ($report->status === EventReport::STATUS_ARCHIVED) {
            $this->fail('report', 'Archived reports cannot be finalized.');
        }
        $report->update([
            'status' => EventReport::STATUS_FINAL,
            'generated_at' => $report->generated_at ?? now(),
        ]);

        return $report->fresh();
    }

    public function deleteReport(EventReport $report): void
    {
        if ($report->status === EventReport::STATUS_ARCHIVED) {
            $this->fail('report', 'Archived reports cannot be deleted.');
        }
        $report->delete();
    }

    public function shareReport(Event $event, EventReport $report, array $data, User $actor): array
    {
        $userIds = array_values(array_unique(array_filter((array) ($data['user_ids'] ?? []))));
        if (empty($userIds)) {
            $this->fail('user_ids', 'Select at least one user to share the report with.');
        }
        $users = User::where('tenant_id', $event->tenant_id)->whereIn('id', $userIds)->get();
        if ($users->isEmpty()) {
            $this->fail('user_ids', 'No valid users found in this school.');
        }
        $shared = $report->shared_to ?? [];
        $existingIds = collect($shared)->pluck('user_id')->filter()->all();
        foreach ($users as $user) {
            if (in_array($user->id, $existingIds, true)) {
                continue;
            }
            $shared[] = [
                'user_id' => $user->id,
                'name' => $user->name_en ?? $user->name_bn,
                'email' => $user->email,
                'shared_by' => $actor->id,
                'shared_at' => now()->toIso8601String(),
            ];
        }
        $report->update([
            'shared_to' => $shared,
            'shared_at' => now(),
        ]);

        try {
            app(\App\Services\Notifications\NotificationEngine::class)->trigger((string) $event->tenant_id, 'event.report.shared', [
                'event_name' => $event->name_en,
                'event_code' => $event->code,
                'report_title' => $report->title,
                'report_number' => $report->report_number,
                'shared_by' => $actor->name_en ?? $actor->name_bn,
                'message' => sprintf(
                    '%s shared the event report %s (%s).',
                    $actor->name_en ?? $actor->name_bn,
                    $report->report_number,
                    $report->title
                ),
            ], ['user_ids' => $users->pluck('id')->values()->all()]);
        } catch (\Throwable $e) {
            // Notification failure must not block report sharing.
        }

        return [
            'message' => 'Report shared with '.$users->count().' user(s).',
            'shared_count' => $users->count(),
            'report' => $this->reportPayload($report->fresh(), true),
        ];
    }

    public function emailReport(Event $event, EventReport $report, array $data, User $actor): array
    {
        $emails = [];
        foreach ((array) ($data['emails'] ?? []) as $email) {
            $email = trim((string) $email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $email;
            }
        }
        if (! empty($data['email'])) {
            $email = trim((string) $data['email']);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $emails[] = $email;
            }
        }
        $userIds = array_values(array_unique(array_filter((array) ($data['user_ids'] ?? []))));
        if (! empty($userIds)) {
            $users = User::where('tenant_id', $event->tenant_id)->whereIn('id', $userIds)->get();
            foreach ($users as $user) {
                if ($user->email && filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
                    $emails[] = $user->email;
                }
            }
        }
        $emails = array_values(array_unique($emails));
        if (empty($emails)) {
            $this->fail('emails', 'Provide at least one valid email recipient.');
        }

        $text = $this->reportPlainText($report);
        $sent = [];
        $failed = [];
        foreach ($emails as $email) {
            try {
                Mail::raw($text, function ($message) use ($email, $report, $event) {
                    $message->to($email)->subject($report->title.' - '.$event->name_en);
                });
                $sent[] = $email;
            } catch (\Throwable $e) {
                $failed[$email] = $e->getMessage();
            }
        }
        if (empty($sent)) {
            $firstError = reset($failed) ?: 'Mail transport failed.';
            $this->fail('emails', 'Unable to send report email: '.$firstError);
        }
        $existing = $report->email_recipients ?? [];
        foreach ($sent as $email) {
            $existing[] = [
                'email' => $email,
                'sent_by' => $actor->id,
                'sent_at' => now()->toIso8601String(),
            ];
        }
        $report->update([
            'emailed_at' => now(),
            'email_recipients' => $existing,
        ]);

        return [
            'message' => 'Report emailed to '.count($sent).' recipient(s).',
            'sent' => $sent,
            'failed' => $failed,
            'report' => $this->reportPayload($report->fresh(), true),
        ];
    }

    private function reportPlainText(EventReport $report): string
    {
        $snapshot = $report->snapshot ?? [];
        $fin = data_get($snapshot, 'financial_report.financial_summary', []);
        $att = data_get($snapshot, 'attendance_report', []);
        $fb = data_get($snapshot, 'feedback_summary', []);
        $lines = [
            $report->title,
            'Report Number: '.$report->report_number,
            'Event: '.data_get($snapshot, 'event.name_en', 'Event').' ('.data_get($snapshot, 'event.code', '').')',
            '',
            'Executive Summary:',
            (string) $report->executive_summary,
            '',
            sprintf(
                'Attendance: Registered %s, Attended %s, No-show rate %.2f%%',
                $att['total_registered'] ?? 0,
                $att['total_attended'] ?? 0,
                (float) ($att['no_show_rate_percent'] ?? 0)
            ),
            sprintf(
                'Finance: Revenue %s, Expense %s, Net %s, P&L Margin %.2f%%',
                number_format((float) ($fin['total_revenue_income'] ?? 0), 2),
                number_format((float) ($fin['total_investment_expense'] ?? 0), 2),
                number_format((float) ($fin['net_surplus_deficit'] ?? 0), 2),
                (float) ($fin['pl_margin_percent'] ?? 0)
            ),
            sprintf(
                'Feedback: Average Rating %.2f/5 from %s response(s)',
                (float) ($fb['overall_rating'] ?? 0),
                $fb['total_responses'] ?? 0
            ),
            '',
            'What Went Well:',
        ];
        foreach ((array) ($report->what_went_well ?? []) as $item) {
            $lines[] = '- '.$item;
        }
        $lines[] = '';
        $lines[] = 'What Could Be Improved:';
        foreach ((array) ($report->what_could_improve ?? []) as $item) {
            $lines[] = '- '.$item;
        }
        $lines[] = '';
        $lines[] = 'Recommendations:';
        foreach ((array) ($report->recommendations ?? []) as $item) {
            $lines[] = '- '.$item;
        }
        $lines[] = '';
        $lines[] = 'Regards,';
        $lines[] = 'Event Management Team';

        return implode("\n", $lines);
    }

    public function archiveReport(EventReport $report): EventReport
    {
        $report->update([
            'status' => EventReport::STATUS_ARCHIVED,
            'archived_at' => now(),
        ]);

        return $report->fresh();
    }

    public function printReportHtml(EventReport $report): string
    {
        $snapshot = $report->snapshot ?? [];
        $att = data_get($snapshot, 'attendance_report', []);
        $fin = data_get($snapshot, 'financial_report.financial_summary', []);
        $vol = data_get($snapshot, 'volunteer_report.summary', []);
        $fb = data_get($snapshot, 'feedback_summary', []);
        $eventName = data_get($snapshot, 'event.name_en', 'Event');

        $list = function (array $items): string {
            $html = '<ul>';
            foreach ($items as $item) {
                $html .= '<li>'.e(is_scalar($item) ? (string) $item : json_encode($item)).'</li>';
            }

            return $html.'</ul>';
        };

        $categoryRatings = '';
        foreach ((array) ($fb['category_ratings'] ?? []) as $row) {
            $categoryRatings .= '<tr><td>'.e((string) ($row['label'] ?? $row['key'] ?? '')).'</td><td>'.e($row['average'] !== null ? number_format((float) $row['average'], 2) : '-').'</td><td>'.e((string) ($row['count'] ?? 0)).'</td></tr>';
        }
        $gallery = '';
        foreach ((array) ($report->photo_gallery ?? []) as $photo) {
            $url = is_array($photo) ? ($photo['url'] ?? '') : (string) $photo;
            if ($url !== '') {
                $gallery .= '<img src="'.e($url).'" alt="Event photo" style="max-width:280px;margin:6px;border:1px solid #cbd5e1">';
            }
        }

        return '<!doctype html><html><head><meta charset="utf-8"><title>'.e($report->title).'</title>'
            .'<style>body{font-family:Arial,sans-serif;color:#0f172a;padding:24px;line-height:1.5}h1{color:#1d4ed8;margin-bottom:4px}h2{border-bottom:2px solid #e2e8f0;padding-bottom:4px;margin-top:24px}table{border-collapse:collapse;width:100%;margin:8px 0}th,td{border:1px solid #cbd5e1;padding:6px;text-align:left;font-size:13px}th{background:#f1f5f9}.muted{color:#64748b;font-size:13px}@media print{body{padding:0}}</style></head><body>'
            .'<h1>'.e($report->title).'</h1>'
            .'<p class="muted">Report No: '.e($report->report_number).' | Event: '.e((string) $eventName).' | Status: '.e(strtoupper($report->status)).' | Generated: '.e($report->generated_at?->format('d M Y, h:i A') ?? now()->format('d M Y, h:i A')).'</p>'
            .'<h2>Executive Summary</h2><p>'.nl2br(e((string) $report->executive_summary)).'</p>'
            .'<h2>Attendance Report</h2><table>'
            .'<tr><th>Total Registered</th><td>'.e((string) ($att['total_registered'] ?? 0)).'</td><th>Total Attended</th><td>'.e((string) ($att['total_attended'] ?? 0)).'</td></tr>'
            .'<tr><th>No-show Rate</th><td>'.e(number_format((float) ($att['no_show_rate_percent'] ?? 0), 2)).'%</td><th>Attendance Rate</th><td>'.e(number_format((float) ($att['attendance_rate_percent'] ?? 0), 2)).'%</td></tr>'
            .'</table>'
            .'<h2>Financial Report</h2><table>'
            .'<tr><th>Total Revenue</th><td>'.e(number_format((float) ($fin['total_revenue_income'] ?? 0), 2)).' BDT</td><th>Total Expense</th><td>'.e(number_format((float) ($fin['total_investment_expense'] ?? 0), 2)).' BDT</td></tr>'
            .'<tr><th>Net Surplus/(Deficit)</th><td>'.e(number_format((float) ($fin['net_surplus_deficit'] ?? 0), 2)).' BDT</td><th>P&amp;L Margin</th><td>'.e(number_format((float) ($fin['pl_margin_percent'] ?? 0), 2)).'%</td></tr>'
            .'<tr><th>ROI</th><td>'.e(number_format((float) ($fin['roi_percent'] ?? 0), 2)).'%</td><th>Per Participant Cost</th><td>'.e(number_format((float) ($fin['per_participant_cost'] ?? 0), 2)).' BDT</td></tr>'
            .'</table>'
            .'<h2>Volunteer Report</h2><table>'
            .'<tr><th>Total Volunteers</th><td>'.e((string) ($vol['total_volunteers'] ?? 0)).'</td><th>Total Hours</th><td>'.e(number_format((float) ($vol['total_hours'] ?? 0), 2)).'</td></tr>'
            .'<tr><th>Average Rating</th><td>'.e(number_format((float) ($vol['average_rating'] ?? 0), 2)).'</td><th>Assignments Completed</th><td>'.e((string) ($vol['assignments_completed'] ?? 0)).'</td></tr>'
            .'</table>'
            .'<h2>Feedback Summary</h2><table>'
            .'<tr><th>Overall Rating</th><td>'.e(number_format((float) ($fb['overall_rating'] ?? 0), 2)).' / 5</td><th>Total Responses</th><td>'.e((string) ($fb['total_responses'] ?? 0)).'</td></tr>'
            .'</table>'
            .'<table><tr><th>Category</th><th>Average Rating</th><th>Responses</th></tr>'.$categoryRatings.'</table>'
            .'<h2>Lessons Learned</h2>'
            .'<h3>What Went Well</h3>'.$list((array) ($report->what_went_well ?? []))
            .'<h3>What Could Be Improved</h3>'.$list((array) ($report->what_could_improve ?? []))
            .'<h3>Recommendations for Next Time</h3>'.$list((array) ($report->recommendations ?? []))
            .($gallery !== '' ? '<h2>Photo Gallery</h2>'.$gallery : '')
            .'</body></html>';
    }

    public function downloadReport(EventReport $report): array
    {
        $html = $this->printReportHtml($report);
        $filename = 'event-report-'.$report->report_number.'.html';

        return [
            'filename' => $filename,
            'mime_type' => 'text/html',
            'size' => strlen($html),
            'content' => $html,
            'print_html' => $html,
        ];
    }
}
