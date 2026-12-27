<?php

namespace App\Services\Certificate;

use App\Models\CertificateIssuance;
use App\Models\CertificateRequest;
use App\Models\CertificateRequestPayment;
use App\Models\CertificateType;
use App\Models\Student;
use App\Models\User;
use App\Services\Certificate\Concerns\CertificateIssueHelpers;
use App\Services\Notifications\NotificationEngine;
use App\Services\Settings\NotificationDispatchService;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CertificateRequestService
{
    use CertificateIssueHelpers;

    public function __construct(
        protected CertificateIssueService $issues,
        protected CertificateTypeService $types,
        protected NotificationEngine $engine,
        protected NotificationDispatchService $dispatcher
    ) {
    }

    public function meta(string $tenantId): array
    {
        $this->types->ensureDefaultTypes($tenantId);
        $certificateTypes = CertificateType::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (CertificateType $type) => [
                'id' => $type->id,
                'name' => $type->name,
                'code' => $type->code,
                'system_key' => $type->system_key,
                'approval_required' => (bool) $type->approval_required,
                'fee_required' => (bool) $type->fee_required,
                'fee_amount' => $type->fee_amount !== null ? (float) $type->fee_amount : null,
                'default_template_id' => $type->default_template_id,
            ])->values()->all();

        return [
            'requester_types' => CertificateRequest::REQUESTER_TYPES,
            'statuses' => CertificateRequest::STATUSES,
            'payment_statuses' => CertificateRequest::PAYMENT_STATUSES,
            'payment_methods' => CertificateRequestPayment::METHODS,
            'delivery_days' => CertificateRequest::DELIVERY_DAYS,
            'certificate_types' => $certificateTypes,
            'additional_info_hint' => 'Provide any additional details that help the school process this certificate request.',
        ];
    }

    public function createRequest(string $tenantId, array $input, User $actor): array
    {
        $this->types->ensureDefaultTypes($tenantId);
        $type = $this->findCertificateType($tenantId, (string) ($input['certificate_type_id'] ?? ''));
        if (! $type->is_active) {
            $this->fail('certificate_type_id', 'Selected certificate type is inactive.');
        }
        $studentIdentifier = $input['student_id'] ?? ($input['student_code'] ?? null);
        $student = $this->resolveRequestStudent($tenantId, $actor, $studentIdentifier !== null ? (string) $studentIdentifier : null);
        $own = $this->certificateStudentForUser($tenantId, $actor);
        $requesterType = ($own && $own->id === $student->id) ? 'student' : 'parent';

        $purpose = trim((string) ($input['purpose'] ?? ($input['reason'] ?? '')));
        if ($purpose === '') {
            $this->fail('purpose', 'Purpose or reason is required for a certificate request.');
        }
        $isUrgent = filter_var($input['is_urgent'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $deliveryDays = CertificateRequest::DELIVERY_DAYS[$isUrgent ? 'urgent' : 'normal'] ?? 5;
        $estimatedDate = now()->startOfDay()->addDays($deliveryDays);
        $estimatedNote = trim((string) ($input['estimated_delivery_note'] ?? ''));
        if ($estimatedNote === '') {
            $estimatedNote = $isUrgent
                ? 'Urgent request - estimated delivery within '.$deliveryDays.' days.'
                : 'Estimated delivery within '.$deliveryDays.' days.';
        }
        $feeRequired = (bool) $type->fee_required && (float) $type->fee_amount > 0;
        $feeAmount = $feeRequired ? round((float) $type->fee_amount, 2) : 0.0;
        $paymentStatus = $feeRequired ? 'pending' : 'not_required';
        $studentData = $this->certificateStudentData($student);
        $fieldValues = $this->certificateSanitizeFieldValues(
            $type,
            is_array($input['field_values'] ?? null) ? $input['field_values'] : []
        );

        $request = DB::transaction(function () use (
            $tenantId,
            $type,
            $actor,
            $student,
            $studentData,
            $requesterType,
            $purpose,
            $isUrgent,
            $estimatedDate,
            $estimatedNote,
            $feeRequired,
            $feeAmount,
            $paymentStatus,
            $fieldValues,
            $input
        ) {
            $request = CertificateRequest::create([
                'tenant_id' => $tenantId,
                'request_number' => $this->generateRequestNumber($tenantId),
                'certificate_type_id' => $type->id,
                'requester_user_id' => $actor->id,
                'requester_type' => $requesterType,
                'student_id' => $student->id,
                'student_name' => $studentData['recipient_name'],
                'student_code' => $studentData['recipient_id_number'],
                'class_name' => $studentData['recipient_class'],
                'section_name' => $studentData['recipient_section'],
                'roll_number' => isset($studentData['recipient_roll']) && $studentData['recipient_roll'] !== null ? (string) $studentData['recipient_roll'] : null,
                'purpose' => $purpose,
                'is_urgent' => $isUrgent,
                'additional_info' => trim((string) ($input['additional_info'] ?? ($input['additional_information'] ?? ''))) ?: null,
                'field_values' => $fieldValues,
                'estimated_delivery_date' => $estimatedDate->format('Y-m-d'),
                'estimated_delivery_note' => substr($estimatedNote, 0, 120),
                'fee_required' => $feeRequired,
                'fee_amount' => $feeAmount,
                'payment_status' => $paymentStatus,
                'status' => 'submitted',
                'metadata' => [
                    'requester_ip' => request()?->ip(),
                    'requested_delivery_days' => CertificateRequest::DELIVERY_DAYS[$isUrgent ? 'urgent' : 'normal'] ?? 5,
                ],
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $request->loadMissing(['certificateType', 'requester']);
            $this->notifyStaffRequestSubmitted($request);
            $this->notifyRequester(
                $request,
                'submitted',
                'Your certificate request '.$request->request_number.' has been submitted successfully.'
            );

            return $request;
        });

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'request_submitted',
            'certificate_request',
            $request->id,
            null,
            [
                'request_number' => $request->request_number,
                'certificate_type_id' => $request->certificate_type_id,
                'certificate_type' => $type->name,
                'student_name' => $request->student_name,
                'status' => 'submitted',
                'reason' => $purpose,
            ]
        );

        return [
            'request' => $this->requestPayload($request->fresh(), true),
        ];
    }

    public function showRequest(string $tenantId, string $id, User $viewer): array
    {
        $request = $this->findCertificateRequest($tenantId, $id);
        $this->authorizeRequestView($request, $viewer);
        $request->load([
            'certificateType:id,name,code,system_key,approval_required,fee_required,fee_amount',
            'requester:id,name_en,name_bn,email,phone',
            'student:id,student_id,name_en,name_bn',
            'reviewer:id,name_en,name_bn,email',
            'approver:id,name_en,name_bn,email',
            'processor:id,name_en,name_bn,email',
            'deliverer:id,name_en,name_bn,email',
            'canceller:id,name_en,name_bn,email',
            'certificateIssuance:id,certificate_number,status,issue_date,verify_url,tamper_hash',
            'payments' => fn ($query) => $query->orderByDesc('created_at'),
        ]);

        return [
            'request' => $this->requestPayload($request, true),
        ];
    }

    public function listRequests(string $tenantId, array $filters, User $viewer, int $perPage = 25): LengthAwarePaginator
    {
        $query = CertificateRequest::where('tenant_id', $tenantId)
            ->with([
                'certificateType:id,name,code,system_key',
                'requester:id,name_en,name_bn,email,phone',
                'certificateIssuance:id,certificate_number,status,issue_date',
            ]);
        $isStaff = $this->certificateCanManage($viewer);
        $mineOnly = filter_var($filters['mine'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $isStaff || $mineOnly) {
            $linkedStudentIds = $this->certificateLinkedStudentIds($tenantId, $viewer);
            $query->where(function ($where) use ($viewer, $linkedStudentIds) {
                $where->where('requester_user_id', $viewer->id);
                if ($linkedStudentIds !== []) {
                    $where->orWhereIn('student_id', $linkedStudentIds);
                }
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['payment_status'])) {
            $query->where('payment_status', $filters['payment_status']);
        }
        if (! empty($filters['certificate_type_id'])) {
            $query->where('certificate_type_id', $filters['certificate_type_id']);
        }
        if (isset($filters['is_urgent']) && $filters['is_urgent'] !== '' && $filters['is_urgent'] !== null) {
            $query->where('is_urgent', filter_var($filters['is_urgent'], FILTER_VALIDATE_BOOLEAN));
        }
        if (! empty($filters['requester_type'])) {
            $query->where('requester_type', $filters['requester_type']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $search = '%'.trim((string) $filters['search']).'%';
            $query->where(function ($where) use ($search) {
                $where->where('request_number', 'ilike', $search)
                    ->orWhere('student_name', 'ilike', $search)
                    ->orWhere('student_code', 'ilike', $search)
                    ->orWhere('purpose', 'ilike', $search);
            });
        }
        $query->orderByDesc('created_at')->orderByDesc('id');

        return $query->paginate($perPage)->through(fn (CertificateRequest $request) => $this->requestPayload($request, false));
    }

    public function trackRequest(string $tenantId, string $requestNumber, User $viewer): array
    {
        $number = trim($requestNumber);
        if ($number === '') {
            $this->fail('request_number', 'Request number is required.');
        }
        $request = CertificateRequest::where('tenant_id', $tenantId)
            ->where('request_number', $number)
            ->first();
        if (! $request) {
            $this->fail('request_number', 'Certificate request not found for this tracking number.');
        }
        $this->authorizeRequestView($request, $viewer);
        $request->load([
            'certificateType:id,name,code,system_key',
            'requester:id,name_en,name_bn,email,phone',
            'student:id,student_id,name_en,name_bn',
            'reviewer:id,name_en,name_bn,email',
            'approver:id,name_en,name_bn,email',
            'processor:id,name_en,name_bn,email',
            'deliverer:id,name_en,name_bn,email',
            'canceller:id,name_en,name_bn,email',
            'certificateIssuance:id,certificate_number,status,issue_date,verify_url,tamper_hash',
            'payments' => fn ($query) => $query->orderByDesc('created_at'),
        ]);

        return [
            'request' => $this->requestPayload($request, true),
            'timeline' => $this->requestTimeline($request),
        ];
    }

    public function cancelRequest(string $tenantId, string $id, array $data, User $viewer): array
    {
        $request = $this->findCertificateRequest($tenantId, $id);
        $this->authorizeRequestView($request, $viewer, 'You are not allowed to cancel this certificate request.');
        if (in_array($request->status, ['delivered', 'cancelled', 'rejected', 'ready'], true)) {
            $this->fail('status', 'This certificate request can no longer be cancelled.');
        }
        $reason = trim((string) ($data['reason'] ?? ($data['cancellation_reason'] ?? '')));
        $request->update([
            'status' => 'cancelled',
            'cancellation_reason' => $reason !== '' ? $reason : null,
            'cancelled_by' => $viewer->id,
            'cancelled_at' => now(),
            'updated_by' => $viewer->id,
        ]);
        $request = $request->fresh();

        $this->certificateLogAudit(
            $tenantId,
            $viewer,
            'request_cancelled',
            'certificate_request',
            $request->id,
            null,
            [
                'request_number' => $request->request_number,
                'student_name' => $request->student_name,
                'status' => 'cancelled',
                'reason' => $reason !== '' ? $reason : 'Request cancelled.',
            ]
        );

        return [
            'request' => $this->requestPayload($request->fresh(), true),
        ];
    }

    public function initiatePayment(string $tenantId, string $requestId, array $data, User $viewer): array
    {
        $request = $this->findCertificateRequest($tenantId, $requestId);
        $this->authorizeRequestView($request, $viewer, 'You are not allowed to make a payment for this certificate request.');
        if (in_array($request->status, ['cancelled', 'rejected', 'delivered'], true)) {
            $this->fail('status', 'This certificate request can no longer be paid.');
        }
        if (! $request->fee_required || (float) $request->fee_amount <= 0) {
            $this->fail('payment', 'This certificate request does not require any fee payment.');
        }
        if ($request->payment_status === 'paid') {
            $this->fail('payment', 'This certificate request has already been paid.');
        }
        $method = strtolower(trim((string) ($data['payment_method'] ?? ($data['method'] ?? 'bkash'))));
        if (! array_key_exists($method, CertificateRequestPayment::METHODS)) {
            $this->fail('payment_method', 'Invalid payment method selected.');
        }

        $payment = DB::transaction(function () use ($tenantId, $request, $data, $method, $viewer) {
            CertificateRequestPayment::where('tenant_id', $tenantId)
                ->where('request_id', $request->id)
                ->where('status', 'pending')
                ->update([
                    'status' => 'failed',
                    'failure_reason' => 'Superseded by a new payment attempt.',
                    'updated_at' => now(),
                ]);
            $payment = CertificateRequestPayment::create([
                'tenant_id' => $tenantId,
                'request_id' => $request->id,
                'amount' => (float) $request->fee_amount,
                'payment_method' => $method,
                'transaction_id' => trim((string) ($data['transaction_id'] ?? '')) ?: null,
                'gateway_reference' => trim((string) ($data['gateway_reference'] ?? '')) ?: null,
                'status' => 'pending',
                'metadata' => [
                    'request_number' => $request->request_number,
                    'gateway' => $data['gateway'] ?? $method,
                ],
                'created_by' => $viewer->id,
            ]);
            $request->update([
                'payment_status' => 'pending',
                'updated_by' => $viewer->id,
            ]);
            $this->notifyRequester(
                $request,
                'payment_initiated',
                'Payment of '.number_format((float) $payment->amount, 2, '.', '')
                    .' initiated via '.CertificateRequestPayment::METHODS[$payment->payment_method].' for request '.$request->request_number.'.',
                [
                    'payment_status_label' => CertificateRequest::PAYMENT_STATUSES['pending'],
                ]
            );

            return $payment;
        });
        $request = $request->fresh();

        return [
            'payment' => $this->paymentPayload($payment->fresh()),
            'request' => $this->requestPayload($request->fresh(), true),
        ];
    }

    public function confirmPayment(string $tenantId, string $requestId, string $paymentId, array $data, User $viewer): array
    {
        $this->assertRequestStaff($viewer, 'You do not have permission to confirm certificate request payments.');
        $request = $this->findCertificateRequest($tenantId, $requestId);
        $payment = $this->findCertificateRequestPayment($tenantId, $request->id, $paymentId);
        if ($payment->status === 'paid') {
            $this->fail('payment', 'This payment has already been confirmed.');
        }
        if ($payment->status !== 'pending') {
            $this->fail('payment', 'Only pending payments can be confirmed.');
        }

        $payment = DB::transaction(function () use ($tenantId, $request, $payment, $data, $viewer) {
            $paidAt = now();
            $payment->update([
                'status' => 'paid',
                'paid_at' => $paidAt,
                'verified_by' => $viewer->id,
                'transaction_id' => trim((string) ($data['transaction_id'] ?? '')) ?: ($payment->transaction_id ?: 'TXN-'.$paidAt->format('YmdHis')),
                'gateway_reference' => trim((string) ($data['gateway_reference'] ?? '')) ?: $payment->gateway_reference,
                'failure_reason' => null,
            ]);
            $request->update([
                'payment_status' => 'paid',
                'paid_at' => $paidAt,
                'updated_by' => $viewer->id,
            ]);
            $this->notifyRequester(
                $request,
                'payment_confirmed',
                'Payment of '.number_format((float) $payment->amount, 2, '.', '')
                    .' confirmed for request '.$request->request_number.'.',
                [
                    'payment_status_label' => CertificateRequest::PAYMENT_STATUSES['paid'],
                ]
            );

            return $payment;
        });
        $request = $request->fresh();

        return [
            'payment' => $this->paymentPayload($payment->fresh()),
            'request' => $this->requestPayload($request->fresh(), true),
        ];
    }

    public function failPayment(string $tenantId, string $requestId, string $paymentId, array $data, User $viewer): array
    {
        $this->assertRequestStaff($viewer, 'You do not have permission to update certificate request payments.');
        $request = $this->findCertificateRequest($tenantId, $requestId);
        $payment = $this->findCertificateRequestPayment($tenantId, $request->id, $paymentId);
        if ($payment->status !== 'pending') {
            $this->fail('payment', 'Only pending payments can be marked as failed.');
        }
        $reason = trim((string) ($data['failure_reason'] ?? ($data['reason'] ?? '')));
        if ($reason === '') {
            $reason = 'Payment failed or was declined.';
        }
        $payment = DB::transaction(function () use ($tenantId, $request, $payment, $reason, $viewer) {
            $payment->update([
                'status' => 'failed',
                'failure_reason' => $reason,
            ]);
            $hasPaid = CertificateRequestPayment::where('tenant_id', $tenantId)
                ->where('request_id', $request->id)
                ->where('status', 'paid')
                ->exists();
            if (! $hasPaid && $request->payment_status !== 'paid') {
                $request->update([
                    'payment_status' => 'failed',
                    'updated_by' => $viewer->id,
                ]);
            }
            $this->notifyRequester(
                $request,
                'payment_failed',
                'Payment failed for request '.$request->request_number.': '.$reason,
                [
                    'payment_status_label' => CertificateRequest::PAYMENT_STATUSES['failed'],
                    'reason' => $reason,
                ]
            );

            return $payment;
        });
        $request = $request->fresh();

        return [
            'payment' => $this->paymentPayload($payment->fresh()),
            'request' => $this->requestPayload($request->fresh(), true),
        ];
    }

    public function listPayments(string $tenantId, string $requestId, User $viewer): array
    {
        $request = $this->findCertificateRequest($tenantId, $requestId);
        $this->authorizeRequestView($request, $viewer, 'You are not allowed to view payments for this certificate request.');
        $payments = CertificateRequestPayment::where('tenant_id', $tenantId)
            ->where('request_id', $request->id)
            ->with(['verifier:id,name_en,name_bn,email', 'creator:id,name_en,name_bn,email'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (CertificateRequestPayment $payment) => $this->paymentPayload($payment))
            ->values()
            ->all();

        return [
            'request_id' => $request->id,
            'request_number' => $request->request_number,
            'fee_required' => (bool) $request->fee_required,
            'fee_amount' => (float) $request->fee_amount,
            'payment_status' => $request->payment_status,
            'payment_status_label' => CertificateRequest::PAYMENT_STATUSES[$request->payment_status] ?? $request->payment_status,
            'paid_at' => $request->paid_at?->toIso8601String(),
            'payments' => $payments,
        ];
    }

    public function reviewRequest(string $tenantId, string $id, array $data, User $actor): array
    {
        $this->assertRequestStaff($actor, 'You do not have permission to review certificate requests.');
        $request = $this->findCertificateRequest($tenantId, $id);
        if (! in_array($request->status, ['submitted', 'under_review'], true)) {
            $this->fail('status', 'Only submitted or under review requests can be reviewed.');
        }
        $notes = array_key_exists('review_notes', $data)
            ? trim((string) $data['review_notes'])
            : (array_key_exists('notes', $data) ? trim((string) $data['notes']) : (string) $request->review_notes);
        $request->update([
            'status' => 'under_review',
            'review_notes' => $notes !== '' ? $notes : null,
            'reviewed_by' => $actor->id,
            'reviewed_at' => $request->reviewed_at ?: now(),
            'updated_by' => $actor->id,
        ]);
        $request->loadMissing(['certificateType', 'requester']);
        $this->notifyRequester(
            $request,
            'under_review',
            'Your certificate request '.$request->request_number.' is now under review.'
        );

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'request_reviewed',
            'certificate_request',
            $request->id,
            null,
            [
                'request_number' => $request->request_number,
                'certificate_type_id' => $request->certificate_type_id,
                'student_name' => $request->student_name,
                'status' => 'under_review',
                'reason' => $notes !== '' ? $notes : 'Request moved under review.',
            ]
        );

        return [
            'request' => $this->requestPayload($request->fresh(), true),
        ];
    }

    public function updateStatus(string $tenantId, string $id, array $data, User $actor): array
    {
        $this->assertRequestStaff($actor, 'You do not have permission to update certificate request status.');
        $request = $this->findCertificateRequest($tenantId, $id);
        if (in_array($request->status, ['delivered', 'cancelled', 'rejected'], true)) {
            $this->fail('status', 'This certificate request can no longer be updated.');
        }
        $target = strtolower(trim((string) ($data['status'] ?? ($data['request_status'] ?? ''))));
        $allowed = ['under_review', 'processing', 'approved', 'ready'];
        if (! in_array($target, $allowed, true)) {
            $this->fail('status', 'Status must be one of: '.implode(', ', $allowed).'.');
        }
        if ($request->status === $target) {
            $this->fail('status', 'Certificate request is already in this status.');
        }
        $updates = [
            'status' => $target,
            'updated_by' => $actor->id,
        ];
        if ($target === 'under_review') {
            $updates['reviewed_by'] = $request->reviewed_by ?: $actor->id;
            $updates['reviewed_at'] = $request->reviewed_at ?: now();
        } elseif ($target === 'processing') {
            $updates['processed_by'] = $request->processed_by ?: $actor->id;
            $updates['processed_at'] = $request->processed_at ?: now();
        } elseif ($target === 'approved') {
            $updates['approved_by'] = $request->approved_by ?: $actor->id;
            $updates['approved_at'] = $request->approved_at ?: now();
        } elseif ($target === 'ready') {
            $updates['ready_at'] = $request->ready_at ?: now();
        }
        if (array_key_exists('review_notes', $data)) {
            $notes = trim((string) $data['review_notes']);
            $updates['review_notes'] = $notes !== '' ? $notes : null;
        }
        $previousStatus = $request->status;
        $request->update($updates);
        $request->loadMissing(['certificateType', 'requester']);
        $statusLabel = CertificateRequest::STATUSES[$target] ?? $target;
        $this->notifyRequester(
            $request,
            $target,
            'Your certificate request '.$request->request_number.' status changed to '.$statusLabel.'.'
        );

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'request_status_updated',
            'certificate_request',
            $request->id,
            ['status' => $previousStatus],
            [
                'request_number' => $request->request_number,
                'certificate_type_id' => $request->certificate_type_id,
                'student_name' => $request->student_name,
                'status' => $target,
                'status_label' => $statusLabel,
                'reason' => trim((string) ($data['review_notes'] ?? $data['reason'] ?? 'Request status updated.')) ?: 'Request status updated.',
            ]
        );

        return [
            'request' => $this->requestPayload($request->fresh(), true),
        ];
    }

    public function rejectRequest(string $tenantId, string $id, array $data, User $actor): array
    {
        $this->assertRequestStaff($actor, 'You do not have permission to reject certificate requests.');
        $request = $this->findCertificateRequest($tenantId, $id);
        if (in_array($request->status, ['delivered', 'cancelled', 'rejected'], true)) {
            $this->fail('status', 'This certificate request can no longer be rejected.');
        }
        $reason = trim((string) ($data['reason'] ?? ($data['rejection_reason'] ?? ($data['review_notes'] ?? ''))));
        if ($reason === '') {
            $this->fail('reason', 'Rejection reason is required.');
        }
        $request->update([
            'status' => 'rejected',
            'rejection_reason' => $reason,
            'reviewed_by' => $request->reviewed_by ?: $actor->id,
            'reviewed_at' => $request->reviewed_at ?: now(),
            'updated_by' => $actor->id,
        ]);
        $request->loadMissing(['certificateType', 'requester']);
        $this->notifyRequester(
            $request,
            'rejected',
            'Your certificate request '.$request->request_number.' has been rejected: '.$reason,
            [
                'reason' => $reason,
                'rejection_reason' => $reason,
            ]
        );

        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'request_rejected',
            'certificate_request',
            $request->id,
            null,
            [
                'request_number' => $request->request_number,
                'certificate_type_id' => $request->certificate_type_id,
                'student_name' => $request->student_name,
                'status' => 'rejected',
                'reason' => $reason,
            ]
        );

        return [
            'request' => $this->requestPayload($request->fresh(), true),
        ];
    }

    public function issueRequest(string $tenantId, string $id, array $data, User $actor): array
    {
        $this->assertRequestStaff($actor, 'You do not have permission to issue certificates for requests.');
        $request = $this->findCertificateRequest($tenantId, $id);
        if (! in_array($request->status, ['under_review', 'processing', 'approved'], true)) {
            $this->fail('status', 'Request must be under review, processing, or approved before issuing a certificate.');
        }
        if ($request->fee_required && $request->payment_status !== 'paid') {
            $this->fail('payment', 'Payment must be completed before issuing this certificate.');
        }
        if ($request->certificate_issuance_id) {
            $existing = CertificateIssuance::where('tenant_id', $tenantId)->find($request->certificate_issuance_id);
            if ($existing && $existing->status !== 'rejected') {
                $this->fail('request', 'A certificate has already been issued for this request.');
            }
        }
        $student = $request->student_id
            ? Student::where('tenant_id', $tenantId)->find($request->student_id)
            : null;
        $fieldValues = array_merge(
            is_array($request->field_values) ? $request->field_values : [],
            is_array($data['field_values'] ?? null) ? $data['field_values'] : []
        );
        $notes = trim((string) ($data['notes'] ?? ''));
        if ($notes === '') {
            $notes = 'Issued from certificate request '.$request->request_number;
        }
        $input = [
            'certificate_type_id' => $request->certificate_type_id,
            'template_id' => $data['template_id'] ?? null,
            'language' => $data['language'] ?? null,
            'date_format' => $data['date_format'] ?? 'bn',
            'issue_date' => $data['issue_date'] ?? now()->toDateString(),
            'backdate_reason' => $data['backdate_reason'] ?? null,
            'recipient_type' => 'student',
            'recipient_id' => $request->student_id,
            'recipient_code' => $request->student_code,
            'recipient_name' => $student?->name_en ?: ($request->student_name ?: null),
            'recipient_email' => $student?->email ?: null,
            'recipient_mobile' => $student?->mobile ?: null,
            'recipient_class' => $request->class_name,
            'recipient_section' => $request->section_name,
            'recipient_roll' => $request->roll_number,
            'field_values' => $fieldValues,
            'notes' => $notes,
            'metadata' => [
                'request_number' => $request->request_number,
                'purpose' => $request->purpose,
                'is_urgent' => (bool) $request->is_urgent,
            ],
        ];
        $previousRequestStatus = $request->status;
        $issuance = $this->issues->createIssuance($tenantId, $input, $actor, 'request', null, $request->id);
        $request->update([
            'certificate_issuance_id' => $issuance->id,
            'updated_by' => $actor->id,
        ]);
        $request = $request->fresh();
        $this->certificateLogAudit(
            $tenantId,
            $actor,
            'request_issued',
            'certificate_request',
            $request->id,
            ['status' => $previousRequestStatus],
            [
                'request_number' => $request->request_number,
                'certificate_issuance_id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'certificate_issuance_status' => $issuance->status,
                'status' => $request->status,
                'reason' => $notes,
            ]
        );

        return [
            'request' => $this->requestPayload($request->fresh(), true),
            'issuance' => $this->issues->issuancePayload(
                $issuance->fresh(['certificateType:id,name,code', 'template:id,name,version,canvas_size']),
                false
            ),
        ];
    }

    public function deliverRequest(string $tenantId, string $id, array $data, User $actor): array
    {
        $this->assertRequestStaff($actor, 'You do not have permission to mark certificate requests as delivered.');
        $request = $this->findCertificateRequest($tenantId, $id);
        if ($request->status !== 'ready') {
            $this->fail('status', 'Only ready certificate requests can be marked as delivered.');
        }
        $method = strtolower(trim((string) ($data['delivery_method'] ?? ($data['method'] ?? 'hand_delivery'))));
        if ($method === '') {
            $method = 'hand_delivery';
        }
        $notes = trim((string) ($data['delivery_notes'] ?? ($data['notes'] ?? '')));
        $request->update([
            'status' => 'delivered',
            'delivery_method' => substr($method, 0, 30),
            'delivery_notes' => $notes !== '' ? $notes : null,
            'delivered_by' => $actor->id,
            'delivered_at' => now(),
            'updated_by' => $actor->id,
        ]);
        $request->loadMissing(['certificateType', 'requester']);
        $this->notifyRequester(
            $request,
            'delivered',
            'Your certificate request '.$request->request_number.' has been delivered.'
        );

        return [
            'request' => $this->requestPayload($request->fresh(), true),
        ];
    }

    // ===== Internal helpers =====

    protected function resolveRequestStudent(string $tenantId, User $actor, ?string $identifier): Student
    {
        $student = null;
        if ($identifier !== null && trim($identifier) !== '') {
            $identifier = trim($identifier);
            $student = Student::where('tenant_id', $tenantId)
                ->where(function ($where) use ($identifier) {
                    if (Str::isUuid($identifier)) {
                        $where->where('id', $identifier)->orWhere('student_id', $identifier);
                    } else {
                        $where->where('student_id', $identifier);
                    }
                })
                ->first();
            if (! $student) {
                $this->fail('student_id', 'Student not found in this school.');
            }
        } else {
            $own = $this->certificateStudentForUser($tenantId, $actor);
            if ($own) {
                $student = $own;
            } else {
                $ids = $this->certificateParentStudentIds($tenantId, $actor);
                if (count($ids) === 1) {
                    $student = Student::where('tenant_id', $tenantId)->find($ids[0]);
                } elseif (count($ids) > 1) {
                    $this->fail('student_id', 'Please select which student this request is for.');
                } else {
                    $this->fail('student_id', 'No student profile is linked to your account.');
                }
                if (! $student) {
                    $this->fail('student_id', 'Student not found in this school.');
                }
            }
        }
        if (! $this->certificateIsLinkedToStudent($actor, $student)) {
            $this->fail('permission', 'You are not allowed to request a certificate for this student.');
        }

        return $student;
    }

    protected function generateRequestNumber(string $tenantId): string
    {
        $prefix = 'REQ-'.now()->year.'-';
        $last = CertificateRequest::where('tenant_id', $tenantId)
            ->where('request_number', 'like', $prefix.'%')
            ->orderByDesc('request_number')
            ->value('request_number');
        $sequence = 1;
        if ($last) {
            $sequence = ((int) substr((string) $last, strlen($prefix))) + 1;
        }
        do {
            $number = $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
            $exists = CertificateRequest::where('tenant_id', $tenantId)->where('request_number', $number)->exists();
            if ($exists) {
                $sequence++;
            }
        } while ($exists);

        return $number;
    }

    protected function authorizeRequestView(
        CertificateRequest $request,
        User $viewer,
        string $message = 'You are not allowed to access this certificate request.'
    ): void {
        if ($this->certificateCanManage($viewer)) {
            return;
        }
        if ($request->requester_user_id && $request->requester_user_id === $viewer->id) {
            return;
        }
        if ($request->student_id) {
            $student = Student::where('tenant_id', $request->tenant_id)->find($request->student_id);
            if ($student && $this->certificateIsLinkedToStudent($viewer, $student)) {
                return;
            }
        }
        $this->fail('permission', $message);
    }

    protected function assertRequestStaff(User $actor, string $message = 'You do not have permission to manage certificate requests.'): void
    {
        if (! $this->certificateCanManage($actor)) {
            $this->fail('permission', $message);
        }
    }

    public function requestPayload(CertificateRequest $request, bool $withDetails = false): array
    {
        $request->loadMissing([
            'certificateType:id,name,code,system_key',
            'requester:id,name_en,name_bn,email,phone',
            'reviewer:id,name_en,name_bn,email',
            'approver:id,name_en,name_bn,email',
            'processor:id,name_en,name_bn,email',
            'deliverer:id,name_en,name_bn,email',
            'canceller:id,name_en,name_bn,email',
            'certificateIssuance:id,certificate_number,status,issue_date,verify_url,tamper_hash',
        ]);
        $status = (string) $request->status;
        $feeAmount = (float) $request->fee_amount;
        $issuance = $request->certificateIssuance;
        $requesterName = $request->requester
            ? $this->certificateDisplayName($request->requester)
            : ($request->student_name ?: null);
        $data = [
            'id' => $request->id,
            'tenant_id' => $request->tenant_id,
            'request_number' => $request->request_number,
            'certificate_type_id' => $request->certificate_type_id,
            'certificate_type' => $request->certificateType ? [
                'id' => $request->certificateType->id,
                'name' => $request->certificateType->name,
                'code' => $request->certificateType->code,
                'system_key' => $request->certificateType->system_key,
            ] : null,
            'requester_user_id' => $request->requester_user_id,
            'requester_name' => $requesterName,
            'requester_type' => $request->requester_type,
            'requester_type_label' => CertificateRequest::REQUESTER_TYPES[$request->requester_type] ?? $request->requester_type,
            'student_id' => $request->student_id,
            'student_name' => $request->student_name,
            'student_code' => $request->student_code,
            'class_name' => $request->class_name,
            'section_name' => $request->section_name,
            'roll_number' => $request->roll_number,
            'purpose' => $request->purpose,
            'is_urgent' => (bool) $request->is_urgent,
            'additional_info' => $request->additional_info,
            'field_values' => $request->field_values ?? [],
            'estimated_delivery_date' => $request->estimated_delivery_date?->format('Y-m-d'),
            'estimated_delivery_note' => $request->estimated_delivery_note,
            'fee_required' => (bool) $request->fee_required,
            'fee_amount' => $feeAmount,
            'payment_status' => $request->payment_status,
            'payment_status_label' => CertificateRequest::PAYMENT_STATUSES[$request->payment_status] ?? $request->payment_status,
            'paid_at' => $request->paid_at?->toIso8601String(),
            'status' => $status,
            'status_label' => CertificateRequest::STATUSES[$status] ?? $status,
            'review_notes' => $request->review_notes,
            'rejection_reason' => $request->rejection_reason,
            'reviewed_by' => $request->reviewed_by,
            'reviewer_name' => $request->reviewer ? $this->certificateDisplayName($request->reviewer) : null,
            'reviewed_at' => $request->reviewed_at?->toIso8601String(),
            'approved_by' => $request->approved_by,
            'approver_name' => $request->approver ? $this->certificateDisplayName($request->approver) : null,
            'approved_at' => $request->approved_at?->toIso8601String(),
            'processed_by' => $request->processed_by,
            'processor_name' => $request->processor ? $this->certificateDisplayName($request->processor) : null,
            'processed_at' => $request->processed_at?->toIso8601String(),
            'ready_at' => $request->ready_at?->toIso8601String(),
            'delivered_by' => $request->delivered_by,
            'deliverer_name' => $request->deliverer ? $this->certificateDisplayName($request->deliverer) : null,
            'delivered_at' => $request->delivered_at?->toIso8601String(),
            'delivery_method' => $request->delivery_method,
            'delivery_notes' => $request->delivery_notes,
            'certificate_issuance_id' => $request->certificate_issuance_id,
            'certificate_number' => $issuance?->certificate_number,
            'certificate_status' => $issuance?->status,
            'certificate' => $issuance ? [
                'id' => $issuance->id,
                'certificate_number' => $issuance->certificate_number,
                'status' => $issuance->status,
                'issue_date' => $issuance->issue_date?->format('Y-m-d'),
                'verify_url' => $issuance->verify_url,
                'tamper_hash' => $issuance->tamper_hash,
            ] : null,
            'cancellation_reason' => $request->cancellation_reason,
            'cancelled_by' => $request->cancelled_by,
            'canceller_name' => $request->canceller ? $this->certificateDisplayName($request->canceller) : null,
            'cancelled_at' => $request->cancelled_at?->toIso8601String(),
            'metadata' => $request->metadata,
            'created_by' => $request->created_by,
            'updated_by' => $request->updated_by,
            'created_at' => $request->created_at?->toIso8601String(),
            'updated_at' => $request->updated_at?->toIso8601String(),
            'can_cancel' => ! in_array($status, ['delivered', 'cancelled', 'rejected', 'ready'], true),
            'can_pay' => (bool) $request->fee_required
                && $request->payment_status !== 'paid'
                && $request->payment_status !== 'refunded'
                && ! in_array($status, ['cancelled', 'rejected', 'delivered'], true),
            'can_issue' => in_array($status, ['under_review', 'processing', 'approved'], true)
                && (! $request->fee_required || $request->payment_status === 'paid')
                && ! $request->certificate_issuance_id,
            'can_deliver' => $status === 'ready',
        ];
        if ($withDetails) {
            $payments = $request->relationLoaded('payments')
                ? $request->payments
                : CertificateRequestPayment::where('tenant_id', $request->tenant_id)
                    ->where('request_id', $request->id)
                    ->with(['verifier:id,name_en,name_bn,email', 'creator:id,name_en,name_bn,email'])
                    ->orderByDesc('created_at')
                    ->get();
            $data['payments'] = $payments
                ->map(fn (CertificateRequestPayment $payment) => $this->paymentPayload($payment))
                ->values()
                ->all();
            $data['timeline'] = $this->requestTimeline($request);
        }

        return $data;
    }

    public function paymentPayload(CertificateRequestPayment $payment): array
    {
        $payment->loadMissing(['verifier:id,name_en,name_bn,email', 'creator:id,name_en,name_bn,email']);

        return [
            'id' => $payment->id,
            'request_id' => $payment->request_id,
            'amount' => (float) $payment->amount,
            'payment_method' => $payment->payment_method,
            'payment_method_label' => CertificateRequestPayment::METHODS[$payment->payment_method] ?? $payment->payment_method,
            'transaction_id' => $payment->transaction_id,
            'gateway_reference' => $payment->gateway_reference,
            'status' => $payment->status,
            'status_label' => CertificateRequestPayment::STATUSES[$payment->status] ?? $payment->status,
            'paid_at' => $payment->paid_at?->toIso8601String(),
            'verified_by' => $payment->verified_by,
            'verifier_name' => $payment->verifier ? $this->certificateDisplayName($payment->verifier) : null,
            'failure_reason' => $payment->failure_reason,
            'metadata' => $payment->metadata,
            'created_by' => $payment->created_by,
            'creator_name' => $payment->creator ? $this->certificateDisplayName($payment->creator) : null,
            'created_at' => $payment->created_at?->toIso8601String(),
            'updated_at' => $payment->updated_at?->toIso8601String(),
        ];
    }

    protected function requestTimeline(CertificateRequest $request): array
    {
        $events = [];
        $requesterName = $request->requester
            ? $this->certificateDisplayName($request->requester)
            : ($request->requester_type === 'parent' ? 'Parent' : 'Student');
        $events[] = [
            'key' => 'submitted',
            'label' => 'Request Submitted',
            'at' => $request->created_at?->toIso8601String(),
            'by' => $requesterName,
            'note' => $request->purpose,
        ];
        if ($request->reviewed_at) {
            $events[] = [
                'key' => 'under_review',
                'label' => 'Under Review',
                'at' => $request->reviewed_at->toIso8601String(),
                'by' => $request->reviewer ? $this->certificateDisplayName($request->reviewer) : null,
                'note' => $request->review_notes,
            ];
        }
        if ($request->approved_at) {
            $events[] = [
                'key' => 'approved',
                'label' => 'Approved',
                'at' => $request->approved_at->toIso8601String(),
                'by' => $request->approver ? $this->certificateDisplayName($request->approver) : null,
                'note' => null,
            ];
        }
        if ($request->processed_at) {
            $events[] = [
                'key' => 'processing',
                'label' => 'Processing',
                'at' => $request->processed_at->toIso8601String(),
                'by' => $request->processor ? $this->certificateDisplayName($request->processor) : null,
                'note' => null,
            ];
        }
        if ($request->ready_at) {
            $events[] = [
                'key' => 'ready',
                'label' => 'Ready for Delivery',
                'at' => $request->ready_at->toIso8601String(),
                'by' => null,
                'note' => $request->certificateIssuance?->certificate_number,
            ];
        }
        if ($request->delivered_at) {
            $events[] = [
                'key' => 'delivered',
                'label' => 'Delivered',
                'at' => $request->delivered_at->toIso8601String(),
                'by' => $request->deliverer ? $this->certificateDisplayName($request->deliverer) : null,
                'note' => $request->delivery_method,
            ];
        }
        if ($request->status === 'rejected' || $request->rejection_reason) {
            $events[] = [
                'key' => 'rejected',
                'label' => 'Rejected',
                'at' => ($request->updated_at ?? $request->reviewed_at)?->toIso8601String(),
                'by' => $request->reviewer ? $this->certificateDisplayName($request->reviewer) : null,
                'note' => $request->rejection_reason,
            ];
        }
        if ($request->cancelled_at) {
            $events[] = [
                'key' => 'cancelled',
                'label' => 'Cancelled',
                'at' => $request->cancelled_at->toIso8601String(),
                'by' => $request->canceller ? $this->certificateDisplayName($request->canceller) : null,
                'note' => $request->cancellation_reason,
            ];
        }
        $events = array_values(array_filter($events, fn ($event) => ! empty($event['at'])));
        usort($events, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));

        return $events;
    }

    protected function requestNotificationVariables(CertificateRequest $request, array $values = []): array
    {
        $request->loadMissing(['certificateType:id,name,code', 'certificateIssuance:id,certificate_number,status']);
        $now = now();
        $statusLabel = CertificateRequest::STATUSES[$request->status] ?? $request->status;

        return array_merge([
            'message' => '',
            'school_name' => $this->certificateNotificationSchoolName($request->tenant_id),
            'date' => $now->format('Y-m-d'),
            'time' => $now->format('H:i'),
            'subject' => 'Certificate Request '.$request->request_number,
            'action' => $request->status,
            'status' => $request->status,
            'status_label' => $statusLabel,
            'certificate_type' => $request->certificateType?->name ?? '',
            'certificate_type_code' => $request->certificateType?->code ?? '',
            'certificate_number' => (string) ($request->certificateIssuance?->certificate_number ?? ''),
            'recipient_name' => (string) ($request->student_name ?? ''),
            'student_name' => (string) ($request->student_name ?? ''),
            'student_code' => (string) ($request->student_code ?? ''),
            'class_name' => (string) ($request->class_name ?? ''),
            'section_name' => (string) ($request->section_name ?? ''),
            'issue_date' => $request->certificateIssuance?->issue_date?->format('Y-m-d') ?? '',
            'authority_name' => '',
            'issued_by' => '',
            'request_number' => (string) $request->request_number,
            'purpose' => (string) $request->purpose,
            'fee_amount' => number_format((float) $request->fee_amount, 2, '.', ''),
            'payment_status_label' => CertificateRequest::PAYMENT_STATUSES[$request->payment_status] ?? $request->payment_status,
            'estimated_delivery_date' => $request->estimated_delivery_date?->format('Y-m-d') ?? '',
            'batch_number' => '',
            'batch_title' => '',
            'total_items' => '',
            'issued_items' => '',
            'pending_approval_items' => '',
            'scheduled_items' => '',
            'failed_items' => '',
            'reason' => (string) ($request->rejection_reason ?? ''),
            'rejection_reason' => (string) ($request->rejection_reason ?? ''),
            'approver_role' => '',
            'approver_roles' => '',
            'comments' => (string) ($request->review_notes ?? ''),
            'distribution_type' => '',
            'delivered_count' => '',
            'failed_count' => '',
        ], $values);
    }

    protected function notifyRequester(CertificateRequest $request, string $action, string $message, array $extra = []): void
    {
        if (! $request->requester_user_id) {
            return;
        }
        $variables = $this->requestNotificationVariables($request, array_merge([
            'action' => $action,
            'message' => $message,
        ], $extra));
        $this->notifyCertificateRequestStatus($request->tenant_id, $variables, [$request->requester_user_id]);
    }

    protected function notifyStaffRequestSubmitted(CertificateRequest $request): void
    {
        $request->loadMissing(['certificateType:id,name,code', 'requester:id,name_en,name_bn,email,phone']);
        $requesterName = $request->requester
            ? $this->certificateDisplayName($request->requester)
            : ($request->requester_type === 'parent' ? 'Parent' : 'Student');
        $variables = $this->requestNotificationVariables($request, [
            'action' => 'submitted',
            'status' => 'submitted',
            'status_label' => CertificateRequest::STATUSES['submitted'] ?? 'Submitted',
            'issued_by' => $requesterName,
            'message' => 'New certificate request '.$request->request_number.' submitted by '.$requesterName
                .' for '.($request->student_name ?: 'a student').'.',
        ]);
        $targets = $this->certificateApproverUserIds($request->tenant_id, ['school_admin', 'principal', 'vice_principal']);
        $targets = array_values(array_diff($targets, [$request->requester_user_id]));
        $this->notifyCertificateRequestSubmitted($request->tenant_id, $variables, $targets);
    }
}
