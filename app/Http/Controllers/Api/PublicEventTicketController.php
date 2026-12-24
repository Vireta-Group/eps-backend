<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventTicketOrder;
use App\Models\Tenant;
use App\Services\Event\EventTicketService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Public event ticket sales (no login): ticket types with pricing and availability, online purchase flow with buyer information and payment method, order status lookup with token and payment retry.', weight: 115)]
class PublicEventTicketController extends Controller
{
    public function __construct(
        protected EventTicketService $tickets
    ) {
    }

    public function showEvent(Request $request, string $tenant, string $event): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }
        $eventModel = $this->resolvePublicEvent($school, $event);
        if ($eventModel instanceof JsonResponse) {
            return $eventModel;
        }

        $types = $this->tickets->listTypes($eventModel, [], true);
        $eventModel->loadMissing('organizer:id,name_en,name_bn');

        return response()->json([
            'status' => 'success',
            'data' => [
                'school' => [
                    'name' => $school->name_en,
                    'logo_url' => $school->logo_url,
                ],
                'event' => [
                    'id' => $eventModel->id,
                    'name_en' => $eventModel->name_en,
                    'code' => $eventModel->code,
                    'start_at' => $eventModel->start_at?->toIso8601String(),
                    'end_at' => $eventModel->end_at?->toIso8601String(),
                    'venue_name' => $eventModel->venue_name,
                    'venue_address' => $eventModel->venue_address,
                    'cover_image' => $eventModel->cover_image,
                    'is_multi_day' => (bool) $eventModel->is_multi_day,
                    'organizer_name' => $eventModel->organizer?->name_en ?? $eventModel->organizer?->name_bn ?? $eventModel->organizer_name,
                ],
                'ticket_types' => $types,
                'payment_methods' => [
                    EventTicketOrder::METHOD_BKASH,
                    EventTicketOrder::METHOD_NAGAD,
                    EventTicketOrder::METHOD_CARD,
                    EventTicketOrder::METHOD_BANK_TRANSFER,
                ],
                'buyer_types' => EventTicketOrder::BUYER_TYPES,
            ],
        ]);
    }

    public function purchase(Request $request, string $tenant, string $event): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }
        $eventModel = $this->resolvePublicEvent($school, $event);
        if ($eventModel instanceof JsonResponse) {
            return $eventModel;
        }

        $validated = $request->validate([
            'buyer_name' => ['required', 'string', 'max:150'],
            'buyer_email' => ['required', 'email', 'max:150'],
            'buyer_phone' => ['required', 'string', 'max:30'],
            'buyer_type' => ['nullable', Rule::in(EventTicketOrder::BUYER_TYPES)],
            'buyer_age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.ticket_type_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100'],
            'promo_code' => ['nullable', 'string', 'max:60'],
            'payment_method' => ['required', Rule::in([
                EventTicketOrder::METHOD_BKASH,
                EventTicketOrder::METHOD_NAGAD,
                EventTicketOrder::METHOD_CARD,
                EventTicketOrder::METHOD_BANK_TRANSFER,
            ])],
            'transaction_id' => ['nullable', 'string', 'max:120'],
            'gateway_reference' => ['nullable', 'string', 'max:120'],
            'holder' => ['nullable', 'array'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->tickets->createOrder($eventModel, $validated + [
                'channel' => EventTicketOrder::CHANNEL_ONLINE,
            ], null, true);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'] ?? 'Ticket order created. Please complete payment.',
            'data' => $result,
        ], 201);
    }

    public function orderStatus(Request $request, string $tenant, string $event, string $orderNumber): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }
        $eventModel = $this->resolvePublicEvent($school, $event);
        if ($eventModel instanceof JsonResponse) {
            return $eventModel;
        }

        $token = (string) $request->query('token', '');

        try {
            $order = $this->tickets->findOrderByNumber($school, $eventModel, $orderNumber, $token);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 404, ['errors' => $e->errors()]);
        }

        $includeTickets = in_array($order->payment_status, [
            EventTicketOrder::STATUS_PAID,
            EventTicketOrder::STATUS_PARTIALLY_REFUNDED,
            EventTicketOrder::STATUS_REFUNDED,
        ], true);

        return response()->json([
            'status' => 'success',
            'data' => [
                'order' => $this->tickets->orderPayload($order->fresh(), $includeTickets),
                'payment_instructions' => $this->tickets->paymentInstructions($order),
            ],
        ]);
    }

    public function retryPayment(Request $request, string $tenant, string $event, string $orderNumber): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }
        $eventModel = $this->resolvePublicEvent($school, $event);
        if ($eventModel instanceof JsonResponse) {
            return $eventModel;
        }

        $token = (string) $request->query('token', $request->input('token', ''));

        $validated = $request->validate([
            'payment_method' => ['nullable', Rule::in([
                EventTicketOrder::METHOD_BKASH,
                EventTicketOrder::METHOD_NAGAD,
                EventTicketOrder::METHOD_CARD,
                EventTicketOrder::METHOD_BANK_TRANSFER,
            ])],
        ]);

        try {
            $order = $this->tickets->findOrderByNumber($school, $eventModel, $orderNumber, $token);
            $result = $this->tickets->retryPayment($order, $validated);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    private function resolvePublicTenant(string $identifier): Tenant|JsonResponse
    {
        $query = Tenant::query()->where('slug', $identifier);
        if (Str::isUuid($identifier)) {
            $query->orWhere('id', $identifier);
        }

        $tenant = $query->first();
        if (! $tenant) {
            return $this->publicError('School not found.', 404);
        }

        return $tenant;
    }

    private function resolvePublicEvent(Tenant $tenant, string $identifier): Event|JsonResponse
    {
        $query = Event::where('tenant_id', $tenant->id);
        if (Str::isUuid($identifier)) {
            $query->where('id', $identifier);
        } else {
            $query->where('code', $identifier);
        }

        $event = $query->first();
        if (! $event) {
            return $this->publicError('Event not found.', 404);
        }

        return $event;
    }

    private function publicError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }
}
