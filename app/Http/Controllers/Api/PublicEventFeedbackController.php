<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventFeedbackResponse;
use App\Models\Tenant;
use App\Services\Event\EventFeedbackService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

#[Group('Event Management', description: 'Public event feedback form (no login): rating categories, written feedback, would-attend-next-year selection, anonymous or identified submission via public link/QR token.', weight: 115)]
class PublicEventFeedbackController extends Controller
{
    public function __construct(
        protected EventFeedbackService $feedback
    ) {
    }

    public function showForm(Request $request, string $tenant, string $token): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        try {
            $data = $this->feedback->publicFormPayload($school, $token);
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    public function submit(Request $request, string $tenant, string $token): JsonResponse
    {
        $school = $this->resolvePublicTenant($tenant);
        if ($school instanceof JsonResponse) {
            return $school;
        }

        $validated = $request->validate([
            'overall_rating' => ['required', 'integer', 'min:1', 'max:5'],
            'program_quality' => ['nullable', 'integer', 'min:1', 'max:5'],
            'organization' => ['nullable', 'integer', 'min:1', 'max:5'],
            'venue_facility' => ['nullable', 'integer', 'min:1', 'max:5'],
            'food_refreshment' => ['nullable', 'integer', 'min:1', 'max:5'],
            'host_mc_performance' => ['nullable', 'integer', 'min:1', 'max:5'],
            'time_management' => ['nullable', 'integer', 'min:1', 'max:5'],
            'highlights' => ['nullable', 'string', 'max:4000'],
            'improvements' => ['nullable', 'string', 'max:4000'],
            'suggestions' => ['nullable', 'string', 'max:4000'],
            'attend_next_year' => ['nullable', Rule::in(EventFeedbackResponse::ATTEND_OPTIONS)],
            'respondent_name' => ['nullable', 'string', 'max:150'],
            'name' => ['nullable', 'string', 'max:150'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'participant_id' => ['nullable', 'uuid'],
            'source' => ['nullable', Rule::in(EventFeedbackResponse::SOURCES)],
            'qr' => ['nullable', 'boolean'],
        ]);

        try {
            $result = $this->feedback->submitResponse($school, $token, $validated, $request->ip());
        } catch (ValidationException $e) {
            return $this->publicError($e->getMessage(), 422, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $result['response'],
        ], 201);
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
