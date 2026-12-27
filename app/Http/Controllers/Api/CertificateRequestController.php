<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithCertificates;
use App\Http\Controllers\Controller;
use App\Models\CertificateRequest;
use App\Models\CertificateRequestPayment;
use App\Models\CertificateTemplate;
use App\Models\CertificateIssuance;
use App\Services\Certificate\CertificateRequestService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

#[Group('Certificate Management', description: 'Module 18 Phase 2: Certificate Request System - students/parents submit certificate requests (type, purpose, urgent flag, additional info, estimated delivery time), track requests by request number with timeline, cancel own requests, online fee payment lifecycle (initiate/pending/paid/failed via bKash/Nagad/Card records), staff review/status workflow, rejection with reason, converting approved requests into certificate issuance, and delivery confirmation with notifications.')]
class CertificateRequestController extends Controller
{
    use InteractsWithCertificates;

    public function __construct(
        protected CertificateRequestService $requests
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        return $this->success($this->requests->meta($request->user()->tenant_id));
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateRequest::STATUSES))],
            'payment_status' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateRequest::PAYMENT_STATUSES))],
            'certificate_type_id' => ['sometimes', 'nullable', 'uuid'],
            'requester_type' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateRequest::REQUESTER_TYPES))],
            'is_urgent' => ['sometimes', 'nullable', 'boolean'],
            'mine' => ['sometimes', 'nullable', 'boolean'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return $this->success($this->requests->listRequests(
            $request->user()->tenant_id,
            $validated,
            $request->user(),
            (int) ($validated['per_page'] ?? 25)
        ));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'certificate_type_id' => ['required', 'uuid'],
            'student_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'student_code' => ['sometimes', 'nullable', 'string', 'max:100'],
            'purpose' => ['required', 'string', 'max:2000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_urgent' => ['sometimes', 'nullable', 'boolean'],
            'additional_info' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'field_values' => ['sometimes', 'nullable', 'array'],
            'estimated_delivery_note' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        return $this->attempt(
            fn () => $this->requests->createRequest($request->user()->tenant_id, $validated, $request->user()),
            'Certificate request submitted.',
            201
        );
    }

    public function show(Request $request, string $certificateRequest): JsonResponse
    {
        return $this->attempt(
            fn () => $this->requests->showRequest(
                $request->user()->tenant_id,
                $certificateRequest,
                $request->user()
            )
        );
    }

    public function track(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'request_number' => ['required', 'string', 'max:60'],
        ]);

        return $this->attempt(
            fn () => $this->requests->trackRequest(
                $request->user()->tenant_id,
                $validated['request_number'],
                $request->user()
            )
        );
    }

    public function cancel(Request $request, string $certificateRequest): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'cancellation_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->requests->cancelRequest(
                $request->user()->tenant_id,
                $certificateRequest,
                $validated,
                $request->user()
            ),
            'Certificate request cancelled.'
        );
    }

    public function pay(Request $request, string $certificateRequest): JsonResponse
    {
        $validated = $request->validate([
            'payment_method' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateRequestPayment::METHODS))],
            'method' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateRequestPayment::METHODS))],
            'transaction_id' => ['sometimes', 'nullable', 'string', 'max:150'],
            'gateway_reference' => ['sometimes', 'nullable', 'string', 'max:150'],
            'gateway' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        return $this->attempt(
            fn () => $this->requests->initiatePayment(
                $request->user()->tenant_id,
                $certificateRequest,
                $validated,
                $request->user()
            ),
            'Certificate request payment initiated.'
        );
    }

    public function payments(Request $request, string $certificateRequest): JsonResponse
    {
        return $this->attempt(
            fn () => $this->requests->listPayments(
                $request->user()->tenant_id,
                $certificateRequest,
                $request->user()
            )
        );
    }

    public function confirmPayment(Request $request, string $certificateRequest, string $payment): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request, 'You are not allowed to confirm certificate request payments.')) {
            return $denied;
        }

        $validated = $request->validate([
            'transaction_id' => ['sometimes', 'nullable', 'string', 'max:150'],
            'gateway_reference' => ['sometimes', 'nullable', 'string', 'max:150'],
        ]);

        return $this->attempt(
            fn () => $this->requests->confirmPayment(
                $request->user()->tenant_id,
                $certificateRequest,
                $payment,
                $validated,
                $request->user()
            ),
            'Certificate request payment confirmed.'
        );
    }

    public function failPayment(Request $request, string $certificateRequest, string $payment): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request, 'You are not allowed to update certificate request payments.')) {
            return $denied;
        }

        $validated = $request->validate([
            'failure_reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        return $this->attempt(
            fn () => $this->requests->failPayment(
                $request->user()->tenant_id,
                $certificateRequest,
                $payment,
                $validated,
                $request->user()
            ),
            'Certificate request payment marked as failed.'
        );
    }

    public function review(Request $request, string $certificateRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request, 'You are not allowed to review certificate requests.')) {
            return $denied;
        }

        $validated = $request->validate([
            'review_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(
            fn () => $this->requests->reviewRequest(
                $request->user()->tenant_id,
                $certificateRequest,
                $validated,
                $request->user()
            ),
            'Certificate request reviewed.'
        );
    }

    public function updateStatus(Request $request, string $certificateRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request, 'You are not allowed to update certificate request status.')) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(['under_review', 'processing', 'approved', 'ready'])],
            'review_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(
            fn () => $this->requests->updateStatus(
                $request->user()->tenant_id,
                $certificateRequest,
                $validated,
                $request->user()
            ),
            'Certificate request status updated.'
        );
    }

    public function reject(Request $request, string $certificateRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request, 'You are not allowed to reject certificate requests.')) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'rejection_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'review_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(
            fn () => $this->requests->rejectRequest(
                $request->user()->tenant_id,
                $certificateRequest,
                $validated,
                $request->user()
            ),
            'Certificate request rejected.'
        );
    }

    public function issue(Request $request, string $certificateRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request, 'You are not allowed to issue certificates for requests.')) {
            return $denied;
        }

        $validated = $request->validate([
            'template_id' => ['sometimes', 'nullable', 'uuid'],
            'language' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateTemplate::LANGUAGES))],
            'date_format' => ['sometimes', 'nullable', Rule::in(array_keys(CertificateIssuance::DATE_FORMATS))],
            'issue_date' => ['sometimes', 'nullable', 'date'],
            'backdate_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
            'field_values' => ['sometimes', 'nullable', 'array'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(
            fn () => $this->requests->issueRequest(
                $request->user()->tenant_id,
                $certificateRequest,
                $validated,
                $request->user()
            ),
            'Certificate issued for request.'
        );
    }

    public function deliver(Request $request, string $certificateRequest): JsonResponse
    {
        if ($denied = $this->denyUnlessCertificateStaff($request, 'You are not allowed to mark certificate requests as delivered.')) {
            return $denied;
        }

        $validated = $request->validate([
            'delivery_method' => ['sometimes', 'nullable', 'string', 'max:30'],
            'method' => ['sometimes', 'nullable', 'string', 'max:30'],
            'delivery_notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        return $this->attempt(
            fn () => $this->requests->deliverRequest(
                $request->user()->tenant_id,
                $certificateRequest,
                $validated,
                $request->user()
            ),
            'Certificate request marked as delivered.'
        );
    }
}
