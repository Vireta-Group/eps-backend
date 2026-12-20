<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibrarySetting;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Library Management', description: 'Digital resources, online reading, digital borrowing, members, policies, cards and analytics.', weight: 116)]
class LibrarySettingController extends Controller
{
    use ResolvesLibraryMember;

    public function showSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $settings = LibrarySetting::forTenant($tenant->id);

        return response()->json([
            'status' => 'success',
            'data' => $settings->fresh(),
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        $settings = LibrarySetting::forTenant($tenant->id);

        $validated = $request->validate([
            'digital_max_file_size_mb' => ['sometimes', 'integer', 'min:1', 'max:1024'],
            'virus_scan_enabled' => ['sometimes', 'boolean'],
            'digital_max_borrowings' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'digital_borrowing_period_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'digital_max_renewals' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'digital_reservation_expiry_days' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'digital_default_simultaneous_access' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'digital_default_time_limit_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1440'],
        ]);

        $settings->update($validated + ['updated_by' => $request->user()->id]);

        return response()->json([
            'status' => 'success',
            'message' => 'Library settings updated.',
            'data' => $settings->fresh(),
        ]);
    }
}
