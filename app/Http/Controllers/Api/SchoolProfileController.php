<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Holiday;
use App\Models\TenantAddress;
use App\Models\TenantContact;
use App\Models\TenantLanguage;
use App\Models\TenantSetting;
use App\Models\User;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

#[Group('System Settings', description: 'School profile, roles & permissions, notifications, integrations, security, audit log, backup, API keys and webhooks.', weight: 80)]
class SchoolProfileController extends Controller
{
    // ── ১. School Profile ─────────────────────────────────────────────

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant->load(['addresses', 'contacts']);

        return response()->json([
            'status' => 'success',
            'data' => [
                'identity' => [
                    'name_bn' => $tenant->name_bn,
                    'name_en' => $tenant->name_en,
                    'name_short' => $tenant->name_short,
                    'school_code' => $tenant->slug, // পরিবর্তন করা যাবে না
                    'school_type' => $tenant->school_type,
                    'established_year' => $tenant->established_year,
                ],
                'branding' => $tenant->settings['branding'] ?? [],
                'contact' => [
                    'phone_primary' => $tenant->phone_primary,
                    'phone_secondary' => $tenant->phone_secondary,
                    'whatsapp_number' => $tenant->whatsapp_number,
                    'email' => $tenant->email,
                    'website_url' => $tenant->website_url,
                    'extra' => $tenant->settings['contact'] ?? [],
                ],
                'legal' => array_merge([
                    'eiin_number' => $tenant->eiin_number,
                    'board_affiliation' => $tenant->board_affiliation,
                    'mpo_status' => $tenant->mpo_status,
                    'mpo_index' => $tenant->mpo_index,
                    'tin_number' => $tenant->tin_number,
                ], $tenant->settings['legal'] ?? []),
                'addresses' => $tenant->addresses,
                'key_personnel' => $tenant->contacts,
                'logo_url' => $tenant->logo_url,
                'timezone' => $tenant->timezone,
                'default_language' => $tenant->default_language,
                'currency' => $tenant->currency,
                'date_format' => $tenant->date_format,
                'name_change_history' => $this->nameChangeHistory($tenant->id),
            ],
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'name_bn' => ['sometimes', 'string', 'max:200'],
            'name_en' => ['sometimes', 'string', 'max:200'],
            'name_short' => ['sometimes', 'nullable', 'string', 'max:50'],
            'school_type' => ['sometimes', 'string', 'max:50'],
            'established_year' => ['sometimes', 'integer', 'min:1800', 'max:'.(int) date('Y')],
            'confirm_name_change' => ['sometimes', 'boolean'],

            // Contact
            'phone_primary' => ['sometimes', 'nullable', 'string', 'max:30'],
            'phone_secondary' => ['sometimes', 'nullable', 'string', 'max:30'],
            'whatsapp_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'nullable', 'email', 'max:254'],
            'website_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'facebook_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'youtube_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'twitter_handle' => ['sometimes', 'nullable', 'string', 'max:100'],
            'linkedin_url' => ['sometimes', 'nullable', 'url', 'max:500'],

            // Legal
            'eiin_number' => ['sometimes', 'nullable', 'string', 'max:20'],
            'board_affiliation' => ['sometimes', 'nullable', 'string', 'max:100'],
            'mpo_status' => ['sometimes', 'boolean'],
            'mpo_index' => ['sometimes', 'nullable', 'string', 'max:50'],
            'tin_number' => ['sometimes', 'nullable', 'string', 'max:30'],
            'trade_license' => ['sometimes', 'nullable', 'array'],
            'fire_license' => ['sometimes', 'nullable', 'array'],
            'education_license' => ['sometimes', 'nullable', 'array'],

            // Branding (Color Picker / HEX / Brand Font)
            'branding' => ['sometimes', 'array'],
            'branding.primary_color' => ['sometimes', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'branding.secondary_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'branding.accent_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'branding.brand_font' => ['sometimes', 'nullable', 'string', 'max:100'],
            'branding.secondary_logo_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'branding.dark_logo_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'branding.favicon_url' => ['sometimes', 'nullable', 'url', 'max:500'],
            'branding.logo_url' => ['sometimes', 'nullable', 'url', 'max:500'],

            // Language & Timezone
            'default_language' => ['sometimes', 'string', 'max:10'],
            'timezone' => ['sometimes', 'string', 'max:64'],
            'currency' => ['sometimes', 'string', 'max:10'],
            'date_format' => ['sometimes', 'string', 'max:20'],
        ]);

        // নাম পরিবর্তনে Confirmation নিতে হবে
        $changingName = isset($validated['name_bn']) && $validated['name_bn'] !== $tenant->name_bn
            || isset($validated['name_en']) && $validated['name_en'] !== $tenant->name_en;

        if ($changingName && ! ($validated['confirm_name_change'] ?? false)) {
            return response()->json([
                'status' => 'error',
                'message' => 'School name change requires confirmation. Pass confirm_name_change = true.',
            ], 422);
        }

        // tenants টেবিলে নেই এমন ফিল্ড — tenant.settings JSON এ রাখা হয়
        $settings = $tenant->settings ?? [];

        if (isset($validated['branding'])) {
            $settings['branding'] = array_merge($settings['branding'] ?? [], $validated['branding']);
            unset($validated['branding']);
        }

        foreach (['facebook_url', 'youtube_url', 'twitter_handle', 'linkedin_url'] as $socialKey) {
            if (array_key_exists($socialKey, $validated)) {
                $settings['contact'][$socialKey] = $validated[$socialKey];
                unset($validated[$socialKey]);
            }
        }

        foreach (['trade_license', 'fire_license', 'education_license'] as $legalKey) {
            if (array_key_exists($legalKey, $validated)) {
                $settings['legal'][$legalKey] = $validated[$legalKey];
                unset($validated[$legalKey]);
            }
        }

        if ($settings !== ($tenant->settings ?? [])) {
            $validated['settings'] = $settings;
        }

        unset($validated['confirm_name_change']);

        $oldValues = $tenant->only(array_keys($validated));
        $oldBranding = $tenant->settings['branding'] ?? null;

        $tenant->update($validated);

        // নাম পরিবর্তনের ইতিহাস রেকর্ড থাকবে
        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id,
            userId: $request->user()->id,
            userType: $request->user()->user_type,
            action: 'update',
            module: 'settings',
            entityType: 'SchoolProfile',
            entityId: $tenant->id,
            oldValues: array_merge($oldValues, ['branding' => $oldBranding]),
            newValues: array_merge($validated, ['branding' => $tenant->settings['branding'] ?? null]),
            ip: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'School profile updated successfully.',
            'data' => $tenant->fresh(['addresses', 'contacts']),
        ]);
    }

    public function saveAddress(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'address_id' => ['sometimes', 'uuid'],
            'address_type' => ['sometimes', 'string', 'max:30'],
            'division' => ['required', 'string', 'max:100'],
            'district' => ['required', 'string', 'max:100'],
            'upazila' => ['nullable', 'string', 'max:100'],
            'post_office' => ['nullable', 'string', 'max:100'],
            'post_code' => ['nullable', 'string', 'max:10'],
            'village_area' => ['nullable', 'string', 'max:200'],
            'full_address' => ['nullable', 'string', 'max:500'],
            'full_address_en' => ['nullable', 'string', 'max:500'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'google_map_url' => ['nullable', 'url', 'max:500'],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        $address = isset($validated['address_id'])
            ? TenantAddress::where('tenant_id', $tenant->id)->where('id', $validated['address_id'])->firstOrFail()
            : null;

        $old = $address?->only(array_keys($validated));

        if ($validated['is_primary'] ?? false) {
            TenantAddress::where('tenant_id', $tenant->id)->update(['is_primary' => false]);
        }

        $data = array_merge(['tenant_id' => $tenant->id], $validated);

        if ($address) {
            $address->update($data);
        } else {
            $address = TenantAddress::create($data);
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id,
            userId: $request->user()->id,
            userType: $request->user()->user_type,
            action: $old ? 'update' : 'create',
            module: 'settings',
            entityType: 'SchoolAddress',
            entityId: $address->id,
            oldValues: $old,
            newValues: $address->only(array_keys($validated)),
            ip: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $address]);
    }

    public function saveContact(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'contact_id' => ['sometimes', 'uuid'],
            'contact_type' => ['required', 'string', 'max:50'], // principal|vice_principal|admin_officer|admission
            'name_bn' => ['nullable', 'string', 'max:200'],
            'name_en' => ['nullable', 'string', 'max:200'],
            'designation' => ['nullable', 'string', 'max:100'],
            'mobile' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:254'],
            'signature_url' => ['nullable', 'url', 'max:500'],
            'photo_url' => ['nullable', 'url', 'max:500'],
            'is_primary' => ['sometimes', 'boolean'],
        ]);

        $contact = isset($validated['contact_id'])
            ? TenantContact::where('tenant_id', $tenant->id)->where('id', $validated['contact_id'])->firstOrFail()
            : null;

        $old = $contact?->only(array_keys($validated));

        $data = array_merge(['tenant_id' => $tenant->id], $validated);

        if ($contact) {
            $contact->update($data);
        } else {
            $contact = TenantContact::create($data);
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id,
            userId: $request->user()->id,
            userType: $request->user()->user_type,
            action: $old ? 'update' : 'create',
            module: 'settings',
            entityType: 'SchoolContact',
            entityId: $contact->id,
            oldValues: $old,
            newValues: $contact->only(array_keys($validated)),
            ip: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $contact]);
    }

    // ── Working Day নির্ধারণ + Working Hours ─────────────────────────

    public function showWorkingDays(Request $request): JsonResponse
    {
        $row = TenantSetting::where('tenant_id', $request->user()->tenant_id)
            ->where('group_key', 'working_hours')->first();

        return response()->json([
            'status' => 'success',
            'data' => $row?->settings ?? [],
        ]);
    }

    public function updateWorkingDays(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'working_days' => ['sometimes', 'array'], // ['sat','sun','mon','tue','wed','thu']
            'working_days.*' => ['string', 'in:sat,sun,mon,tue,wed,thu,fri'],
            'weekend_policy' => ['sometimes', 'string', 'in:friday_saturday,saturday_sunday,friday_only,custom'],
            'half_day' => ['sometimes', 'array'],
            'half_day.*' => ['string', 'in:sat,sun,mon,tue,wed,thu,fri'],
            'school_start_time' => ['sometimes', 'date_format:H:i'],
            'school_end_time' => ['sometimes', 'date_format:H:i'],
            'office_start_time' => ['sometimes', 'date_format:H:i'],
            'office_end_time' => ['sometimes', 'date_format:H:i'],
            'shifts' => ['sometimes', 'array'],
            'shifts.morning.start_time' => ['sometimes', 'date_format:H:i'],
            'shifts.morning.end_time' => ['sometimes', 'date_format:H:i'],
            'shifts.day.start_time' => ['sometimes', 'date_format:H:i'],
            'shifts.day.end_time' => ['sometimes', 'date_format:H:i'],
            'shifts.evening.start_time' => ['sometimes', 'date_format:H:i'],
            'shifts.evening.end_time' => ['sometimes', 'date_format:H:i'],
            'gate_opening_time' => ['sometimes', 'date_format:H:i'],
            'gate_closing_time' => ['sometimes', 'date_format:H:i'],
        ]);

        $row = TenantSetting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'group_key' => 'working_hours'],
            ['settings' => $validated]
        );

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id,
            userId: $request->user()->id,
            userType: $request->user()->user_type,
            action: 'update',
            module: 'settings',
            entityType: 'WorkingHours',
            entityId: $row->id,
            oldValues: null,
            newValues: $validated,
            ip: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $row->settings]);
    }

    /**
     * Monthly Working Day Count Auto Calculate (Fee/Salary/Attendance % এ ব্যবহার)।
     */
    public function monthlyWorkingDayCount(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'year' => ['required', 'integer', 'min:2000', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $row = TenantSetting::where('tenant_id', $tenant->id)
            ->where('group_key', 'working_hours')->first();
        $settings = $row?->settings ?? [];

        $workingDays = $settings['working_days'] ?? ['sat', 'sun', 'mon', 'tue', 'wed', 'thu'];
        $halfDays = $settings['half_day'] ?? [];

        $start = \Illuminate\Support\Carbon::create($validated['year'], $validated['month'], 1)->startOfMonth();
        $end = $start->copy()->endOfMonth();

        $holidays = Holiday::where('tenant_id', $tenant->id)
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->get();

        $holidayDates = collect();
        foreach ($holidays as $holiday) {
            $cursor = $holiday->start_date->copy()->max($start);
            while ($cursor <= $holiday->end_date && $cursor <= $end) {
                if (! $holiday->is_half_day) {
                    $holidayDates->push($cursor->toDateString());
                }
                $cursor->addDay();
            }
        }

        $total = 0;
        $half = 0;
        $cursor = $start->copy();
        while ($cursor <= $end) {
            $dayCode = strtolower($cursor->format('D'));

            if (! in_array($dayCode, $workingDays, true)) {
                $cursor->addDay();
                continue;
            }
            if ($holidayDates->contains($cursor->toDateString())) {
                $cursor->addDay();
                continue;
            }
            if (in_array($dayCode, $halfDays, true)) {
                $half++;
            } else {
                $total++;
            }
            $cursor->addDay();
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'year' => $validated['year'],
                'month' => $validated['month'],
                'working_days' => $total,
                'half_days' => $half,
                'effective_working_days' => $total + ($half / 2),
                'holidays_in_month' => $holidays->count(),
            ],
        ]);
    }

    // ── Academic Year Transition Settings ─────────────────────────────

    public function showYearTransition(Request $request): JsonResponse
    {
        $row = TenantSetting::where('tenant_id', $request->user()->tenant_id)
            ->where('group_key', 'year_transition')->first();

        return response()->json(['status' => 'success', 'data' => $row?->settings ?? []]);
    }

    public function updateYearTransition(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'automatic_year_change' => ['sometimes', 'boolean'],
            'transition_date' => ['sometimes', 'nullable', 'date'],
            'confirmation_required' => ['sometimes', 'boolean'],
            'year_end_checklist' => ['sometimes', 'array'],
            'year_end_checklist.*' => ['string', 'max:100'],
        ]);

        $row = TenantSetting::updateOrCreate(
            ['tenant_id' => $tenant->id, 'group_key' => 'year_transition'],
            ['settings' => $validated]
        );

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id,
            userId: $request->user()->id,
            userType: $request->user()->user_type,
            action: 'update',
            module: 'settings',
            entityType: 'YearTransition',
            entityId: $row->id,
            newValues: $validated,
            ip: $request->ip(),
            userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $row->settings]);
    }

    // ── Language নির্ধারণ ─────────────────────────────────────────────

    public function indexLanguages(Request $request): JsonResponse
    {
        $languages = TenantLanguage::where('tenant_id', $request->user()->tenant_id)
            ->orderByDesc('is_default')->orderBy('language_code')->get();

        return response()->json(['status' => 'success', 'data' => $languages]);
    }

    public function storeLanguage(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'language_code' => ['required', 'string', 'max:10'],
            'language_name' => ['required', 'string', 'max:100'],
            'is_default' => ['sometimes', 'boolean'],
            'is_rtl' => ['sometimes', 'boolean'],
        ]);

        $exists = TenantLanguage::where('tenant_id', $tenant->id)
            ->where('language_code', $validated['language_code'])->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'This language already exists.',
            ], 422);
        }

        $language = TenantLanguage::create(array_merge($validated, [
            'tenant_id' => $tenant->id,
            'created_by' => $request->user()->id,
        ]));

        if ($validated['is_default'] ?? false) {
            TenantLanguage::where('tenant_id', $tenant->id)->where('id', '!=', $language->id)->update(['is_default' => false]);
            $tenant->update(['default_language' => $validated['language_code']]);
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'TenantLanguage', entityId: $language->id,
            newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $language], 201);
    }

    public function setDefaultLanguage(Request $request, TenantLanguage $language): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($language->tenant_id !== $tenant->id) {
            abort(404);
        }

        TenantLanguage::where('tenant_id', $tenant->id)->update(['is_default' => false]);
        $language->update(['is_default' => true]);
        $tenant->update(['default_language' => $language->language_code]);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'TenantLanguage', entityId: $language->id,
            newValues: ['is_default' => true, 'language_code' => $language->language_code],
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Default language updated.']);
    }

    public function deleteLanguage(Request $request, TenantLanguage $language): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($language->tenant_id !== $tenant->id) {
            abort(404);
        }

        if ($language->is_default) {
            return response()->json([
                'status' => 'error',
                'message' => 'Default language cannot be deleted. Set another default first.',
            ], 422);
        }

        $old = $language->only(['language_code', 'language_name', 'is_default', 'is_rtl']);
        $language->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'settings', entityType: 'TenantLanguage', entityId: $language->id,
            oldValues: $old, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Language removed.']);
    }

    // ── Holiday Calendar ──────────────────────────────────────────────

    public function indexHolidays(Request $request): JsonResponse
    {
        $query = Holiday::where('tenant_id', $request->user()->tenant_id);

        if ($request->filled('year')) {
            $query->whereYear('start_date', $request->integer('year'));
        }
        if ($request->filled('type')) {
            $query->where('holiday_type', $request->string('type'));
        }

        $holidays = $query->orderBy('start_date')->get();

        return response()->json(['status' => 'success', 'data' => $holidays]);
    }

    public function storeHoliday(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $this->holidayValidation($request);

        $holiday = Holiday::create(array_merge($validated, [
            'tenant_id' => $tenant->id,
            'created_by' => $request->user()->id,
        ]));

        // Emergency Holiday — সবাইকে Immediate Notification (admin + webhook event)
        if ($validated['holiday_type'] === Holiday::TYPE_EMERGENCY) {
            app(\App\Services\Settings\WebhookService::class)->dispatch($tenant->id, 'holiday.emergency', [
                'holiday_name' => $holiday->holiday_name,
                'start_date' => $holiday->start_date->toDateString(),
                'end_date' => $holiday->end_date->toDateString(),
                'description' => $holiday->description,
                'declared_at' => now()->toIso8601String(),
            ]);

            $dispatcher = app(\App\Services\Settings\NotificationDispatchService::class);

            User::where('tenant_id', $tenant->id)
                ->whereHas('roles', fn ($q) => $q->whereIn('slug', ['school_admin', 'principal', 'vice_principal']))
                ->get(['id', 'phone', 'email', 'user_type'])
                ->each(function ($admin) use ($dispatcher, $tenant, $holiday) {
                    $dispatcher->queue(
                        $tenant->id,
                        'emergency.alert',
                        'sms',
                        [
                            'emergency_type' => 'আকস্মিক ছুটি: '.$holiday->holiday_name,
                            'school_name' => $tenant->name_bn,
                            'instructions' => $holiday->description ?? 'পরদিন নিয়মিত ক্লাস চালু হবে।',
                        ],
                        $admin->id,
                        'user',
                        $admin->phone,
                        $admin->email
                    );
                });
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'Holiday', entityId: $holiday->id,
            newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $holiday], 201);
    }

    public function showHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        if ($holiday->tenant_id !== $request->user()->tenant_id) {
            abort(404);
        }

        return response()->json(['status' => 'success', 'data' => $holiday]);
    }

    public function updateHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($holiday->tenant_id !== $tenant->id) {
            abort(404);
        }

        $validated = $this->holidayValidation($request);
        $old = $holiday->only(array_keys($validated));
        $holiday->update($validated);

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'update', module: 'settings', entityType: 'Holiday', entityId: $holiday->id,
            oldValues: $old, newValues: $validated, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $holiday->fresh()]);
    }

    public function deleteHoliday(Request $request, Holiday $holiday): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($holiday->tenant_id !== $tenant->id) {
            abort(404);
        }

        $old = $holiday->only(['holiday_name', 'holiday_type', 'start_date', 'end_date']);
        $holiday->delete();

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'delete', module: 'settings', entityType: 'Holiday', entityId: $holiday->id,
            oldValues: $old, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'message' => 'Holiday deleted.']);
    }

    /**
     * Bulk Import (Government Holiday List Excel থেকে — frontend JSON array পাঠায়)।
     */
    public function bulkImportHolidays(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'holidays' => ['required', 'array', 'min:1', 'max:500'],
            'holidays.*.holiday_name' => ['required', 'string', 'max:200'],
            'holidays.*.holiday_name_bn' => ['nullable', 'string', 'max:300'],
            'holidays.*.holiday_type' => ['required', 'string', 'in:national,religious,school,exam,emergency,vacation,custom'],
            'holidays.*.start_date' => ['required', 'date'],
            'holidays.*.end_date' => ['required', 'date'],
            'holidays.*.is_half_day' => ['sometimes', 'boolean'],
            'holidays.*.is_recurring' => ['sometimes', 'boolean'],
            'holidays.*.description' => ['sometimes', 'nullable', 'string'],
            'holidays.*.color' => ['sometimes', 'string', 'max:20'],
        ]);

        $created = 0;

        DB::transaction(function () use ($validated, $tenant, $request, &$created) {
            foreach ($validated['holidays'] as $item) {
                Holiday::create(array_merge($item, [
                    'tenant_id' => $tenant->id,
                    'created_by' => $request->user()->id,
                ]));
                $created++;
            }
        });

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'create', module: 'settings', entityType: 'Holiday',
            newValues: ['bulk_import_count' => $created], ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => $created.' holidays imported.',
        ]);
    }

    // ── Settings Management: Export / Import / Rollback ───────────────

    /**
     * Settings Export (JSON Format)।
     */
    public function exportSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $payload = [
            'exported_at' => now()->toIso8601String(),
            'version' => 1,
            'tenant' => $tenant->only([
                'name_bn', 'name_en', 'name_short', 'school_type', 'eiin_number', 'board_affiliation',
                'mpo_status', 'mpo_index', 'tin_number', 'phone_primary', 'phone_secondary',
                'whatsapp_number', 'email', 'website_url', 'timezone', 'default_language',
                'currency', 'date_format', 'settings',
            ]),
            'addresses' => TenantAddress::where('tenant_id', $tenant->id)->get()->makeHidden(['id', 'tenant_id', 'created_at', 'updated_at'])->toArray(),
            'contacts' => TenantContact::where('tenant_id', $tenant->id)->get()->makeHidden(['id', 'tenant_id', 'created_at', 'updated_at'])->toArray(),
            'languages' => TenantLanguage::where('tenant_id', $tenant->id)->get()->makeHidden(['id', 'tenant_id', 'created_at', 'updated_at'])->toArray(),
            'settings_groups' => TenantSetting::where('tenant_id', $tenant->id)->get(['group_key', 'settings'])->toArray(),
            'holidays' => Holiday::where('tenant_id', $tenant->id)->get()->makeHidden(['id', 'tenant_id', 'created_by', 'created_at', 'updated_at'])->toArray(),
        ];

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'export', module: 'settings', entityType: 'SettingsExport',
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'data' => $payload,
        ]);
    }

    /**
     * Settings Import (JSON Format — নতুন School Setup এ Template Apply)।
     */
    public function importSettings(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;

        $validated = $request->validate([
            'payload' => ['required', 'array'],
            'payload.tenant' => ['sometimes', 'array'],
            'payload.settings_groups' => ['sometimes', 'array'],
            'payload.holidays' => ['sometimes', 'array'],
            'payload.languages' => ['sometimes', 'array'],
        ]);

        $payload = $validated['payload'];
        $applied = ['tenant_fields' => 0, 'settings_groups' => 0, 'holidays' => 0, 'languages' => 0];

        // Tenant profile fields (school code/slug বাদে)
        if (! empty($payload['tenant'])) {
            $fields = collect($payload['tenant'])->except(['slug', 'subdomain', 'custom_domain'])->only([
                'name_bn', 'name_en', 'name_short', 'school_type', 'eiin_number', 'board_affiliation',
                'mpo_status', 'mpo_index', 'tin_number', 'phone_primary', 'phone_secondary',
                'whatsapp_number', 'email', 'website_url', 'timezone', 'default_language',
                'currency', 'date_format', 'settings',
            ])->toArray();

            $tenant->update($fields);
            $applied['tenant_fields'] = count($fields);
        }

        foreach ($payload['settings_groups'] ?? [] as $group) {
            if (empty($group['group_key'])) {
                continue;
            }

            TenantSetting::updateOrCreate(
                ['tenant_id' => $tenant->id, 'group_key' => $group['group_key']],
                ['settings' => (array) ($group['settings'] ?? [])]
            );
            $applied['settings_groups']++;
        }

        foreach ($payload['holidays'] ?? [] as $item) {
            if (empty($item['holiday_name']) || empty($item['start_date'])) {
                continue;
            }

            Holiday::create([
                'tenant_id' => $tenant->id,
                'holiday_name' => $item['holiday_name'],
                'holiday_name_bn' => $item['holiday_name_bn'] ?? null,
                'holiday_type' => $item['holiday_type'] ?? 'custom',
                'start_date' => $item['start_date'],
                'end_date' => $item['end_date'] ?? $item['start_date'],
                'is_half_day' => (bool) ($item['is_half_day'] ?? false),
                'is_recurring' => (bool) ($item['is_recurring'] ?? false),
                'description' => $item['description'] ?? null,
                'color' => $item['color'] ?? '#ef4444',
                'created_by' => $request->user()->id,
            ]);
            $applied['holidays']++;
        }

        foreach ($payload['languages'] ?? [] as $item) {
            if (empty($item['language_code']) || empty($item['language_name'])) {
                continue;
            }

            TenantLanguage::firstOrCreate(
                ['tenant_id' => $tenant->id, 'language_code' => $item['language_code']],
                [
                    'language_name' => $item['language_name'],
                    'is_default' => (bool) ($item['is_default'] ?? false),
                    'is_rtl' => (bool) ($item['is_rtl'] ?? false),
                    'created_by' => $request->user()->id,
                ]
            );
            $applied['languages']++;
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'import', module: 'settings', entityType: 'SettingsImport',
            newValues: $applied, ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json(['status' => 'success', 'data' => $applied]);
    }

    /**
     * Settings Rollback — নির্দিষ্ট Audit entry এর old_values দিয়ে ফিরিয়ে নেওয়া।
     */
    public function rollbackSetting(Request $request, AuditLog $auditLog): JsonResponse
    {
        $tenant = $request->user()->tenant;

        if ($auditLog->tenant_id !== $tenant->id || ! $auditLog->old_values) {
            abort(404);
        }

        $restorable = in_array($auditLog->entity_type, ['SchoolProfile', 'WorkingHours', 'YearTransition', 'TenantLanguage']);

        if (! $restorable) {
            return response()->json([
                'status' => 'error',
                'message' => 'This audit entry is not rollback-able.',
            ], 422);
        }

        $old = (array) $auditLog->old_values;

        if ($auditLog->entity_type === 'SchoolProfile') {
            $tenant->update(collect($old)->except(['branding'])->toArray());
        } else {
            $groupMap = [
                'WorkingHours' => 'working_hours',
                'YearTransition' => 'year_transition',
            ];

            if (isset($groupMap[$auditLog->entity_type])) {
                TenantSetting::updateOrCreate(
                    ['tenant_id' => $tenant->id, 'group_key' => $groupMap[$auditLog->entity_type]],
                    ['settings' => $old]
                );
            }
        }

        app(\App\Services\Settings\AuditService::class)->record(
            tenantId: $tenant->id, userId: $request->user()->id, userType: $request->user()->user_type,
            action: 'rollback', module: 'settings', entityType: $auditLog->entity_type, entityId: $auditLog->id,
            oldValues: $auditLog->new_values, newValues: $old,
            ip: $request->ip(), userAgent: $request->userAgent(),
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Setting rolled back to previous values.',
        ]);
    }

    // ── Helpers ───────────────────────────────────────────────────────

    protected function holidayValidation(Request $request): array
    {
        return $request->validate([
            'holiday_name' => ['required', 'string', 'max:200'],
            'holiday_name_bn' => ['nullable', 'string', 'max:300'],
            'holiday_type' => ['required', 'string', 'in:national,religious,school,exam,emergency,vacation,custom'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'is_half_day' => ['sometimes', 'boolean'],
            'is_recurring' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string'],
            'color' => ['sometimes', 'string', 'max:20'],
        ]);
    }

    protected function nameChangeHistory(string $tenantId): array
    {
        return AuditLog::where('tenant_id', $tenantId)
            ->where('entity_type', 'SchoolProfile')
            ->where('action', 'update')
            ->whereNotNull('old_values')
            ->where(fn ($q) => $q->where('old_values->name_bn', '!=', null)->orWhere('old_values->name_en', '!=', null))
            ->orderByDesc('created_at')
            ->limit(20)
            ->get(['id', 'old_values', 'new_values', 'user_id', 'created_at'])
            ->map(fn ($entry) => [
                'old_name' => ['bn' => $entry->old_values['name_bn'] ?? null, 'en' => $entry->old_values['name_en'] ?? null],
                'new_name' => ['bn' => $entry->new_values['name_bn'] ?? null, 'en' => $entry->new_values['name_en'] ?? null],
                'changed_by' => $entry->user_id,
                'changed_at' => $entry->created_at?->toIso8601String(),
            ])
            ->values()
            ->toArray();
    }
}
