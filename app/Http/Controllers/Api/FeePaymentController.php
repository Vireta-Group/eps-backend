<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeePayment;
use App\Services\Fee\PaymentService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Fee Management', description: 'Payment collection, receipts, and online payments.', weight: 73)]
class FeePaymentController extends Controller
{
    public function __construct(private PaymentService $payments)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['nullable', 'uuid'],
            'method' => ['nullable', 'in:cash,bkash,nagad,card,bank_transfer,cheque'],
            'channel' => ['nullable', 'in:counter,online,bank'],
            'status' => ['nullable', 'in:pending,confirmed,failed,cancelled'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = FeePayment::where('tenant_id', $tenant->id)
            ->with(['student:id,tenant_id,student_id,name_en,name_bn', 'allocations.bill:id,bill_number,bill_month,bill_year,due_amount']);

        if ($validated['student_id'] ?? null) {
            $query->where('student_id', $validated['student_id']);
        }

        if ($validated['method'] ?? null) {
            $query->where('payment_method', $validated['method']);
        }

        if ($validated['channel'] ?? null) {
            $query->where('payment_channel', $validated['channel']);
        }

        if ($validated['status'] ?? null) {
            $query->where('status', $validated['status']);
        }

        if ($validated['date_from'] ?? null) {
            $query->whereDate('paid_at', '>=', $validated['date_from']);
        }

        if ($validated['date_to'] ?? null) {
            $query->whereDate('paid_at', '<=', $validated['date_to']);
        }

        $payments = $query->orderByDesc('created_at')->paginate($validated['per_page'] ?? 25);

        return response()->json([
            'status' => 'success',
            'data' => $payments,
        ]);
    }

    public function show(Request $request, FeePayment $payment): JsonResponse
    {
        if ($payment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $payment->load(['student:id,tenant_id,student_id,name_en,name_bn', 'allocations.bill.items']),
        ]);
    }

    /**
     * Counter cash payment (multiple bills together, partial payment, change calculation).
     */
    public function payCounter(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'in:cash,bkash,nagad,card,bank_transfer,cheque'],
            'bill_ids' => ['nullable', 'array'],
            'bill_ids.*' => ['uuid'],
            'allocations' => ['nullable', 'array'], // required when allocation_method = manual
            'allocations.*.bill_id' => ['required_with:allocations', 'uuid'],
            'allocations.*.amount' => ['required_with:allocations', 'numeric', 'min:0'],
            'cash_tendered' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $payment = $this->payments->collectCounterPayment(
                $tenant->id,
                $validated['student_id'],
                (float) $validated['amount'],
                $validated['payment_method'],
                $request->user()->id,
                $validated['bill_ids'] ?? null,
                $validated['allocations'] ?? null,
                isset($validated['cash_tendered']) ? (float) $validated['cash_tendered'] : null,
                $validated['notes'] ?? null
            );
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Payment failed.',
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Payment recorded. Receipt generated.',
            'data' => [
                'payment' => $payment,
                'receipt' => $this->payments->buildReceipt($payment),
            ],
        ], 201);
    }

    /**
     * Record an online payment attempt (bKash / Nagad / Card via SSLCOMMERZ).
     */
    public function payOnline(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', 'in:bkash,nagad,card'],
            'transaction_id' => ['nullable', 'string', 'max:100'],
            'gateway_reference' => ['nullable', 'string', 'max:100'],
            'bill_ids' => ['nullable', 'array'],
            'bill_ids.*' => ['uuid'],
        ]);

        try {
            $payment = $this->payments->recordOnlinePayment(
                $tenant->id,
                $validated['student_id'],
                (float) $validated['amount'],
                $validated['payment_method'],
                $request->user()->id,
                $validated['transaction_id'] ?? null,
                $validated['bill_ids'] ?? null,
                $validated['gateway_reference'] ?? null
            );
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => 'Payment initiation failed.',
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Online payment recorded as pending. Confirm after gateway verification (OTP / 3D Secure).',
            'data' => $payment,
        ], 201);
    }

    /**
     * Confirm an online payment (gateway success callback).
     */
    public function confirmOnline(Request $request, FeePayment $payment): JsonResponse
    {
        if ($payment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'transaction_id' => ['nullable', 'string', 'max:100'],
        ]);

        if ($validated['transaction_id'] ?? null) {
            $payment->update(['transaction_id' => $validated['transaction_id']]);
        }

        try {
            $payment = $this->payments->confirmOnlinePayment($payment, $request->user()->id);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Payment confirmed and applied to bills.',
            'data' => [
                'payment' => $payment,
                'receipt' => $this->payments->buildReceipt($payment),
            ],
        ]);
    }

    /**
     * Mark online payment as failed (retry by creating a new payment).
     */
    public function failOnline(Request $request, FeePayment $payment): JsonResponse
    {
        if ($payment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        try {
            $payment = $this->payments->failOnlinePayment($payment);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Payment marked as failed. A new payment can be initiated for retry.',
            'data' => $payment,
        ]);
    }

    /**
     * Bank transfer manual verification (Admin Verify করবে).
     */
    public function verifyBankTransfer(Request $request, FeePayment $payment): JsonResponse
    {
        if ($payment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'payment_reference' => ['required', 'string', 'max:100'],
        ]);

        $payment->update(['gateway_reference' => $validated['payment_reference']]);

        try {
            $payment = $this->payments->verifyBankTransfer($payment, $request->user()->id);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bank transfer verified. Payment confirmed.',
            'data' => [
                'payment' => $payment,
                'receipt' => $this->payments->buildReceipt($payment),
            ],
        ]);
    }

    /**
     * Receipt (full structured data; supports A4/half/thermal/email/SMS formats client-side).
     */
    public function receipt(Request $request, FeePayment $payment): JsonResponse
    {
        if ($payment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($payment->status !== FeePayment::STATUS_CONFIRMED) {
            return response()->json([
                'status' => 'error',
                'message' => 'Receipt is only available for confirmed payments.',
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->payments->buildReceipt($payment),
        ]);
    }

    /**
     * Issue a duplicate receipt (কারণসহ).
     */
    public function duplicateReceipt(Request $request, FeePayment $payment): JsonResponse
    {
        if ($payment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string'],
        ]);

        try {
            $payment = $this->payments->issueDuplicateReceipt($payment, $validated['reason'], $request->user()->id);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Duplicate receipt issued.',
            'data' => [
                'payment' => $payment,
                'receipt' => $this->payments->buildReceipt($payment),
            ],
        ]);
    }

    /**
     * Cancel a payment with mandatory reason (reverses bill updates).
     */
    public function cancel(Request $request, FeePayment $payment): JsonResponse
    {
        if ($payment->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string'],
        ]);

        try {
            $payment = $this->payments->cancelPayment($payment, $validated['reason'], $request->user()->id);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Payment cancelled. Bill statuses reversed.',
            'data' => $payment,
        ]);
    }
}
