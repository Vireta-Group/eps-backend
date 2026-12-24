<?php

namespace App\Services\Event;

use App\Models\Event;
use App\Models\EventEntryGate;
use App\Models\EventIssuedTicket;
use App\Models\EventPromoCode;
use App\Models\EventTicketOrder;
use App\Models\EventTicketOrderItem;
use App\Models\EventTicketPaymentAttempt;
use App\Models\EventTicketRefund;
use App\Models\EventTicketScan;
use App\Models\EventTicketTransfer;
use App\Models\EventTicketType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EventTicketService
{
    public const RESERVATION_MINUTES = 30;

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

    // ===== Ticket Types =====

    public function syncTypeStatus(EventTicketType $type, ?Carbon $now = null): void
    {
        $now = $now ?? now();
        $capacity = (int) $type->total_quantity;
        $used = (int) $type->sold_quantity + (int) $type->reserved_quantity;

        if ($capacity > 0 && $used >= $capacity) {
            $status = EventTicketType::STATUS_SOLD_OUT;
        } elseif ($type->sale_end_at && $now->gt($type->sale_end_at)) {
            $status = EventTicketType::STATUS_EXPIRED;
        } else {
            $status = EventTicketType::STATUS_ACTIVE;
        }

        if ($type->status !== $status) {
            $type->update(['status' => $status]);
        }
    }

    public function syncEventTypeStatuses(Event $event): void
    {
        EventTicketType::where('event_id', $event->id)->get()
            ->each(fn (EventTicketType $type) => $this->syncTypeStatus($type));
    }

    public function syncAllTypeStatuses(?string $tenantId = null): int
    {
        $query = EventTicketType::query();
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $count = 0;
        foreach ($query->get() as $type) {
            $this->syncTypeStatus($type);
            $count++;
        }

        return $count;
    }

    public function typePayload(EventTicketType $type, bool $public = false): array
    {
        $available = max(0, (int) $type->total_quantity - (int) $type->sold_quantity - (int) $type->reserved_quantity);
        $base = [
            'id' => $type->id,
            'event_id' => $type->event_id,
            'name' => $type->name,
            'description' => $type->description,
            'price' => (float) $type->price,
            'online_price' => $type->online_price !== null ? (float) $type->online_price : null,
            'total_quantity' => (int) $type->total_quantity,
            'sold_quantity' => (int) $type->sold_quantity,
            'reserved_quantity' => (int) $type->reserved_quantity,
            'available_quantity' => $available,
            'sale_start_at' => $type->sale_start_at?->toIso8601String(),
            'sale_end_at' => $type->sale_end_at?->toIso8601String(),
            'early_bird_deadline' => $type->early_bird_deadline?->toIso8601String(),
            'early_bird_price' => $type->early_bird_price !== null ? (float) $type->early_bird_price : null,
            'group_min_quantity' => $type->group_min_quantity,
            'group_discount_percent' => $type->group_discount_percent !== null ? (float) $type->group_discount_percent : null,
            'student_discount_percent' => $type->student_discount_percent !== null ? (float) $type->student_discount_percent : null,
            'staff_discount_percent' => $type->staff_discount_percent !== null ? (float) $type->staff_discount_percent : null,
            'benefits' => $type->benefits ?? [],
            'is_refundable' => (bool) $type->is_refundable,
            'is_transferable' => (bool) $type->is_transferable,
            'min_age' => $type->min_age,
            'max_age' => $type->max_age,
            'is_fast_lane' => (bool) $type->is_fast_lane,
            'status' => $type->status,
            'is_active' => (bool) $type->is_active,
            'sort_order' => (int) $type->sort_order,
        ];

        if (! $public) {
            $base['allowed_gate_ids'] = $type->allowed_gate_ids ?? [];
            $base['created_by'] = $type->created_by;
            $base['updated_by'] = $type->updated_by;
            $base['created_at'] = $type->created_at?->toIso8601String();
            $base['updated_at'] = $type->updated_at?->toIso8601String();
        }

        return $base;
    }

    public function listTypes(Event $event, array $filters = [], bool $public = false): array
    {
        $this->syncEventTypeStatuses($event);

        $query = EventTicketType::where('event_id', $event->id);
        if ($public) {
            $query->where('is_active', true);
        } elseif (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $query->where('is_active', filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderBy('sort_order')->orderBy('created_at')
            ->get()
            ->map(fn (EventTicketType $type) => $this->typePayload($type, $public))
            ->values()->all();
    }

    public function findType(Event $event, string $id): EventTicketType
    {
        $type = EventTicketType::where('event_id', $event->id)->find($id);
        if (! $type) {
            $this->fail('ticket_type', 'Ticket type not found for this event.');
        }

        return $type;
    }

    public function createType(Event $event, User $actor, array $data): EventTicketType
    {
        $type = EventTicketType::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price' => $data['price'] ?? 0,
            'online_price' => $data['online_price'] ?? null,
            'total_quantity' => $data['total_quantity'] ?? 0,
            'sold_quantity' => 0,
            'reserved_quantity' => 0,
            'sale_start_at' => $data['sale_start_at'] ?? null,
            'sale_end_at' => $data['sale_end_at'] ?? null,
            'early_bird_deadline' => $data['early_bird_deadline'] ?? null,
            'early_bird_price' => $data['early_bird_price'] ?? null,
            'group_min_quantity' => $data['group_min_quantity'] ?? null,
            'group_discount_percent' => $data['group_discount_percent'] ?? null,
            'student_discount_percent' => $data['student_discount_percent'] ?? null,
            'staff_discount_percent' => $data['staff_discount_percent'] ?? null,
            'benefits' => $data['benefits'] ?? [],
            'is_refundable' => (bool) ($data['is_refundable'] ?? false),
            'is_transferable' => (bool) ($data['is_transferable'] ?? false),
            'min_age' => $data['min_age'] ?? null,
            'max_age' => $data['max_age'] ?? null,
            'allowed_gate_ids' => $data['allowed_gate_ids'] ?? [],
            'is_fast_lane' => (bool) ($data['is_fast_lane'] ?? false),
            'status' => EventTicketType::STATUS_ACTIVE,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'sort_order' => $data['sort_order'] ?? 0,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ]);

        $this->syncTypeStatus($type);

        return $type->fresh();
    }

    public function updateType(EventTicketType $type, array $data, User $actor): EventTicketType
    {
        $fields = [
            'name', 'description', 'price', 'online_price', 'total_quantity', 'sale_start_at', 'sale_end_at',
            'early_bird_deadline', 'early_bird_price', 'group_min_quantity', 'group_discount_percent',
            'student_discount_percent', 'staff_discount_percent', 'benefits', 'is_refundable',
            'is_transferable', 'min_age', 'max_age', 'allowed_gate_ids', 'is_fast_lane', 'is_active', 'sort_order',
        ];

        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        $update['updated_by'] = $actor->id;

        $newTotal = (int) ($update['total_quantity'] ?? $type->total_quantity);
        if ($newTotal > 0 && $newTotal < ((int) $type->sold_quantity + (int) $type->reserved_quantity)) {
            $this->fail('total_quantity', 'Total quantity cannot be less than already sold and reserved tickets.');
        }

        $type->update($update);
        $this->syncTypeStatus($type->fresh());

        return $type->fresh();
    }

    public function deleteType(Event $event, EventTicketType $type): void
    {
        if ($type->event_id !== $event->id) {
            $this->fail('ticket_type', 'Ticket type does not belong to this event.');
        }
        if ((int) $type->sold_quantity > 0 || (int) $type->reserved_quantity > 0 || $type->orderItems()->exists()) {
            $this->fail('ticket_type', 'Ticket type has orders or issued tickets and cannot be deleted. Deactivate it instead.');
        }

        $type->delete();
    }

    // ===== Pricing / Auto Discounts =====

    public function priceLine(EventTicketType $type, int $quantity, Carbon $now, string $channel, ?User $buyer): array
    {
        if (! $type->is_active) {
            $this->fail('ticket_type', 'Ticket type "'.$type->name.'" is not available.');
        }
        $this->syncTypeStatus($type, $now);
        if ($type->status === EventTicketType::STATUS_EXPIRED) {
            $this->fail('ticket_type', 'Ticket type "'.$type->name.'" sale period has ended.');
        }

        $basePrice = (float) $type->price;
        if ($channel === EventTicketOrder::CHANNEL_ONLINE && $type->online_price !== null) {
            $basePrice = (float) $type->online_price;
        }

        $unitPrice = $basePrice;
        $earlyBirdApplied = false;
        $breakdown = [
            'list_price' => $this->round2((float) $type->price),
            'channel_price' => $this->round2($basePrice),
            'early_bird' => false,
            'student_discount' => 0.0,
            'staff_discount' => 0.0,
            'group_discount' => 0.0,
        ];

        if ($type->early_bird_price !== null && $type->early_bird_deadline && $now->lte($type->early_bird_deadline)
            && (float) $type->early_bird_price < $unitPrice) {
            $unitPrice = (float) $type->early_bird_price;
            $earlyBirdApplied = true;
            $breakdown['early_bird'] = true;
            $breakdown['early_bird_price'] = $this->round2($unitPrice);
        }

        $buyerType = null;
        if ($buyer) {
            $buyerType = match ($buyer->user_type) {
                'student' => 'student',
                'staff' => 'staff',
                default => null,
            };
        }

        if ($buyerType === 'student' && $type->student_discount_percent !== null && (float) $type->student_discount_percent > 0) {
            $pct = (float) $type->student_discount_percent;
            $discount = $this->round2($unitPrice * $pct / 100);
            $unitPrice = $this->round2($unitPrice - $discount);
            $breakdown['student_discount'] = $discount;
            $breakdown['student_discount_percent'] = $pct;
        }

        if ($buyerType === 'staff' && $type->staff_discount_percent !== null && (float) $type->staff_discount_percent > 0) {
            $pct = (float) $type->staff_discount_percent;
            $discount = $this->round2($unitPrice * $pct / 100);
            $unitPrice = $this->round2($unitPrice - $discount);
            $breakdown['staff_discount'] = $discount;
            $breakdown['staff_discount_percent'] = $pct;
        }

        $lineGross = $this->round2($basePrice * $quantity);
        $lineAfterAuto = $this->round2($unitPrice * $quantity);
        $autoDiscount = $this->round2($lineGross - $lineAfterAuto);

        $groupDiscount = 0.0;
        if ($type->group_min_quantity && $type->group_discount_percent
            && $quantity >= (int) $type->group_min_quantity && (float) $type->group_discount_percent > 0) {
            $pct = (float) $type->group_discount_percent;
            $groupDiscount = $this->round2($lineAfterAuto * $pct / 100);
            $breakdown['group_discount'] = $groupDiscount;
            $breakdown['group_discount_percent'] = $pct;
        }

        $lineTotal = $this->round2($lineAfterAuto - $groupDiscount);
        $lineDiscount = $this->round2($lineGross - $lineTotal);

        return [
            'base_price' => $this->round2($basePrice),
            'unit_price' => $this->round2($unitPrice),
            'line_gross' => $lineGross,
            'line_total' => $lineTotal,
            'discount_amount' => $lineDiscount,
            'auto_discount' => $this->round2($autoDiscount + $groupDiscount),
            'early_bird_applied' => $earlyBirdApplied,
            'pricing_breakdown' => $breakdown,
        ];
    }

    // ===== Promo Codes =====

    public function promoPayload(EventPromoCode $promo): array
    {
        return [
            'id' => $promo->id,
            'event_id' => $promo->event_id,
            'ticket_type_id' => $promo->ticket_type_id,
            'code' => $promo->code,
            'description' => $promo->description,
            'discount_type' => $promo->discount_type,
            'discount_value' => (float) $promo->discount_value,
            'usage_limit' => $promo->usage_limit,
            'used_count' => (int) $promo->used_count,
            'remaining_uses' => $promo->usage_limit !== null ? max(0, (int) $promo->usage_limit - (int) $promo->used_count) : null,
            'expires_at' => $promo->expires_at?->toIso8601String(),
            'is_active' => (bool) $promo->is_active,
            'is_expired' => $promo->expires_at ? now()->gt($promo->expires_at) : false,
            'created_at' => $promo->created_at?->toIso8601String(),
        ];
    }

    public function listPromos(Event $event): array
    {
        return EventPromoCode::where('event_id', $event->id)
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (EventPromoCode $promo) => $this->promoPayload($promo))
            ->values()->all();
    }

    public function findPromo(Event $event, string $id): EventPromoCode
    {
        $promo = EventPromoCode::where('event_id', $event->id)->find($id);
        if (! $promo) {
            $this->fail('promo', 'Promo code not found for this event.');
        }

        return $promo;
    }

    public function createPromo(Event $event, User $actor, array $data): EventPromoCode
    {
        $code = strtoupper(trim((string) $data['code']));
        if (EventPromoCode::where('tenant_id', $event->tenant_id)->where('code', $code)->exists()) {
            $this->fail('code', 'This promo code already exists.');
        }
        if (! empty($data['ticket_type_id'])) {
            $this->findType($event, $data['ticket_type_id']);
        }

        return EventPromoCode::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'ticket_type_id' => $data['ticket_type_id'] ?? null,
            'code' => $code,
            'description' => $data['description'] ?? null,
            'discount_type' => $data['discount_type'] ?? EventPromoCode::TYPE_PERCENTAGE,
            'discount_value' => $data['discount_value'],
            'usage_limit' => $data['usage_limit'] ?? null,
            'used_count' => 0,
            'expires_at' => $data['expires_at'] ?? null,
            'is_active' => (bool) ($data['is_active'] ?? true),
            'created_by' => $actor->id,
        ]);
    }

    public function updatePromo(EventPromoCode $promo, array $data): EventPromoCode
    {
        if (array_key_exists('code', $data)) {
            $code = strtoupper(trim((string) $data['code']));
            $duplicate = EventPromoCode::where('tenant_id', $promo->tenant_id)
                ->where('code', $code)->where('id', '!=', $promo->id)->exists();
            if ($duplicate) {
                $this->fail('code', 'This promo code already exists.');
            }
            $data['code'] = $code;
        }
        if (! empty($data['ticket_type_id'])) {
            $this->findType($promo->event, $data['ticket_type_id']);
        }

        $fields = ['code', 'description', 'discount_type', 'discount_value', 'usage_limit', 'expires_at', 'is_active', 'ticket_type_id'];
        $update = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $update[$field] = $data[$field];
            }
        }
        $promo->update($update);

        return $promo->fresh();
    }

    public function deletePromo(Event $event, EventPromoCode $promo): void
    {
        if ($promo->event_id !== $event->id) {
            $this->fail('promo', 'Promo code does not belong to this event.');
        }
        if ($promo->orders()->exists()) {
            $promo->update(['is_active' => false]);
            return;
        }
        $promo->delete();
    }

    public function resolvePromo(Event $event, ?string $code, ?EventTicketType $type, float $eligibleAmount, ?Carbon $now = null): array
    {
        $code = trim((string) $code);
        if ($code === '') {
            return ['promo' => null, 'discount' => 0.0];
        }
        $now = $now ?? now();

        $promo = EventPromoCode::where('event_id', $event->id)
            ->whereRaw('UPPER(code) = ?', [strtoupper($code)])
            ->first();

        if (! $promo) {
            $this->fail('promo_code', 'Invalid promo code.');
        }
        if (! $promo->is_active) {
            $this->fail('promo_code', 'This promo code is not active.');
        }
        if ($promo->expires_at && $now->gt($promo->expires_at)) {
            $this->fail('promo_code', 'This promo code has expired.');
        }
        if ($promo->usage_limit !== null && (int) $promo->used_count >= (int) $promo->usage_limit) {
            $this->fail('promo_code', 'This promo code usage limit has been reached.');
        }
        if ($promo->ticket_type_id && (! $type || $promo->ticket_type_id !== $type->id)) {
            $this->fail('promo_code', 'This promo code is not applicable to the selected ticket type.');
        }

        if ($promo->discount_type === EventPromoCode::TYPE_FIXED) {
            $discount = min((float) $promo->discount_value, $eligibleAmount);
        } else {
            $discount = $eligibleAmount * (float) $promo->discount_value / 100;
        }

        return ['promo' => $promo, 'discount' => $this->round2(max(0, $discount))];
    }

    public function promoUsage(Event $event, EventPromoCode $promo): array
    {
        $orders = EventTicketOrder::where('event_id', $event->id)
            ->where('promo_code_id', $promo->id)
            ->orderByDesc('ordered_at')
            ->get();

        $paidOrders = $orders->filter(fn (EventTicketOrder $o) => in_array($o->payment_status, [
            EventTicketOrder::STATUS_PAID,
            EventTicketOrder::STATUS_PARTIALLY_REFUNDED,
            EventTicketOrder::STATUS_REFUNDED,
        ], true));

        return [
            'promo' => $this->promoPayload($promo),
            'orders_count' => $orders->count(),
            'paid_orders_count' => $paidOrders->count(),
            'total_tickets' => (int) $orders->sum(fn (EventTicketOrder $o) => $o->items->sum('quantity')),
            'total_discount_given' => $this->round2((float) $paidOrders->sum('discount_amount')),
            'total_revenue' => $this->round2((float) $paidOrders->sum('total_amount')),
            'orders' => $orders->map(fn (EventTicketOrder $o) => [
                'id' => $o->id,
                'order_number' => $o->order_number,
                'buyer_name' => $o->buyer_name,
                'payment_status' => $o->payment_status,
                'total_amount' => (float) $o->total_amount,
                'discount_amount' => (float) $o->discount_amount,
                'ordered_at' => $o->ordered_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    // ===== Orders =====

    public function generateOrderNumber(string $tenantId): string
    {
        $prefix = 'TIX-'.now()->format('Ymd').'-';
        $numbers = EventTicketOrder::where('tenant_id', $tenantId)
            ->where('order_number', 'like', $prefix.'%')->pluck('order_number');
        $max = 0;
        foreach ($numbers as $number) {
            $seq = (int) substr((string) $number, strlen($prefix));
            if ($seq > $max) {
                $max = $seq;
            }
        }
        $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        while (EventTicketOrder::where('tenant_id', $tenantId)->where('order_number', $candidate)->exists()) {
            $max++;
            $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    public function generateTicketNumber(string $tenantId): string
    {
        $prefix = 'TKT-'.now()->format('Ymd').'-';
        $numbers = EventIssuedTicket::where('tenant_id', $tenantId)
            ->where('ticket_number', 'like', $prefix.'%')->pluck('ticket_number');
        $max = 0;
        foreach ($numbers as $number) {
            $seq = (int) substr((string) $number, strlen($prefix));
            if ($seq > $max) {
                $max = $seq;
            }
        }
        $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        while (EventIssuedTicket::where('tenant_id', $tenantId)->where('ticket_number', $candidate)->exists()) {
            $max++;
            $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    public function generatePublicToken(): string
    {
        do {
            $token = Str::random(48);
        } while (EventTicketOrder::where('public_token', $token)->exists());

        return $token;
    }

    private function generateQrCode(): string
    {
        do {
            $raw = Str::random(32);
            $qr = $raw.'.'.hash_hmac('sha256', $raw, (string) config('app.key'));
        } while (EventIssuedTicket::where('qr_code', $qr)->exists());

        return $qr;
    }

    public function quoteOrder(
        Event $event,
        array $items,
        ?string $promoCode,
        string $channel,
        ?User $buyer,
        ?Carbon $now = null,
        bool $lock = false,
        ?int $buyerAge = null
    ): array {
        $now = $now ?? now();
        if (! in_array($channel, EventTicketOrder::CHANNELS, true)) {
            $this->fail('channel', 'Invalid sales channel.');
        }
        if (! $items) {
            $this->fail('items', 'At least one ticket is required.');
        }

        $merged = [];
        foreach ($items as $item) {
            $typeId = (string) ($item['ticket_type_id'] ?? '');
            $qty = (int) ($item['quantity'] ?? 0);
            if ($typeId === '') {
                $this->fail('items', 'Ticket type is required for each item.');
            }
            if ($qty < 1) {
                $this->fail('items', 'Ticket quantity must be at least 1.');
            }
            $merged[$typeId] = ($merged[$typeId] ?? 0) + $qty;
        }

        $query = EventTicketType::where('event_id', $event->id)->whereIn('id', array_keys($merged));
        if ($lock) {
            $query->lockForUpdate();
        }
        $types = $query->get()->keyBy('id');

        $lines = [];
        $subtotal = 0.0;
        $lineDiscountTotal = 0.0;
        $typeDiscounts = [];
        $firstType = null;

        foreach ($merged as $typeId => $qty) {
            /** @var EventTicketType|null $type */
            $type = $types->get($typeId);
            if (! $type) {
                $this->fail('items', 'One of the selected ticket types does not belong to this event.');
            }
            $firstType = $firstType ?? $type;

            if ($type->sale_start_at && $now->lt($type->sale_start_at)) {
                $this->fail('ticket_type', 'Ticket type "'.$type->name.'" sale has not started yet.');
            }
            if ($type->sale_end_at && $now->gt($type->sale_end_at)) {
                $this->fail('ticket_type', 'Ticket type "'.$type->name.'" sale period has ended.');
            }
            if ($buyerAge !== null) {
                if ($type->min_age !== null && $buyerAge < (int) $type->min_age) {
                    $this->fail('age', 'Buyer age is below the minimum age for '.$type->name.'.');
                }
                if ($type->max_age !== null && $buyerAge > (int) $type->max_age) {
                    $this->fail('age', 'Buyer age exceeds the maximum age for '.$type->name.'.');
                }
            }

            $available = (int) $type->total_quantity - (int) $type->sold_quantity - (int) $type->reserved_quantity;
            if ($qty > $available) {
                $this->fail('items', 'Only '.max(0, $available).' ticket(s) available for '.$type->name.'.');
            }

            $piece = $this->priceLine($type, $qty, $now, $channel, $buyer);
            $lines[] = [
                'type' => $type,
                'quantity' => $qty,
                'base_price' => $piece['base_price'],
                'unit_price' => $piece['unit_price'],
                'discount_amount' => $piece['discount_amount'],
                'line_total' => $piece['line_total'],
                'line_gross' => $piece['line_gross'],
                'early_bird_applied' => $piece['early_bird_applied'],
                'pricing_breakdown' => $piece['pricing_breakdown'],
            ];
            $subtotal += $piece['line_gross'];
            $lineDiscountTotal += $piece['discount_amount'];
            $typeDiscounts[$typeId] = $piece['line_total'];
        }

        $subtotal = $this->round2($subtotal);
        $autoDiscount = $this->round2($lineDiscountTotal);
        $afterAuto = $this->round2($subtotal - $autoDiscount);
        $promo = null;
        $promoDiscount = 0.0;

        if ($promoCode !== null && trim($promoCode) !== '') {
            $candidate = EventPromoCode::where('event_id', $event->id)
                ->whereRaw('UPPER(code) = ?', [strtoupper(trim($promoCode))])->first();
            $eligible = $candidate && $candidate->ticket_type_id
                ? (float) ($typeDiscounts[$candidate->ticket_type_id] ?? 0)
                : $afterAuto;
            $resolved = $this->resolvePromo($event, $promoCode, $candidate?->ticket_type_id ? $firstType : null, $eligible, $now);
            /** @var EventPromoCode $promo */
            $promo = $resolved['promo'];
            $promoDiscount = $resolved['discount'];
        }

        $discountTotal = $this->round2($autoDiscount + $promoDiscount);
        $total = $this->round2(max(0, $subtotal - $discountTotal));

        return [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'auto_discount' => $autoDiscount,
            'promo_discount' => $promoDiscount,
            'discount_amount' => $discountTotal,
            'total_amount' => $total,
            'promo' => $promo,
            'promo_code' => $promo?->code,
        ];
    }

    public function createOrder(Event $event, array $data, ?User $actor = null, bool $public = false, ?User $buyerUser = null): array
    {
        $channel = $public ? EventTicketOrder::CHANNEL_ONLINE : ($data['channel'] ?? EventTicketOrder::CHANNEL_ONLINE);
        if (! in_array($channel, EventTicketOrder::CHANNELS, true)) {
            $this->fail('channel', 'Invalid sales channel.');
        }

        if (! $buyerUser && ! empty($data['buyer_user_id'])) {
            $buyerUser = User::where('tenant_id', $event->tenant_id)->find($data['buyer_user_id']);
            if (! $buyerUser) {
                $this->fail('buyer_user_id', 'Buyer user not found in this school.');
            }
        }
        if ($buyerUser && $buyerUser->tenant_id !== $event->tenant_id) {
            $this->fail('buyer_user_id', 'Buyer user does not belong to this school.');
        }

        $buyerType = $data['buyer_type'] ?? 'public';
        if ($buyerUser) {
            $buyerType = match ($buyerUser->user_type) {
                'student' => 'student',
                'staff' => 'staff',
                default => $buyerType,
            };
        }
        if (! in_array($buyerType, EventTicketOrder::BUYER_TYPES, true)) {
            $buyerType = 'public';
        }

        $now = now();
        $promoInput = $data['promo_code'] ?? null;
        $paymentMethod = $data['payment_method'] ?? null;

        $order = DB::transaction(function () use ($event, $data, $actor, $buyerUser, $buyerType, $channel, $promoInput, $paymentMethod, $now) {
            $quote = $this->quoteOrder(
                $event,
                $data['items'] ?? [],
                $promoInput,
                $channel,
                $buyerUser,
                $now,
                true,
                isset($data['buyer_age']) ? (int) $data['buyer_age'] : null
            );

            $order = EventTicketOrder::create([
                'tenant_id' => $event->tenant_id,
                'event_id' => $event->id,
                'order_number' => $this->generateOrderNumber($event->tenant_id),
                'public_token' => $this->generatePublicToken(),
                'buyer_user_id' => $buyerUser?->id,
                'buyer_type' => $buyerType,
                'buyer_name' => $data['buyer_name'] ?? $buyerUser?->name_en ?? $buyerUser?->name_bn ?? 'Guest',
                'buyer_email' => $data['buyer_email'] ?? $buyerUser?->email,
                'buyer_phone' => $data['buyer_phone'] ?? $buyerUser?->phone ?? null,
                'channel' => $channel,
                'subtotal' => $quote['subtotal'],
                'discount_amount' => $quote['discount_amount'],
                'total_amount' => $quote['total_amount'],
                'promo_code_id' => $quote['promo']?->id,
                'promo_code' => $quote['promo']?->code,
                'payment_status' => EventTicketOrder::STATUS_PENDING,
                'payment_method' => $paymentMethod,
                'expires_at' => $channel === EventTicketOrder::CHANNEL_ONLINE ? $now->copy()->addMinutes(self::RESERVATION_MINUTES) : null,
                'ordered_at' => $now,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor?->id,
            ]);

            foreach ($quote['lines'] as $line) {
                /** @var EventTicketType $type */
                $type = $line['type'];
                EventTicketOrderItem::create([
                    'tenant_id' => $event->tenant_id,
                    'order_id' => $order->id,
                    'ticket_type_id' => $type->id,
                    'ticket_type_name' => $type->name,
                    'quantity' => $line['quantity'],
                    'base_price' => $line['base_price'],
                    'unit_price' => $line['unit_price'],
                    'discount_amount' => $line['discount_amount'],
                    'total_amount' => $line['line_total'],
                    'early_bird_applied' => $line['early_bird_applied'],
                    'pricing_breakdown' => array_merge($line['pricing_breakdown'], [
                        'promo_code' => $quote['promo']?->code,
                    ]),
                ]);

                $newReserved = (int) $type->reserved_quantity + (int) $line['quantity'];
                $type->update(['reserved_quantity' => $newReserved]);
                $this->syncTypeStatus($type->fresh(), $now);
            }

            if ($paymentMethod) {
                EventTicketPaymentAttempt::create([
                    'tenant_id' => $event->tenant_id,
                    'order_id' => $order->id,
                    'method' => $paymentMethod,
                    'amount' => $order->total_amount,
                    'status' => EventTicketPaymentAttempt::STATUS_INITIATED,
                    'attempted_at' => $now,
                ]);
            }

            return $order;
        });

        if (! empty($data['confirm_payment'])) {
            return $this->confirmPayment($order, [
                'payment_method' => $paymentMethod ?? EventTicketOrder::METHOD_CASH,
                'transaction_id' => $data['transaction_id'] ?? null,
                'gateway_reference' => $data['gateway_reference'] ?? null,
            ], $actor);
        }

        $order->refresh();

        return [
            'message' => 'Ticket order created. Please complete payment before '.($order->expires_at?->format('d M Y, h:i A') ?? 'the deadline').'.',
            'order' => $this->orderPayload($order, true),
            'payment_instructions' => $this->paymentInstructions($order),
        ];
    }

    public function paymentInstructions(EventTicketOrder $order): array
    {
        return [
            'order_number' => $order->order_number,
            'total_amount' => (float) $order->total_amount,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'expires_at' => $order->expires_at?->toIso8601String(),
            'methods' => $order->channel === EventTicketOrder::CHANNEL_COUNTER
                ? [EventTicketOrder::METHOD_CASH, EventTicketOrder::METHOD_BKASH, EventTicketOrder::METHOD_NAGAD, EventTicketOrder::METHOD_CARD, EventTicketOrder::METHOD_BANK_TRANSFER]
                : [EventTicketOrder::METHOD_BKASH, EventTicketOrder::METHOD_NAGAD, EventTicketOrder::METHOD_CARD, EventTicketOrder::METHOD_BANK_TRANSFER],
            'status_url' => '/api/public/events/{tenant}/tickets/{event}/orders/'.$order->order_number.'?token='.$order->public_token,
        ];
    }

    public function findOrder(Event $event, string $id): EventTicketOrder
    {
        $order = EventTicketOrder::where('event_id', $event->id)->find($id);
        if (! $order) {
            $this->fail('order', 'Ticket order not found for this event.');
        }

        return $order;
    }

    public function findOrderByNumber(Tenant $tenant, Event $event, string $orderNumber, ?string $token = null): EventTicketOrder
    {
        $order = EventTicketOrder::where('tenant_id', $tenant->id)
            ->where('event_id', $event->id)
            ->where('order_number', $orderNumber)
            ->first();
        if (! $order) {
            $this->fail('order', 'Order not found.');
        }
        if ($token !== null && $token !== '' && ! hash_equals((string) $order->public_token, (string) $token)) {
            $this->fail('token', 'Invalid order access token.');
        }
        if ($token === null || $token === '') {
            $this->fail('token', 'Order access token is required.');
        }

        return $order;
    }

    public function itemPayload(EventTicketOrderItem $item): array
    {
        return [
            'id' => $item->id,
            'ticket_type_id' => $item->ticket_type_id,
            'ticket_type_name' => $item->ticket_type_name,
            'quantity' => (int) $item->quantity,
            'base_price' => (float) $item->base_price,
            'unit_price' => (float) $item->unit_price,
            'discount_amount' => (float) $item->discount_amount,
            'total_amount' => (float) $item->total_amount,
            'early_bird_applied' => (bool) $item->early_bird_applied,
            'pricing_breakdown' => $item->pricing_breakdown ?? [],
        ];
    }

    public function orderPayload(EventTicketOrder $order, bool $includeTickets = false): array
    {
        $order->loadMissing(['items', 'tickets.ticketType', 'refunds', 'paymentAttempts', 'event']);
        $tickets = $order->tickets;
        $pendingRefunds = $order->refunds->where('status', EventTicketRefund::STATUS_PENDING);

        $payload = [
            'id' => $order->id,
            'event_id' => $order->event_id,
            'event_name' => $order->event?->name_en,
            'order_number' => $order->order_number,
            'buyer_user_id' => $order->buyer_user_id,
            'buyer_type' => $order->buyer_type,
            'buyer_name' => $order->buyer_name,
            'buyer_email' => $order->buyer_email,
            'buyer_phone' => $order->buyer_phone,
            'channel' => $order->channel,
            'subtotal' => (float) $order->subtotal,
            'discount_amount' => (float) $order->discount_amount,
            'total_amount' => (float) $order->total_amount,
            'promo_code_id' => $order->promo_code_id,
            'promo_code' => $order->promo_code,
            'payment_status' => $order->payment_status,
            'payment_method' => $order->payment_method,
            'transaction_id' => $order->transaction_id,
            'gateway_reference' => $order->gateway_reference,
            'paid_at' => $order->paid_at?->toIso8601String(),
            'expires_at' => $order->expires_at?->toIso8601String(),
            'ordered_at' => $order->ordered_at?->toIso8601String(),
            'cancelled_at' => $order->cancelled_at?->toIso8601String(),
            'cancel_reason' => $order->cancel_reason,
            'refunded_amount' => (float) $order->refunded_amount,
            'refundable_amount' => $this->round2(max(0, (float) $order->total_amount - (float) $order->refunded_amount - (float) $pendingRefunds->sum('amount'))),
            'download_count' => (int) $order->download_count,
            'last_downloaded_at' => $order->last_downloaded_at?->toIso8601String(),
            'emailed_at' => $order->emailed_at?->toIso8601String(),
            'sms_sent_at' => $order->sms_sent_at?->toIso8601String(),
            'notes' => $order->notes,
            'ticket_count' => (int) $order->items->sum('quantity'),
            'issued_ticket_count' => $tickets->count(),
            'items' => $order->items->map(fn (EventTicketOrderItem $item) => $this->itemPayload($item))->values()->all(),
            'refunds' => $order->refunds->map(fn (EventTicketRefund $refund) => $this->refundPayload($refund))->values()->all(),
            'payment_attempts' => $order->paymentAttempts->map(fn (EventTicketPaymentAttempt $attempt) => [
                'id' => $attempt->id,
                'method' => $attempt->method,
                'amount' => (float) $attempt->amount,
                'status' => $attempt->status,
                'transaction_id' => $attempt->transaction_id,
                'gateway_reference' => $attempt->gateway_reference,
                'failure_reason' => $attempt->failure_reason,
                'attempted_at' => $attempt->attempted_at?->toIso8601String(),
            ])->values()->all(),
            'created_at' => $order->created_at?->toIso8601String(),
        ];

        if ($includeTickets) {
            $payload['tickets'] = $tickets->map(fn (EventIssuedTicket $ticket) => $this->ticketPayload($ticket))->values()->all();
        }

        return $payload;
    }

    public function listOrders(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventTicketOrder::where('event_id', $event->id)
            ->with(['items', 'tickets', 'refunds', 'paymentAttempts', 'event'])
            ->orderByDesc('ordered_at');

        if (! empty($filters['payment_status'])) {
            $query->where('payment_status', $filters['payment_status']);
        }
        if (! empty($filters['channel'])) {
            $query->where('channel', $filters['channel']);
        }
        if (! empty($filters['payment_method'])) {
            $query->where('payment_method', $filters['payment_method']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('ordered_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('ordered_at', '<=', $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', '%'.$search.'%')
                    ->orWhere('buyer_name', 'like', '%'.$search.'%')
                    ->orWhere('buyer_email', 'like', '%'.$search.'%')
                    ->orWhere('buyer_phone', 'like', '%'.$search.'%')
                    ->orWhere('transaction_id', 'like', '%'.$search.'%');
            });
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventTicketOrder $order) => $this->orderPayload($order));

        return $paginator;
    }

    private function issueTicket(EventTicketOrder $order, EventTicketOrderItem $item, EventTicketType $type, array $data = []): EventIssuedTicket
    {
        return EventIssuedTicket::create([
            'tenant_id' => $order->tenant_id,
            'event_id' => $order->event_id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'ticket_type_id' => $type->id,
            'ticket_number' => $this->generateTicketNumber($order->tenant_id),
            'qr_code' => $this->generateQrCode(),
            'barcode' => 'BC'.strtoupper(bin2hex(random_bytes(8))),
            'holder_name' => $data['holder_name'] ?? $order->buyer_name,
            'holder_email' => $data['holder_email'] ?? $order->buyer_email,
            'holder_phone' => $data['holder_phone'] ?? $order->buyer_phone,
            'seat_number' => $data['seat_number'] ?? null,
            'status' => EventIssuedTicket::STATUS_ACTIVE,
            'issued_at' => now(),
        ]);
    }

    public function confirmPayment(EventTicketOrder $order, array $data, ?User $actor = null): array
    {
        $method = $data['payment_method'] ?? $order->payment_method;
        if (! $method) {
            $method = $order->channel === EventTicketOrder::CHANNEL_COUNTER
                ? EventTicketOrder::METHOD_CASH
                : null;
        }
        if (! $method || ! in_array($method, EventTicketOrder::PAYMENT_METHODS, true)) {
            $this->fail('payment_method', 'A valid payment method is required.');
        }

        $paidOrder = DB::transaction(function () use ($order, $data, $method, $actor) {
            $locked = EventTicketOrder::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked) {
                $this->fail('order', 'Ticket order not found.');
            }
            if ($locked->payment_status !== EventTicketOrder::STATUS_PENDING) {
                $this->fail('order', 'Only pending orders can be marked as paid. Current status: '.$locked->payment_status.'.');
            }

            $items = EventTicketOrderItem::where('order_id', $locked->id)->get();
            $now = now();

            foreach ($items as $item) {
                $type = EventTicketType::whereKey($item->ticket_type_id)->lockForUpdate()->first();
                if (! $type) {
                    $this->fail('ticket_type', 'Ticket type not found for order item.');
                }
                $reserved = max(0, (int) $type->reserved_quantity - (int) $item->quantity);
                $type->update([
                    'reserved_quantity' => $reserved,
                    'sold_quantity' => (int) $type->sold_quantity + (int) $item->quantity,
                ]);
                $this->syncTypeStatus($type->fresh(), $now);
            }

            $locked->update([
                'payment_status' => EventTicketOrder::STATUS_PAID,
                'payment_method' => $method,
                'transaction_id' => $data['transaction_id'] ?? $locked->transaction_id,
                'gateway_reference' => $data['gateway_reference'] ?? $locked->gateway_reference,
                'paid_at' => $now,
                'expires_at' => null,
            ]);

            if ($locked->promo_code_id) {
                EventPromoCode::whereKey($locked->promo_code_id)->increment('used_count');
            }

            EventTicketPaymentAttempt::create([
                'tenant_id' => $locked->tenant_id,
                'order_id' => $locked->id,
                'method' => $method,
                'amount' => $locked->total_amount,
                'status' => EventTicketPaymentAttempt::STATUS_SUCCESS,
                'transaction_id' => $data['transaction_id'] ?? null,
                'gateway_reference' => $data['gateway_reference'] ?? null,
                'attempted_at' => $now,
            ]);

            if (! $locked->tickets()->exists()) {
                $holderOverrides = $data['holder'] ?? [];
                foreach ($items as $item) {
                    $type = EventTicketType::find($item->ticket_type_id);
                    for ($i = 0; $i < (int) $item->quantity; $i++) {
                        $override = is_array($holderOverrides[$item->id] ?? null)
                            ? $holderOverrides[$item->id][$i] ?? []
                            : [];
                        $this->issueTicket($locked, $item, $type, is_array($override) ? $override : []);
                    }
                }
            }

            return $locked->fresh();
        });

        $this->notifyOrderPurchased($paidOrder);

        return [
            'message' => 'Payment confirmed and tickets issued.',
            'order' => $this->orderPayload($paidOrder->fresh(), true),
            'tickets' => $paidOrder->tickets()->with('ticketType')->get()
                ->map(fn (EventIssuedTicket $t) => $this->ticketPayload($t, true))->values()->all(),
        ];
    }

    private function queueForOrder(EventTicketOrder $order, string $eventKey, string $channel, array $extra = []): bool
    {
        if ($channel === 'email' && (! $order->buyer_email || ! filter_var($order->buyer_email, FILTER_VALIDATE_EMAIL))) {
            return false;
        }
        if ($channel === 'sms' && ! $order->buyer_phone) {
            return false;
        }
        if ($channel === 'push' && ! $order->buyer_user_id) {
            return false;
        }

        try {
            $notification = $this->dispatcher->queue(
                $order->tenant_id,
                $eventKey,
                $channel,
                $this->orderNotificationVariables($order, $extra),
                $order->buyer_user_id,
                $order->buyer_user_id ? 'user' : 'event_ticket_buyer',
                $order->buyer_phone,
                $order->buyer_email
            );

            return $notification !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function orderNotificationVariables(EventTicketOrder $order, array $extra = []): array
    {
        $order->loadMissing(['event', 'items', 'tickets']);
        $event = $order->event;
        $venue = trim((string) (($event?->venue_name ?? '').' '.($event?->venue_room ?? '').' '.($event?->venue_address ?? '')));

        return array_merge([
            'buyer_name' => $order->buyer_name,
            'event_name' => $event?->name_en ?? '',
            'event_code' => $event?->code ?? '',
            'order_number' => $order->order_number,
            'total_amount' => (string) number_format((float) $order->total_amount, 2),
            'ticket_count' => (string) $order->items->sum('quantity'),
            'payment_status' => $order->payment_status,
            'payment_method' => (string) ($order->payment_method ?? ''),
            'transaction_id' => (string) ($order->transaction_id ?? ''),
            'event_date' => $event?->start_at?->format('d M Y, h:i A') ?? '',
            'venue' => $venue,
            'subject' => ($event?->name_en ?? 'Event').' Tickets - '.$order->order_number,
            'message' => '',
        ], $extra);
    }

    private function notifyOrderPurchased(EventTicketOrder $order): void
    {
        $flags = [];
        $extra = ['message' => 'Your payment is confirmed. Tickets for '.($order->event?->name_en ?? 'the event').' have been issued. Order: '.$order->order_number.'.'];
        if ($this->queueForOrder($order, 'event.ticket.purchased', 'email', $extra)) {
            $flags['emailed_at'] = now();
        }
        if ($this->queueForOrder($order, 'event.ticket.purchased', 'sms', $extra)) {
            $flags['sms_sent_at'] = now();
        }
        $this->queueForOrder($order, 'event.ticket.purchased', 'push', $extra);

        if ($flags) {
            $order->update($flags);
        }
    }

    public function releaseReservation(EventTicketOrder $order): void
    {
        $items = EventTicketOrderItem::where('order_id', $order->id)->get();
        foreach ($items as $item) {
            $type = EventTicketType::find($item->ticket_type_id);
            if ($type) {
                $type->update([
                    'reserved_quantity' => max(0, (int) $type->reserved_quantity - (int) $item->quantity),
                ]);
                $this->syncTypeStatus($type->fresh());
            }
        }
    }

    public function markPaymentFailed(EventTicketOrder $order, array $data, ?User $actor = null): array
    {
        $failed = DB::transaction(function () use ($order, $data) {
            $locked = EventTicketOrder::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked) {
                $this->fail('order', 'Ticket order not found.');
            }
            if ($locked->payment_status !== EventTicketOrder::STATUS_PENDING) {
                $this->fail('order', 'Only pending orders can be marked as failed.');
            }

            $this->releaseReservation($locked);
            $locked->update([
                'payment_status' => EventTicketOrder::STATUS_FAILED,
                'expires_at' => null,
            ]);

            EventTicketPaymentAttempt::create([
                'tenant_id' => $locked->tenant_id,
                'order_id' => $locked->id,
                'method' => $data['payment_method'] ?? $locked->payment_method,
                'amount' => $locked->total_amount,
                'status' => EventTicketPaymentAttempt::STATUS_FAILED,
                'transaction_id' => $data['transaction_id'] ?? null,
                'gateway_reference' => $data['gateway_reference'] ?? null,
                'failure_reason' => $data['failure_reason'] ?? 'Payment failed.',
                'attempted_at' => now(),
            ]);

            return $locked->fresh();
        });

        return [
            'message' => 'Payment marked as failed. Tickets have been released.',
            'order' => $this->orderPayload($failed, true),
        ];
    }

    public function retryPayment(EventTicketOrder $order, array $data = []): array
    {
        $now = now();
        $updated = DB::transaction(function () use ($order, $data, $now) {
            $locked = EventTicketOrder::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked) {
                $this->fail('order', 'Ticket order not found.');
            }
            if (! in_array($locked->payment_status, [EventTicketOrder::STATUS_FAILED, EventTicketOrder::STATUS_EXPIRED], true)) {
                $this->fail('order', 'Only failed or expired orders can be retried.');
            }

            $items = EventTicketOrderItem::where('order_id', $locked->id)->get();
            $types = EventTicketType::whereIn('id', $items->pluck('ticket_type_id'))->lockForUpdate()->get()->keyBy('id');

            foreach ($items as $item) {
                $type = $types->get($item->ticket_type_id);
                if (! $type) {
                    $this->fail('ticket_type', 'Ticket type not found for order item.');
                }
                $available = (int) $type->total_quantity - (int) $type->sold_quantity - (int) $type->reserved_quantity;
                if ((int) $item->quantity > $available) {
                    $this->fail('items', 'Only '.max(0, $available).' ticket(s) available for '.$type->name.'.');
                }
            }

            foreach ($items as $item) {
                $type = $types->get($item->ticket_type_id);
                $type->update(['reserved_quantity' => (int) $type->reserved_quantity + (int) $item->quantity]);
                $this->syncTypeStatus($type->fresh(), $now);
            }

            $locked->update([
                'payment_status' => EventTicketOrder::STATUS_PENDING,
                'payment_method' => $data['payment_method'] ?? $locked->payment_method,
                'expires_at' => $locked->channel === EventTicketOrder::CHANNEL_ONLINE
                    ? $now->copy()->addMinutes(self::RESERVATION_MINUTES)
                    : null,
            ]);

            EventTicketPaymentAttempt::create([
                'tenant_id' => $locked->tenant_id,
                'order_id' => $locked->id,
                'method' => $data['payment_method'] ?? $locked->payment_method,
                'amount' => $locked->total_amount,
                'status' => EventTicketPaymentAttempt::STATUS_INITIATED,
                'attempted_at' => $now,
            ]);

            return $locked->fresh();
        });

        return [
            'message' => 'Payment retry initiated. Please complete payment before the reservation expires.',
            'order' => $this->orderPayload($updated, true),
            'payment_instructions' => $this->paymentInstructions($updated),
        ];
    }

    public function expirePendingOrders(?string $tenantId = null): array
    {
        $query = EventTicketOrder::where('channel', EventTicketOrder::CHANNEL_ONLINE)
            ->where('payment_status', EventTicketOrder::STATUS_PENDING)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now());
        if ($tenantId) {
            $query->where('tenant_id', $tenantId);
        }

        $expired = 0;
        foreach ($query->pluck('id') as $orderId) {
            DB::transaction(function () use ($orderId, &$expired) {
                $locked = EventTicketOrder::whereKey($orderId)->lockForUpdate()->first();
                if (! $locked || $locked->payment_status !== EventTicketOrder::STATUS_PENDING) {
                    return;
                }
                $this->releaseReservation($locked);
                $locked->update([
                    'payment_status' => EventTicketOrder::STATUS_EXPIRED,
                    'cancel_reason' => 'Payment timeout / reservation expired.',
                ]);
                $expired++;
            });
        }

        return ['expired_count' => $expired];
    }

    public function cancelOrder(EventTicketOrder $order, ?User $actor = null, ?string $reason = null): array
    {
        $result = DB::transaction(function () use ($order, $actor, $reason) {
            $locked = EventTicketOrder::whereKey($order->id)->lockForUpdate()->first();
            if (! $locked) {
                $this->fail('order', 'Ticket order not found.');
            }
            if ($locked->payment_status === EventTicketOrder::STATUS_PENDING) {
                $this->releaseReservation($locked);
                $locked->update([
                    'payment_status' => EventTicketOrder::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancel_reason' => $reason ?? 'Order cancelled.',
                    'cancelled_by' => $actor?->id,
                    'expires_at' => null,
                ]);

                return ['message' => 'Order cancelled and reserved tickets released.', 'order' => $locked->fresh(), 'refund' => null];
            }

            if (in_array($locked->payment_status, [EventTicketOrder::STATUS_FAILED, EventTicketOrder::STATUS_EXPIRED], true)) {
                $locked->update([
                    'payment_status' => EventTicketOrder::STATUS_CANCELLED,
                    'cancelled_at' => now(),
                    'cancel_reason' => $reason ?? 'Order cancelled.',
                    'cancelled_by' => $actor?->id,
                ]);

                return ['message' => 'Order cancelled.', 'order' => $locked->fresh(), 'refund' => null];
            }

            if ($locked->payment_status === EventTicketOrder::STATUS_CANCELLED) {
                $this->fail('order', 'Order is already cancelled.');
            }
            if ($locked->payment_status === EventTicketOrder::STATUS_REFUNDED) {
                $this->fail('order', 'Order is already fully refunded.');
            }
            if (! in_array($locked->payment_status, [EventTicketOrder::STATUS_PAID, EventTicketOrder::STATUS_PARTIALLY_REFUNDED], true)) {
                $this->fail('order', 'This order cannot be cancelled.');
            }

            $tickets = EventIssuedTicket::where('order_id', $locked->id)->get();
            if ($tickets->contains(fn (EventIssuedTicket $t) => $t->status === EventIssuedTicket::STATUS_USED)) {
                $this->fail('order', 'Tickets already used for entry cannot be cancelled.');
            }

            $items = EventTicketOrderItem::where('order_id', $locked->id)->with('ticketType')->get();
            foreach ($items as $item) {
                if (! $item->ticketType || ! $item->ticketType->is_refundable) {
                    $this->fail('order', 'This order contains non-refundable tickets and cannot be cancelled.');
                }
            }

            $pendingRefunds = (float) EventTicketRefund::where('order_id', $locked->id)
                ->where('status', EventTicketRefund::STATUS_PENDING)->sum('amount');
            $remaining = $this->round2((float) $locked->total_amount - (float) $locked->refunded_amount - $pendingRefunds);
            if ($remaining <= 0) {
                $this->fail('order', 'A refund for this order is already pending or processed.');
            }

            EventIssuedTicket::where('order_id', $locked->id)
                ->where('status', EventIssuedTicket::STATUS_ACTIVE)
                ->update(['status' => EventIssuedTicket::STATUS_REVOKED, 'updated_at' => now()]);

            $refund = EventTicketRefund::create([
                'tenant_id' => $locked->tenant_id,
                'event_id' => $locked->event_id,
                'order_id' => $locked->id,
                'refund_number' => $this->generateRefundNumber($locked->tenant_id),
                'amount' => $remaining,
                'reason' => $reason ?? 'Order cancelled.',
                'status' => EventTicketRefund::STATUS_PENDING,
                'payment_method' => $locked->payment_method,
                'requested_by' => $actor?->id,
                'notes' => 'Auto-created pending refund for cancelled paid order.',
            ]);

            $locked->update([
                'cancelled_at' => now(),
                'cancel_reason' => $reason ?? 'Order cancelled.',
                'cancelled_by' => $actor?->id,
            ]);

            return ['message' => 'Order cancelled. Tickets revoked and a pending refund has been created.', 'order' => $locked->fresh(), 'refund' => $refund];
        });

        return [
            'message' => $result['message'],
            'order' => $this->orderPayload($result['order']->fresh(), true),
            'refund' => $result['refund'] ? $this->refundPayload($result['refund']->fresh()) : null,
        ];
    }

    public function sendOrderEmail(EventTicketOrder $order): array
    {
        $order->loadMissing(['event', 'items', 'tickets.ticketType']);
        $email = $order->buyer_email;
        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->fail('email', 'Buyer email is not available for this order.');
        }

        $event = $order->event;
        $lines = [
            'Dear '.$order->buyer_name.',',
            '',
            'Your ticket order '.$order->order_number.' for '.($event?->name_en ?? 'the event').' is '.$order->payment_status.'.',
            'Total Amount: '.number_format((float) $order->total_amount, 2),
            'Event Date: '.($event?->start_at?->format('d M Y, h:i A') ?? 'N/A'),
            '',
            'Tickets:',
        ];
        foreach ($order->tickets as $ticket) {
            $lines[] = '- '.$ticket->ticket_number.' | '.($ticket->ticketType?->name ?? 'Ticket').' | Holder: '.$ticket->holder_name.' | QR: '.$ticket->qr_code;
        }
        $lines[] = '';
        $lines[] = 'Thank you.';

        try {
            Mail::raw(implode("\n", $lines), function ($message) use ($email, $event, $order) {
                $message->to($email)->subject('Tickets - '.($event?->name_en ?? 'Event').' - '.$order->order_number);
            });
        } catch (\Throwable $e) {
            $this->fail('email', 'Unable to send email: '.$e->getMessage());
        }

        $order->update(['emailed_at' => now()]);

        return ['message' => 'Ticket email sent to '.$email.'.'];
    }

    public function sendOrderSms(EventTicketOrder $order): array
    {
        $sent = $this->queueForOrder($order, 'event.ticket.purchased', 'sms', [
            'message' => 'Your tickets for '.($order->event?->name_en ?? 'the event').' are ready. Order: '.$order->order_number.'.',
        ]);
        if ($sent) {
            $order->update(['sms_sent_at' => now()]);
        }

        return ['message' => $sent ? 'Ticket SMS queued.' : 'SMS could not be queued (missing phone or channel disabled).', 'queued' => $sent];
    }

    public function orderDownloadPayload(EventTicketOrder $order): array
    {
        $order->loadMissing(['event', 'items', 'tickets.ticketType']);
        $order->increment('download_count');
        $order->update(['last_downloaded_at' => now()]);

        return [
            'order' => $this->orderPayload($order->fresh(), true),
            'print_html' => $this->printOrderHtml($order->fresh()),
        ];
    }

    public function printOrderHtml(EventTicketOrder $order): string
    {
        $order->loadMissing(['event', 'items', 'tickets.ticketType']);
        $event = $order->event;
        $cards = '';
        foreach ($order->tickets as $ticket) {
            $type = $ticket->ticketType;
            $benefits = $type?->benefits ? implode(', ', (array) $type->benefits) : '';
            $cards .= '<div class="ticket">'
                .'<h2>'.e($event?->name_en ?? 'Event Ticket').'</h2>'
                .'<p><strong>'.e($type?->name ?? 'Ticket').'</strong></p>'
                .'<p>Ticket #: '.e($ticket->ticket_number).'</p>'
                .'<p>Holder: '.e($ticket->holder_name).'</p>'
                .($ticket->seat_number ? '<p>Seat: '.e($ticket->seat_number).'</p>' : '')
                .'<p>Date: '.e($event?->start_at?->format('d M Y, h:i A') ?? '').'</p>'
                .'<p>Venue: '.e(trim((string) (($event?->venue_name ?? '').' '.($event?->venue_address ?? '')))).'</p>'
                .($benefits !== '' ? '<p>Benefits: '.e($benefits).'</p>' : '')
                .'<p>QR: <code>'.e($ticket->qr_code).'</code></p>'
                .'<p>Barcode: '.e($ticket->barcode).'</p>'
                .'<p>Status: '.e($ticket->status).'</p>'
                .'</div>';
        }
        if ($cards === '') {
            $cards = '<div class="ticket"><h2>'.e($event?->name_en ?? 'Ticket Order').'</h2>'
                .'<p>Order '.e($order->order_number).' - '.e($order->buyer_name).'</p>'
                .'<p>Status: '.e($order->payment_status).'</p>'
                .'<p>Total: '.e(number_format((float) $order->total_amount, 2)).'</p></div>';
        }

        return '<!doctype html><html><head><meta charset="utf-8"><title>'.e($order->order_number).'</title>'
            .'<style>body{font-family:Arial,sans-serif;padding:20px;background:#f8fafc}.ticket{border:1px solid #cbd5e1;border-radius:8px;padding:16px;margin:12px 0;background:#fff;page-break-inside:avoid}</style>'
            .'</head><body><h1>'.e($event?->name_en ?? 'Event').' - Ticket Order '.e($order->order_number).'</h1>'
            .'<p>Buyer: '.e($order->buyer_name).' | Total: '.e(number_format((float) $order->total_amount, 2)).'</p>'
            .$cards.'</body></html>';
    }

    // ===== Issued Tickets =====

    public function ticketPayload(EventIssuedTicket $ticket, bool $includeEvent = false): array
    {
        $ticket->loadMissing(['ticketType', 'order', 'event']);
        $payload = [
            'id' => $ticket->id,
            'event_id' => $ticket->event_id,
            'order_id' => $ticket->order_id,
            'order_number' => $ticket->order?->order_number,
            'ticket_type_id' => $ticket->ticket_type_id,
            'ticket_type_name' => $ticket->ticketType?->name,
            'ticket_number' => $ticket->ticket_number,
            'qr_code' => $ticket->qr_code,
            'barcode' => $ticket->barcode,
            'holder_name' => $ticket->holder_name,
            'holder_email' => $ticket->holder_email,
            'holder_phone' => $ticket->holder_phone,
            'seat_number' => $ticket->seat_number,
            'status' => $ticket->status,
            'scan_count' => (int) $ticket->scan_count,
            'last_scanned_at' => $ticket->last_scanned_at?->toIso8601String(),
            'transfer_count' => (int) $ticket->transfer_count,
            'transferred_at' => $ticket->transferred_at?->toIso8601String(),
            'reissue_count' => (int) $ticket->reissue_count,
            'last_reissued_at' => $ticket->last_reissued_at?->toIso8601String(),
            'issued_at' => $ticket->issued_at?->toIso8601String(),
            'benefits' => $ticket->ticketType?->benefits ?? [],
            'is_fast_lane' => (bool) ($ticket->ticketType?->is_fast_lane ?? false),
            'is_transferable' => (bool) ($ticket->ticketType?->is_transferable ?? false),
            'is_refundable' => (bool) ($ticket->ticketType?->is_refundable ?? false),
        ];

        if ($includeEvent && $ticket->event) {
            $event = $ticket->event;
            $payload['event'] = [
                'id' => $event->id,
                'name_en' => $event->name_en,
                'code' => $event->code,
                'start_at' => $event->start_at?->toIso8601String(),
                'end_at' => $event->end_at?->toIso8601String(),
                'venue_name' => $event->venue_name,
                'venue_address' => $event->venue_address,
                'cover_image' => $event->cover_image,
            ];
        }

        return $payload;
    }

    public function listIssuedTickets(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventIssuedTicket::where('event_id', $event->id)
            ->with(['ticketType', 'order', 'event'])
            ->orderByDesc('issued_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['ticket_type_id'])) {
            $query->where('ticket_type_id', $filters['ticket_type_id']);
        }
        if (! empty($filters['order_id'])) {
            $query->where('order_id', $filters['order_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('ticket_number', 'like', '%'.$search.'%')
                    ->orWhere('holder_name', 'like', '%'.$search.'%')
                    ->orWhere('holder_email', 'like', '%'.$search.'%')
                    ->orWhere('holder_phone', 'like', '%'.$search.'%')
                    ->orWhere('barcode', $search);
            });
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventIssuedTicket $t) => $this->ticketPayload($t));

        return $paginator;
    }

    public function findIssuedTicket(Event $event, string $id): EventIssuedTicket
    {
        $ticket = EventIssuedTicket::where('event_id', $event->id)->find($id);
        if (! $ticket) {
            $this->fail('ticket', 'Issued ticket not found for this event.');
        }

        return $ticket;
    }

    public function downloadTicket(EventIssuedTicket $ticket): array
    {
        $ticket->loadMissing(['order', 'ticketType', 'event']);
        if ($ticket->order) {
            $ticket->order->increment('download_count');
            $ticket->order->update(['last_downloaded_at' => now()]);
        }

        return [
            'ticket' => $this->ticketPayload($ticket, true),
            'print_html' => $this->printTicketHtml($ticket),
        ];
    }

    public function printTicketHtml(EventIssuedTicket $ticket): string
    {
        $ticket->loadMissing(['event', 'ticketType', 'order']);
        $event = $ticket->event;
        $type = $ticket->ticketType;
        $benefits = $type?->benefits ? implode(', ', (array) $type->benefits) : '';

        return '<!doctype html><html><head><meta charset="utf-8"><title>'.e($ticket->ticket_number).'</title>'
            .'<style>body{font-family:Arial,sans-serif;padding:24px;background:#f8fafc}.ticket{max-width:560px;border:1px solid #cbd5e1;border-radius:10px;padding:20px;background:#fff}</style>'
            .'</head><body><div class="ticket">'
            .'<h1>'.e($event?->name_en ?? 'Event Ticket').'</h1>'
            .'<p><strong>'.e($type?->name ?? 'Ticket').'</strong></p>'
            .'<p>Ticket #: '.e($ticket->ticket_number).'</p>'
            .'<p>Holder: '.e($ticket->holder_name).'</p>'
            .($ticket->seat_number ? '<p>Seat: '.e($ticket->seat_number).'</p>' : '')
            .'<p>Date: '.e($event?->start_at?->format('d M Y, h:i A') ?? '').'</p>'
            .'<p>Venue: '.e(trim((string) (($event?->venue_name ?? '').' '.($event?->venue_address ?? '')))).'</p>'
            .($benefits !== '' ? '<p>Benefits: '.e($benefits).'</p>' : '')
            .'<p>QR: <code>'.e($ticket->qr_code).'</code></p>'
            .'<p>Barcode: '.e($ticket->barcode).'</p>'
            .'<p>Status: '.e($ticket->status).'</p>'
            .'</div></body></html>';
    }

    public function bulkDownload(Event $event, array $data): array
    {
        $query = EventIssuedTicket::where('event_id', $event->id)->with(['ticketType', 'event', 'order']);
        if (! empty($data['ticket_ids']) && is_array($data['ticket_ids'])) {
            $query->whereIn('id', $data['ticket_ids']);
        } elseif (! empty($data['order_id'])) {
            $query->where('order_id', $data['order_id']);
        } else {
            $this->fail('ticket_ids', 'Select tickets or an order to download.');
        }

        $tickets = $query->get();
        if (! $tickets->count()) {
            $this->fail('ticket_ids', 'No tickets found for download.');
        }

        foreach ($tickets->pluck('order_id')->filter()->unique() as $orderId) {
            $order = EventTicketOrder::find($orderId);
            if ($order) {
                $order->increment('download_count');
                $order->update(['last_downloaded_at' => now()]);
            }
        }

        return [
            'count' => $tickets->count(),
            'tickets' => $tickets->map(fn (EventIssuedTicket $t) => $this->ticketPayload($t, true))->values()->all(),
            'print_html' => '<!doctype html><html><body style="font-family:Arial">'.implode('<hr>', $tickets->map(
                fn (EventIssuedTicket $t) => '<div style="padding:12px"><h2>'.e($t->ticket_number).' - '.e($t->holder_name).'</h2><p>'.e($t->ticketType?->name).' | QR: '.e($t->qr_code).' | Barcode: '.e($t->barcode).'</p></div>'
            )->all()).'</body></html>',
        ];
    }

    public function reissueTicket(EventIssuedTicket $ticket, ?User $actor = null): array
    {
        if ($ticket->status !== EventIssuedTicket::STATUS_ACTIVE) {
            $this->fail('ticket', 'Only active tickets can be reissued.');
        }

        $ticket->update([
            'qr_code' => $this->generateQrCode(),
            'barcode' => 'BC'.strtoupper(bin2hex(random_bytes(8))),
            'reissue_count' => (int) $ticket->reissue_count + 1,
            'last_reissued_at' => now(),
        ]);

        return [
            'message' => 'Ticket reissued with new QR and barcode.',
            'ticket' => $this->ticketPayload($ticket->fresh(), true),
        ];
    }

    public function transferTicket(EventIssuedTicket $ticket, array $data, ?User $actor = null): array
    {
        $ticket->loadMissing('ticketType');
        if (! $ticket->ticketType || ! $ticket->ticketType->is_transferable) {
            $this->fail('ticket', 'This ticket type is not transferable.');
        }
        if ($ticket->status !== EventIssuedTicket::STATUS_ACTIVE) {
            $this->fail('ticket', 'Only active tickets can be transferred.');
        }

        $transfer = DB::transaction(function () use ($ticket, $data, $actor) {
            $record = EventTicketTransfer::create([
                'tenant_id' => $ticket->tenant_id,
                'event_id' => $ticket->event_id,
                'ticket_id' => $ticket->id,
                'from_name' => $ticket->holder_name,
                'from_email' => $ticket->holder_email,
                'from_phone' => $ticket->holder_phone,
                'to_name' => $data['to_name'],
                'to_email' => $data['to_email'] ?? null,
                'to_phone' => $data['to_phone'] ?? null,
                'transferred_by' => $actor?->id,
                'transferred_at' => now(),
            ]);

            $ticket->update([
                'holder_name' => $data['to_name'],
                'holder_email' => $data['to_email'] ?? null,
                'holder_phone' => $data['to_phone'] ?? null,
                'transfer_count' => (int) $ticket->transfer_count + 1,
                'transferred_at' => now(),
            ]);

            return $record;
        });

        return [
            'message' => 'Ticket transferred successfully.',
            'ticket' => $this->ticketPayload($ticket->fresh(), true),
            'transfer' => [
                'id' => $transfer->id,
                'from_name' => $transfer->from_name,
                'to_name' => $transfer->to_name,
                'transferred_at' => $transfer->transferred_at?->toIso8601String(),
            ],
        ];
    }

    // ===== Refunds =====

    public function refundPayload(EventTicketRefund $refund): array
    {
        $refund->loadMissing(['order', 'requester', 'processor']);

        return [
            'id' => $refund->id,
            'event_id' => $refund->event_id,
            'order_id' => $refund->order_id,
            'order_number' => $refund->order?->order_number,
            'refund_number' => $refund->refund_number,
            'amount' => (float) $refund->amount,
            'reason' => $refund->reason,
            'status' => $refund->status,
            'payment_method' => $refund->payment_method,
            'transaction_id' => $refund->transaction_id,
            'requested_by' => $refund->requested_by,
            'processed_by' => $refund->processed_by,
            'processed_at' => $refund->processed_at?->toIso8601String(),
            'notes' => $refund->notes,
            'created_at' => $refund->created_at?->toIso8601String(),
        ];
    }

    public function listRefunds(Event $event, array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        $query = EventTicketRefund::where('event_id', $event->id)
            ->with(['order', 'requester', 'processor'])
            ->orderByDesc('created_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['order_id'])) {
            $query->where('order_id', $filters['order_id']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('refund_number', 'like', '%'.$search.'%')
                    ->orWhere('reason', 'like', '%'.$search.'%')
                    ->orWhereHas('order', fn ($oq) => $oq->where('order_number', 'like', '%'.$search.'%'));
            });
        }

        $paginator = $query->paginate($perPage);
        $paginator->getCollection()->transform(fn (EventTicketRefund $r) => $this->refundPayload($r));

        return $paginator;
    }

    public function generateRefundNumber(string $tenantId): string
    {
        $prefix = 'RFD-'.now()->format('Ymd').'-';
        $numbers = EventTicketRefund::where('tenant_id', $tenantId)
            ->where('refund_number', 'like', $prefix.'%')->pluck('refund_number');
        $max = 0;
        foreach ($numbers as $number) {
            $seq = (int) substr((string) $number, strlen($prefix));
            if ($seq > $max) {
                $max = $seq;
            }
        }
        $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        while (EventTicketRefund::where('tenant_id', $tenantId)->where('refund_number', $candidate)->exists()) {
            $max++;
            $candidate = $prefix.str_pad((string) ($max + 1), 4, '0', STR_PAD_LEFT);
        }

        return $candidate;
    }

    public function findRefund(Event $event, string $id): EventTicketRefund
    {
        $refund = EventTicketRefund::where('event_id', $event->id)->find($id);
        if (! $refund) {
            $this->fail('refund', 'Refund not found for this event.');
        }

        return $refund;
    }

    public function requestRefund(EventTicketOrder $order, array $data, ?User $actor = null, bool $public = false): array
    {
        $order->loadMissing(['items.ticketType', 'tickets', 'refunds']);

        if (! in_array($order->payment_status, [EventTicketOrder::STATUS_PAID, EventTicketOrder::STATUS_PARTIALLY_REFUNDED], true)) {
            $this->fail('order', 'Only paid orders are eligible for refund.');
        }
        if ($order->cancelled_at) {
            $this->fail('order', 'This order has already been cancelled.');
        }
        if ($order->tickets->contains(fn (EventIssuedTicket $t) => $t->status === EventIssuedTicket::STATUS_USED)) {
            $this->fail('order', 'Tickets already used for entry are not refundable.');
        }
        foreach ($order->items as $item) {
            if (! $item->ticketType || ! $item->ticketType->is_refundable) {
                $this->fail('order', 'This order contains non-refundable tickets.');
            }
        }
        if ($order->refunds->contains(fn (EventTicketRefund $r) => in_array($r->status, [EventTicketRefund::STATUS_PENDING, EventTicketRefund::STATUS_APPROVED], true))) {
            $this->fail('order', 'A refund request is already pending for this order.');
        }

        $pendingAmount = (float) $order->refunds->whereIn('status', [EventTicketRefund::STATUS_PENDING, EventTicketRefund::STATUS_APPROVED])->sum('amount');
        $remaining = $this->round2((float) $order->total_amount - (float) $order->refunded_amount - $pendingAmount);
        $amount = isset($data['amount']) ? $this->round2((float) $data['amount']) : $remaining;

        if ($amount <= 0) {
            $this->fail('amount', 'Refund amount must be greater than zero.');
        }
        if ($amount > $remaining) {
            $this->fail('amount', 'Refund amount cannot exceed the refundable balance ('.$remaining.').');
        }

        $refund = EventTicketRefund::create([
            'tenant_id' => $order->tenant_id,
            'event_id' => $order->event_id,
            'order_id' => $order->id,
            'refund_number' => $this->generateRefundNumber($order->tenant_id),
            'amount' => $amount,
            'reason' => $data['reason'] ?? 'Refund requested by customer.',
            'status' => EventTicketRefund::STATUS_PENDING,
            'payment_method' => $order->payment_method,
            'requested_by' => $actor?->id,
            'notes' => $data['notes'] ?? null,
        ]);

        return [
            'message' => 'Refund request submitted and is pending review.',
            'refund' => $this->refundPayload($refund->fresh()),
            'order' => $this->orderPayload($order->fresh(), true),
        ];
    }

    public function processRefund(EventTicketRefund $refund, array $data, User $actor): array
    {
        $processed = DB::transaction(function () use ($refund, $data, $actor) {
            $locked = EventTicketRefund::whereKey($refund->id)->lockForUpdate()->first();
            if (! $locked) {
                $this->fail('refund', 'Refund not found.');
            }
            if (! in_array($locked->status, [EventTicketRefund::STATUS_PENDING, EventTicketRefund::STATUS_APPROVED], true)) {
                $this->fail('refund', 'Only pending or approved refunds can be processed.');
            }

            $order = EventTicketOrder::whereKey($locked->order_id)->lockForUpdate()->first();
            if (! $order) {
                $this->fail('order', 'Order not found for this refund.');
            }

            $now = now();
            $locked->update([
                'status' => EventTicketRefund::STATUS_PROCESSED,
                'processed_by' => $actor->id,
                'processed_at' => $now,
                'transaction_id' => $data['transaction_id'] ?? $locked->transaction_id,
                'payment_method' => $data['payment_method'] ?? $locked->payment_method,
                'notes' => $data['notes'] ?? $locked->notes,
            ]);

            $newRefunded = $this->round2((float) $order->refunded_amount + (float) $locked->amount);
            $isFull = $newRefunded >= ((float) $order->total_amount - 0.01);

            $order->update([
                'refunded_amount' => $newRefunded,
                'payment_status' => $isFull ? EventTicketOrder::STATUS_REFUNDED : EventTicketOrder::STATUS_PARTIALLY_REFUNDED,
            ]);

            if ($isFull) {
                $items = EventTicketOrderItem::where('order_id', $order->id)->get();
                foreach ($items as $item) {
                    $type = EventTicketType::whereKey($item->ticket_type_id)->lockForUpdate()->first();
                    if ($type) {
                        $type->update([
                            'sold_quantity' => max(0, (int) $type->sold_quantity - (int) $item->quantity),
                        ]);
                        $this->syncTypeStatus($type->fresh(), $now);
                    }
                }
                EventIssuedTicket::where('order_id', $order->id)
                    ->whereIn('status', [EventIssuedTicket::STATUS_ACTIVE, EventIssuedTicket::STATUS_USED])
                    ->update(['status' => EventIssuedTicket::STATUS_REVOKED, 'updated_at' => $now]);
            }

            return ['refund' => $locked->fresh(), 'order' => $order->fresh()];
        });

        return [
            'message' => 'Refund processed successfully.',
            'refund' => $this->refundPayload($processed['refund']),
            'order' => $this->orderPayload($processed['order'], true),
        ];
    }

    public function rejectRefund(EventTicketRefund $refund, array $data, User $actor): array
    {
        if (! in_array($refund->status, [EventTicketRefund::STATUS_PENDING, EventTicketRefund::STATUS_APPROVED], true)) {
            $this->fail('refund', 'Only pending or approved refunds can be rejected.');
        }

        $refund->update([
            'status' => EventTicketRefund::STATUS_REJECTED,
            'processed_by' => $actor->id,
            'processed_at' => now(),
            'notes' => $data['notes'] ?? $refund->notes,
        ]);

        return [
            'message' => 'Refund request rejected.',
            'refund' => $this->refundPayload($refund->fresh()),
        ];
    }

    // ===== Gate Scanning =====

    private function recordScan(
        Event $event,
        ?EventEntryGate $gate,
        ?EventIssuedTicket $ticket,
        string $code,
        string $result,
        string $message,
        ?User $scanner,
        array $data,
        Carbon $scannedAt,
        bool $isOfflineSync,
        ?Carbon $offlineCapturedAt,
        ?string $entryDay = null
    ): EventTicketScan {
        return EventTicketScan::create([
            'tenant_id' => $event->tenant_id,
            'event_id' => $event->id,
            'ticket_id' => $ticket?->id,
            'gate_id' => $gate?->id,
            'gate_name' => $gate?->name,
            'scanned_code' => Str::limit($code, 250, ''),
            'result' => $result,
            'entry_day' => $result === EventTicketScan::RESULT_VALID ? $entryDay : null,
            'scanned_by' => $scanner?->id,
            'device_info' => isset($data['device_info']) ? Str::limit((string) $data['device_info'], 250, '') : null,
            'is_offline_sync' => $isOfflineSync,
            'offline_captured_at' => $offlineCapturedAt,
            'scanned_at' => $scannedAt,
            'message' => Str::limit($message, 250, ''),
        ]);
    }

    public function scanPayload(EventTicketScan $log): array
    {
        return [
            'id' => $log->id,
            'event_id' => $log->event_id,
            'ticket_id' => $log->ticket_id,
            'gate_id' => $log->gate_id,
            'gate_name' => $log->gate_name,
            'scanned_code' => $log->scanned_code,
            'result' => $log->result,
            'color' => EventTicketScan::COLORS[$log->result] ?? '#64748b',
            'entry_day' => $log->entry_day?->toDateString(),
            'scanned_by' => $log->scanned_by,
            'device_info' => $log->device_info,
            'is_offline_sync' => (bool) $log->is_offline_sync,
            'offline_captured_at' => $log->offline_captured_at?->toIso8601String(),
            'scanned_at' => $log->scanned_at?->toIso8601String(),
            'message' => $log->message,
        ];
    }

    public function scan(Event $event, array $data, ?User $scanner = null): array
    {
        $code = trim((string) ($data['code'] ?? ''));
        if ($code === '') {
            $this->fail('code', 'Ticket code is required.');
        }

        $gate = null;
        if (! empty($data['gate_id'])) {
            $gate = EventEntryGate::where('event_id', $event->id)->find($data['gate_id']);
            if (! $gate) {
                $this->fail('gate_id', 'Entry gate not found for this event.');
            }
        }

        $scannedAt = ! empty($data['scanned_at']) ? Carbon::parse($data['scanned_at']) : now();
        $isOfflineSync = (bool) ($data['is_offline_sync'] ?? false);
        $offlineCapturedAt = ! empty($data['offline_captured_at'])
            ? Carbon::parse($data['offline_captured_at'])
            : ($isOfflineSync ? $scannedAt : null);
        $effectiveTime = $offlineCapturedAt ?? $scannedAt;
        $day = $effectiveTime->toDateString();

        $outcome = DB::transaction(function () use ($event, $code, $gate, $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt, $effectiveTime, $day) {
            $ticket = EventIssuedTicket::where('tenant_id', $event->tenant_id)
                ->where(function ($q) use ($code) {
                    $q->where('qr_code', $code)
                        ->orWhere('barcode', $code)
                        ->orWhere('ticket_number', $code);
                })
                ->lockForUpdate()
                ->first();

            if (! $ticket) {
                $log = $this->recordScan($event, $gate, null, $code, EventTicketScan::RESULT_INVALID, 'Invalid ticket. Not found.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'ticket' => null];
            }

            if ($ticket->event_id !== $event->id) {
                $log = $this->recordScan($event, $gate, $ticket, $code, EventTicketScan::RESULT_WRONG_EVENT, 'Wrong event. This ticket belongs to another event.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'ticket' => $ticket];
            }

            $ticket->loadMissing('ticketType');

            if (in_array($ticket->status, [EventIssuedTicket::STATUS_REVOKED, EventIssuedTicket::STATUS_CANCELLED], true)) {
                $log = $this->recordScan($event, $gate, $ticket, $code, EventTicketScan::RESULT_INVALID, 'Ticket has been '.$ticket->status.'.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'ticket' => $ticket];
            }

            if ($ticket->status === EventIssuedTicket::STATUS_EXPIRED) {
                $log = $this->recordScan($event, $gate, $ticket, $code, EventTicketScan::RESULT_EXPIRED, 'Ticket has expired.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'ticket' => $ticket];
            }

            $startDay = $event->start_at?->toDateString();
            $endDay = $event->end_at?->toDateString() ?? $startDay;
            if (($startDay && $day < $startDay) || ($endDay && $day > $endDay)) {
                $log = $this->recordScan($event, $gate, $ticket, $code, EventTicketScan::RESULT_EXPIRED, 'Ticket is not valid for this event date.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'ticket' => $ticket];
            }

            $allowedGates = (array) ($ticket->ticketType?->allowed_gate_ids ?? []);
            if ($allowedGates) {
                if (! $gate || ! in_array($gate->id, $allowedGates, true)) {
                    $log = $this->recordScan($event, $gate, $ticket, $code, EventTicketScan::RESULT_INVALID, 'This ticket is not valid for the selected entry gate.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                    return ['log' => $log, 'ticket' => $ticket];
                }
            }

            if ($event->is_multi_day) {
                $alreadyToday = EventTicketScan::where('ticket_id', $ticket->id)
                    ->where('result', EventTicketScan::RESULT_VALID)
                    ->whereDate('entry_day', $day)
                    ->exists();
                if ($alreadyToday) {
                    $last = EventTicketScan::where('ticket_id', $ticket->id)
                        ->where('result', EventTicketScan::RESULT_VALID)
                        ->whereDate('entry_day', $day)
                        ->orderByDesc('scanned_at')->first();
                    $message = 'Ticket already used for this event day at '.($last?->scanned_at?->format('d M Y, h:i A') ?? 'earlier').'.';
                    $log = $this->recordScan($event, $gate, $ticket, $code, EventTicketScan::RESULT_ALREADY_USED, $message, $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                    return ['log' => $log, 'ticket' => $ticket];
                }
            } elseif ($ticket->status === EventIssuedTicket::STATUS_USED || (int) $ticket->scan_count > 0) {
                $at = $ticket->last_scanned_at?->format('d M Y, h:i A') ?? 'earlier';
                $log = $this->recordScan($event, $gate, $ticket, $code, EventTicketScan::RESULT_ALREADY_USED, 'Ticket already used at '.$at.'.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt);

                return ['log' => $log, 'ticket' => $ticket];
            }

            $ticket->update([
                'status' => EventIssuedTicket::STATUS_USED,
                'scan_count' => (int) $ticket->scan_count + 1,
                'last_scanned_at' => $effectiveTime,
            ]);

            $log = $this->recordScan($event, $gate, $ticket, $code, EventTicketScan::RESULT_VALID, 'Valid ticket. Entry allowed.', $scanner, $data, $scannedAt, $isOfflineSync, $offlineCapturedAt, $day);

            return ['log' => $log, 'ticket' => $ticket->fresh(['ticketType'])];
        });

        /** @var EventTicketScan $log */
        $log = $outcome['log'];
        $result = $log->result;
        $ticket = $outcome['ticket'];
        $quickStats = $this->quickStats($event, $gate?->id, $effectiveTime);

        return [
            'result' => $result,
            'color' => EventTicketScan::COLORS[$result] ?? '#64748b',
            'allowed' => $result === EventTicketScan::RESULT_VALID,
            'alert' => $result !== EventTicketScan::RESULT_VALID,
            'sound' => $result === EventTicketScan::RESULT_VALID ? 'success' : 'error',
            'message' => $log->message,
            'gate' => $gate ? ['id' => $gate->id, 'name' => $gate->name, 'location' => $gate->location] : null,
            'scanned_at' => $scannedAt->toIso8601String(),
            'scan' => $this->scanPayload($log),
            'ticket' => $ticket ? $this->ticketPayload($ticket) : null,
            'holder' => $ticket ? [
                'name' => $ticket->holder_name,
                'email' => $ticket->holder_email,
                'phone' => $ticket->holder_phone,
                'seat_number' => $ticket->seat_number,
                'ticket_type' => $ticket->ticketType?->name,
                'status' => $ticket->status,
                'fast_lane' => (bool) ($ticket->ticketType?->is_fast_lane ?? false),
            ] : null,
            'quick_stats' => $quickStats,
        ];
    }

    public function syncOfflineScans(Event $event, array $scans, ?User $scanner = null): array
    {
        $results = [];
        $summary = [
            'total' => 0,
            'valid' => 0,
            'invalid' => 0,
            'already_used' => 0,
            'wrong_event' => 0,
            'expired' => 0,
        ];

        foreach ($scans as $item) {
            $payload = is_array($item) ? $item : [];
            $payload['is_offline_sync'] = true;

            try {
                $outcome = $this->scan($event, $payload, $scanner);
                $summary['total']++;
                $summary[$outcome['result']] = ($summary[$outcome['result']] ?? 0) + 1;
                $results[] = [
                    'code' => $outcome['scan']['scanned_code'] ?? null,
                    'result' => $outcome['result'],
                    'color' => $outcome['color'],
                    'allowed' => $outcome['allowed'],
                    'message' => $outcome['message'],
                    'scanned_at' => $outcome['scanned_at'],
                ];
            } catch (ValidationException $e) {
                $summary['total']++;
                $summary['invalid']++;
                $results[] = [
                    'code' => $payload['code'] ?? null,
                    'result' => EventTicketScan::RESULT_INVALID,
                    'color' => EventTicketScan::COLORS[EventTicketScan::RESULT_INVALID],
                    'allowed' => false,
                    'message' => $e->getMessage(),
                    'scanned_at' => null,
                ];
            } catch (\Throwable $e) {
                $summary['total']++;
                $summary['invalid']++;
                $results[] = [
                    'code' => $payload['code'] ?? null,
                    'result' => EventTicketScan::RESULT_INVALID,
                    'color' => EventTicketScan::COLORS[EventTicketScan::RESULT_INVALID],
                    'allowed' => false,
                    'message' => $e->getMessage(),
                    'scanned_at' => null,
                ];
            }
        }

        return ['summary' => $summary, 'results' => $results];
    }

    public function offlinePreload(Event $event, ?string $gateId = null): array
    {
        $tickets = EventIssuedTicket::where('event_id', $event->id)
            ->whereIn('status', [EventIssuedTicket::STATUS_ACTIVE, EventIssuedTicket::STATUS_USED])
            ->with('ticketType:id,name,is_fast_lane,allowed_gate_ids')
            ->orderBy('ticket_number')
            ->get()
            ->map(fn (EventIssuedTicket $ticket) => [
                'id' => $ticket->id,
                'ticket_number' => $ticket->ticket_number,
                'qr_code' => $ticket->qr_code,
                'barcode' => $ticket->barcode,
                'status' => $ticket->status,
                'scan_count' => (int) $ticket->scan_count,
                'holder_name' => $ticket->holder_name,
                'holder_email' => $ticket->holder_email,
                'holder_phone' => $ticket->holder_phone,
                'seat_number' => $ticket->seat_number,
                'ticket_type' => $ticket->ticketType ? [
                    'id' => $ticket->ticketType->id,
                    'name' => $ticket->ticketType->name,
                    'is_fast_lane' => (bool) $ticket->ticketType->is_fast_lane,
                    'allowed_gate_ids' => $ticket->ticketType->allowed_gate_ids ?? [],
                ] : null,
            ])->values()->all();

        $gates = EventEntryGate::where('event_id', $event->id)
            ->when($gateId, fn ($q) => $q->where('id', $gateId))
            ->where('is_active', true)
            ->get(['id', 'name', 'code', 'location', 'scanner_user_id', 'is_active'])
            ->toArray();

        return [
            'event' => [
                'id' => $event->id,
                'name_en' => $event->name_en,
                'code' => $event->code,
                'start_at' => $event->start_at?->toIso8601String(),
                'end_at' => $event->end_at?->toIso8601String(),
                'is_multi_day' => (bool) $event->is_multi_day,
            ],
            'generated_at' => now()->toIso8601String(),
            'ticket_count' => count($tickets),
            'gates' => $gates,
            'tickets' => $tickets,
        ];
    }

    public function quickStats(Event $event, ?string $gateId = null, ?Carbon $now = null): array
    {
        $now = $now ?? now();
        $today = $now->toDateString();

        $todayQuery = EventTicketScan::where('event_id', $event->id)->whereDate('scanned_at', $today);
        $validQuery = EventTicketScan::where('event_id', $event->id)->where('result', EventTicketScan::RESULT_VALID);
        if ($gateId) {
            $todayQuery->where('gate_id', $gateId);
            $validQuery->where('gate_id', $gateId);
        }

        return [
            'valid_today' => (clone $validQuery)->whereDate('scanned_at', $today)->count(),
            'invalid_today' => (clone $todayQuery)->where('result', '!=', EventTicketScan::RESULT_VALID)->count(),
            'already_used_today' => (clone $todayQuery)->where('result', EventTicketScan::RESULT_ALREADY_USED)->count(),
            'total_valid_scans' => (clone $validQuery)->count(),
            'total_issued_tickets' => EventIssuedTicket::where('event_id', $event->id)->count(),
            'total_used_tickets' => EventIssuedTicket::where('event_id', $event->id)->where('status', EventIssuedTicket::STATUS_USED)->count(),
            'tickets_sold' => (int) EventTicketType::where('event_id', $event->id)->sum('sold_quantity'),
        ];
    }

    // ===== Revenue / Reports =====

    private function paidStatuses(): array
    {
        return [
            EventTicketOrder::STATUS_PAID,
            EventTicketOrder::STATUS_PARTIALLY_REFUNDED,
            EventTicketOrder::STATUS_REFUNDED,
        ];
    }

    public function salesDashboard(Event $event): array
    {
        $this->syncEventTypeStatuses($event);

        $types = EventTicketType::where('event_id', $event->id)->orderBy('sort_order')->get();
        $paidOrders = EventTicketOrder::where('event_id', $event->id)
            ->whereIn('payment_status', $this->paidStatuses())
            ->with(['items'])
            ->orderBy('ordered_at')
            ->get();

        $totalRevenue = $this->round2((float) $paidOrders->sum('total_amount'));
        $totalDiscount = $this->round2((float) $paidOrders->sum('discount_amount'));
        $refundsProcessed = $this->round2((float) EventTicketRefund::where('event_id', $event->id)
            ->where('status', EventTicketRefund::STATUS_PROCESSED)->sum('amount'));

        $soldCount = (int) $types->sum('sold_quantity');
        $totalCapacity = (int) $types->sum('total_quantity');
        $reservedCount = (int) $types->sum('reserved_quantity');
        $availableCount = max(0, $totalCapacity - $soldCount - $reservedCount);

        $byType = [];
        foreach ($types as $type) {
            $typeItems = $paidOrders->flatMap(fn (EventTicketOrder $o) => $o->items->where('ticket_type_id', $type->id));
            $byType[] = [
                'ticket_type_id' => $type->id,
                'name' => $type->name,
                'sold_quantity' => (int) $type->sold_quantity,
                'reserved_quantity' => (int) $type->reserved_quantity,
                'available_quantity' => max(0, (int) $type->total_quantity - (int) $type->sold_quantity - (int) $type->reserved_quantity),
                'total_quantity' => (int) $type->total_quantity,
                'revenue' => $this->round2((float) $typeItems->sum('total_amount')),
                'tickets_sold_in_orders' => (int) $typeItems->sum('quantity'),
            ];
        }

        $byMethod = [];
        foreach ($paidOrders->groupBy(fn (EventTicketOrder $o) => $o->payment_method ?: 'unassigned') as $method => $orders) {
            $byMethod[] = [
                'payment_method' => $method,
                'orders_count' => $orders->count(),
                'revenue' => $this->round2((float) $orders->sum('total_amount')),
            ];
        }

        $daily = [];
        foreach ($paidOrders->groupBy(fn (EventTicketOrder $o) => ($o->paid_at ?? $o->ordered_at ?? $o->created_at)?->toDateString() ?? 'unknown') as $date => $orders) {
            $daily[$date] = [
                'date' => $date,
                'orders' => $orders->count(),
                'tickets' => (int) $orders->flatMap(fn (EventTicketOrder $o) => $o->items)->sum('quantity'),
                'revenue' => $this->round2((float) $orders->sum('total_amount')),
            ];
        }
        ksort($daily);
        $cumulative = 0.0;
        $dailyList = [];
        foreach ($daily as $row) {
            $cumulative = $this->round2($cumulative + $row['revenue']);
            $row['cumulative_revenue'] = $cumulative;
            $dailyList[] = $row;
        }

        $projected = 0.0;
        if ($soldCount > 0) {
            $projected = $this->round2($totalRevenue + ($totalRevenue / $soldCount) * $availableCount);
        }

        return [
            'summary' => [
                'total_tickets_sold' => $soldCount,
                'total_tickets_reserved' => $reservedCount,
                'total_revenue' => $totalRevenue,
                'total_discounts' => $totalDiscount,
                'refunds_processed' => $refundsProcessed,
                'net_revenue' => $this->round2($totalRevenue - $refundsProcessed),
                'paid_orders' => $paidOrders->count(),
                'total_orders' => EventTicketOrder::where('event_id', $event->id)->count(),
                'projected_final_revenue' => $projected,
            ],
            'by_ticket_type' => $byType,
            'by_payment_method' => $byMethod,
            'daily_sales' => $dailyList,
            'capacity' => [
                'total_capacity' => $totalCapacity,
                'sold' => $soldCount,
                'reserved' => $reservedCount,
                'available' => $availableCount,
                'sold_percent' => $totalCapacity > 0 ? round($soldCount / $totalCapacity * 100, 2) : 0.0,
            ],
            'quick_stats' => $this->quickStats($event),
        ];
    }

    public function salesReport(Event $event, array $filters = []): array
    {
        $query = EventTicketOrder::where('event_id', $event->id)
            ->whereIn('payment_status', $this->paidStatuses())
            ->with(['items']);
        if (! empty($filters['date_from'])) {
            $query->whereDate('ordered_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('ordered_at', '<=', $filters['date_to']);
        }
        $orders = $query->orderBy('ordered_at')->get();

        $ordersTotal = $this->round2((float) $orders->sum('total_amount'));
        $discountTotal = $this->round2((float) $orders->sum('discount_amount'));
        $gross = $this->round2((float) $orders->sum('subtotal'));
        $ticketTotal = (int) $orders->flatMap(fn (EventTicketOrder $o) => $o->items)->sum('quantity');

        $refundQuery = EventTicketRefund::where('event_id', $event->id);
        if (! empty($filters['date_from'])) {
            $refundQuery->whereDate('created_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $refundQuery->whereDate('created_at', '<=', $filters['date_to']);
        }
        $refunds = $refundQuery->get();
        $refundsProcessed = $this->round2((float) $refunds->where('status', EventTicketRefund::STATUS_PROCESSED)->sum('amount'));

        $typeRows = [];
        foreach ($orders->flatMap(fn (EventTicketOrder $o) => $o->items)->groupBy('ticket_type_id') as $typeId => $items) {
            $typeRows[] = [
                'ticket_type_id' => $typeId,
                'ticket_type_name' => $items->first()->ticket_type_name,
                'quantity' => (int) $items->sum('quantity'),
                'discount_amount' => $this->round2((float) $items->sum('discount_amount')),
                'revenue' => $this->round2((float) $items->sum('total_amount')),
            ];
        }

        $dateRows = [];
        foreach ($orders->groupBy(fn (EventTicketOrder $o) => ($o->paid_at ?? $o->ordered_at ?? $o->created_at)?->toDateString() ?? 'unknown') as $date => $dayOrders) {
            $dateRows[] = [
                'date' => $date,
                'orders' => $dayOrders->count(),
                'tickets' => (int) $dayOrders->flatMap(fn (EventTicketOrder $o) => $o->items)->sum('quantity'),
                'revenue' => $this->round2((float) $dayOrders->sum('total_amount')),
            ];
        }
        usort($dateRows, fn ($a, $b) => strcmp($a['date'], $b['date']));

        $promoRows = [];
        foreach (EventPromoCode::where('event_id', $event->id)->orderByDesc('used_count')->get() as $promo) {
            $promoOrders = $orders->where('promo_code_id', $promo->id);
            $promoRows[] = [
                'promo_code_id' => $promo->id,
                'code' => $promo->code,
                'used_count' => (int) $promo->used_count,
                'usage_limit' => $promo->usage_limit,
                'orders_count' => $promoOrders->count(),
                'total_discount' => $this->round2((float) $promoOrders->sum('discount_amount')),
                'total_revenue' => $this->round2((float) $promoOrders->sum('total_amount')),
                'is_active' => (bool) $promo->is_active,
            ];
        }

        return [
            'summary' => [
                'orders' => $orders->count(),
                'tickets_sold' => $ticketTotal,
                'gross_revenue' => $gross,
                'discounts_given' => $discountTotal,
                'total_revenue' => $ordersTotal,
                'refunds_processed' => $refundsProcessed,
                'net_revenue' => $this->round2($ordersTotal - $refundsProcessed),
            ],
            'by_type' => $typeRows,
            'by_date' => $dateRows,
            'promo_usage' => $promoRows,
            'refund_summary' => [
                'total_requests' => $refunds->count(),
                'pending' => $refunds->where('status', EventTicketRefund::STATUS_PENDING)->count(),
                'approved' => $refunds->where('status', EventTicketRefund::STATUS_APPROVED)->count(),
                'processed' => $refunds->where('status', EventTicketRefund::STATUS_PROCESSED)->count(),
                'rejected' => $refunds->where('status', EventTicketRefund::STATUS_REJECTED)->count(),
                'processed_amount' => $refundsProcessed,
                'pending_amount' => $this->round2((float) $refunds->where('status', EventTicketRefund::STATUS_PENDING)->sum('amount')),
            ],
        ];
    }

    public function financialSummary(Event $event): array
    {
        $orders = EventTicketOrder::where('event_id', $event->id)
            ->whereIn('payment_status', $this->paidStatuses())
            ->get();

        $grossRevenue = $this->round2((float) $orders->sum('subtotal'));
        $discountsGiven = $this->round2((float) $orders->sum('discount_amount'));
        $netSales = $this->round2((float) $orders->sum('total_amount'));
        $refunds = $this->round2((float) EventTicketRefund::where('event_id', $event->id)
            ->where('status', EventTicketRefund::STATUS_PROCESSED)->sum('amount'));
        $gatewayPercent = (float) config('event.gateway_charge_percent', 1.5);
        $gatewayCharges = $this->round2($netSales * $gatewayPercent / 100);
        $netRevenue = $this->round2($netSales - $refunds - $gatewayCharges);
        $pendingRefunds = $this->round2((float) EventTicketRefund::where('event_id', $event->id)
            ->where('status', EventTicketRefund::STATUS_PENDING)->sum('amount'));

        return [
            'gross_revenue' => $grossRevenue,
            'discounts_given' => $discountsGiven,
            'net_sales' => $netSales,
            'refunds' => $refunds,
            'refunds_pending' => $pendingRefunds,
            'payment_gateway_charges_percent' => $gatewayPercent,
            'payment_gateway_charges' => $gatewayCharges,
            'net_revenue' => $netRevenue,
            'orders_count' => $orders->count(),
            'collected' => $this->round2($netSales - $refunds),
        ];
    }

    public function reconciliation(Event $event): array
    {
        $paidOrders = EventTicketOrder::where('event_id', $event->id)
            ->whereIn('payment_status', $this->paidStatuses())->get();
        $expected = $this->round2((float) $paidOrders->sum('total_amount'));
        $refundsProcessed = $this->round2((float) EventTicketRefund::where('event_id', $event->id)
            ->where('status', EventTicketRefund::STATUS_PROCESSED)->sum('amount'));
        $collected = $this->round2($expected - $refundsProcessed);

        $outstandingOrders = EventTicketOrder::where('event_id', $event->id)
            ->where('channel', EventTicketOrder::CHANNEL_COUNTER)
            ->where('payment_status', EventTicketOrder::STATUS_PENDING)
            ->with(['items'])
            ->orderByDesc('ordered_at')
            ->get();
        $outstandingTotal = $this->round2((float) $outstandingOrders->sum('total_amount'));

        $pendingRefunds = EventTicketRefund::where('event_id', $event->id)
            ->whereIn('status', [EventTicketRefund::STATUS_PENDING, EventTicketRefund::STATUS_APPROVED])
            ->with(['order'])
            ->orderByDesc('created_at')
            ->get();

        return [
            'expected_revenue' => $expected,
            'collected_revenue' => $collected,
            'variance' => $this->round2($expected - $collected),
            'refunds_processed' => $refundsProcessed,
            'outstanding_payments' => [
                'total' => $outstandingTotal,
                'count' => $outstandingOrders->count(),
                'orders' => $outstandingOrders->map(fn (EventTicketOrder $order) => [
                    'id' => $order->id,
                    'order_number' => $order->order_number,
                    'buyer_name' => $order->buyer_name,
                    'buyer_phone' => $order->buyer_phone,
                    'total_amount' => (float) $order->total_amount,
                    'ordered_at' => $order->ordered_at?->toIso8601String(),
                ])->values()->all(),
            ],
            'refund_pending' => [
                'total' => $this->round2((float) $pendingRefunds->sum('amount')),
                'count' => $pendingRefunds->count(),
                'refunds' => $pendingRefunds->map(fn (EventTicketRefund $refund) => $this->refundPayload($refund))->values()->all(),
            ],
        ];
    }

    public function salesExportData(Event $event, array $filters = []): array
    {
        $query = EventTicketOrder::where('event_id', $event->id)
            ->with(['items', 'refunds'])
            ->orderByDesc('ordered_at');
        if (! empty($filters['date_from'])) {
            $query->whereDate('ordered_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('ordered_at', '<=', $filters['date_to']);
        }
        if (! empty($filters['payment_status'])) {
            $query->where('payment_status', $filters['payment_status']);
        }

        $headers = [
            'Order Number', 'Order Date', 'Buyer', 'Buyer Type', 'Channel', 'Payment Status', 'Payment Method',
            'Transaction ID', 'Ticket Types', 'Total Quantity', 'Subtotal', 'Discount', 'Total Amount', 'Refunded Amount',
        ];

        $rows = $query->get()->map(fn (EventTicketOrder $order) => [
            $order->order_number,
            $order->ordered_at?->format('Y-m-d H:i') ?? '',
            $order->buyer_name,
            $order->buyer_type,
            $order->channel,
            $order->payment_status,
            $order->payment_method ?? '',
            $order->transaction_id ?? '',
            $order->items->map(fn (EventTicketOrderItem $item) => $item->ticket_type_name.' x '.$item->quantity)->implode(', '),
            (int) $order->items->sum('quantity'),
            number_format((float) $order->subtotal, 2, '.', ''),
            number_format((float) $order->discount_amount, 2, '.', ''),
            number_format((float) $order->total_amount, 2, '.', ''),
            number_format((float) $order->refunded_amount, 2, '.', ''),
        ])->values()->all();

        return ['headers' => $headers, 'rows' => $rows];
    }
}
