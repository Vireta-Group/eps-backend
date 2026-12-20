<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CanteenAutoRechargeSetting;
use App\Models\CanteenWallet;
use App\Models\CanteenWalletLimit;
use App\Models\CanteenWalletRecharge;
use App\Models\CanteenWalletRefund;
use App\Models\CanteenWalletSetting;
use App\Models\CanteenWalletTransaction;
use App\Models\Student;
use App\Models\User;
use App\Services\Notifications\NotificationEngine;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

#[Group('Canteen Management')]
class CanteenWalletController extends Controller
{
    public function __construct(protected NotificationEngine $notifications) {}

    // ── ১. Wallet List / Lookup ──────────────────────────────────

    public function indexWallets(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $wallets = CanteenWallet::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->when($request->query('holder_type'), function ($q, $type) {
                $q->when($type === 'student', fn ($w) => $w->whereNotNull('student_id'))
                    ->when($type === 'staff', fn ($w) => $w->whereNotNull('user_id'));
            })
            ->when($request->query('low_balance'), function ($q) use ($request) {
                $settings = CanteenWalletSetting::where('tenant_id', $request->user()->tenant->id)->first();
                $threshold = $settings?->low_balance_threshold ?? 100;
                $q->where('balance', '<=', $threshold);
            })
            ->when($request->query('search'), function ($q, $search) {
                $q->where(function ($w) use ($search) {
                    $w->where('wallet_id', 'ilike', "%{$search}%")
                        ->orWhere('card_number', 'ilike', "%{$search}%")
                        ->orWhereHas('student', fn ($sq) => $sq->where('student_id', 'ilike', "%{$search}%")
                            ->orWhere('name_bn', 'ilike', "%{$search}%")
                            ->orWhere('name_en', 'ilike', "%{$search}%"));
                });
            })
            ->with(['student:id,student_id,name_bn,name_en', 'user:id,name_bn,name_en'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $wallets,
        ]);
    }

    public function showWallet(Request $request, CanteenWallet $wallet): JsonResponse
    {
        if ($wallet->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $wallet->load([
                'student:id,student_id,name_bn,name_en',
                'user:id,name_bn,name_en',
                'limits',
                'autoRecharge',
            ]),
        ]);
    }

    /**
     * Wallet QR বা Student ID দিয়ে lookup (cashier scan এর পরে balance দেখাবে)।
     */
    public function lookupWallet(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'qr_code' => ['required_without_all:wallet_id,student_id,student_code', 'nullable', 'string', 'max:100'],
            'wallet_id' => ['required_without_all:qr_code,student_id,student_code', 'nullable', 'string', 'max:30'],
            'student_id' => ['required_without_all:qr_code,wallet_id,student_code', 'nullable', 'uuid'],
            'student_code' => ['required_without_all:qr_code,wallet_id,student_id', 'nullable', 'string', 'max:50'],
        ]);

        $wallet = CanteenWallet::where('tenant_id', $tenant->id)
            ->when($validated['wallet_id'] ?? null, fn ($q, $id) => $q->where('wallet_id', $id))
            ->when($validated['student_id'] ?? null, fn ($q, $id) => $q->where('student_id', $id))
            ->when($validated['student_code'] ?? null, function ($q, $code) {
                $student = Student::where('tenant_id', $tenant->id)
                    ->where('student_id', $code)
                    ->first();
                $q->when($student, fn ($w) => $w->where('student_id', $student->id))
                    ->when(! $student, fn ($w) => $w->whereRaw('1=0'));
            })
            ->when($validated['qr_code'] ?? null, function ($q, $qr) {
                // Static wallet QR: "EPS-WLT-xxxx" format, নাহলে dynamic token
                $q->where(function ($w) use ($qr) {
                    $w->where('wallet_id', $qr);
                    $token = \App\Models\CanteenDynamicQrToken::where('token', $qr)
                        ->whereNull('used_at')
                        ->where('expires_at', '>', now())
                        ->first();
                    if ($token) {
                        $w->orWhere('id', $token->wallet_id);
                    }
                });
            })
            ->with(['student:id,student_id,name_bn,name_en', 'user:id,name_bn,name_en', 'limits'])
            ->first();

        if (! $wallet) {
            return response()->json([
                'status' => 'error',
                'message' => 'Wallet not found for this QR / ID.',
            ], 404);
        }

        if ($wallet->status !== CanteenWallet::STATUS_ACTIVE) {
            return response()->json([
                'status' => 'error',
                'message' => "Wallet is {$wallet->status}.",
                'data' => $wallet->only(['wallet_id', 'status']),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => $wallet,
        ]);
    }

    /**
     * Student বা Staff এর wallet স্বয়ংক্রিয়ভাবে তৈরি (doc: "Digital Wallet স্বয়ংক্রিয়ভাবে তৈরি হবে")।
     */
    public function ensureWallet(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required_without:user_id', 'nullable', 'uuid'],
            'user_id' => ['required_without:student_id', 'nullable', 'uuid'],
        ]);

        $wallet = $this->getOrCreateWallet($tenant->id, $validated['student_id'] ?? null, $validated['user_id'] ?? null, $request->user()->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Wallet ready.',
            'data' => $wallet->load(['student:id,student_id,name_bn,name_en', 'user:id,name_bn,name_en']),
        ]);
    }

    /**
     * Wallet statement — সব transaction ledger।
     */
    public function walletStatement(Request $request, CanteenWallet $wallet): JsonResponse
    {
        if ($wallet->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $transactions = $wallet->transactions()
            ->when($request->query('txn_type'), fn ($q, $type) => $q->where('txn_type', $type))
            ->orderByDesc('created_at')
            ->paginate($request->query('per_page', 25));

        return response()->json([
            'status' => 'success',
            'data' => [
                'wallet' => $wallet->only(['id', 'wallet_id', 'balance', 'status', 'last_transaction_at']),
                'transactions' => $transactions,
            ],
        ]);
    }

    // ── ২. Recharge ──────────────────────────────────────────────

    /**
     * Counter (cash) / Online (parent) / Bulk (admin) recharge।
     * Recharge হলে Student ও Parent কে Notification + balance update।
     */
    public function recharge(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'wallet_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['required', Rule::in(CanteenWalletRecharge::METHODS)],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'source' => ['nullable', Rule::in(CanteenWalletRecharge::SOURCES)],
        ]);

        $wallet = CanteenWallet::where('tenant_id', $tenant->id)
            ->where('id', $validated['wallet_id'])
            ->first();

        if (! $wallet) {
            return response()->json([
                'status' => 'error',
                'message' => 'Wallet not found.',
            ], 422);
        }

        if ($wallet->status !== CanteenWallet::STATUS_ACTIVE) {
            return response()->json([
                'status' => 'error',
                'message' => "Wallet is {$wallet->status} — cannot recharge.",
            ], 422);
        }

        $settings = $this->tenantSettings($tenant->id);

        // Minimum / Maximum Recharge Amount validation
        if ($validated['amount'] < (float) $settings->min_recharge) {
            return response()->json([
                'status' => 'error',
                'message' => "Minimum recharge amount is ৳{$settings->min_recharge}.",
            ], 422);
        }

        if ($validated['amount'] > (float) $settings->max_recharge) {
            return response()->json([
                'status' => 'error',
                'message' => "Maximum recharge amount is ৳{$settings->max_recharge}.",
            ], 422);
        }

        $result = DB::transaction(function () use ($validated, $wallet, $tenant, $request) {
            $recharge = CanteenWalletRecharge::create([
                'tenant_id' => $tenant->id,
                'wallet_id' => $wallet->id,
                'amount' => $validated['amount'],
                'payment_method' => $validated['payment_method'],
                'reference_no' => $validated['reference_no'] ?? null,
                'source' => $validated['source'] ?? 'counter',
                'recharged_by' => $request->user()->id,
                'created_by' => $request->user()->id,
            ]);

            $this->applyWalletCredit($wallet, (float) $validated['amount'], CanteenWalletTransaction::TXN_RECHARGE, $validated['payment_method'], $recharge->id);

            return $recharge;
        });

        $holderName = $wallet->holder_name;

        // Student ও Parent কে Notification
        $this->notifications->trigger($tenant->id, 'canteen.wallet.recharged', [
            'student_name' => $holderName,
            'amount' => number_format((float) $validated['amount'], 2),
            'balance' => number_format((float) $wallet->fresh()->balance, 2),
        ], $wallet->student_id ? ['student_ids' => [$wallet->student_id]] : []);

        return response()->json([
            'status' => 'success',
            'message' => 'Wallet recharged.',
            'data' => [
                'recharge' => $result,
                'new_balance' => $wallet->fresh()->balance,
            ],
        ], 201);
    }

    // ── ৩. Auto Recharge Setup ───────────────────────────────────

    /**
     * Parent Auto Recharge Configure: Balance ৳100 এর নিচে গেলে ৳500 add।
     */
    public function setupAutoRecharge(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'wallet_id' => ['required', 'uuid'],
            'trigger_below' => ['required', 'numeric', 'min:0'],
            'recharge_amount' => ['required', 'numeric', 'min:0'],
            'source' => ['nullable', Rule::in(CanteenAutoRechargeSetting::SOURCES)],
            'is_enabled' => ['nullable', 'boolean'],
        ]);

        $wallet = CanteenWallet::where('tenant_id', $tenant->id)
            ->where('id', $validated['wallet_id'])
            ->first();

        if (! $wallet) {
            return response()->json([
                'status' => 'error',
                'message' => 'Wallet not found.',
            ], 422);
        }

        $setting = CanteenAutoRechargeSetting::updateOrCreate(
            ['wallet_id' => $wallet->id],
            [
                'tenant_id' => $tenant->id,
                'trigger_below' => $validated['trigger_below'],
                'recharge_amount' => $validated['recharge_amount'],
                'source' => $validated['source'] ?? 'bkash_autopay',
                'is_enabled' => $validated['is_enabled'] ?? true,
                'configured_by' => $request->user()->id,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Auto recharge configured.',
            'data' => $setting->fresh(),
        ]);
    }

    // ── ৪. Spending Limits ───────────────────────────────────────

    /**
     * Parent প্রতিদিনের / category / time-based spending limit set করতে পারবে।
     */
    public function setLimits(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'wallet_id' => ['required', 'uuid'],
            'daily_limit' => ['nullable', 'numeric', 'min:0'],
            'category_limits' => ['nullable', 'array'],
            'category_limits.*' => ['numeric', 'min:0'],
            'time_limits' => ['nullable', 'array'],
            'time_limits.*' => ['nullable', 'numeric', 'min:0'],
            'low_balance_threshold' => ['nullable', 'numeric', 'min:0'], // Parent custom
            'purchase_blocked_outside_time' => ['nullable', 'boolean'],
            'emergency_override' => ['nullable', 'boolean'],
        ]);

        $wallet = CanteenWallet::where('tenant_id', $tenant->id)
            ->where('id', $validated['wallet_id'])
            ->first();

        if (! $wallet) {
            return response()->json([
                'status' => 'error',
                'message' => 'Wallet not found.',
            ], 422);
        }

        $limits = CanteenWalletLimit::updateOrCreate(
            ['wallet_id' => $wallet->id],
            $validated + [
                'tenant_id' => $tenant->id,
                'set_by' => $request->user()->id,
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Spending limits saved.',
            'data' => $limits->fresh(),
        ]);
    }

    // ── ৫. Wallet Refund (TC / Year-end / Close / Error) ─────────

    /**
     * Refund Request — Admin approve করবে।
     */
    public function storeRefundRequest(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'wallet_id' => ['required', 'uuid'],
            'reason' => ['required', Rule::in(CanteenWalletRefund::REASONS)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $wallet = CanteenWallet::where('tenant_id', $tenant->id)
            ->where('id', $validated['wallet_id'])
            ->first();

        if (! $wallet) {
            return response()->json([
                'status' => 'error',
                'message' => 'Wallet not found.',
            ], 422);
        }

        $pending = $wallet->refunds()->where('status', CanteenWalletRefund::STATUS_PENDING)->exists();

        if ($pending) {
            return response()->json([
                'status' => 'error',
                'message' => 'A pending refund request already exists for this wallet.',
            ], 422);
        }

        $refund = CanteenWalletRefund::create([
            'tenant_id' => $tenant->id,
            'wallet_id' => $wallet->id,
            'reason' => $validated['reason'],
            'requested_amount' => $wallet->balance, // current balance
            'status' => CanteenWalletRefund::STATUS_PENDING,
            'notes' => $validated['notes'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Refund request submitted for admin approval.',
            'data' => $refund,
        ], 201);
    }

    public function indexRefunds(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $refunds = CanteenWalletRefund::where('tenant_id', $tenant->id)
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->with(['wallet:id,wallet_id,balance,student_id,user_id', 'wallet.student:id,student_id,name_bn,name_en'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $refunds,
        ]);
    }

    /**
     * Admin approve — Refund Amount Calculate: current balance, pending transactions বাদ দিয়ে।
     */
    public function approveRefund(Request $request, CanteenWalletRefund $refund): JsonResponse
    {
        if ($refund->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($refund->status !== CanteenWalletRefund::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending refund requests can be approved.',
            ], 422);
        }

        $validated = $request->validate([
            'refund_method' => ['required', Rule::in(CanteenWalletRefund::METHODS)],
            'refunded_amount' => ['nullable', 'numeric', 'min:0'], // override হলে
        ]);

        $wallet = $refund->wallet;

        // Pending purchase বাদ দিয়ে refundable amount
        $pendingHold = 0; // POS sale ইনস্ট্যান্ট settle হয়, তাই current balance-ই refundable
        $refundable = (float) $validated['refunded_amount'] ?? max(0, (float) $wallet->balance - $pendingHold);

        $refund->update([
            'status' => CanteenWalletRefund::STATUS_APPROVED,
            'refund_method' => $validated['refund_method'],
            'refunded_amount' => $refundable,
            'approved_by' => $request->user()->id,
            'approved_at' => now(),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Refund approved.',
            'data' => $refund->fresh(),
        ]);
    }

    /**
     * Refund paid — Wallet Balance শূন্য, Status Closed, Notification + history।
     */
    public function payRefund(Request $request, CanteenWalletRefund $refund): JsonResponse
    {
        if ($refund->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($refund->status !== CanteenWalletRefund::STATUS_APPROVED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Refund must be approved before payment.',
            ], 422);
        }

        $wallet = $refund->wallet;
        $studentId = $wallet->student_id;

        DB::transaction(function () use ($refund, $wallet, $request) {
            // Wallet balance শূন্য হবে
            if ((float) $wallet->balance > 0) {
                $this->applyWalletDebit($wallet, (float) $wallet->balance, CanteenWalletTransaction::TXN_REFUND, $refund->refund_method, $refund->id);
            }

            $wallet->update([
                'balance' => 0,
                'status' => CanteenWallet::STATUS_CLOSED, // Wallet Status Closed হবে
                'last_transaction_at' => now(),
            ]);

            $refund->update(['status' => CanteenWalletRefund::STATUS_PAID, 'paid_at' => now()]);
        });

        // Notification যাবে
        $this->notifications->trigger($refund->tenant_id, 'canteen.wallet.refunded', [
            'student_name' => $wallet->holder_name,
            'amount' => number_format((float) $refund->refunded_amount, 2),
            'method' => $refund->refund_method,
        ], $studentId ? ['student_ids' => [$studentId]] : []);

        return response()->json([
            'status' => 'success',
            'message' => 'Refund paid — wallet closed.',
            'data' => $refund->fresh(),
        ]);
    }

    // ── ৬. Wallet Settings (tenant config) ───────────────────────

    public function showSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        return response()->json([
            'status' => 'success',
            'data' => $this->tenantSettings($tenant->id),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'min_recharge' => ['sometimes', 'required', 'numeric', 'min:0'],
            'max_recharge' => ['sometimes', 'required', 'numeric', 'min:0'],
            'low_balance_threshold' => ['sometimes', 'required', 'numeric', 'min:0'],
            'low_balance_frequency' => ['sometimes', 'required', Rule::in(CanteenWalletSetting::FREQUENCIES)],
            'credit_limit_allowed' => ['sometimes', 'required', 'numeric', 'min:0'],
            'staff_override_allowed' => ['sometimes', 'required', 'boolean'],
            'void_time_limit_hours' => ['sometimes', 'required', 'integer', 'min:1'],
            'receipt_print_default' => ['sometimes', 'required', 'boolean'],
            'qr_validity_minutes' => ['sometimes', 'required', 'integer', 'min:1'],
            'rush_hour_active' => ['sometimes', 'required', 'boolean'],
        ]);

        $settings = $this->tenantSettings($tenant->id);
        $settings->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Canteen wallet settings updated.',
            'data' => $settings->fresh(),
        ]);
    }

    // ── helpers (POS controller ও ব্যবহার করে) ────────────────────

    /**
     * Wallet খুঁজে না পেলে স্বয়ংক্রিয়ভাবে তৈরি করে।
     */
    public static function getOrCreateWallet(string $tenantId, ?string $studentId, ?string $userId, ?string $createdBy = null): CanteenWallet
    {
        $wallet = CanteenWallet::when($studentId, fn ($q) => $q->where('student_id', $studentId))
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->first();

        if ($wallet) {
            return $wallet;
        }

        return CanteenWallet::create([
            'tenant_id' => $tenantId,
            'wallet_id' => 'WLT-' . strtoupper(Str::random(8)),
            'student_id' => $studentId,
            'user_id' => $userId,
            'balance' => 0,
            'status' => CanteenWallet::STATUS_ACTIVE,
            'created_by' => $createdBy,
        ]);
    }

    public static function tenantSettings(string $tenantId): CanteenWalletSetting
    {
        return CanteenWalletSetting::firstOrCreate(
            ['tenant_id' => $tenantId],
            ['created_by' => null]
        );
    }

    /**
     * Credit transaction apply (balance + amount, ledger entry)।
     */
    public static function applyWalletCredit(CanteenWallet $wallet, float $amount, string $txnType, ?string $method = null, ?string $referenceNo = null): void
    {
        $wallet->refresh();
        $newBalance = (float) $wallet->balance + $amount;

        $wallet->update(['balance' => $newBalance, 'last_transaction_at' => now()]);

        CanteenWalletTransaction::create([
            'tenant_id' => $wallet->tenant_id,
            'wallet_id' => $wallet->id,
            'txn_type' => $txnType,
            'amount' => $amount,
            'balance_after' => $newBalance,
            'payment_method' => $method,
            'reference_no' => $referenceNo,
        ]);
    }

    /**
     * Debit transaction apply (balance - amount, ledger entry)।
     */
    public static function applyWalletDebit(CanteenWallet $wallet, float $amount, string $txnType, ?string $method = null, ?string $referenceNo = null): void
    {
        $wallet->refresh();
        $newBalance = round((float) $wallet->balance - $amount, 2);

        $wallet->update(['balance' => $newBalance, 'last_transaction_at' => now()]);

        CanteenWalletTransaction::create([
            'tenant_id' => $wallet->tenant_id,
            'wallet_id' => $wallet->id,
            'txn_type' => $txnType,
            'amount' => -$amount,
            'balance_after' => $newBalance,
            'payment_method' => $method,
            'reference_no' => $referenceNo,
        ]);
    }
}
