<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithSecurity;
use App\Http\Controllers\Controller;
use App\Models\EmergencyContactEntry;
use App\Models\User;
use App\Services\Security\EmergencyContactService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Security Management', description: 'Emergency contact directory: internal/external/management contacts, 20 contact types, primary/secondary/backup numbers, availability and response times, one-click dialing with call logs and tel: URL, one-click speed dials, quick-access contact list, most-called stats, offline-ready contact list, printable emergency contact list PDF HTML and 6-month contact update tracking with reminders.', weight: 116)]
class EmergencyContactController extends Controller
{
    use InteractsWithSecurity;

    public function __construct(
        protected EmergencyContactService $contacts
    ) {
    }

    protected function canAccessContacts(User $user): bool
    {
        if ($this->isSecurityAdmin($user)) {
            return true;
        }

        return $this->userHasAnyRole($user, [
            'security_manager',
            'security_officer',
            'security_staff',
            'security_guard',
            'gate_staff',
            'school_admin',
            'principal',
            'vice_principal',
        ]);
    }

    protected function validationFailure(ValidationException $e): JsonResponse
    {
        $status = str_contains(strtolower($e->getMessage()), 'permission') ? 403 : 422;

        return $this->securityError($e->getMessage(), $status, ['errors' => $e->errors()]);
    }

    protected function contactValidationRules(bool $creating): array
    {
        return [
            'category' => [$creating ? 'required' : 'sometimes', Rule::in(array_keys(EmergencyContactEntry::CATEGORIES))],
            'contact_type' => ['sometimes', 'nullable', Rule::in(array_keys(EmergencyContactEntry::CONTACT_TYPES))],
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:150'],
            'designation' => ['sometimes', 'nullable', 'string', 'max:150'],
            'organization' => ['sometimes', 'nullable', 'string', 'max:150'],
            'primary_phone' => [$creating ? 'required' : 'sometimes', 'string', 'max:40'],
            'secondary_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'email' => ['sometimes', 'nullable', 'email', 'max:150'],
            'address' => ['sometimes', 'nullable', 'string'],
            'response_time' => ['sometimes', 'nullable', 'string', 'max:100'],
            'availability' => ['sometimes', 'nullable', Rule::in(array_keys(EmergencyContactEntry::AVAILABILITIES))],
            'backup_contact_name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'backup_contact_phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'last_updated_date' => ['sometimes', 'nullable', 'date'],
            'sort_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
            'notes' => ['sometimes', 'nullable', 'string'],
            'in_speed_dial' => ['sometimes', 'boolean'],
            'speed_dial_label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'dial_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
        ];
    }

    // ===== Meta & Dashboard =====

    public function meta(Request $request): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to access emergency contacts.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->meta(),
        ]);
    }

    public function dashboard(Request $request): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to view emergency contacts.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->dashboard($request->user()->tenant_id),
        ]);
    }

    // ===== Contact Directory =====

    public function index(Request $request): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to view emergency contacts.', 403);
        }

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(array_keys(EmergencyContactEntry::CATEGORIES))],
            'contact_type' => ['nullable', Rule::in(array_keys(EmergencyContactEntry::CONTACT_TYPES))],
            'availability' => ['nullable', Rule::in(array_keys(EmergencyContactEntry::AVAILABILITIES))],
            'is_active' => ['nullable', 'boolean'],
            'update_status' => ['nullable', Rule::in(['overdue', 'up_to_date'])],
            'search' => ['nullable', 'string', 'max:150'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $perPage = (int) ($validated['per_page'] ?? 25);
        unset($validated['per_page']);

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->listContacts($request->user()->tenant_id, $validated, $perPage),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to create emergency contacts.', 403);
        }

        $validated = $request->validate($this->contactValidationRules(true));

        try {
            $data = $this->contacts->createContact($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency contact created.',
        ], 201);
    }

    public function show(Request $request, string $contact): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to view emergency contacts.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->showContact($request->user()->tenant_id, $contact),
        ]);
    }

    public function update(Request $request, string $contact): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to update emergency contacts.', 403);
        }

        $validated = $request->validate($this->contactValidationRules(false));

        try {
            $data = $this->contacts->updateContact($request->user()->tenant_id, $contact, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency contact updated.',
        ]);
    }

    public function destroy(Request $request, string $contact): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to delete emergency contacts.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->deleteContact($request->user()->tenant_id, $contact),
            'message' => 'Emergency contact deleted.',
        ]);
    }

    public function offline(Request $request): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to view emergency contacts.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->offlineList($request->user()->tenant_id),
        ]);
    }

    public function contactListPdf(Request $request): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to view the emergency contact list.', 403);
        }

        $validated = $request->validate([
            'category' => ['nullable', Rule::in(array_keys(EmergencyContactEntry::CATEGORIES))],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->contactListDocument($request->user()->tenant_id, $validated),
        ]);
    }

    public function quickAccess(Request $request): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to view emergency quick access.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->quickAccess($request->user()->tenant_id),
        ]);
    }

    public function mostCalled(Request $request): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to view emergency call statistics.', 403);
        }

        $validated = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->mostCalled($request->user()->tenant_id, (int) ($validated['limit'] ?? 10)),
        ]);
    }

    public function dial(Request $request, string $contact): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to dial emergency contacts.', 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $data = $this->contacts->dial($request->user()->tenant_id, $contact, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Emergency call logged.',
        ]);
    }

    // ===== Speed Dial =====

    public function speedDialsIndex(Request $request): JsonResponse
    {
        if (! $this->canAccessContacts($request->user())) {
            return $this->securityError('You are not allowed to view speed dials.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->listSpeedDials($request->user()->tenant_id),
        ]);
    }

    public function speedDialsStore(Request $request): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to manage speed dials.', 403);
        }

        $validated = $request->validate([
            'contact_id' => ['required', 'uuid'],
            'label' => ['nullable', 'string', 'max:100'],
            'dial_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        try {
            $data = $this->contacts->createSpeedDial($request->user()->tenant_id, $validated, $request->user());
        } catch (ValidationException $e) {
            return $this->validationFailure($e);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
            'message' => 'Speed dial saved.',
        ], 201);
    }

    public function speedDialsUpdate(Request $request, string $speedDial): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to manage speed dials.', 403);
        }

        $validated = $request->validate([
            'label' => ['sometimes', 'nullable', 'string', 'max:100'],
            'dial_order' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->updateSpeedDial($request->user()->tenant_id, $speedDial, $validated),
            'message' => 'Speed dial updated.',
        ]);
    }

    public function speedDialsDestroy(Request $request, string $speedDial): JsonResponse
    {
        if (! $this->isSecurityAdmin($request->user())) {
            return $this->securityError('You are not allowed to manage speed dials.', 403);
        }

        return response()->json([
            'status' => 'success',
            'data' => $this->contacts->deleteSpeedDial($request->user()->tenant_id, $speedDial),
            'message' => 'Speed dial deleted.',
        ]);
    }
}
