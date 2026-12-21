<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ResolvesLibraryMember;
use App\Http\Controllers\Controller;
use App\Models\LibrarySetting;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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
            'due_date_calculation' => ['sometimes', Rule::in(['calendar', 'working_days'])],
            'extend_due_date_for_holidays' => ['sometimes', 'boolean'],
            'fine_calculation_method' => ['sometimes', Rule::in(['calendar', 'working_days'])],
            'fine_cap_type' => ['sometimes', Rule::in(['fixed', 'book_price_percent'])],
            'fine_max_fixed' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'fine_book_price_cap_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'reservation_hold_days' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'reservation_reminder_hours' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'waive_librarian_max_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'lost_processing_fee' => ['sometimes', 'numeric', 'min:0', 'max:100000'],
            'depreciation_rate_percent' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'low_stock_threshold' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'weeding_no_issue_years' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'opac_public_enabled' => ['sometimes', 'boolean'],
        ]);

        $settings->update($validated + ['updated_by' => $request->user()->id]);

        return response()->json([
            'status' => 'success',
            'message' => 'Library settings updated.',
            'data' => $settings->fresh(),
        ]);
    }
}
