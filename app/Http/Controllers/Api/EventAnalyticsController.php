<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventReport;
use App\Services\Event\EventAnalyticsService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event analytics & comprehensive reporting: pre-event dashboard metrics (registration, ticket progress, budget utilization, task completion, volunteer enrollment, days until event), post-event analysis (attendance vs expected, revenue vs target, expense vs budget, volunteer performance, satisfaction, social engagement), comprehensive report generation with lessons learned, edit/finalize/regenerate/delete, print/download, email, share and archive.', weight: 115)]
class EventAnalyticsController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventAnalyticsService $analytics
    ) {
    }

    private function ensureReport(Event $event, EventReport $report): void
    {
        if ($report->event_id !== $event->id) {
            abort(404);
        }
    }

    public function dashboard(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event analytics.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->analytics->dashboard($event),
        ]);
    }

    public function preEvent(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event analytics.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->analytics->preEvent($event),
        ]);
    }

    public function postEvent(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event analytics.', 403);
        }
        $validated = $request->validate([
            'revenue_target' => ['nullable', 'numeric', 'min:0'],
            'social_media_engagement' => ['nullable', 'integer', 'min:0'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->analytics->postEvent($event, $validated),
        ]);
    }

    public function reportsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event reports.', 403);
        }
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventReport::STATUSES)],
            'report_type' => ['nullable', Rule::in(array_keys(EventReport::TYPES))],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 20);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->analytics->listReports($event, $validated, $perPage),
        ]);
    }

    private function reportRules(bool $creating): array
    {
        return [
            'title' => ['nullable', 'string', 'max:200'],
            'report_type' => [$creating ? 'nullable' : 'sometimes', Rule::in(array_keys(EventReport::TYPES))],
            'executive_summary' => ['nullable', 'string', 'max:6000'],
            'what_went_well' => ['nullable'],
            'what_could_improve' => ['nullable'],
            'recommendations' => ['nullable'],
            'photo_gallery' => ['nullable', 'array'],
            'revenue_target' => ['nullable', 'numeric', 'min:0'],
            'social_media_engagement' => ['nullable', 'integer', 'min:0'],
            'regenerate_lessons' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function reportStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to generate event reports.', 403);
        }
        $validated = $request->validate($this->reportRules(true));

        try {
            $report = $this->analytics->createReport($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Comprehensive event report generated.',
            'data' => $this->analytics->reportPayload($report, true),
        ], 201);
    }

    public function reportShow(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view event reports.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->analytics->reportPayload($report, true),
        ]);
    }

    public function reportUpdate(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update event reports.', 403);
        }
        $validated = $request->validate($this->reportRules(false));

        try {
            $updated = $this->analytics->updateReport($report, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event report updated.',
            'data' => $this->analytics->reportPayload($updated, true),
        ]);
    }

    public function reportRegenerate(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to regenerate event reports.', 403);
        }
        $validated = $request->validate($this->reportRules(false));

        try {
            $updated = $this->analytics->regenerateReport($event, $report, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event report regenerated with latest data.',
            'data' => $this->analytics->reportPayload($updated, true),
        ]);
    }

    public function reportFinalize(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to finalize event reports.', 403);
        }

        try {
            $updated = $this->analytics->finalizeReport($report);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event report finalized.',
            'data' => $this->analytics->reportPayload($updated, true),
        ]);
    }

    public function reportDelete(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete event reports.', 403);
        }

        try {
            $this->analytics->deleteReport($report);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event report deleted.',
        ]);
    }

    public function reportPrint(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to print event reports.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'report' => $this->analytics->reportPayload($report->fresh(), true),
                'print_html' => $this->analytics->printReportHtml($report->fresh()),
            ],
        ]);
    }

    public function reportDownload(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to download event reports.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->analytics->downloadReport($report),
        ]);
    }

    public function reportEmail(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to email event reports.', 403);
        }
        $validated = $request->validate([
            'emails' => ['nullable', 'array'],
            'emails.*' => ['email', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'user_ids' => ['nullable', 'array'],
            'user_ids.*' => ['uuid'],
        ]);

        try {
            $result = $this->analytics->emailReport($event, $report, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function reportShare(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to share event reports.', 403);
        }
        $validated = $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['uuid'],
        ]);

        try {
            $result = $this->analytics->shareReport($event, $report, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function reportArchive(Request $request, Event $event, EventReport $report): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureReport($event, $report);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to archive event reports.', 403);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Event report archived.',
            'data' => $this->analytics->reportPayload($this->analytics->archiveReport($report), true),
        ]);
    }
}
