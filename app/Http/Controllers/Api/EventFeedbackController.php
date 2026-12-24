<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventFeedbackResponse;
use App\Services\Event\EventFeedbackService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event feedback & satisfaction analytics: configurable feedback form with public link/QR code, send feedback link and reminders to attendees via email/SMS, view/filter responses with auto sentiment detection, feedback analytics (average rating, category averages, rating distribution, word cloud, key comments), year-over-year comparison and gate QR print sheet.', weight: 115)]
class EventFeedbackController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventFeedbackService $feedback
    ) {
    }

    private function ensureResponse(Event $event, EventFeedbackResponse $response): void
    {
        if ($response->event_id !== $event->id) {
            abort(404);
        }
    }

    public function formShow(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view the feedback form.', 403);
        }

        $existing = $this->feedback->existingForm($event);
        if (! $existing) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'event_id' => $event->id,
                    'form' => null,
                    'rating_fields' => array_merge(['overall_rating' => 'Overall Event Rating'], EventFeedbackService::RATING_CATEGORIES),
                    'attend_options' => EventFeedbackResponse::ATTEND_OPTIONS,
                ],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'event_id' => $event->id,
                'form' => $this->feedback->formPayload($existing),
                'rating_fields' => array_merge(['overall_rating' => 'Overall Event Rating'], EventFeedbackService::RATING_CATEGORIES),
                'attend_options' => EventFeedbackResponse::ATTEND_OPTIONS,
            ],
        ]);
    }

    public function formSave(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to configure the feedback form.', 403);
        }
        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'opens_at' => ['nullable', 'date'],
            'closes_at' => ['nullable', 'date'],
            'collect_name' => ['nullable', 'boolean'],
            'collect_email' => ['nullable', 'boolean'],
            'collect_phone' => ['nullable', 'boolean'],
            'thank_you_message' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $form = $this->feedback->saveForm($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Feedback form saved.',
            'data' => $this->feedback->formPayload($form),
        ]);
    }

    public function qr(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to generate the feedback QR code.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->feedback->gateQrPayload($event, $request->user()),
        ]);
    }

    private function dispatchRules(): array
    {
        return [
            'channels' => ['nullable', 'array'],
            'channels.*' => [Rule::in(['email', 'sms', 'push'])],
            'channel' => ['nullable', Rule::in(['email', 'sms', 'push'])],
            'participant_ids' => ['nullable', 'array'],
            'participant_ids.*' => ['uuid'],
            'filters' => ['nullable', 'array'],
            'custom_emails' => ['nullable', 'array'],
            'custom_emails.*' => ['email', 'max:150'],
            'custom_phones' => ['nullable', 'array'],
            'custom_phones.*' => ['string', 'max:30'],
            'include_responded' => ['nullable', 'boolean'],
            'subject' => ['nullable', 'string', 'max:200'],
            'message' => ['nullable', 'string', 'max:2000'],
            'name' => ['nullable', 'string', 'max:150'],
        ];
    }

    public function sendLinks(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to send feedback links.', 403);
        }
        $validated = $request->validate($this->dispatchRules());

        try {
            $result = $this->feedback->sendLinks($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function sendReminder(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to send feedback reminders.', 403);
        }
        $validated = $request->validate($this->dispatchRules());

        try {
            $result = $this->feedback->sendReminder($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function responsesIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view feedback responses.', 403);
        }
        $validated = $request->validate([
            'sentiment' => ['nullable', Rule::in(EventFeedbackResponse::SENTIMENTS)],
            'source' => ['nullable', Rule::in(EventFeedbackResponse::SOURCES)],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'min_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'max_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->feedback->listResponses($event, $validated, $perPage),
        ]);
    }

    public function responseShow(Request $request, Event $event, EventFeedbackResponse $response): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureResponse($event, $response);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view feedback responses.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->feedback->responsePayload($response),
        ]);
    }

    public function analytics(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view feedback analytics.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->feedback->analytics($event),
        ]);
    }

    public function yearOverYear(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view year-over-year feedback comparison.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->feedback->yearOverYear($event),
        ]);
    }
}
