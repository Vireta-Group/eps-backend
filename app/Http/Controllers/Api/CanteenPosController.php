<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Allergy;
use App\Models\CanteenDynamicQrToken;
use App\Models\CanteenItem;
use App\Models\CanteenItemVariant;
use App\Models\CanteenPosSale;
use App\Models\CanteenPosSaleItem;
use App\Models\CanteenPosSalePayment;
use App\Models\CanteenQuickSaleButton;
use App\Models\CanteenSaleVoid;
use App\Models\CanteenWallet;
use App\Models\CanteenWalletLimit;
use App\Models\CanteenWalletTransaction;
use App\Models\Student;
use App\Services\Accounting\AccountingLedgerService;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Canteen Management')]
class CanteenPosController extends Controller
{
    public function __construct(protected NotificationEngine $notifications, protected AccountingLedgerService $ledger) {}

    private const MEAL_WINDOWS = [
        'breakfast' => ['07:00', '10:00'],
        'lunch' => ['12:00', '14:00'],
        'snacks' => ['16:00', '17:00'],
        'dinner' => ['19:00', '20:00'],
    ];

    // ── ১. Counter Sale ──────────────────────────────────────────

    /**
     * POS Sale — Item Select → Cart → Payment Confirm → Receipt।
     *
     * Payment mode:
     * - wallet (single student)
     * - cash (anonymous / visitor)
     * - mixed (partial wallet + cash, auto বা manual split)
     * - split (একটি bill একাধিক student এর wallet থেকে)
     */
    public function storeSale(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.item_id' => ['required', 'uuid'],
            'items.*.variant_id' => ['nullable', 'uuid'],
            'items.*.combo_id' => ['nullable', 'uuid'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
            'customer_type' => ['nullable', Rule::in(CanteenPosSale::CUSTOMER_TYPES)],
            'customer_name' => ['nullable', 'string', 'max:150'], // anonymous/visitor নাম
            'wallet_id' => ['nullable', 'uuid'], // primary customer wallet (student)
            'payment_method' => ['nullable', Rule::in(CanteenPosSale::PAYMENT_METHODS)],
            'payments' => ['nullable', 'array'], // split/mixed এর ভাগ
            'payments.*.payment_method' => ['required_with:payments', Rule::in(['wallet', 'cash'])],
            'payments.*.wallet_id' => ['required_if:payments.*.payment_method,wallet', 'nullable', 'uuid'],
            'payments.*.amount' => ['required_with:payments', 'numeric', 'min:0'],
            'cash_received' => ['nullable', 'numeric', 'min:0'], // cash change calculation
            'discount' => ['nullable', 'numeric', 'min:0'], // Admin Permission এ
            'note' => ['nullable', 'string', 'max:255'],
            'sale_mode' => ['nullable', Rule::in(CanteenPosSale::SALE_MODES)],
            'receipt_printed' => ['nullable', 'boolean'],
        ]);

        $paymentMethod = $validated['payment_method'] ?? 'cash';
        $saleMode = $validated['sale_mode'] ?? 'normal';

        // ── Cart build + price calculation ──
        $cart = [];
        $subtotal = 0.0;

        foreach ($validated['items'] as $entry) {
            $item = CanteenItem::where('tenant_id', $tenant->id)
                ->where('id', $entry['item_id'])
                ->with(['category:id,name_en,status,available_from,available_to', 'allergens'])
                ->first();

            if (! $item) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Item not found in cart.',
                ], 422);
            }

            // Out of stock item POS এ বিক্রি হবে না
            if ($item->status === CanteenItem::STATUS_OUT_OF_STOCK) {
                return response()->json([
                    'status' => 'error',
                    'message' => "{$item->name_bn} is out of stock.",
                ], 422);
            }

            if ($item->status === CanteenItem::STATUS_DISCONTINUED) {
                return response()->json([
                    'status' => 'error',
                    'message' => "{$item->name_bn} is discontinued.",
                ], 422);
            }

            // Available days check (নির্দিষ্ট দিন)
            if ($item->available_days !== null && ! in_array(strtolower(now()->format('l')), array_map('strtolower', $item->available_days))) {
                return response()->json([
                    'status' => 'error',
                    'message' => "{$item->name_bn} is not available today.",
                ], 422);
            }

            // Item available time slot check
            if ($item->available_from && $item->available_to) {
                $nowTime = now()->format('H:i');
                if ($nowTime < $item->available_from->format('H:i') || $nowTime > $item->available_to->format('H:i')) {
                    return response()->json([
                        'status' => 'error',
                        'message' => "{$item->name_bn} is outside its available time slot.",
                    ], 422);
                }
            }

            $variant = null;
            if (! empty($entry['variant_id'])) {
                $variant = CanteenItemVariant::where('item_id', $item->id)
                    ->where('id', $entry['variant_id'])
                    ->first();

                if (! $variant || ! $variant->is_available) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Variant not available.',
                    ], 422);
                }
            }

            // Unit price (variant হলে variant price, নাহলে special price → bulk price → base)
            $unitPrice = (float) ($variant?->price ?? $item->student_price);

            // Bulk price (৫+ কিনলে discount) — cash sale এ প্রযোজ্য (per line)
            if ($item->bulk_min_qty && $entry['quantity'] >= $item->bulk_min_qty && $item->bulk_price !== null && ! $variant) {
                $unitPrice = (float) $item->bulk_price;
            }

            $lineTotal = round($unitPrice * $entry['quantity'], 2);
            $subtotal += $lineTotal;

            $cart[] = [
                'item' => $item,
                'variant' => $variant,
                'combo_id' => $entry['combo_id'] ?? null,
                'quantity' => $entry['quantity'],
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
            ];
        }

        // Discount (Admin Permission এ apply হয়)
        $discount = (float) ($validated['discount'] ?? 0);

        // Tax (যদি Applicable হয়)
        $tax = 0.0;
        foreach ($cart as $line) {
            $tax += round(((float) $line['item']->tax_rate / 100) * $line['line_total'], 2);
        }

        $total = round($subtotal - $discount + $tax, 2);

        if ($total < 0) {
            $total = 0.0;
        }

        // ── Customer + wallet resolve ──
        $wallet = null;

        if (! empty($validated['wallet_id'])) {
            $wallet = CanteenWallet::where('tenant_id', $tenant->id)
                ->where('id', $validated['wallet_id'])
                ->first();

            if (! $wallet) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Customer wallet not found.',
                ], 422);
            }

            if ($wallet->status !== CanteenWallet::STATUS_ACTIVE) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Customer wallet is {$wallet->status}.",
                ], 422);
            }
        }

        // Allergen match alert (Student Health Record এর Allergy)
        $allergenWarnings = [];
        if ($wallet?->student_id) {
            $allergenWarnings = $this->checkAllergens($wallet->student_id, $cart);
        }

        // ── Payment validation + wallet debit ──
        $settings = CanteenWalletController::tenantSettings($tenant->id);
        $payments = []; // resolved: [method, wallet, amount]

        if ($paymentMethod === 'wallet' || $paymentMethod === 'mixed' || $paymentMethod === 'split') {
            if (empty($validated['payments']) && $paymentMethod === 'wallet' && $wallet) {
                $validated['payments'] = [['payment_method' => 'wallet', 'wallet_id' => $wallet->id, 'amount' => $total]];
            }

            foreach ($validated['payments'] ?? [] as $pay) {
                if ($pay['payment_method'] === 'wallet') {
                    $payWallet = CanteenWallet::where('tenant_id', $tenant->id)
                        ->where('id', $pay['wallet_id'])
                        ->first();

                    if (! $payWallet || $payWallet->status !== CanteenWallet::STATUS_ACTIVE) {
                        return response()->json([
                            'status' => 'error',
                            'message' => 'Payment wallet not found or inactive.',
                        ], 422);
                    }

                    $payments[] = ['method' => 'wallet', 'wallet' => $payWallet, 'amount' => (float) $pay['amount']];
                } else {
                    $payments[] = ['method' => 'cash', 'wallet' => null, 'amount' => (float) $pay['amount']];
                }
            }

            // Spending limit + balance validation per wallet
            foreach ($payments as $pay) {
                if ($pay['method'] === 'wallet') {
                    $limitError = $this->validateWalletSpend($pay['wallet'], $pay['amount'], $cart, (float) $settings->credit_limit_allowed);

                    if ($limitError !== null) {
                        return response()->json([
                            'status' => 'error',
                            'message' => $limitError,
                        ], 422);
                    }
                }
            }

            $walletTotal = round(collect($payments)->where('method', 'wallet')->sum('amount'), 2);
            $cashTotal = round(collect($payments)->where('method', 'cash')->sum('amount'), 2);

            // Auto split: সর্বোচ্চ Wallet Balance Use করে বাকি Cash (mixed)
            if ($paymentMethod === 'mixed' && empty($validated['payments']) && $wallet) {
                $maxWallet = min((float) $wallet->balance, $total);
                $walletTotal = $maxWallet;
                $cashTotal = round($total - $maxWallet, 2);
                $payments = [
                    ['method' => 'wallet', 'wallet' => $wallet, 'amount' => $walletTotal],
                    ['method' => 'cash', 'wallet' => null, 'amount' => $cashTotal],
                ];
            }

            $paidTotal = round($walletTotal + $cashTotal, 2);

            if ($paidTotal != $total) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Payment split (৳{$paidTotal}) does not match bill total (৳{$total}).",
                ], 422);
            }
        } else {
            // Cash only
            $payments = [['method' => 'cash', 'wallet' => null, 'amount' => $total]];
        }

        // Cash change calculation
        $cashReceived = isset($validated['cash_received']) ? (float) $validated['cash_received'] : null;
        $change = 0.0;

        $cashDue = round(collect($payments)->where('method', 'cash')->sum('amount'), 2);

        if ($cashReceived !== null) {
            if ($cashReceived < $cashDue) {
                return response()->json([
                    'status' => 'error',
                    'message' => "Cash received (৳{$cashReceived}) is less than cash due (৳{$cashDue}).",
                ], 422);
            }

            $change = round($cashReceived - $cashDue, 2);
        }

        // ── Sale create (transaction) ──
        $sale = DB::transaction(function () use ($validated, $tenant, $request, $cart, $subtotal, $discount, $tax, $total, $payments, $wallet, $paymentMethod, $saleMode, $change, $cashReceived, $settings) {
            $sale = CanteenPosSale::create([
                'tenant_id' => $tenant->id,
                'receipt_number' => 'RCP-' . now()->format('ymd') . '-' . strtoupper(Str::random(5)),
                'cashier_id' => $request->user()->id,
                'wallet_id' => $wallet?->id,
                'customer_type' => $validated['customer_type'] ?? ($wallet ? ($wallet->student_id ? 'student' : 'staff') : 'anonymous'),
                'customer_name' => $validated['customer_name'] ?? ($wallet?->holder_name),
                'sale_mode' => $saleMode,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'tax' => $tax,
                'total_amount' => $total,
                'payment_method' => $paymentMethod,
                'wallet_paid' => round(collect($payments)->where('method', 'wallet')->sum('amount'), 2),
                'cash_paid' => $cashReceived ?? round(collect($payments)->where('method', 'cash')->sum('amount'), 2),
                'change_given' => $change,
                'status' => CanteenPosSale::STATUS_COMPLETED,
                'note' => $validated['note'] ?? null,
                'receipt_printed' => $validated['receipt_printed'] ?? (bool) $settings->receipt_print_default,
                'created_by' => $request->user()->id,
            ]);

            // Cart items
            foreach ($cart as $line) {
                $saleItem = CanteenPosSaleItem::create([
                    'tenant_id' => $tenant->id,
                    'pos_sale_id' => $sale->id,
                    'item_id' => $line['item']->id,
                    'variant_id' => $line['variant']?->id,
                    'combo_id' => $line['combo_id'],
                    'quantity' => $line['quantity'],
                    'unit_price' => $line['unit_price'],
                    'line_total' => $line['line_total'],
                    'created_by' => $request->user()->id,
                ]);

                // Item stock deduct + auto out-of-stock (production এ যোগ হওয়া stock)
                $item = $line['item'];

                if ((float) $item->current_stock > 0) {
                    $newStock = max(0, (float) $item->current_stock - $line['quantity']);

                    $item->update([
                        'current_stock' => $newStock,
                        // Stock শেষ হলে auto out_of_stock
                        'status' => $newStock <= 0 && $item->status === CanteenItem::STATUS_AVAILABLE
                            ? CanteenItem::STATUS_OUT_OF_STOCK
                            : $item->status,
                    ]);
                }

                // Recipe অনুযায়ী Raw Material Deduct (Auto Deduction)
                // Recipe ছাড়া Item থাকলে Manual Deduction করা যাবে (skip)
                CanteenInventoryController::deductForSale($item, $line['quantity'], $saleItem->id);
            }

            // Payments (mixed/split এর প্রতিটি ভাগ) + wallet debit
            foreach ($payments as $pay) {
                CanteenPosSalePayment::create([
                    'tenant_id' => $tenant->id,
                    'pos_sale_id' => $sale->id,
                    'payment_method' => $pay['method'],
                    'wallet_id' => $pay['wallet']?->id,
                    'amount' => $pay['amount'],
                    'created_by' => $request->user()->id,
                ]);

                if ($pay['method'] === 'wallet' && $pay['amount'] > 0) {
                    CanteenWalletController::applyWalletDebit($pay['wallet'], $pay['amount'], CanteenWalletTransaction::TXN_PURCHASE, 'wallet', $sale->receipt_number);
                }
            }

            return $sale;
        });

        $this->ledger->safeRecordCanteenSale($sale->fresh());

        // ── Post-payment side effects ──
        $walletPayments = collect($payments)->where('method', 'wallet');

        foreach ($walletPayments as $pay) {
            $freshWallet = $pay['wallet']->fresh();
            $studentId = $freshWallet->student_id;

            // Low / Zero balance alert
            $this->checkLowBalance($tenant->id, $freshWallet, $settings);

            // Auto Recharge: Balance নির্ধারিত সীমার নিচে গেলে স্বয়ংক্রিয়ভাবে add
            $this->tryAutoRecharge($tenant->id, $freshWallet);

            // Payment notification — doc text: "৳[Amount] Canteen এ খরচ হয়েছে। বাকি Balance: ৳[Balance]"
            $this->notifications->trigger($tenant->id, 'canteen.pos.purchase', [
                'amount' => number_format($pay['amount'], 2),
                'balance' => number_format((float) $freshWallet->balance, 2),
            ], $studentId ? ['student_ids' => [$studentId]] : []);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Sale completed.',
            'data' => [
                'sale' => $sale->load(['saleItems.item:id,name_bn,name_en,unit', 'payments.wallet:id,wallet_id,balance']),
                'receipt' => $this->receiptData($sale->fresh()->load(['saleItems.item:id,name_bn,name_en,unit', 'saleItems.variant:id,variant_name', 'cashier:id,name_bn,name_en', 'wallet.student:id,student_id,name_bn,name_en'])),
                'allergen_warnings' => $allergenWarnings,
            ],
        ], 201);
    }

    /**
     * Sale Cancel — Payment এর আগে (draft hold না থাকায় instant cancel শুধু রেকর্ড)।
     */
    public function cancelSale(Request $request, CanteenPosSale $sale): JsonResponse
    {
        if ($sale->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($sale->status !== CanteenPosSale::STATUS_COMPLETED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a completed sale can be cancelled/voided.',
            ], 422);
        }

        $sale->update(['status' => CanteenPosSale::STATUS_CANCELLED]);
        $this->ledger->safeReverseCanteenSale($sale->fresh(), 'cancel', 'Sale cancelled', $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Sale cancelled.',
            'data' => $sale->fresh(),
        ]);
    }

    /**
     * Void — Payment এর পরে (কারণসহ), time limit এর ভিতরে, wallet balance restore।
     */
    public function voidSale(Request $request, CanteenPosSale $sale): JsonResponse
    {
        if ($sale->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($sale->status !== CanteenPosSale::STATUS_COMPLETED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only a completed sale can be voided.',
            ], 422);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'], // কারণ mandatory
        ]);

        $settings = CanteenWalletController::tenantSettings($sale->tenant_id);
        $limitHours = $settings->void_time_limit_hours ?? 24;

        if ($sale->created_at->lt(now()->subHours($limitHours))) {
            return response()->json([
                'status' => 'error',
                'message' => "Void time limit ({$limitHours} hours) has passed.",
            ], 422);
        }

        $restored = 0.0;

        DB::transaction(function () use ($sale, $validated, $request, &$restored) {
            // Wallet balance restore (প্রতিটি wallet payment এ)
            foreach ($sale->payments()->where('payment_method', 'wallet')->get() as $payment) {
                if ($payment->wallet && $payment->amount > 0) {
                    CanteenWalletController::applyWalletCredit($payment->wallet, (float) $payment->amount, CanteenWalletTransaction::TXN_VOID_RESTORE, 'wallet', $sale->receipt_number);
                    $restored += (float) $payment->amount;
                }
            }

            CanteenSaleVoid::create([
                'tenant_id' => $sale->tenant_id,
                'pos_sale_id' => $sale->id,
                'reason' => $validated['reason'],
                'voided_by' => $request->user()->id,
                'wallet_restored' => $restored,
                'created_by' => $request->user()->id,
            ]);

            $sale->update(['status' => CanteenPosSale::STATUS_VOIDED]);
        });

        $this->ledger->safeReverseCanteenSale($sale->fresh(), 'void', $validated['reason'], $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Sale voided.' . ($restored > 0 ? " Wallet restored ৳" . number_format($restored, 2) . '.' : ''),
            'data' => $sale->fresh()->load('voidRecord'),
        ]);
    }

    /**
     * Receipt — Digital (verify QR সহ)।
     */
    public function showReceipt(Request $request, CanteenPosSale $sale): JsonResponse
    {
        if ($sale->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->receiptData($sale->load(['saleItems.item:id,name_bn,name_en,unit', 'saleItems.variant:id,variant_name', 'cashier:id,name_bn,name_en', 'wallet.student:id,student_id,name_bn,name_en'])),
        ]);
    }

    /**
     * Receipt QR verify — scan করলে receipt এর authenticity যাচাই।
     */
    public function verifyReceiptQr(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'receipt_number' => ['required', 'string', 'max:30'],
        ]);

        $sale = CanteenPosSale::where('tenant_id', $tenant->id)
            ->where('receipt_number', $validated['receipt_number'])
            ->first();

        if (! $sale) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid receipt — not found.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'valid' => true,
                'receipt_number' => $sale->receipt_number,
                'date' => $sale->created_at->format('d-m-Y H:i'),
                'total' => $sale->total_amount,
                'status' => $sale->status,
            ],
        ]);
    }

    // ── ২. Quick Sale Buttons (16-20 fast-moving item) ────────────

    public function indexQuickSale(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $buttons = CanteenQuickSaleButton::where('tenant_id', $tenant->id)
            ->with(['item:id,name_bn,name_en,student_price,photo_path,status,item_type,unit', 'variant:id,item_id,variant_name,price'])
            ->orderBy('display_order')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $buttons,
        ]);
    }

    public function storeQuickSaleButton(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'item_id' => ['required', 'uuid'],
            'variant_id' => ['nullable', 'uuid'],
            'display_order' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $item = CanteenItem::where('tenant_id', $tenant->id)
            ->where('id', $validated['item_id'])
            ->first();

        if (! $item) {
            return response()->json([
                'status' => 'error',
                'message' => 'Item not found.',
            ], 422);
        }

        // Maximum 16-20 button limit
        $count = CanteenQuickSaleButton::where('tenant_id', $tenant->id)->count();

        if ($count >= 20) {
            return response()->json([
                'status' => 'error',
                'message' => 'Quick sale button limit reached (maximum 20).',
            ], 422);
        }

        $button = CanteenQuickSaleButton::create($validated + [
            'tenant_id' => $tenant->id,
            'display_order' => $validated['display_order'] ?? $count + 1,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Quick sale button added.',
            'data' => $button->load(['item:id,name_bn,name_en,student_price,photo_path', 'variant:id,variant_name,price']),
        ], 201);
    }

    public function deleteQuickSaleButton(Request $request, CanteenQuickSaleButton $button): JsonResponse
    {
        if ($button->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $button->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Quick sale button removed.',
        ]);
    }

    // ── ৩. Dynamic QR (Mobile one-time, ৫ মিনিট validity) ────────

    /**
     * Student App থেকে Dynamic QR Generate (one-time use)।
     */
    public function generateDynamicQr(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'wallet_id' => ['required', 'uuid'],
        ]);

        $wallet = CanteenWallet::where('tenant_id', $tenant->id)
            ->where('id', $validated['wallet_id'])
            ->first();

        if (! $wallet || $wallet->status !== CanteenWallet::STATUS_ACTIVE) {
            return response()->json([
                'status' => 'error',
                'message' => 'Wallet not found or inactive.',
            ], 422);
        }

        $settings = CanteenWalletController::tenantSettings($tenant->id);
        $validityMinutes = $settings->qr_validity_minutes ?? 5;

        $token = CanteenDynamicQrToken::create([
            'tenant_id' => $tenant->id,
            'wallet_id' => $wallet->id,
            'token' => Str::random(48),
            'expires_at' => now()->addMinutes($validityMinutes),
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'data' => [
                'token' => $token->token,
                'expires_at' => $token->expires_at->format('d-m-Y H:i:s'),
                'validity_minutes' => $validityMinutes,
                'balance' => $wallet->balance,
            ],
        ], 201);
    }

    // ── helpers ───────────────────────────────────────────────────

    /**
     * Daily + category + time-based spending limit validation।
     */
    private function validateWalletSpend(CanteenWallet $wallet, float $amount, array $cart, float $creditLimit): ?string
    {
        $limits = CanteenWalletLimit::where('wallet_id', $wallet->id)->first();

        // Zero balance block: "Wallet Balance শেষ। অভিভাবককে জানান।"
        if ((float) $wallet->balance <= 0 && $amount > 0) {
            if ($creditLimit > 0 && ($amount - (float) $wallet->balance) <= $creditLimit) {
                // Credit Limit Allow (নির্দিষ্ট amount পর্যন্ত)
            } else {
                return 'Wallet Balance শেষ। অভিভাবককে জানান।';
            }
        } elseif ((float) $wallet->balance < $amount) {
            $shortage = $amount - (float) $wallet->balance;
            if ($creditLimit <= 0 || $shortage > $creditLimit) {
                return "Insufficient balance (৳" . number_format((float) $wallet->balance, 2) . "). Short ৳" . number_format($shortage, 2) . '.';
            }
        }

        // আজকের খরচ (purchase txn)
        $todaySpend = (float) CanteenWalletTransaction::where('wallet_id', $wallet->id)
            ->where('txn_type', CanteenWalletTransaction::TXN_PURCHASE)
            ->whereDate('created_at', today())
            ->sum(DB::raw('ABS(amount)'));

        if ($limits && $limits->daily_limit !== null) {
            if ($limits->emergency_override) {
                // Emergency এ Parent Override
            } elseif ($todaySpend + $amount > (float) $limits->daily_limit) {
                return 'Daily spending limit reached. প্রতিদিনের limit ৳' . number_format((float) $limits->daily_limit, 2) . '.';
            }
        }

        // Category limit (আজকের category-wise খরচ + এই cart)
        if ($limits && $limits->category_limits) {
            $categorySpend = $this->todayCategorySpend($wallet->id);

            foreach ($cart as $line) {
                $catKey = strtolower(str_replace(' ', '_', $line['item']->category?->name_en ?? ''));

                if (isset($limits->category_limits[$catKey])) {
                    $planned = $categorySpend[$catKey] ?? 0 + $line['line_total'];

                    if ($planned > (float) $limits->category_limits[$catKey]) {
                        return "Category limit exceeded for {$line['item']->category->name_en} (৳" . number_format($limits->category_limits[$catKey], 2) . '/day).';
                    }
                }
            }
        }

        // Time-based limit — কোন meal window এ আছি
        $nowTime = now()->format('H:i');

        foreach (self::MEAL_WINDOWS as $meal => [$from, $to]) {
            if ($nowTime >= $from && $nowTime <= $to) {
                if ($limits && $limits->time_limits && isset($limits->time_limits[$meal])) {
                    $mealLimit = $limits->time_limits[$meal];

                    if ($mealLimit !== null && $todaySpend + $amount > (float) $mealLimit) {
                        return ucfirst($meal) . " time spending limit reached (৳" . number_format($mealLimit, 2) . ').';
                    }
                }

                break;
            }
        }

        return null;
    }

    private function todayCategorySpend(string $walletId): array
    {
        $rows = CanteenWalletTransaction::where('wallet_id', $walletId)
            ->where('txn_type', CanteenWalletTransaction::TXN_PURCHASE)
            ->whereDate('created_at', today())
            ->get(['amount']);

        // sale item থেকে category breakdown
        $saleIds = CanteenPosSalePayment::where('wallet_id', $walletId)
            ->whereDate('created_at', today())
            ->pluck('pos_sale_id');

        if ($saleIds->isEmpty()) {
            return [];
        }

        return CanteenPosSaleItem::whereIn('pos_sale_id', $saleIds)
            ->join('canteen_items', 'canteen_items.id', '=', 'canteen_pos_sale_items.item_id')
            ->join('canteen_categories', 'canteen_categories.id', '=', 'canteen_items.category_id')
            ->selectRaw('LOWER(REPLACE(canteen_categories.name_en, \' \', \'_\')) as cat_key, SUM(canteen_pos_sale_items.line_total) as total')
            ->groupBy('cat_key')
            ->pluck('total', 'cat_key')
            ->toArray();
    }

    /**
     * Low / Zero balance alert — doc: threshold default ৳100, parent custom।
     */
    private function checkLowBalance(string $tenantId, CanteenWallet $wallet, CanteenWalletSetting $settings): void
    {
        $balance = (float) $wallet->balance;
        $limits = CanteenWalletLimit::where('wallet_id', $wallet->id)->first();
        $threshold = (float) ($limits?->low_balance_threshold ?? $settings->low_balance_threshold ?? 100);
        $studentId = $wallet->student_id;

        $variables = [
            'student_name' => $wallet->holder_name,
            'balance' => number_format($balance, 2),
            'threshold' => number_format($threshold, 2),
        ];

        if ($balance <= 0) {
            // Zero Balance হলে Special Alert
            $this->notifications->trigger($tenantId, 'canteen.wallet.zero_balance', $variables, $studentId ? ['student_ids' => [$studentId]] : []);

            return;
        }

        if ($balance <= $threshold) {
            // Frequency: once / every_txn / daily
            $frequency = $settings->low_balance_frequency ?? 'once';

            if ($frequency === 'once' && $studentId) {
                $already = CanteenWalletTransaction::where('wallet_id', $wallet->id)->exists() && $this->alreadyLowBalanceAlerted($wallet);
                if ($already) {
                    return;
                }
            }

            $this->notifications->trigger($tenantId, 'canteen.wallet.low_balance', $variables, $studentId ? ['student_ids' => [$studentId]] : []);
        }
    }

    private function alreadyLowBalanceAlerted(CanteenWallet $wallet): bool
    {
        // আগেই low balance alert গেছে কিনা — notification log থেকে
        return \App\Models\SystemNotification::where('event_key', 'canteen.wallet.low_balance')
            ->whereDate('created_at', '>=', today())
            ->exists() && $wallet->transactions()->count() > 1;
    }

    /**
     * Auto Recharge — balance trigger এর নিচে গেলে configured amount add।
     */
    private function tryAutoRecharge(string $tenantId, CanteenWallet $wallet): void
    {
        $auto = $wallet->autoRecharge()->where('is_enabled', true)->first();

        if (! $auto) {
            return;
        }

        if ((float) $wallet->balance >= (float) $auto->trigger_below) {
            return;
        }

        DB::transaction(function () use ($auto, $wallet, $tenantId) {
            $wallet->refresh();

            if ((float) $wallet->balance >= (float) $auto->trigger_below) {
                return; // double-check
            }

            \App\Models\CanteenWalletRecharge::create([
                'tenant_id' => $tenantId,
                'wallet_id' => $wallet->id,
                'amount' => $auto->recharge_amount,
                'payment_method' => $auto->source === 'saved_card' ? 'card' : 'bkash',
                'source' => 'auto',
                'recharged_by' => $auto->configured_by,
            ]);

            CanteenWalletController::applyWalletCredit($wallet, (float) $auto->recharge_amount, CanteenWalletTransaction::TXN_RECHARGE, $auto->source === 'saved_card' ? 'card' : 'bkash');
        });

        // Auto Recharge হলে Notification যাবে
        $this->notifications->trigger($tenantId, 'canteen.wallet.auto_recharged', [
            'student_name' => $wallet->holder_name,
            'amount' => number_format((float) $auto->recharge_amount, 2),
            'balance' => number_format((float) $wallet->fresh()->balance, 2),
        ], $wallet->student_id ? ['student_ids' => [$wallet->student_id]] : []);
    }

    /**
     * Student Health Record এর Allergy এর সাথে cart এর item allergen match।
     */
    private function checkAllergens(string $studentId, array $cart): array
    {
        $student = Student::find($studentId);

        if (! $student) {
            return [];
        }

        $keywordMap = [
            'gluten' => ['gluten', 'wheat', 'গম'],
            'dairy' => ['milk', 'dairy', 'lactose', 'দুধ'],
            'eggs' => ['egg', 'ডিম'],
            'nuts' => ['nut', 'peanut', 'cashew', 'almond', 'বাদাম'],
            'fish_seafood' => ['fish', 'seafood', 'shrimp', 'prawn', 'মাছ', 'চিংড়ি'],
            'soy' => ['soy', 'soya', 'সয়া'],
            'sesame' => ['sesame', 'তিল'],
        ];

        $allergies = Allergy::where('student_id', $studentId)
            ->where('is_active', true)
            ->get();

        if ($allergies->isEmpty()) {
            return [];
        }

        $warnings = [];

        foreach ($cart as $line) {
            foreach ($line['item']->allergens as $itemAllergen) {
                $keywords = $itemAllergen->allergen === 'custom'
                    ? [mb_strtolower($itemAllergen->custom_name ?? '')]
                    : ($keywordMap[$itemAllergen->allergen] ?? []);

                foreach ($allergies as $allergy) {
                    $haystack = mb_strtolower(($allergy->allergy_name ?? '') . ' ' . ($allergy->allergy_type ?? ''));

                    foreach ($keywords as $keyword) {
                        if ($keyword !== '' && str_contains($haystack, $keyword)) {
                            $warnings[] = [
                                'item' => $line['item']->name_bn,
                                'allergen' => $itemAllergen->allergen === 'custom' ? $itemAllergen->custom_name : $itemAllergen->allergen,
                                'student_allergy' => $allergy->allergy_name,
                                'severity' => $allergy->severity,
                            ];

                            break 2;
                        }
                    }
                }
            }
        }

        return $warnings;
    }

    /**
     * Digital Receipt data — doc অনুযায়ী সব তথ্য + verify QR।
     */
    private function receiptData(CanteenPosSale $sale): array
    {
        return [
            'receipt_number' => $sale->receipt_number,
            'date_time' => $sale->created_at->format('d-m-Y h:i A'),
            'cashier_name' => $sale->cashier?->name_bn ?? $sale->cashier?->name_en,
            'customer' => $sale->wallet ? [
                'name' => $sale->wallet->holder_name,
                'student_id' => $sale->wallet->student?->student_id,
                'wallet_id' => $sale->wallet->wallet_id,
            ] : ['name' => $sale->customer_name ?? 'Anonymous'],
            'items' => $sale->saleItems->map(fn ($li) => [
                'name' => $li->item?->name_bn,
                'variant' => $li->variant?->variant_name,
                'quantity' => $li->quantity,
                'unit_price' => $li->unit_price,
                'total' => $li->line_total,
            ]),
            'subtotal' => $sale->subtotal,
            'discount' => $sale->discount,
            'tax' => $sale->tax,
            'total' => $sale->total_amount,
            'payment_method' => $sale->payment_method,
            'amount_paid' => $sale->wallet_paid + $sale->cash_paid,
            'change' => $sale->change_given,
            'wallet_balance_after' => $sale->wallet?->fresh()->balance,
            'status' => $sale->status,
            'verify_qr' => 'RCPVERIFY:' . $sale->receipt_number,
        ];
    }
}
