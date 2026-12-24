<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventCommunication;
use App\Models\EventFeedbackForm;
use App\Models\EventFeedbackResponse;
use App\Models\EventParticipant;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EventFeedbackService
{
    public const RATING_CATEGORIES = [
        'program_quality' => 'Program Quality',
        'organization' => 'Organization',
        'venue_facility' => 'Venue & Facility',
        'food_refreshment' => 'Food & Refreshment',
        'host_mc_performance' => 'Host/MC Performance',
        'time_management' => 'Time Management',
    ];

    private const POSITIVE_WORDS = [
        'great', 'excellent', 'amazing', 'wonderful', 'good', 'nice', 'well', 'organized', 'helpful',
        'fun', 'enjoy', 'enjoyed', 'best', 'smooth', 'clean', 'friendly', 'informative', 'fantastic',
        'love', 'loved', 'perfect', 'awesome', 'beautiful', 'memorable', 'successful', 'impressive',
    ];

    private const NEGATIVE_WORDS = [
        'poor', 'bad', 'worst', 'late', 'delay', 'delayed', 'cold', 'crowded', 'disorganized', 'boring',
        'waste', 'problem', 'issue', 'dirty', 'rude', 'unsafe', 'difficult', 'long', 'wait', 'waiting',
        'confusing', 'insufficient', 'missing', 'broken', 'noisy', 'expensive', 'slow', 'unprofessional',
    ];

    private const STOP_WORDS = [
        'the', 'and', 'was', 'were', 'for', 'with', 'this', 'that', 'very', 'good', 'great', 'nice',
        'event', 'program', 'programme', 'have', 'had', 'not', 'but', 'are', 'you', 'your', 'our',
        'from', 'they', 'them', 'there', 'their', 'would', 'could', 'should', 'about', 'also', 'more',
        'much', 'many', 'some', 'into', 'than', 'then', 'when', 'what', 'which', 'will', 'been', 'being',
        'well', 'just', 'like', 'really', 'quite', 'too', 'only', 'over', 'under', 'after', 'before',
        'during', 'because', 'all', 'any', 'can', 'did', 'does', 'done', 'has', 'how', 'its', 'may',
        'might', 'must', 'need', 'off', 'once', 'other', 'out', 'own', 'same', 'she', 'him', 'her',
        'his', 'it', 'of', 'to', 'in', 'is', 'as', 'at', 'be', 'by', 'if', 'so', 'up', 'we', 'me',
        'my', 'us', 'am', 'an', 'a', 'no', 'nor', 'or', 'on', 'one', 'two', 'three', 'were', 'who',
        'আর', 'এবং', 'বা', 'যে', 'এই', 'সেই', 'একটি', 'করে', 'হয়', 'হয়েছে', 'ছিল', 'জন্য', 'থেকে',
        'দিয়ে', 'খুব', 'ভালো', 'ভাল', 'ইভেন্ট', 'অনুষ্ঠান', 'আমি', 'আমরা', 'আপনি', 'তারা', 'সব',
        'কিছু', 'কিন্তু', 'তাই', 'না', 'নেই', 'তো', 'ও', 'এর', 'কে', 'তে', 'রা', 'য়',
    ];

    public function __construct(
        protected NotificationDispatchService $dispatcher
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

    public function generateToken(): string
    {
        do {
            $token = Str::random(48);
        } while (EventFeedbackForm::where('public_token', $token)->exists());

        return $token;
    }

    public function existingForm(Event $event): ?EventFeedbackForm
    {
        return EventFeedbackForm::where('event_id', $event->id)->first();
    }

    public function formFor(Event $event, ?User $actor = null): EventFeedbackForm
    {
        $form = $this->existingForm($event);
        if ($form) {
            return $form;
        }

        return EventFeedbackForm::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'title' => $event->name_en.' - Feedback',
            'description' => 'Please share your experience of '.$event->name_en.'.',
            'public_token' => $this->generateToken(),
            'is_active' => false,
            'collect_name' => true,
            'collect_email' => false,
            'collect_phone' => false,
            'thank_you_message' => 'Thank you for your valuable feedback!',
            'created_by' => $actor?->id,
        ]);
    }

    public function feedbackUrl(Event $event, EventFeedbackForm $form): string
    {
        $event->loadMissing('tenant');
        $tenant = $event->tenant?->slug ?: $event->tenant_id;
        $base = rtrim((string) config('app.url', ''), '/');

        return $base.'/api/public/events/'.$tenant.'/feedback/'.$form->public_token;
    }

    public function qrImageUrl(string $data): string
    {
        return 'https://api.qrserver.com/v1/create-qr-code/?size=320x320&data='.rawurlencode($data);
    }

    public function isFormAccepting(EventFeedbackForm $form, ?Carbon $now = null): bool
    {
        $now = $now ?? now();
        if (! $form->is_active) {
            return false;
        }
        if ($form->opens_at && $now->lt($form->opens_at)) {
            return false;
        }
        if ($form->closes_at && $now->gt($form->closes_at)) {
            return false;
        }

        return true;
    }

    public function formPayload(EventFeedbackForm $form, bool $withStats = true): array
    {
        $form->loadMissing('event.tenant');
        $event = $form->event;
        $url = $event ? $this->feedbackUrl($event, $form) : null;
        $payload = [
            'id' => $form->id,
            'event_id' => $form->event_id,
            'title' => $form->title,
            'description' => $form->description,
            'public_token' => $form->public_token,
            'is_active' => (bool) $form->is_active,
            'opens_at' => $form->opens_at?->toIso8601String(),
            'closes_at' => $form->closes_at?->toIso8601String(),
            'collect_name' => (bool) $form->collect_name,
            'collect_email' => (bool) $form->collect_email,
            'collect_phone' => (bool) $form->collect_phone,
            'thank_you_message' => $form->thank_you_message,
            'feedback_url' => $url,
            'qr_image_url' => $url ? $this->qrImageUrl($url) : null,
            'link_sent_at' => $form->link_sent_at?->toIso8601String(),
            'link_sent_count' => (int) $form->link_sent_count,
            'last_reminder_at' => $form->last_reminder_at?->toIso8601String(),
            'reminder_sent_count' => (int) $form->reminder_sent_count,
            'created_by' => $form->created_by,
            'created_at' => $form->created_at?->toIso8601String(),
            'updated_at' => $form->updated_at?->toIso8601String(),
        ];
        if ($withStats && $event) {
            $payload['stats'] = $this->responseRate($event, $form);
        }

        return $payload;
    }

    public function saveForm(Event $event, array $data, User $actor): EventFeedbackForm
    {
        if (! empty($data['opens_at']) && ! empty($data['closes_at'])) {
            if (Carbon::parse($data['closes_at'])->lt(Carbon::parse($data['opens_at']))) {
                $this->fail('closes_at', 'Close time must be after open time.');
            }
        }
        $form = $this->formFor($event, $actor);
        $fields = [
            'title', 'description', 'is_active', 'opens_at', 'closes_at',
            'collect_name', 'collect_email', 'collect_phone', 'thank_you_message',
        ];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        if (! empty($update['is_active']) && empty($update['opens_at']) && empty($form->opens_at) && empty($update['closes_at']) && empty($form->closes_at)) {
            // No date window configured: keep always-open while active.
            $update['opens_at'] = null;
        }
        $form->update($update);

        return $form->fresh();
    }

    public function findFormByToken(Tenant $tenant, string $token): EventFeedbackForm
    {
        $form = EventFeedbackForm::where('tenant_id', $tenant->id)->where('public_token', $token)->first();
        if (! $form) {
            $this->fail('token', 'Feedback form not found.');
        }

        return $form;
    }

    public function publicFormPayload(Tenant $tenant, string $token): array
    {
        $form = $this->findFormByToken($tenant, $token);
        if (! $this->isFormAccepting($form)) {
            $this->fail('form', 'This feedback form is not accepting responses right now.');
        }
        $form->loadMissing('event');
        $event = $form->event;

        return [
            'school' => [
                'id' => $tenant->id,
                'name' => $tenant->name,
            ],
            'event' => [
                'id' => $event?->id,
                'name_en' => $event?->name_en,
                'name_bn' => $event?->name_bn,
                'code' => $event?->code,
                'start_at' => $event?->start_at?->toIso8601String(),
                'end_at' => $event?->end_at?->toIso8601String(),
                'venue_name' => $event?->venue_name,
            ],
            'form' => [
                'title' => $form->title,
                'description' => $form->description,
                'closes_at' => $form->closes_at?->toIso8601String(),
                'collect_name' => (bool) $form->collect_name,
                'collect_email' => (bool) $form->collect_email,
                'collect_phone' => (bool) $form->collect_phone,
                'thank_you_message' => $form->thank_you_message,
                'rating_fields' => array_merge(['overall_rating' => 'Overall Event Rating'], self::RATING_CATEGORIES),
                'attend_options' => EventFeedbackResponse::ATTEND_OPTIONS,
            ],
        ];
    }

    public function submitResponse(Tenant $tenant, string $token, array $data, ?string $ip = null): array
    {
        $form = $this->findFormByToken($tenant, $token);
        if (! $this->isFormAccepting($form)) {
            $this->fail('form', 'This feedback form is not accepting responses right now.');
        }
        $form->loadMissing('event');
        $event = $form->event;
        if (! $event) {
            $this->fail('form', 'Event not found for this feedback form.');
        }

        $participantId = $data['participant_id'] ?? null;
        if ($participantId) {
            $participant = EventParticipant::where('event_id', $event->id)->find($participantId);
            if (! $participant) {
                $this->fail('participant_id', 'Participant not found for this event.');
            }
        } else {
            $participant = null;
            if (! empty($data['email'])) {
                $participant = EventParticipant::where('event_id', $event->id)->where('email', $data['email'])->first();
            }
            if (! $participant && ! empty($data['phone'])) {
                $participant = EventParticipant::where('event_id', $event->id)->where('phone', $data['phone'])->first();
            }
        }

        $text = trim(implode(' ', array_filter([
            $data['highlights'] ?? null,
            $data['improvements'] ?? null,
            $data['suggestions'] ?? null,
        ])));
        $rating = (int) $data['overall_rating'];
        $sentiment = $this->detectSentiment($rating, $text);
        $source = 'public';
        if (! empty($data['source']) && in_array($data['source'], EventFeedbackResponse::SOURCES, true)) {
            $source = $data['source'];
        } elseif (! empty($data['qr'])) {
            $source = 'qr';
        }
        $name = $data['respondent_name'] ?? $data['name'] ?? ($form->collect_name ? null : null);
        $email = $data['email'] ?? null;
        $phone = $data['phone'] ?? null;

        $response = EventFeedbackResponse::create([
            'tenant_id' => $tenant->id,
            'event_id' => $event->id,
            'form_id' => $form->id,
            'participant_id' => $participant?->id,
            'user_id' => $participant?->user_id ?? null,
            'respondent_name' => $name ?? $participant?->name,
            'email' => $email ?? $participant?->email,
            'phone' => $phone ?? $participant?->phone,
            'overall_rating' => $rating,
            'program_quality' => isset($data['program_quality']) ? (int) $data['program_quality'] : null,
            'organization' => isset($data['organization']) ? (int) $data['organization'] : null,
            'venue_facility' => isset($data['venue_facility']) ? (int) $data['venue_facility'] : null,
            'food_refreshment' => isset($data['food_refreshment']) ? (int) $data['food_refreshment'] : null,
            'host_mc_performance' => isset($data['host_mc_performance']) ? (int) $data['host_mc_performance'] : null,
            'time_management' => isset($data['time_management']) ? (int) $data['time_management'] : null,
            'highlights' => $data['highlights'] ?? null,
            'improvements' => $data['improvements'] ?? null,
            'attend_next_year' => $data['attend_next_year'] ?? null,
            'suggestions' => $data['suggestions'] ?? null,
            'sentiment' => $sentiment,
            'source' => $source,
            'ip_address' => $ip,
            'submitted_at' => now(),
        ]);

        return [
            'message' => $form->thank_you_message ?: 'Thank you for your valuable feedback!',
            'response' => $this->responsePayload($response->fresh()),
        ];
    }

    public function detectSentiment(int $rating, string $text): string
    {
        $lower = mb_strtolower($text);
        $pos = 0;
        $neg = 0;
        foreach (self::POSITIVE_WORDS as $word) {
            if (str_contains($lower, $word)) {
                $pos++;
            }
        }
        foreach (self::NEGATIVE_WORDS as $word) {
            if (str_contains($lower, $word)) {
                $neg++;
            }
        }
        if ($rating >= 4) {
            return $neg > $pos + 1 ? EventFeedbackResponse::SENTIMENT_NEUTRAL : EventFeedbackResponse::SENTIMENT_POSITIVE;
        }
        if ($rating <= 2) {
            return $pos > $neg + 1 ? EventFeedbackResponse::SENTIMENT_NEUTRAL : EventFeedbackResponse::SENTIMENT_NEGATIVE;
        }

        if ($pos > $neg) {
            return EventFeedbackResponse::SENTIMENT_POSITIVE;
        }
        if ($neg > $pos) {
            return EventFeedbackResponse::SENTIMENT_NEGATIVE;
        }

        return EventFeedbackResponse::SENTIMENT_NEUTRAL;
    }

    public function responsePayload(EventFeedbackResponse $response): array
    {
        $response->loadMissing(['participant:id,name,registration_number,participant_type', 'user:id,name_en,name_bn']);

        return [
            'id' => $response->id,
            'event_id' => $response->event_id,
            'form_id' => $response->form_id,
            'participant_id' => $response->participant_id,
            'participant_name' => $response->participant?->name,
            'registration_number' => $response->participant?->registration_number,
            'participant_type' => $response->participant?->participant_type,
            'user_id' => $response->user_id,
            'user_name' => $response->user?->name_en ?? $response->user?->name_bn,
            'respondent_name' => $response->respondent_name,
            'email' => $response->email,
            'phone' => $response->phone,
            'overall_rating' => (int) $response->overall_rating,
            'program_quality' => $response->program_quality,
            'organization' => $response->organization,
            'venue_facility' => $response->venue_facility,
            'food_refreshment' => $response->food_refreshment,
            'host_mc_performance' => $response->host_mc_performance,
            'time_management' => $response->time_management,
            'ratings' => [
                'program_quality' => $response->program_quality,
                'organization' => $response->organization,
                'venue_facility' => $response->venue_facility,
                'food_refreshment' => $response->food_refreshment,
                'host_mc_performance' => $response->host_mc_performance,
                'time_management' => $response->time_management,
            ],
            'highlights' => $response->highlights,
            'improvements' => $response->improvements,
            'attend_next_year' => $response->attend_next_year,
            'suggestions' => $response->suggestions,
            'sentiment' => $response->sentiment,
            'source' => $response->source,
            'submitted_at' => $response->submitted_at?->toIso8601String(),
            'created_at' => $response->created_at?->toIso8601String(),
        ];
    }

    public function listResponses(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventFeedbackResponse::where('event_id', $event->id)
            ->with(['participant:id,name,registration_number,participant_type', 'user:id,name_en,name_bn'])
            ->orderByDesc('submitted_at')->orderByDesc('created_at');
        if (! empty($filters['sentiment'])) {
            $query->where('sentiment', $filters['sentiment']);
        }
        if (! empty($filters['source'])) {
            $query->where('source', $filters['source']);
        }
        if (isset($filters['rating'])) {
            $query->where('overall_rating', (int) $filters['rating']);
        }
        if (! empty($filters['min_rating'])) {
            $query->where('overall_rating', '>=', (int) $filters['min_rating']);
        }
        if (! empty($filters['max_rating'])) {
            $query->where('overall_rating', '<=', (int) $filters['max_rating']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('submitted_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('submitted_at', '<=', $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('respondent_name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhere('phone', 'like', '%'.$search.'%')
                    ->orWhere('highlights', 'like', '%'.$search.'%')
                    ->orWhere('improvements', 'like', '%'.$search.'%')
                    ->orWhere('suggestions', 'like', '%'.$search.'%');
            });
        }
        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventFeedbackResponse $r) => $this->responsePayload($r));

        return $paginator;
    }

    public function findResponse(Event $event, string $id): EventFeedbackResponse
    {
        $response = EventFeedbackResponse::where('event_id', $event->id)->find($id);
        if (! $response) {
            $this->fail('response', 'Feedback response not found.');
        }

        return $response;
    }

    public function responseRate(Event $event, ?EventFeedbackForm $form = null): array
    {
        $form = $form ?? $this->existingForm($event);
        $responses = EventFeedbackResponse::where('event_id', $event->id)->get();
        $attended = EventParticipant::where('event_id', $event->id)
            ->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN)->count();
        $registered = EventParticipant::where('event_id', $event->id)
            ->where('status', '!=', EventParticipant::STATUS_CANCELLED)->count();
        $expected = $attended > 0 ? $attended : $registered;
        $total = $responses->count();
        $avg = $total > 0 ? $this->round2((float) $responses->avg('overall_rating')) : 0.0;

        return [
            'total_responses' => $total,
            'average_rating' => $avg,
            'attended_participants' => $attended,
            'registered_participants' => $registered,
            'expected_respondents' => $expected,
            'response_rate_percent' => $expected > 0 ? $this->round2(($total / $expected) * 100) : 0.0,
            'form_active' => (bool) ($form?->is_active ?? false),
            'link_sent_at' => $form?->link_sent_at?->toIso8601String(),
            'link_sent_count' => (int) ($form?->link_sent_count ?? 0),
            'last_reminder_at' => $form?->last_reminder_at?->toIso8601String(),
            'reminder_sent_count' => (int) ($form?->reminder_sent_count ?? 0),
        ];
    }

    public function sendLinks(Event $event, array $data, User $actor): array
    {
        $form = $this->formFor($event, $actor);

        return $this->dispatchFeedback($event, $form, $data, $actor, false);
    }

    public function sendReminder(Event $event, array $data, User $actor): array
    {
        $form = $this->formFor($event, $actor);

        return $this->dispatchFeedback($event, $form, $data, $actor, true);
    }

    private function dispatchFeedback(Event $event, EventFeedbackForm $form, array $data, User $actor, bool $isReminder): array
    {
        if ($form->closes_at && now()->gt($form->closes_at)) {
            $this->fail('form', 'Feedback form closed at '.$form->closes_at->format('d M Y, h:i A').'.');
        }
        $channels = $this->resolveChannels($data);
        $recipients = $this->resolveRecipients($event, $data, $isReminder && ! ($data['include_responded'] ?? false));
        if ($recipients->isEmpty()) {
            $this->fail('recipients', 'No recipients found for feedback '.($isReminder ? 'reminder' : 'link').'.');
        }

        $url = $this->feedbackUrl($event, $form);
        $subject = $data['subject'] ?? (($isReminder ? 'Reminder: ' : '').'Share your feedback - '.$event->name_en);
        $message = $data['message'] ?? (($isReminder ? 'We still value your feedback for ' : 'Thank you for attending ').$event->name_en.'. Please share your feedback: '.$url);
        $eventKey = $isReminder ? 'event.feedback.reminder' : 'event.feedback.link';
        $queued = 0;

        foreach ($recipients as $recipient) {
            $variables = [
                'name' => $recipient['name'],
                'recipient_name' => $recipient['name'],
                'event_name' => $event->name_en,
                'event_code' => $event->code,
                'event_date' => $event->start_at?->format('d M Y') ?? '',
                'feedback_url' => $url,
                'subject' => $subject,
                'message' => $message,
            ];
            foreach ($channels as $channel) {
                if ($channel === 'email' && (! $recipient['email'] || ! filter_var($recipient['email'], FILTER_VALIDATE_EMAIL))) {
                    continue;
                }
                if ($channel === 'sms' && ! $recipient['phone']) {
                    continue;
                }
                if ($channel === 'push' && ! $recipient['user_id']) {
                    continue;
                }
                try {
                    $notification = $this->dispatcher->queue(
                        (string) $event->tenant_id,
                        $eventKey,
                        $channel,
                        $variables,
                        $recipient['user_id'],
                        $recipient['user_id'] ? 'user' : 'event_participant',
                        $recipient['phone'],
                        $recipient['email']
                    );
                    if ($notification) {
                        $queued++;
                    }
                } catch (\Throwable $e) {
                    // Continue dispatching to the remaining recipients/channels.
                }
            }
        }

        $communication = EventCommunication::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'channel' => count($channels) > 1 ? 'all' : $channels[0],
            'type' => $isReminder ? 'reminder' : 'update',
            'subject' => $subject,
            'body' => $message,
            'recipient_count' => $recipients->count(),
            'recipient_ids' => $recipients->pluck('participant_id')->filter()->values()->all(),
            'filters' => array_filter([
                'feedback_form_id' => $form->id,
                'feedback_url' => $url,
                'channels' => $channels,
            ]),
            'status' => 'sent',
            'created_by' => $actor->id,
            'sent_at' => now(),
        ]);

        $update = $isReminder
            ? [
                'last_reminder_at' => now(),
                'reminder_sent_count' => (int) $form->reminder_sent_count + $recipients->count(),
            ]
            : [
                'is_active' => true,
                'link_sent_at' => now(),
                'link_sent_count' => (int) $form->link_sent_count + $recipients->count(),
            ];
        $form->update($update);

        $communication->setAttribute('queued_messages', $queued);

        return [
            'message' => sprintf(
                'Feedback %s queued for %d recipient(s) via %s.',
                $isReminder ? 'reminder' : 'link',
                $recipients->count(),
                implode(', ', $channels)
            ),
            'queued_messages' => $queued,
            'recipients_count' => $recipients->count(),
            'channels' => $channels,
            'communication' => [
                'id' => $communication->id,
                'channel' => $communication->channel,
                'type' => $communication->type,
                'subject' => $communication->subject,
                'recipient_count' => $communication->recipient_count,
                'sent_at' => $communication->sent_at?->toIso8601String(),
            ],
            'form' => $this->formPayload($form->fresh()),
        ];
    }

    private function resolveChannels(array $data): array
    {
        $raw = $data['channels'] ?? (isset($data['channel']) ? [$data['channel']] : ['email', 'sms']);
        $raw = is_array($raw) ? $raw : [$raw];
        $channels = array_values(array_intersect(['email', 'sms', 'push'], $raw));
        if (empty($channels)) {
            $this->fail('channels', 'At least one valid channel (email, sms, push) is required.');
        }

        return $channels;
    }

    private function resolveRecipients(Event $event, array $data, bool $onlyNonRespondents): Collection
    {
        $recipients = collect();
        $participantIds = is_array($data['participant_ids'] ?? null) ? $data['participant_ids'] : [];
        $filters = is_array($data['filters'] ?? null) ? $data['filters'] : [];

        if (empty($data['custom_emails']) && empty($data['custom_phones'])) {
            $query = EventParticipant::where('event_id', $event->id);
            if (! empty($participantIds)) {
                $query->whereIn('id', $participantIds);
            } else {
                if (! empty($filters['attendee_only'])) {
                    $query->where('attendance_status', EventParticipant::ATTENDANCE_CHECKED_IN);
                }
                if (! empty($filters['attendance_status'])) {
                    $query->where('attendance_status', $filters['attendance_status']);
                }
                if (! empty($filters['status'])) {
                    $query->where('status', $filters['status']);
                } else {
                    $query->where('status', '!=', EventParticipant::STATUS_CANCELLED);
                }
                foreach (['participant_type', 'event_category', 'age_group', 'team_name', 'payment_status', 'source'] as $field) {
                    if (! empty($filters[$field])) {
                        $query->where($field, $filters[$field]);
                    }
                }
            }
            foreach ($query->orderBy('registered_at')->get() as $participant) {
                $recipients->push([
                    'participant_id' => $participant->id,
                    'user_id' => $participant->user_id,
                    'name' => $participant->name,
                    'email' => $participant->email,
                    'phone' => $participant->phone,
                ]);
            }
        }

        foreach ((array) ($data['custom_emails'] ?? []) as $email) {
            $email = trim((string) $email);
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $recipients->push([
                    'participant_id' => null,
                    'user_id' => null,
                    'name' => $data['name'] ?? $email,
                    'email' => $email,
                    'phone' => null,
                ]);
            }
        }
        foreach ((array) ($data['custom_phones'] ?? []) as $phone) {
            $phone = trim((string) $phone);
            if ($phone !== '') {
                $recipients->push([
                    'participant_id' => null,
                    'user_id' => null,
                    'name' => $data['name'] ?? $phone,
                    'email' => null,
                    'phone' => $phone,
                ]);
            }
        }

        $recipients = $recipients->filter(fn ($r) => ! empty($r['email']) || ! empty($r['phone']) || ! empty($r['user_id']));

        if ($onlyNonRespondents) {
            $responses = EventFeedbackResponse::where('event_id', $event->id)->get();
            $respondedParticipantIds = $responses->pluck('participant_id')->filter()->all();
            $respondedEmails = array_map('strtolower', $responses->pluck('email')->filter()->all());
            $respondedPhones = $responses->pluck('phone')->filter()->all();
            $recipients = $recipients->reject(function ($r) use ($respondedParticipantIds, $respondedEmails, $respondedPhones) {
                if ($r['participant_id'] && in_array($r['participant_id'], $respondedParticipantIds, true)) {
                    return true;
                }
                if ($r['email'] && in_array(strtolower($r['email']), $respondedEmails, true)) {
                    return true;
                }
                if ($r['phone'] && in_array($r['phone'], $respondedPhones, true)) {
                    return true;
                }

                return false;
            });
        }

        return $recipients->unique(fn ($r) => strtolower((string) ($r['email'] ?: $r['phone'] ?: $r['participant_id'])))->values();
    }

    public function analytics(Event $event): array
    {
        $form = $this->existingForm($event);
        $responses = EventFeedbackResponse::where('event_id', $event->id)->orderByDesc('submitted_at')->get();
        $total = $responses->count();

        $categoryRows = [];
        foreach (self::RATING_CATEGORIES as $field => $label) {
            $values = $responses->pluck($field)->filter(fn ($v) => $v !== null)->map(fn ($v) => (int) $v);
            $categoryRows[] = [
                'key' => $field,
                'label' => $label,
                'average' => $values->count() > 0 ? $this->round2((float) $values->avg()) : null,
                'count' => $values->count(),
            ];
        }

        $distribution = [];
        for ($i = 1; $i <= 5; $i++) {
            $count = $responses->where('overall_rating', $i)->count();
            $distribution[] = [
                'rating' => $i,
                'count' => $count,
                'percent' => $total > 0 ? $this->round2(($count / $total) * 100) : 0.0,
            ];
        }

        $sentimentCounts = [];
        foreach (EventFeedbackResponse::SENTIMENTS as $sentiment) {
            $count = $responses->where('sentiment', $sentiment)->count();
            $sentimentCounts[$sentiment] = [
                'count' => $count,
                'percent' => $total > 0 ? $this->round2(($count / $total) * 100) : 0.0,
            ];
        }

        $attendCounts = [];
        foreach (EventFeedbackResponse::ATTEND_OPTIONS as $option) {
            $attendCounts[$option] = $responses->where('attend_next_year', $option)->count();
        }

        $keyComments = $responses
            ->filter(fn (EventFeedbackResponse $r) => trim((string) $r->highlights) !== '' || trim((string) $r->improvements) !== '' || trim((string) $r->suggestions) !== '')
            ->take(20)
            ->map(fn (EventFeedbackResponse $r) => [
                'response_id' => $r->id,
                'respondent_name' => $r->respondent_name,
                'overall_rating' => (int) $r->overall_rating,
                'sentiment' => $r->sentiment,
                'highlights' => $r->highlights,
                'improvements' => $r->improvements,
                'suggestions' => $r->suggestions,
                'submitted_at' => $r->submitted_at?->toIso8601String(),
            ])->values()->all();

        return [
            'event_id' => $event->id,
            'summary' => [
                'total_responses' => $total,
                'average_rating' => $total > 0 ? $this->round2((float) $responses->avg('overall_rating')) : 0.0,
                'positive_percent' => $sentimentCounts['positive']['percent'] ?? 0.0,
                'negative_percent' => $sentimentCounts['negative']['percent'] ?? 0.0,
                'neutral_percent' => $sentimentCounts['neutral']['percent'] ?? 0.0,
                'would_attend_next_year' => $attendCounts,
                'form' => $form ? $this->formPayload($form, false) : null,
            ],
            'response_rate' => $this->responseRate($event, $form),
            'category_ratings' => $categoryRows,
            'rating_distribution' => $distribution,
            'sentiment' => $sentimentCounts,
            'word_cloud' => $this->wordCloud($responses),
            'key_comments' => $keyComments,
        ];
    }

    private function wordCloud(Collection $responses, int $limit = 50): array
    {
        $counts = [];
        foreach ($responses as $response) {
            $text = implode(' ', array_filter([$response->highlights, $response->improvements, $response->suggestions]));
            if (trim($text) === '') {
                continue;
            }
            $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($words as $word) {
                if (mb_strlen($word) < 3 || is_numeric($word) || in_array($word, self::STOP_WORDS, true)) {
                    continue;
                }
                $counts[$word] = ($counts[$word] ?? 0) + 1;
            }
        }
        arsort($counts);
        $result = [];
        foreach (array_slice($counts, 0, $limit, true) as $word => $count) {
            $result[] = ['word' => $word, 'count' => $count];
        }

        return $result;
    }

    public function yearOverYear(Event $event): array
    {
        $events = Event::where('tenant_id', $event->tenant_id)
            ->where('event_type', $event->event_type)
            ->whereNotNull('start_at')
            ->with(['feedbackForm.responses'])
            ->get();
        if (! $events->contains('id', $event->id)) {
            $event->loadMissing('feedbackForm.responses');
            $events->push($event);
        }

        $byYear = [];
        foreach ($events as $item) {
            $year = $item->start_at?->year;
            if (! $year) {
                continue;
            }
            $responses = $item->feedbackForm?->responses ?? collect();
            if (! isset($byYear[$year])) {
                $byYear[$year] = [
                    'year' => $year,
                    'event_ids' => [],
                    'responses_count' => 0,
                    'rating_sum' => 0.0,
                    'positive_count' => 0,
                    'negative_count' => 0,
                    'neutral_count' => 0,
                ];
            }
            $byYear[$year]['event_ids'][] = $item->id;
            foreach ($responses as $response) {
                $byYear[$year]['responses_count']++;
                $byYear[$year]['rating_sum'] += (float) $response->overall_rating;
                $byYear[$year][$response->sentiment.'_count'] = ($byYear[$year][$response->sentiment.'_count'] ?? 0) + 1;
            }
        }

        ksort($byYear);
        $rows = [];
        $previousAvg = null;
        foreach ($byYear as $year => $data) {
            $count = $data['responses_count'];
            $avg = $count > 0 ? $this->round2($data['rating_sum'] / $count) : 0.0;
            $positivePercent = $count > 0 ? $this->round2(($data['positive_count'] / $count) * 100) : 0.0;
            $rows[] = [
                'year' => $year,
                'event_ids' => $data['event_ids'],
                'responses_count' => $count,
                'average_rating' => $avg,
                'positive_percent' => $positivePercent,
                'negative_percent' => $count > 0 ? $this->round2(($data['negative_count'] / $count) * 100) : 0.0,
                'neutral_percent' => $count > 0 ? $this->round2(($data['neutral_count'] / $count) * 100) : 0.0,
                'rating_change_from_previous' => ($previousAvg !== null && $count > 0) ? $this->round2($avg - $previousAvg) : null,
                'positive_change_from_previous' => isset($previousPositive) ? $this->round2($positivePercent - $previousPositive) : null,
            ];
            if ($count > 0) {
                $previousAvg = $avg;
                $previousPositive = $positivePercent;
            }
        }

        $withData = array_values(array_filter($rows, fn ($r) => $r['responses_count'] > 0));
        $trend = 'stable';
        $latestDelta = null;
        if (count($withData) >= 2) {
            $latest = end($withData);
            $prev = $withData[count($withData) - 2];
            $latestDelta = $this->round2($latest['average_rating'] - $prev['average_rating']);
            if ($latestDelta > 0.05) {
                $trend = 'improving';
            } elseif ($latestDelta < -0.05) {
                $trend = 'declining';
            }
        }

        return [
            'event_id' => $event->id,
            'event_type' => $event->event_type,
            'rows' => $rows,
            'latest_rating_delta' => $latestDelta,
            'trend' => $trend,
        ];
    }

    public function gateQrPayload(Event $event, ?User $actor = null): array
    {
        $form = $this->formFor($event, $actor);
        $url = $this->feedbackUrl($event, $form);
        $qrUrl = $this->qrImageUrl($url);
        $title = $form->title ?: ($event->name_en.' - Feedback');
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>'.e($title).' QR</title>'
            .'<style>body{font-family:Arial,sans-serif;text-align:center;padding:32px;color:#0f172a}h1{font-size:28px;margin-bottom:8px}p{color:#475569}img{margin:24px auto;display:block;border:1px solid #cbd5e1;padding:12px;background:#fff;max-width:320px}code{font-size:12px;word-break:break-all}</style></head><body>'
            .'<h1>'.e($title).'</h1>'
            .'<p>Scan the QR code to share your feedback</p>'
            .'<img src="'.e($qrUrl).'" alt="Feedback QR Code">'
            .'<p><code>'.e($url).'</code></p>'
            .'</body></html>';

        return [
            'form' => $this->formPayload($form),
            'feedback_url' => $url,
            'qr_payload' => $url,
            'qr_image_url' => $qrUrl,
            'print_html' => $html,
        ];
    }
}
