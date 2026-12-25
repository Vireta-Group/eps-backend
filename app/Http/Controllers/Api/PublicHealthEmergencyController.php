<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\InteractsWithHealth;
use App\Http\Controllers\Controller;
use App\Services\Health\StudentHealthProfileService;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

#[Group('Health Management', description: 'Module 17 Phase 2: Public Emergency Health Access - login-free emergency page accessed by scanning a student health QR code. Shows blood group, critical allergies, current medications, chronic conditions, emergency contact, preferred hospital and special instructions.', weight: 127)]
class PublicHealthEmergencyController extends Controller
{
    use InteractsWithHealth;

    public function __construct(
        protected StudentHealthProfileService $profiles
    ) {
    }

    public function emergency(Request $request, string $token): JsonResponse
    {
        try {
            $data = $this->profiles->emergencyByToken($token);
        } catch (ValidationException $e) {
            return $this->healthError($e->getMessage(), 404, ['errors' => $e->errors()]);
        }

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }
}
