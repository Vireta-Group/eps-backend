<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventParticipant;
use App\Models\Tenant;
use App\Services\Event\EventRegistrationService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Public event registration form (no login): form fields/deadline/capacity/custom fields, participant registration with confirmation and digital entry pass, registration status lookup and waiting-list confirmation.', weight: 115)]
class PublicEventRegistrationController extends Controller
{
    public function __construct(
        protected EventRegistrationService $registrations
    ) {
    }

    public function showForm(Request $request, string $tenant, string $token): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        try {
            $data = $this->registrations->publicFormPayload($school, $token);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function register(Request $request, string $tenant, string $token): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        $validated = $request->validate([
            'name' => ['required_without:student_code', 'nullable', 'string', 'max:150'],
            'participant_type' => ['nullable', Rule::in(array_keys(EventParticipant::TYPES))],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'student_code' => ['nullable', 'string', 'max:50'],
            'student_id' => ['nullable', 'uuid'],
            'class_name' => ['nullable', 'string', 'max:100'],
            'section_name' => ['nullable', 'string', 'max:100'],
            'age_group' => ['nullable', 'string', 'max:50'],
            'team_name' => ['nullable', 'string', 'max:150'],
            'event_category' => ['nullable', 'string', 'max:60'],
            'tshirt_size' => ['nullable', 'string', 'max:20'],
            'food_preference' => ['nullable', Rule::in(EventParticipant::FOOD_PREFERENCES)],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'emergency_contact_relation' => ['nullable', 'string', 'max:80'],
            'custom_field_values' => ['nullable', 'array'],
            'consent_accepted' => ['nullable', 'boolean'],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
        ]);

        if (empty($validated['email']) && empty($validated['phone']) && empty($validated['student_code']) && empty($validated['student_id'])) {
            return $this->publicError('Mobile or email is required for registration.', 422, [
                'errors' => ['email' => ['Mobile or email is required for registration.']],
            ]);
        }

        try {
            $result = $this->registrations->publicRegister($school, $token, $validated);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result,
        ], 201);
    }

    public function status(Request $request, string $tenant, string $token, string $registrationNumber): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        try {
            $data = $this->registrations->publicStatus($school, $token, $registrationNumber);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 404, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function confirmWaiting(Request $request, string $tenant, string $token, string $registrationNumber): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        try {
            $data = $this->registrations->publicConfirmWaiting($school, $token, $registrationNumber);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $data['message'],
            'data' => $data,
        ]);
    }

    private function resolvePublicTenant(string $identifier): Tenant|JsonResponse
    {
        $query = Tenant::query()->where('slug', $identifier);
        if (Str::isUuid($identifier)) {
            $query->orWhere('id', $identifier);
        }

        $tenant = $query->first();
        if (! $tenant) {
            return $this->publicError('School not found.', 404);
        }

        return $tenant;
    }

    private function publicError(string $message, int $status = 422, array $extra = []): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => $message,
        ] + $extra, $status);
    }
}
