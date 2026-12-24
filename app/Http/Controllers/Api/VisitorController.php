<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\Visitor;
use App\Models\VisitorSetting;
use App\Models\VisitorVerification;
use App\Services\Security\VisitorService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Visitor management: visitor settings/badge template, visitor registry, quick lookup, ID verification (NID/passport/other), blacklist/allowed-list checks, verification history and retention policy.', weight: 116)]
class VisitorController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected VisitorService $visitors
    ) {
    }

    public function meta(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to access visitor management.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->visitors->meta(),
        ]);
    }

    public function settingsShow(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitor settings.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->visitors->settings($request->user()->tenant_id),
        ]);
    }

    public function settingsUpdate(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to update visitor settings.', 403);
        }

        $validated = $request->validate([
            'visit_duration_limit_minutes' => ['sometimes', 'integer', 'min:1', 'max:1440'],
            'overstay_reminder_minutes' => ['sometimes', 'integer', 'min:0', 'max:720'],
            'host_response_timeout_minutes' => ['sometimes', 'integer', 'min:1', 'max:120'],
            'alternate_host_user_id' => ['nullable', 'uuid'],
            'waiting_area' => ['nullable', 'string', 'max:150'],
            'badge_template' => ['sometimes', 'array'],
            'badge_template.title' => ['nullable', 'string', 'max:60'],
            'badge_template.show_logo' => ['sometimes', 'boolean'],
            'badge_template.show_photo' => ['sometimes', 'boolean'],
            'badge_template.show_qr' => ['sometimes', 'boolean'],
            'badge_template.show_host' => ['sometimes', 'boolean'],
            'badge_template.show_purpose' => ['sometimes', 'boolean'],
            'badge_template.show_expiry' => ['sometimes', 'boolean'],
            'badge_template.show_date_time' => ['sometimes', 'boolean'],
            'badge_template.footer_text' => ['nullable', 'string', 'max:200'],
            'badge_printer_type' => ['sometimes', Rule::in(VisitorSetting::PRINTER_TYPES)],
            'badge_size' => ['sometimes', Rule::in(VisitorSetting::BADGE_SIZES)],
            'id_retention_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'blacklist_instructions' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->visitors->updateSettings($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visitor settings updated.',
        ]);
    }

    public function visitorsIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitors.', 403);
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'id_type' => ['nullable', Rule::in(array_keys(Visitor::ID_TYPES))],
            'is_allowed' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->visitors->listVisitors($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function visitorsStore(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to register visitors.', 403);
        }

        $validated = $request->validate([
            'name_en' => ['required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:150'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'id_type' => ['nullable', Rule::in(array_keys(Visitor::ID_TYPES))],
            'id_number' => ['nullable', 'string', 'max:100'],
            'id_photo_url' => ['nullable', 'string', 'max:500'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'organization' => ['nullable', 'string', 'max:150'],
            'is_allowed' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->visitors->createVisitor($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visitor registered.',
        ], 201);
    }

    public function visitorsShow(Request $request, string $visitor): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view visitors.', 403);
        }

        $row = $this->visitors->findVisitor($request->user()->tenant_id, $visitor);
        $data = $row->toArray();
        $data['id_type_label'] = $row->id_type ? (Visitor::ID_TYPES[$row->id_type] ?? $row->id_type) : null;
        $data['visits_count'] = $row->visits()->count();

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function visitorsUpdate(Request $request, string $visitor): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to update visitors.', 403);
        }

        $validated = $request->validate([
            'name_en' => ['sometimes', 'required', 'string', 'max:150'],
            'name_bn' => ['nullable', 'string', 'max:150'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'id_type' => ['nullable', Rule::in(array_keys(Visitor::ID_TYPES))],
            'id_number' => ['nullable', 'string', 'max:100'],
            'id_photo_url' => ['nullable', 'string', 'max:500'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'organization' => ['nullable', 'string', 'max:150'],
            'is_allowed' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->visitors->updateVisitor($request->user()->tenant_id, $visitor, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Visitor updated.',
        ]);
    }

    public function visitorsDestroy(Request $request, string $visitor): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to delete visitors.', 403);
        }

        try {
            $this->visitors->deleteVisitor($request->user()->tenant_id, $visitor);
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Visitor deleted.',
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to search visitors.', 403);
        }

        $validated = $request->validate([
            'query' => ['nullable', 'string', 'max:150'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'id_number' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->visitors->lookup($request->user()->tenant_id, $validated),
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to verify visitor IDs.', 403);
        }

        $validated = $request->validate([
            'visitor_id' => ['nullable', 'uuid'],
            'visit_id' => ['nullable', 'uuid'],
            'id_type' => ['nullable', Rule::in(array_keys(Visitor::ID_TYPES))],
            'id_number' => ['nullable', 'string', 'max:100'],
            'mobile' => ['nullable', 'string', 'max:40'],
            'name' => ['nullable', 'string', 'max:150'],
            'id_photo_url' => ['nullable', 'string', 'max:500'],
            'id_valid' => ['nullable', 'boolean'],
            'is_suspicious' => ['nullable', 'boolean'],
            'allowed_list_match' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->visitors->verify($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->securityError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'ID verification completed: '.ucfirst($data['result']).'.',
        ], $data['entry_denied'] ? 422 : 200);
    }

    public function verificationsIndex(Request $request): JsonResponse
    {
        if (! $this->canManageSecurity($request->user())) {
            return $this->securityError('You are not allowed to view verification history.', 403);
        }

        $validated = $request->validate([
            'result' => ['nullable', Rule::in(VisitorVerification::RESULTS)],
            'visitor_id' => ['nullable', 'uuid'],
            'visit_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->visitors->listVerifications($request->user()->tenant_id, $validated, $perPage),
        ]);
    }
}
