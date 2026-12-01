<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeeRefund;
use App\Models\Student;
use App\Services\Fee\RefundService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Fee Management', description: 'TC, overpayment, and security deposit refunds.', weight: 75)]
class FeeRefundController extends Controller
{
    public function __construct(private RefundService $refunds)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'status' => ['nullable', 'in:requested,approved,rejected,paid,cancelled'],
            'refund_type' => ['nullable', 'in:tc,overpayment,security_deposit'],
            'student_id' => ['nullable', 'uuid'],
        ]);

        $refunds = FeeRefund::where('tenant_id', $tenant->id)
            ->with('student:id,tenant_id,student_id,name_en,name_bn')
            ->when($validated['status'] ?? null, fn ($q) => $q->where('status', $validated['status']))
            ->when($validated['refund_type'] ?? null, fn ($q) => $q->where('refund_type', $validated['refund_type']))
            ->when($validated['student_id'] ?? null, fn ($q) => $q->where('student_id', $validated['student_id']))
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'status' => 'success',
            'data' => $refunds,
        ]);
    }

    public function show(Request $request, FeeRefund $refund): JsonResponse
    {
        if ($refund->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $refund->load('student:id,tenant_id,student_id,name_en,name_bn'),
        ]);
    }

    /**
     * TC refund: calculate and create refund request
     * (Advance Fee + Security Deposit − Outstanding − Fines − Damage − Penalty).
     */
    public function tcRefund(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'extra_deductions' => ['nullable', 'array'],
            'extra_deductions.*.reason' => ['required_with:extra_deductions', 'string'],
            'extra_deductions.*.amount' => ['required_with:extra_deductions', 'numeric', 'min:0'],
            'notice_period_given' => ['nullable', 'boolean'],
            'reason' => ['nullable', 'string'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        $calculation = $this->refunds->calculateTcRefund(
            $student,
            $validated['extra_deductions'] ?? [],
            $validated['notice_period_given'] ?? true
        );

        $refund = $this->refunds->createRefund(
            $student,
            FeeRefund::TYPE_TC,
            $calculation,
            $request->user()->id,
            $validated['reason'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => 'TC refund calculated and requested. awaiting approval.',
            'data' => [
                'calculation' => $calculation,
                'refund' => $refund,
            ],
        ], 201);
    }

    /**
     * Overpayment refund (credit balance refund request).
     */
    public function overpaymentRefund(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'amount' => ['nullable', 'numeric', 'min:0'], // defaults to full credit balance
            'reason' => ['nullable', 'string'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        $credit = $this->refunds->calculateOverpayment($student);

        if ($credit <= 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'No overpayment credit balance found for this student.',
            ], 422);
        }

        $amount = isset($validated['amount']) ? min((float) $validated['amount'], $credit) : $credit;

        $calculation = [
            'gross_amount' => $amount,
            'deductions' => [],
            'net_amount' => $amount,
        ];

        $refund = $this->refunds->createRefund(
            $student,
            FeeRefund::TYPE_OVERPAYMENT,
            $calculation,
            $request->user()->id,
            $validated['reason'] ?? 'Overpayment credit balance refund'
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Overpayment refund requested.',
            'data' => [
                'credit_balance' => $credit,
                'refund' => $refund,
            ],
        ], 201);
    }

    /**
     * Security deposit refund (TC / Graduation) with deductions.
     */
    public function securityDepositRefund(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'student_id' => ['required', 'uuid'],
            'deductions' => ['nullable', 'array'],
            'deductions.*.reason' => ['required_with:deductions', 'string'],
            'deductions.*.amount' => ['required_with:deductions', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string'],
        ]);

        $student = Student::where('tenant_id', $tenant->id)->where('id', $validated['student_id'])->firstOrFail();

        $ledger = $this->refunds->securityDepositLedger($student);

        if ($ledger['balance'] <= 0) {
            return response()->json([
                'status' => 'error',
                'message' => 'No security deposit balance found.',
                'data' => $ledger,
            ], 422);
        }

        $deductions = array_values(array_filter(($validated['deductions'] ?? []), fn ($d) => (float) $d['amount'] > 0));
        $net = round(max($ledger['balance'] - collect($deductions)->sum('amount'), 0), 2);

        $calculation = [
            'gross_amount' => $ledger['balance'],
            'deductions' => $deductions,
            'net_amount' => $net,
        ];

        $refund = $this->refunds->createRefund(
            $student,
            FeeRefund::TYPE_SECURITY_DEPOSIT,
            $calculation,
            $request->user()->id,
            $validated['reason'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Security deposit refund requested. Ledger will close after payment.',
            'data' => [
                'ledger' => $ledger,
                'refund' => $refund,
            ],
        ], 201);
    }

    /**
     * Approve refund (Accountant → Admin → Principal workflow by role).
     */
    public function approve(Request $request, FeeRefund $refund): JsonResponse
    {
        if ($refund->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        try {
            $refund = $this->refunds->approve($refund, $request->user()->id);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Refund approved.',
            'data' => $refund,
        ]);
    }

    /**
     * Reject refund with mandatory reason.
     */
    public function reject(Request $request, FeeRefund $refund): JsonResponse
    {
        if ($refund->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string'],
        ]);

        try {
            $refund = $this->refunds->reject($refund, $validated['reason'], $request->user()->id);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Refund rejected.',
            'data' => $refund,
        ]);
    }

    /**
     * Pay an approved refund (Cash / Bank Transfer / bKash / Nagad) — receipt generated.
     */
    public function pay(Request $request, FeeRefund $refund): JsonResponse
    {
        if ($refund->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        $validated = $request->validate([
            'payment_method' => ['required', 'in:cash,bank_transfer,bkash,nagad'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $refund = $this->refunds->pay(
                $refund,
                $validated['payment_method'],
                $validated['payment_reference'] ?? null,
                $request->user()->id
            );
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Refund paid. Receipt number generated.',
            'data' => $refund,
        ]);
    }

    /**
     * Refund receipt (records are permanent — never deleted; reports generated).
     */
    public function receipt(Request $request, FeeRefund $refund): JsonResponse
    {
        if ($refund->tenant_id !== $request->user()->tenant->id) {
            abort(404);
        }

        if ($refund->status !== FeeRefund::STATUS_PAID) {
            return response()->json([
                'status' => 'error',
                'message' => 'Receipt is only available for paid refunds.',
            ], 422);
        }

        $tenant = $request->user()->tenant;
        $student = $refund->student;

        return response()->json([
            'status' => 'success',
            'data' => [
                'receipt_number' => $refund->receipt_number,
                'refund_number' => $refund->refund_number,
                'refund_type' => $refund->refund_type,
                'date' => optional($refund->paid_at)->format('d-m-Y H:i'),
                'school' => [
                    'name' => $tenant->name_en,
                    'name_bn' => $tenant->name_bn,
                    'logo_url' => $tenant->logo_url,
                ],
                'student' => [
                    'name' => $student?->name_en,
                    'name_bn' => $student?->name_bn,
                    'student_id' => $student?->student_id,
                ],
                'gross_amount' => (float) $refund->gross_amount,
                'deductions' => $refund->deductions ?? [],
                'net_amount' => (float) $refund->net_amount,
                'payment_method' => $refund->payment_method,
                'payment_reference' => $refund->payment_reference,
                'approved_by' => $refund->approved_by,
                'paid_by' => $refund->paid_by,
                'qr_verify_token' => $refund->receipt_number,
            ],
        ]);
    }
}
