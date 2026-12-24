<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithEvents;
use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\EventIssuedTicket;
use App\Models\EventPromoCode;
use App\Models\EventTicketOrder;
use App\Models\EventTicketRefund;
use App\Models\EventTicketScan;
use App\Models\EventTicketType;
use App\Services\Event\EventTicketService;
use App\Services\Library\SpreadsheetService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Event ticket management: multiple ticket types with pricing/early bird/group/student/staff discounts, promo codes, online and counter sales, payment confirmation/expiry/retry, issued tickets with QR/barcode/print/reissue/transfer, refunds, gate scanning with offline sync, sales dashboard, financial summary, reconciliation and exports.', weight: 115)]
class EventTicketController extends Controller
{
    use InteractsWithEvents;

    public function __construct(
        protected EventTicketService $tickets,
        protected SpreadsheetService $sheets
    ) {
    }

    private function ensureType(Event $event, EventTicketType $type): void
    {
        if ($type->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensurePromo(Event $event, EventPromoCode $promo): void
    {
        if ($promo->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureOrder(Event $event, EventTicketOrder $order): void
    {
        if ($order->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureTicket(Event $event, EventIssuedTicket $ticket): void
    {
        if ($ticket->event_id !== $event->id) {
            abort(404);
        }
    }

    private function ensureRefund(Event $event, EventTicketRefund $refund): void
    {
        if ($refund->event_id !== $event->id) {
            abort(404);
        }
    }

    private function typeRules(bool $updating = false): array
    {
        $req = $updating ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['sometimes', 'numeric', 'min:0', 'max:99999999'],
            'online_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'total_quantity' => [$req, 'integer', 'min:0', 'max:1000000'],
            'sale_start_at' => ['nullable', 'date'],
            'sale_end_at' => ['nullable', 'date'],
            'early_bird_deadline' => ['nullable', 'date'],
            'early_bird_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'group_min_quantity' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'group_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'student_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'staff_discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'benefits' => ['nullable', 'array'],
            'benefits.*' => ['string', 'max:200'],
            'is_refundable' => ['nullable', 'boolean'],
            'is_transferable' => ['nullable', 'boolean'],
            'min_age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'max_age' => ['nullable', 'integer', 'min:0', 'max:120', 'gte:min_age'],
            'allowed_gate_ids' => ['nullable', 'array'],
            'allowed_gate_ids.*' => ['uuid'],
            'is_fast_lane' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ];
    }

    // ===== Ticket Types =====

    public function typesIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view ticket types.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventTicketType::STATUSES)],
            'is_active' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'ticket_types' => $this->tickets->listTypes($event, $validated),
            ],
        ]);
    }

    public function typeStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create ticket types.', 403);
        }

        $validated = $request->validate($this->typeRules(false));

        try {
            $type = $this->tickets->createType($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Ticket type created.',
            'data' => $this->tickets->typePayload($type),
        ], 201);
    }

    public function typeShow(Request $request, Event $event, EventTicketType $ticketType): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureType($event, $ticketType);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view ticket types.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->typePayload($ticketType),
        ]);
    }

    public function typeUpdate(Request $request, Event $event, EventTicketType $ticketType): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureType($event, $ticketType);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update ticket types.', 403);
        }

        $validated = $request->validate($this->typeRules(true));

        try {
            $type = $this->tickets->updateType($ticketType, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Ticket type updated.',
            'data' => $this->tickets->typePayload($type),
        ]);
    }

    public function typeDelete(Request $request, Event $event, EventTicketType $ticketType): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureType($event, $ticketType);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete ticket types.', 403);
        }

        try {
            $this->tickets->deleteType($event, $ticketType);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Ticket type deleted.',
        ]);
    }

    // ===== Promo Codes =====

    public function promosIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view promo codes.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'promo_codes' => $this->tickets->listPromos($event),
            ],
        ]);
    }

    public function promoStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create promo codes.', 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:60', 'alpha_dash'],
            'description' => ['nullable', 'string', 'max:500'],
            'discount_type' => ['required', Rule::in(EventPromoCode::TYPES)],
            'discount_value' => ['required', 'numeric', 'min:0.01', 'max:99999999'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'expires_at' => ['nullable', 'date'],
            'ticket_type_id' => ['nullable', 'uuid'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $promo = $this->tickets->createPromo($event, $request->user(), $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Promo code created.',
            'data' => $this->tickets->promoPayload($promo),
        ], 201);
    }

    public function promoUpdate(Request $request, Event $event, EventPromoCode $promo): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePromo($event, $promo);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update promo codes.', 403);
        }

        $validated = $request->validate([
            'code' => ['sometimes', 'string', 'max:60', 'alpha_dash'],
            'description' => ['nullable', 'string', 'max:500'],
            'discount_type' => ['sometimes', Rule::in(EventPromoCode::TYPES)],
            'discount_value' => ['sometimes', 'numeric', 'min:0.01', 'max:99999999'],
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'expires_at' => ['nullable', 'date'],
            'ticket_type_id' => ['nullable', 'uuid'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $promo = $this->tickets->updatePromo($promo, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Promo code updated.',
            'data' => $this->tickets->promoPayload($promo),
        ]);
    }

    public function promoDelete(Request $request, Event $event, EventPromoCode $promo): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePromo($event, $promo);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to delete promo codes.', 403);
        }

        try {
            $this->tickets->deletePromo($event, $promo);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Promo code deleted.',
        ]);
    }

    public function promoUsage(Request $request, Event $event, EventPromoCode $promo): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensurePromo($event, $promo);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view promo code usage.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->promoUsage($event, $promo),
        ]);
    }

    // ===== Ticket Orders =====

    public function ordersIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view ticket orders.', 403);
        }

        $validated = $request->validate([
            'payment_status' => ['nullable', Rule::in(EventTicketOrder::PAYMENT_STATUSES)],
            'channel' => ['nullable', Rule::in(EventTicketOrder::CHANNELS)],
            'payment_method' => ['nullable', Rule::in(EventTicketOrder::PAYMENT_METHODS)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->listOrders($event, $validated, $perPage),
        ]);
    }

    public function orderStore(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to create ticket orders.', 403);
        }

        $validated = $request->validate([
            'channel' => ['nullable', Rule::in(EventTicketOrder::CHANNELS)],
            'buyer_user_id' => ['nullable', 'uuid'],
            'buyer_type' => ['nullable', Rule::in(EventTicketOrder::BUYER_TYPES)],
            'buyer_name' => ['required', 'string', 'max:150'],
            'buyer_email' => ['nullable', 'email', 'max:150'],
            'buyer_phone' => ['nullable', 'string', 'max:30'],
            'buyer_age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.ticket_type_id' => ['required', 'uuid'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'promo_code' => ['nullable', 'string', 'max:60'],
            'payment_method' => ['nullable', Rule::in(EventTicketOrder::PAYMENT_METHODS)],
            'transaction_id' => ['nullable', 'string', 'max:120'],
            'gateway_reference' => ['nullable', 'string', 'max:120'],
            'confirm_payment' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->tickets->createOrder($event, $validated, $request->user(), false);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'] ?? 'Ticket order created.',
            'data' => $result,
        ], 201);
    }

    public function orderShow(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view ticket orders.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->orderPayload($order->fresh(), true),
        ]);
    }

    public function orderConfirmPayment(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to confirm ticket payments.', 403);
        }

        $validated = $request->validate([
            'payment_method' => ['nullable', Rule::in(EventTicketOrder::PAYMENT_METHODS)],
            'transaction_id' => ['nullable', 'string', 'max:120'],
            'gateway_reference' => ['nullable', 'string', 'max:120'],
            'holder' => ['nullable', 'array'],
        ]);

        try {
            $result = $this->tickets->confirmPayment($order, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function orderMarkFailed(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to update ticket payments.', 403);
        }

        $validated = $request->validate([
            'payment_method' => ['nullable', Rule::in(EventTicketOrder::PAYMENT_METHODS)],
            'transaction_id' => ['nullable', 'string', 'max:120'],
            'gateway_reference' => ['nullable', 'string', 'max:120'],
            'failure_reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->tickets->markPaymentFailed($order, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function orderRetryPayment(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to retry ticket payments.', 403);
        }

        $validated = $request->validate([
            'payment_method' => ['nullable', Rule::in(EventTicketOrder::PAYMENT_METHODS)],
        ]);

        try {
            $result = $this->tickets->retryPayment($order, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function orderCancel(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to cancel ticket orders.', 403);
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->tickets->cancelOrder($order, $request->user(), $validated['reason'] ?? null);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function orderSendEmail(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to email ticket orders.', 403);
        }

        try {
            $result = $this->tickets->sendOrderEmail($order);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function orderSendSms(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to SMS ticket orders.', 403);
        }

        $result = $this->tickets->sendOrderSms($order);

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function orderDownload(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to download ticket orders.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->orderDownloadPayload($order),
        ]);
    }

    public function orderPrint(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to print ticket orders.', 403);
        }

        $fresh = $order->fresh();

        return response()->json([
            'status' => 'success',
            'data' => [
                'order' => $this->tickets->orderPayload($fresh, true),
                'print_html' => $this->tickets->printOrderHtml($fresh),
            ],
        ]);
    }

    public function orderRefundRequest(Request $request, Event $event, EventTicketOrder $order): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureOrder($event, $order);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to request ticket refunds.', 403);
        }

        $validated = $request->validate([
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'reason' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->tickets->requestRefund($order, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    // ===== Issued Tickets =====

    public function issuedIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view issued tickets.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventIssuedTicket::STATUSES)],
            'ticket_type_id' => ['nullable', 'uuid'],
            'order_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->listIssuedTickets($event, $validated, $perPage),
        ]);
    }

    public function issuedShow(Request $request, Event $event, EventIssuedTicket $ticket): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureTicket($event, $ticket);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view issued tickets.', 403);
        }

        $payload = $this->tickets->ticketPayload($ticket, true);
        $payload['scans'] = EventTicketScan::where('ticket_id', $ticket->id)
            ->orderByDesc('scanned_at')->limit(25)->get()
            ->map(fn (EventTicketScan $scan) => $this->tickets->scanPayload($scan))
            ->values()->all();

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ]);
    }

    public function issuedDownload(Request $request, Event $event, EventIssuedTicket $ticket): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureTicket($event, $ticket);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to download tickets.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->downloadTicket($ticket),
        ]);
    }

    public function issuedPrint(Request $request, Event $event, EventIssuedTicket $ticket): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureTicket($event, $ticket);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to print tickets.', 403);
        }

        $fresh = $ticket->fresh(['event', 'ticketType', 'order']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'ticket' => $this->tickets->ticketPayload($fresh, true),
                'print_html' => $this->tickets->printTicketHtml($fresh),
            ],
        ]);
    }

    public function issuedReissue(Request $request, Event $event, EventIssuedTicket $ticket): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureTicket($event, $ticket);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to reissue tickets.', 403);
        }

        try {
            $result = $this->tickets->reissueTicket($ticket, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function issuedTransfer(Request $request, Event $event, EventIssuedTicket $ticket): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureTicket($event, $ticket);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to transfer tickets.', 403);
        }

        $validated = $request->validate([
            'to_name' => ['required', 'string', 'max:150'],
            'to_email' => ['nullable', 'email', 'max:150'],
            'to_phone' => ['nullable', 'string', 'max:30'],
        ]);

        try {
            $result = $this->tickets->transferTicket($ticket, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function issuedBulkDownload(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to download tickets.', 403);
        }

        $validated = $request->validate([
            'ticket_ids' => ['nullable', 'array'],
            'ticket_ids.*' => ['uuid'],
            'order_id' => ['nullable', 'uuid'],
        ]);

        try {
            $data = $this->tickets->bulkDownload($event, $validated);
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    // ===== Refunds =====

    public function refundsIndex(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view ticket refunds.', 403);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(EventTicketRefund::STATUSES)],
            'order_id' => ['nullable', 'uuid'],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->listRefunds($event, $validated, $perPage),
        ]);
    }

    public function refundProcess(Request $request, Event $event, EventTicketRefund $refund): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureRefund($event, $refund);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to process refunds.', 403);
        }

        $validated = $request->validate([
            'payment_method' => ['nullable', Rule::in(EventTicketOrder::PAYMENT_METHODS)],
            'transaction_id' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->tickets->processRefund($refund, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function refundReject(Request $request, Event $event, EventTicketRefund $refund): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        $this->ensureRefund($event, $refund);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to reject refunds.', 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $result = $this->tickets->rejectRefund($refund, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    // ===== Gate Scanning =====

    public function scan(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to scan event tickets.', 403);
        }

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:255'],
            'gate_id' => ['nullable', 'uuid'],
            'device_info' => ['nullable', 'string', 'max:255'],
            'scanned_at' => ['nullable', 'date'],
            'is_offline_sync' => ['nullable', 'boolean'],
            'offline_captured_at' => ['nullable', 'date'],
        ]);

        try {
            $result = $this->tickets->scan($event, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->eventError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ]);
    }

    public function offlinePreload(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to preload ticket scan data.', 403);
        }

        $validated = $request->validate([
            'gate_id' => ['nullable', 'uuid'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->offlinePreload($event, $validated['gate_id'] ?? null),
        ]);
    }

    public function offlineSync(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to sync offline ticket scans.', 403);
        }

        $validated = $request->validate([
            'scans' => ['required', 'array', 'min:1'],
            'scans.*.code' => ['required', 'string', 'max:255'],
            'scans.*.gate_id' => ['nullable', 'uuid'],
            'scans.*.device_info' => ['nullable', 'string', 'max:255'],
            'scans.*.scanned_at' => ['nullable', 'date'],
            'scans.*.offline_captured_at' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Offline scans synced.',
            'data' => $this->tickets->syncOfflineScans($event, $validated['scans'], $request->user()),
        ]);
    }

    // ===== Sales Dashboard & Reports =====

    public function dashboard(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view ticket sales dashboard.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->salesDashboard($event),
        ]);
    }

    public function salesReport(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view ticket sales reports.', 403);
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->salesReport($event, $validated),
        ]);
    }

    public function financialReport(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view ticket financial reports.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->financialSummary($event),
        ]);
    }

    public function reconciliation(Request $request, Event $event): JsonResponse
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to view ticket reconciliation.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->tickets->reconciliation($event),
        ]);
    }

    public function export(Request $request, Event $event)
    {
        $this->ensureEventTenant($request, $event->tenant_id);
        if (! $this->canManageEvents($request->user())) {
            return $this->eventError('You are not allowed to export ticket sales.', 403);
        }

        $validated = $request->validate([
            'format' => ['nullable', Rule::in(['csv', 'xlsx', 'pdf'])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'payment_status' => ['nullable', Rule::in(EventTicketOrder::PAYMENT_STATUSES)],
        ]);
        $format = $validated['format'] ?? 'csv';
        unset($validated['format'], $validated['format']);

        $filters = array_intersect_key($validated, array_flip(['date_from', 'date_to', 'payment_status']));
        $data = $this->tickets->salesExportData($event, $filters);

        if ($format === 'pdf') {
            $rowsHtml = '';
            foreach ($data['rows'] as $row) {
                $rowsHtml .= '<tr><td>'.implode('</td><td>', array_map(fn ($cell) => e((string) $cell), $row)).'</td></tr>';
            }
            $headHtml = '<tr>'.implode('', array_map(fn ($h) => '<th>'.e((string) $h).'</th>', $data['headers'])).'</tr>';
            $printHtml = '<!doctype html><html><head><meta charset="utf-8"><title>Ticket Sales - '.e((string) $event->name_en).'</title>'
                .'<style>body{font-family:Arial,sans-serif;padding:20px}table{width:100%;border-collapse:collapse;font-size:12px}th,td{border:1px solid #cbd5e1;padding:6px;text-align:left}th{background:#f1f5f9}</style>'
                .'</head><body><h1>'.e((string) $event->name_en).' - Ticket Sales Report</h1>'
                .'<table><thead>'.$headHtml.'</thead><tbody>'.$rowsHtml.'</tbody></table>'
                .'<p>Generated: '.e(now()->format('d M Y, h:i A')).'</p></body></html>';

            return response()->json([
                'status' => 'success',
                'data' => [
                    'event' => ['id' => $event->id, 'name_en' => $event->name_en, 'code' => $event->code],
                    'headers' => $data['headers'],
                    'rows' => $data['rows'],
                    'generated_at' => now()->toIso8601String(),
                    'print_html' => $printHtml,
                ],
            ]);
        }

        $filename = 'event_ticket_sales_'.strtolower((string) $event->code).'.'.$format;

        if ($format === 'xlsx') {
            $path = $this->sheets->buildXlsx($data['headers'], $data['rows']);

            return response()->download($path, $filename, [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])->deleteFileAfterSend(true);
        }

        return response($this->sheets->csvBytes($data['headers'], $data['rows']), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
