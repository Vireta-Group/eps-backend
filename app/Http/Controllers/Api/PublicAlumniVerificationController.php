<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Alumni\AlumniContactService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

#[Group('Alumni Management', description: 'Module 19 Phase 1: Public Alumni Email Verification (no login required) - verifies the alumni contact email using the emailed verification link token.', weight: 149)]
class PublicAlumniVerificationController extends Controller
{
    public function __construct(
        protected AlumniContactService $contacts
    ) {
    }

    public function verifyEmail(string $token): JsonResponse
    {
        try {
            $result = $this->contacts->verifyEmailToken($token);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Email verified successfully.',
            'data' => [
                'already_verified' => $result['already_verified'],
                'request' => $result['request'],
                'contact' => $result['contact'] ?? null,
            ],
        ]);
    }
}
