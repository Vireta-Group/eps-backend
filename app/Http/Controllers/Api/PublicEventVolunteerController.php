<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventVolunteerApplication;
use App\Models\Tenant;
use App\Services\Event\EventVolunteerService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Public event volunteer form (no login): recruitment notice with application form options, application submission, and online certificate QR verification.', weight: 115)]
class PublicEventVolunteerController extends Controller
{
    public function __construct(
        protected EventVolunteerService $volunteers
    ) {
    }

    public function showRecruitment(Request $request, string $tenant, string $token): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        try {
            $data = $this->volunteers->publicRecruitmentPayload($school, $token);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function apply(Request $request, string $tenant, string $token): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'photo_url' => ['nullable', 'string', 'max:500'],
            'availability' => ['nullable', Rule::in(array_keys(EventVolunteerApplication::AVAILABILITIES))],
            'preferred_role' => ['nullable', Rule::in(array_keys(EventVolunteerApplication::PREFERRED_ROLES))],
            'previous_experience' => ['nullable', 'string', 'max:2000'],
            'special_skills' => ['nullable', 'string', 'max:2000'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:30'],
            'tshirt_size' => ['nullable', 'string', 'max:20'],
        ]);

        if (empty($validated['phone']) && empty($validated['email'])) {
            return $this->publicError('Mobile or email is required to apply as a volunteer.', 422, [
                'errors' => ['phone' => ['Mobile or email is required to apply as a volunteer.']],
            ]);
        }

        try {
            $recruitment = $this->volunteers->findRecruitmentByToken($school, $token);
            $result = $this->volunteers->apply($recruitment->event, $validated, null, true);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['application'],
        ], 201);
    }

    public function verifyCertificate(Request $request, string $code): JsonResponse
    {
        $data = $this->volunteers->verifyCertificate($code);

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
