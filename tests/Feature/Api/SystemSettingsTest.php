<?php

namespace Tests\Feature\Api;

use App\Http\Middleware\ApiKeyAuthentication;
use App\Http\Middleware\RecordAuthEvent;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\Holiday;
use App\Models\LoginAttempt;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TenantSetting;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Services\Settings\AuditService;
use App\Services\Settings\TotpService;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class SystemSettingsTest extends TestCase
{
    use DatabaseTransactions;

    private Tenant $tenant;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();

        $this->user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        $schoolAdmin = Role::where('slug', 'school_admin')->first();

        if ($schoolAdmin) {
            DB::table('user_roles')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $this->user->id,
                'role_id' => $schoolAdmin->id,
                'scope_type' => 'tenant',
                'scope_id' => $this->tenant->id,
                'assigned_at' => now(),
                'status' => 'active',
            ]);
        }

        $this->token = $this->user->createToken('test')->plainTextToken;
    }

    private function headers(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }

    // ── ১. School Profile ─────────────────────────────────────────────

    public function test_school_profile_index(): void
    {
        $this->getJson('/api/settings/profile', $this->headers())
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.identity.school_code', $this->tenant->slug)
            ->assertJsonPath('data.identity.name_bn', $this->tenant->name_bn);
    }

    public function test_school_name_change_requires_confirmation(): void
    {
        $response = $this->postJson('/api/settings/profile/update', [
            'name_bn' => 'নতুন নাম',
        ], $this->headers());

        $response->assertStatus(422)
            ->assertJsonPath('status', 'error');

        $this->assertDatabaseMissing('tenants', [
            'id' => $this->tenant->id,
            'name_bn' => 'নতুন নাম',
        ]);
    }

    public function test_school_name_change_with_confirmation_and_audit(): void
    {
        $oldName = $this->tenant->name_bn;

        $this->postJson('/api/settings/profile/update', [
            'name_bn' => 'নতুন নাম',
            'confirm_name_change' => true,
        ], $this->headers())
            ->assertOk();

        $this->assertDatabaseHas('tenants', [
            'id' => $this->tenant->id,
            'name_bn' => 'নতুন নাম',
        ]);

        // নাম পরিবর্তনের ইতিহাস audit log এ
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'entity_type' => 'SchoolProfile',
            'action' => 'update',
            'user_id' => $this->user->id,
        ]);
        $this->assertTrue(
            AuditLog::where('tenant_id', $this->tenant->id)
                ->where('entity_type', 'SchoolProfile')
                ->where('old_values->name_bn', $oldName)
                ->exists()
        );
    }

    public function test_working_days_save_and_monthly_count(): void
    {
        $this->postJson('/api/settings/profile/working-days', [
            'working_days' => ['sat', 'sun', 'mon', 'tue', 'wed', 'thu'],
            'school_start_time' => '08:00',
            'school_end_time' => '14:30',
        ], $this->headers())->assertOk();

        $this->assertDatabaseHas('tenant_settings', [
            'tenant_id' => $this->tenant->id,
            'group_key' => 'working_hours',
        ]);

        $this->getJson('/api/settings/profile/working-days/monthly-count?year=2026&month=1', $this->headers())
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonStructure(['data' => ['working_days', 'half_days', 'effective_working_days']]);
    }

    public function test_holiday_crud(): void
    {
        $store = $this->postJson('/api/settings/holidays', [
            'holiday_name' => 'Independence Day',
            'holiday_type' => 'national',
            'start_date' => '2026-03-26',
            'end_date' => '2026-03-26',
            'is_recurring' => true,
        ], $this->headers());

        $store->assertStatus(201);
        $holidayId = $store->json('data.id');

        $this->assertDatabaseHas('holidays', [
            'tenant_id' => $this->tenant->id,
            'holiday_name' => 'Independence Day',
        ]);

        $this->getJson("/api/settings/holidays/{$holidayId}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.holiday_type', 'national');

        $this->postJson("/api/settings/holidays/{$holidayId}/update", [
            'holiday_name' => 'Independence Day',
            'holiday_type' => 'national',
            'start_date' => '2026-03-26',
            'end_date' => '2026-03-27',
        ], $this->headers())->assertOk();

        $this->postJson("/api/settings/holidays/{$holidayId}/delete", [], $this->headers())
            ->assertOk();

        $this->assertDatabaseMissing('holidays', ['id' => $holidayId]);
    }

    public function test_holiday_bulk_import(): void
    {
        $this->postJson('/api/settings/holidays/bulk-import', [
            'holidays' => [
                ['holiday_name' => 'Eid-ul-Fitr', 'holiday_type' => 'religious', 'start_date' => '2026-03-20', 'end_date' => '2026-03-22'],
                ['holiday_name' => 'May Day', 'holiday_type' => 'national', 'start_date' => '2026-05-01', 'end_date' => '2026-05-01'],
            ],
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('message', '2 holidays imported.');

        $this->assertSame(2, Holiday::where('tenant_id', $this->tenant->id)->count());
    }

    public function test_settings_export_and_import(): void
    {
        // Export এর আগে কিছু data — holidays + settings group
        Holiday::create([
            'tenant_id' => $this->tenant->id,
            'holiday_name' => 'Eid-ul-Fitr',
            'holiday_type' => 'religious',
            'start_date' => '2026-03-20',
            'end_date' => '2026-03-22',
            'created_by' => $this->user->id,
        ]);

        Holiday::create([
            'tenant_id' => $this->tenant->id,
            'holiday_name' => 'May Day',
            'holiday_type' => 'national',
            'start_date' => '2026-05-01',
            'end_date' => '2026-05-01',
            'created_by' => $this->user->id,
        ]);

        $export = $this->getJson('/api/settings/export', $this->headers())
            ->assertOk();

        $payload = $export->json('data');

        // নতুন tenant এ import (Template Apply — নতুন School Setup)
        $newTenant = Tenant::factory()->create();

        $newUser = User::factory()->create(['tenant_id' => $newTenant->id]);
        $newAdmin = Role::where('slug', 'school_admin')->first();

        if ($newAdmin) {
            DB::table('user_roles')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $newUser->id,
                'role_id' => $newAdmin->id,
                'scope_type' => 'tenant',
                'scope_id' => $newTenant->id,
                'assigned_at' => now(),
                'status' => 'active',
            ]);
        }

        $newToken = $newUser->createToken('test2')->plainTextToken;

        $this->postJson('/api/settings/import', [
            'payload' => $payload,
        ], ['Authorization' => 'Bearer '.$newToken])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertSame(2, Holiday::where('tenant_id', $newTenant->id)->count());
    }

    // ── ২. Role & Permission ──────────────────────────────────────────

    public function test_custom_role_with_color_icon(): void
    {
        $response = $this->postJson('/api/settings/roles', [
            'name' => 'Head of Department',
            'description' => 'Department head role',
            'color' => '#3b82f6',
            'icon' => 'users',
        ], $this->headers());

        $response->assertStatus(201)
            ->assertJsonPath('data.color', '#3b82f6')
            ->assertJsonPath('data.is_system', false);

        $this->assertDatabaseHas('roles', [
            'tenant_id' => $this->tenant->id,
            'name' => 'Head of Department',
            'color' => '#3b82f6',
        ]);
    }

    public function test_system_role_cannot_be_deleted(): void
    {
        $systemRole = Role::where('slug', 'principal')->first()
            ?? Role::create([
                'name' => 'Principal', 'slug' => 'principal', 'is_system' => true,
                'display_order' => 4, 'status' => 'active',
            ]);

        $this->postJson("/api/settings/roles/{$systemRole->id}/delete", [], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    public function test_role_matrix_save_lockdown_and_open_mode(): void
    {
        $permission = Permission::firstOrCreate(
            ['key' => 'settings.view'],
            ['module' => 'settings', 'action' => 'view', 'scope' => 'all', 'label' => 'View School Settings', 'group_name' => 'Settings', 'status' => 'active']
        );

        // নন-অ্যাডমিন user — teacher role
        $teacherRole = Role::where('slug', 'teacher')->first()
            ?? Role::create(['name' => 'Teacher', 'slug' => 'teacher', 'is_system' => true, 'display_order' => 9, 'status' => 'active']);

        $teacher = User::factory()->create(['tenant_id' => $this->tenant->id]);

        DB::table('user_roles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $teacher->id,
            'role_id' => $teacherRole->id,
            'scope_type' => 'tenant',
            'scope_id' => $this->tenant->id,
            'assigned_at' => now(),
            'status' => 'active',
        ]);

        $teacherToken = $teacher->createToken('teacher')->plainTextToken;
        $teacherHeaders = ['Authorization' => 'Bearer '.$teacherToken];

        // Open mode — matrix সেভ হওয়ার আগে access allowed
        $this->getJson('/api/settings/profile', $teacherHeaders)->assertOk();

        // Matrix save — teacher কে settings.view deny
        $this->postJson("/api/settings/roles/{$teacherRole->id}/matrix", [
            'permissions' => [
                ['permission_id' => $permission->id, 'granted' => false],
            ],
        ], $this->headers())->assertOk();

        // Lockdown — এখন access denied
        $this->getJson('/api/settings/profile', $teacherHeaders)->assertStatus(403);

        // School admin bypass — সবসময় allowed
        $this->getJson('/api/settings/profile', $this->headers())->assertOk();
    }

    public function test_user_direct_permission_override_wins(): void
    {
        $permission = Permission::firstOrCreate(
            ['key' => 'settings.view'],
            ['module' => 'settings', 'action' => 'view', 'scope' => 'all', 'label' => 'View School Settings', 'group_name' => 'Settings', 'status' => 'active']
        );

        $teacherRole = Role::where('slug', 'teacher')->first()
            ?? Role::create(['name' => 'Teacher', 'slug' => 'teacher', 'is_system' => true, 'display_order' => 9, 'status' => 'active']);

        $teacher = User::factory()->create(['tenant_id' => $this->tenant->id]);

        DB::table('user_roles')->insert([
            'id' => (string) Str::uuid(),
            'user_id' => $teacher->id,
            'role_id' => $teacherRole->id,
            'scope_type' => 'tenant',
            'scope_id' => $this->tenant->id,
            'assigned_at' => now(),
            'status' => 'active',
        ]);

        // Role matrix deny
        $this->postJson("/api/settings/roles/{$teacherRole->id}/matrix", [
            'permissions' => [
                ['permission_id' => $permission->id, 'granted' => false],
            ],
        ], $this->headers())->assertOk();

        // Direct user grant (override) — role deny এর উপরে priority
        $this->postJson("/api/settings/users/{$teacher->id}/permissions", [
            'permission_id' => $permission->id,
            'granted' => true,
            'reason' => 'Temporary project access',
        ], $this->headers())->assertOk();

        $teacherToken = $teacher->createToken('teacher-2')->plainTextToken;

        $this->getJson('/api/settings/profile', ['Authorization' => 'Bearer '.$teacherToken])
            ->assertOk();
    }

    public function test_role_assign_bulk(): void
    {
        $role = $this->postJson('/api/settings/roles', [
            'name' => 'Class Monitor',
        ], $this->headers())->json('data.id');

        $users = User::factory()->count(3)->create(['tenant_id' => $this->tenant->id]);

        $this->postJson('/api/settings/roles/assign', [
            'role_id' => $role,
            'user_ids' => $users->pluck('id')->all(),
            'scope_type' => 'tenant',
            'scope_id' => $this->tenant->id,
            'reason' => 'Bulk assignment test',
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.newly_assigned', 3);

        $this->assertSame(
            3,
            DB::table('user_roles')->where('role_id', $role)->where('status', 'active')->count()
        );
    }

    // ── ৩. Notification Settings ──────────────────────────────────────

    public function test_notification_channels_emergency_locked(): void
    {
        $this->postJson('/api/settings/notification/channels', [
            'channel_matrix' => [
                'attendance.absent' => ['sms' => true, 'email' => false, 'push' => true],
                'fee.reminder' => ['sms' => false, 'email' => true, 'push' => true],
                'emergency.alert' => ['sms' => false, 'email' => false, 'push' => false],
            ],
        ], $this->headers())->assertOk();

        // Emergency alert বন্ধ করা যাবে না — locked true
        $response = $this->getJson('/api/settings/notification/channels', $this->headers())
            ->assertOk();

        $this->assertTrue($response->json('data.channel_matrix.emergency.alert.locked'));
        $this->assertTrue($response->json('data.channel_matrix.emergency.alert.sms'));
        $this->assertFalse($response->json('data.channel_matrix.fee.reminder.sms'));
    }

    public function test_notification_template_preview_renders_variables(): void
    {
        $response = $this->postJson('/api/settings/notification/templates/preview', [
            'body_template' => 'প্রিয় অভিভাবক, {student_name} আজ ({date}) অনুপস্থিত। {school_name}',
            'variables' => ['student_name' => 'রাহুল আহমেদ'],
        ], $this->headers());

        $response->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertStringContainsString('রাহুল আহমেদ', $response->json('data.body'));
        $this->assertStringNotContainsString('{student_name}', $response->json('data.body'));
    }

    public function test_user_preference_locked_event_rejected(): void
    {
        // min_required set — user override করা যাবে না
        TenantSetting::create([
            'tenant_id' => $this->tenant->id,
            'group_key' => 'notification',
            'settings' => ['min_required' => ['fee.reminder']],
        ]);

        $this->postJson('/api/settings/notification/preferences', [
            'event_key' => 'fee.reminder',
            'sms' => false,
        ], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    // ── ৪. Integration Settings ───────────────────────────────────────

    public function test_integration_store_with_masked_config(): void
    {
        $this->postJson('/api/settings/integrations', [
            'provider' => 'bkash',
            'provider_type' => 'payment',
            'mode' => 'sandbox',
            'config' => [
                'app_key' => 'test-app-key',
                'app_secret' => 'test-secret',
                'username' => 'test',
                'password' => 'test-pass',
            ],
            'is_enabled' => true,
        ], $this->headers())->assertStatus(201);

        // Config credentials কখনো response এ আসবে না
        $response = $this->getJson('/api/settings/integrations', $this->headers())
            ->assertOk();

        $this->assertStringNotContainsString('test-secret', $response->getContent());
        $this->assertStringNotContainsString('"config"', $response->getContent());

        // কিন্তু config field গুলোর নাম দেখা যায়
        $integration = collect($response->json('data'))->firstWhere('provider', 'bkash');
        $this->assertContains('app_key', $integration['config_fields']);
    }

    public function test_integration_test_reports_missing_fields(): void
    {
        $integration = $this->postJson('/api/settings/integrations', [
            'provider' => 'bkash',
            'provider_type' => 'payment',
            'config' => ['app_key' => 'only-one'],
        ], $this->headers())->json('data');

        // key_id আসে না (config_fields সহ data আসে) — id দিয়ে fetch
        $id = DB::table('integration_settings')
            ->where('tenant_id', $this->tenant->id)
            ->where('provider', 'bkash')
            ->value('id');

        $this->postJson("/api/settings/integrations/{$id}/test", [], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    // ── ৫. Security Settings ──────────────────────────────────────────

    public function test_change_password_policy_enforcement(): void
    {
        // Weak password — common + no complexity → reject
        $this->postJson('/api/settings/security/change-password', [
            'current_password' => 'password',
            'new_password' => 'password123',
            'confirm_password' => 'password123',
        ], $this->headers())
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');

        // ভুল current password → reject
        $this->postJson('/api/settings/security/change-password', [
            'current_password' => 'wrong-current',
            'new_password' => 'Str0ng#Pass!2026',
            'confirm_password' => 'Str0ng#Pass!2026',
        ], $this->headers())->assertStatus(422);

        // Strong password → success
        $this->postJson('/api/settings/security/change-password', [
            'current_password' => 'password',
            'new_password' => 'Str0ng#Pass!2026',
            'confirm_password' => 'Str0ng#Pass!2026',
        ], $this->headers())
            ->assertOk()
            ->assertJsonPath('status', 'success');

        // History — আগের password আবার ব্যবহার করা যাবে না
        $this->postJson('/api/settings/security/change-password', [
            'current_password' => 'Str0ng#Pass!2026',
            'new_password' => 'password',
            'confirm_password' => 'password',
        ], $this->headers())->assertStatus(422);

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'entity_type' => 'User',
            'new_values->password_changed' => true,
        ]);
    }

    public function test_password_policy_update_with_audit(): void
    {
        $this->postJson('/api/settings/security/password-policy', [
            'min_length' => 10,
            'expiry_days' => 60,
        ], $this->headers())->assertOk();

        $row = TenantSetting::where('tenant_id', $this->tenant->id)
            ->where('group_key', 'security')->first();

        $this->assertSame(10, $row->settings['password_policy']['min_length']);
        $this->assertSame(60, $row->settings['password_policy']['expiry_days']);

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'entity_type' => 'PasswordPolicy',
        ]);
    }

    public function test_2fa_setup_verify_and_backup_codes(): void
    {
        $totp = app(TotpService::class);

        $setup = $this->postJson('/api/settings/security/2fa/setup', [], $this->headers())
            ->assertOk();

        $secret = $setup->json('data.secret');
        $this->assertNotEmpty($secret);
        $this->assertStringStartsWith('otpauth://totp/', $setup->json('data.otpauth_uri'));

        $code = $totp->currentCode($secret);

        $verify = $this->postJson('/api/settings/security/2fa/verify', [
            'code' => $code,
        ], $this->headers())
            ->assertOk();

        // 10 single-use backup codes (plain একবার দেখানো হয়)
        $this->assertCount(10, $verify->json('data.backup_codes'));

        // আবার setup করা যাবে না
        $this->postJson('/api/settings/security/2fa/setup', [], $this->headers())
            ->assertStatus(422);

        // disable — current password লাগবে
        $this->postJson('/api/settings/security/2fa/disable', [
            'password' => 'password',
        ], $this->headers())->assertOk();

        $this->assertDatabaseMissing('two_factor_auth', ['user_id' => $this->user->id]);
    }

    public function test_2fa_wrong_code_rejected(): void
    {
        $this->postJson('/api/settings/security/2fa/setup', [], $this->headers())->assertOk();

        $this->postJson('/api/settings/security/2fa/verify', [
            'code' => '000000',
        ], $this->headers())
            ->assertStatus(422);
    }

    public function test_ip_whitelist_validation(): void
    {
        // ভুল format reject
        $this->postJson('/api/settings/security/ip-whitelist', [
            'ip_range' => 'not-an-ip',
            'label' => 'Office',
        ], $this->headers())->assertStatus(422);

        // CIDR accept
        $this->postJson('/api/settings/security/ip-whitelist', [
            'ip_range' => '103.151.10.0/24',
            'label' => 'Office',
            'applies_to' => 'admin_panel',
        ], $this->headers())->assertStatus(201);

        $this->assertDatabaseHas('ip_whitelist', [
            'tenant_id' => $this->tenant->id,
            'ip_range' => '103.151.10.0/24',
        ]);
    }

    public function test_locked_users_list_and_manual_unlock(): void
    {
        $target = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'failed_login_count' => 15,
            'locked_until' => now()->addHour(),
        ]);

        $this->getJson('/api/settings/security/locked-users', $this->headers())
            ->assertOk()
            ->assertJsonFragment(['id' => $target->id]);

        $this->postJson("/api/settings/security/users/{$target->id}/unlock", [], $this->headers())
            ->assertOk();

        $this->assertDatabaseHas('users', [
            'id' => $target->id,
            'failed_login_count' => 0,
            'locked_until' => null,
        ]);
    }

    // ── ৬. Audit Log ──────────────────────────────────────────────────

    public function test_audit_chain_verify_intact_and_tamper_detected(): void
    {
        $audit = app(AuditService::class);

        $audit->record($this->tenant->id, $this->user->id, 'tenant_admin', 'update', 'settings', 'SchoolProfile', $this->tenant->id, ['name' => 'old'], ['name' => 'new'], '127.0.0.1', 'test-agent');
        $audit->record($this->tenant->id, $this->user->id, 'tenant_admin', 'update', 'settings', 'SchoolProfile', $this->tenant->id, ['name' => 'new'], ['name' => 'newer'], '127.0.0.1', 'test-agent');
        $audit->record($this->tenant->id, $this->user->id, 'tenant_admin', 'delete', 'settings', 'Holiday', null, null, null, '127.0.0.1', 'test-agent');

        // Chain Intact
        $this->getJson('/api/settings/audit-logs/verify', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.chain_intact', true)
            ->assertJsonPath('data.total_entries', 3);

        // Tamper simulate — ভুল hash দিয়ে row insert (chain mismatch detect করতে হবে)
        AuditLog::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'action' => 'update',
            'module' => 'settings',
            'old_values' => ['name' => 'x'],
            'new_values' => ['name' => 'y'],
            'previous_hash' => 'TAMPERED',
            'entry_hash' => 'tampered-hash-value',
        ]);

        $verify = $this->getJson('/api/settings/audit-logs/verify', $this->headers())
            ->assertOk();

        $this->assertFalse($verify->json('data.chain_intact'));
        $this->assertNotNull($verify->json('data.broken_entry_id'));
    }

    public function test_audit_log_filter_and_timeline(): void
    {
        $audit = app(AuditService::class);
        $audit->record($this->tenant->id, $this->user->id, 'tenant_admin', 'create', 'settings', 'Holiday', null, null, ['name' => 'Eid'], '127.0.0.1', 'test-agent');

        // Filter — action দিয়ে
        $this->getJson('/api/settings/audit-logs?action=create', $this->headers())
            ->assertOk()
            ->assertJsonPath('status', 'success');

        // Search — IP দিয়ে
        $this->getJson('/api/settings/audit-logs?search=127.0.0.1', $this->headers())
            ->assertOk();

        // Timeline
        $this->getJson("/api/settings/audit-logs/timeline/{$this->user->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.user_id', $this->user->id)
            ->assertJsonPath('data.total_entries', 1);
    }

    public function test_suspicious_activity_multiple_failed_logins(): void
    {
        for ($i = 0; $i < 5; $i++) {
            LoginAttempt::create([
                'identifier' => '01799999999',
                'tenant_id' => $this->tenant->id,
                'ip_address' => '103.1.2.3',
                'success' => false,
                'failure_reason' => 'invalid_credentials',
                'attempted_at' => now()->subMinutes($i),
            ]);
        }

        $response = $this->getJson('/api/settings/audit-logs/suspicious', $this->headers())
            ->assertOk();

        $flags = collect($response->json('data.flags'));

        $this->assertTrue($flags->contains(
            fn ($flag) => $flag['type'] === 'multiple_failed_logins' && $flag['attempts'] >= 5
        ));
    }

    // ── ৭. Backup ─────────────────────────────────────────────────────

    public function test_backup_settings_update(): void
    {
        $this->postJson('/api/settings/backups/settings', [
            'retention' => ['daily_days' => 15, 'weekly_weeks' => 8],
        ], $this->headers())->assertOk();

        $row = TenantSetting::where('tenant_id', $this->tenant->id)
            ->where('group_key', 'backup')->first();

        $this->assertSame(15, $row->settings['retention']['daily_days']);
    }

    public function test_manual_backup_records_failure_when_pg_dump_missing(): void
    {
        // pg_dump না থাকলেও record হয় + error message থাকে (server এ থাকলে success)
        $this->postJson('/api/settings/backups', [
            'backup_type' => 'database',
            'reason' => 'Before upgrade',
        ], $this->headers());

        $this->assertDatabaseHas('backup_records', [
            'tenant_id' => $this->tenant->id,
            'reason' => 'Before upgrade',
        ]);

        // restore — RESTORE confirmation ছাড়া reject
        $backupId = DB::table('backup_records')
            ->where('tenant_id', $this->tenant->id)
            ->latest('created_at')
            ->value('id');

        $this->postJson("/api/settings/backups/{$backupId}/restore", [
            'confirm' => 'YES',
            'acknowledge_data_loss' => true,
        ], $this->headers())->assertStatus(422); // অবশ্যই "RESTORE" লিখতে হবে
    }

    // ── ৮. API Keys ───────────────────────────────────────────────────

    public function test_api_key_generate_shown_once_and_hidden_in_list(): void
    {
        $create = $this->postJson('/api/settings/api-keys', [
            'name' => 'Third-party App',
            'key_type' => 'read_only',
            'allowed_modules' => ['students'],
            'rate_limit_per_min' => 100,
        ], $this->headers())
            ->assertStatus(201);

        $plainKey = $create->json('data.key');
        $this->assertStringStartsWith('eps_', $plainKey);

        // List এ key_hash ও key কখনোই আসবে না
        $list = $this->getJson('/api/settings/api-keys', $this->headers())
            ->assertOk();

        $this->assertStringNotContainsString($plainKey, $list->getContent());
        $this->assertStringNotContainsString('key_hash', $list->getContent());

        // Prefix দিয়ে lookup সম্ভব
        $this->assertDatabaseHas('api_keys', [
            'tenant_id' => $this->tenant->id,
            'key_prefix' => substr($plainKey, 0, 10),
        ]);
    }

    public function test_external_ping_with_api_key(): void
    {
        $plainKey = $this->makeKey('read_write');

        $this->getJson('/api/external/ping', ['X-Api-Key' => $plainKey])
            ->assertOk()
            ->assertJsonPath('data.pong', true)
            ->assertJsonPath('data.key_type', 'read_write');

        // Key ছাড়া 401
        $this->getJson('/api/external/ping')->assertStatus(401);

        // ভুল key 401
        $this->getJson('/api/external/ping', ['X-Api-Key' => 'eps_wrongkeyvalue00000000000000000'])
            ->assertStatus(401);
    }

    public function test_webhook_type_api_key_denied_for_api_access(): void
    {
        $plainKey = $this->makeKey('webhook');

        $this->getJson('/api/external/ping', ['X-Api-Key' => $plainKey])
            ->assertStatus(403);
    }

    public function test_revoked_api_key_rejected(): void
    {
        $plainKey = $this->makeKey('read_only');

        // ব্যবহার হচ্ছে
        $this->getJson('/api/external/ping', ['X-Api-Key' => $plainKey])->assertOk();

        // Revoke — reason required
        $apiKey = ApiKey::where('tenant_id', $this->tenant->id)->first();

        $this->postJson("/api/settings/api-keys/{$apiKey->id}/revoke", [
            'reason' => 'Third-party contract ended',
        ], $this->headers())->assertOk();

        $this->getJson('/api/external/ping', ['X-Api-Key' => $plainKey])
            ->assertStatus(401);
    }

    public function test_api_key_middleware_logs_usage_and_rate_limit(): void
    {
        $plainKey = $this->makeKey('read_write', ['rate_limit' => 2]);

        $middleware = app(ApiKeyAuthentication::class);

        $run = function () use ($middleware, $plainKey) {
            $request = Request::create('/api/external/ping');
            $request->headers->set('X-Api-Key', $plainKey);
            $request->server->set('REMOTE_ADDR', '127.0.0.1');

            $response = $middleware->handle($request, fn () => new Response('{"status":"success"}', 200, ['Content-Type' => 'application/json']));
            $middleware->terminate($request, $response);

            return $response;
        };

        // Rate limit 2/min — প্রথম দুইটা ok, তৃতীয়টা 429
        $this->assertSame(200, $run()->getStatusCode());
        $this->assertSame(200, $run()->getStatusCode());
        $this->assertSame(429, $run()->getStatusCode());

        // Usage log তৈরি হয়েছে
        $this->assertDatabaseHas('api_logs', [
            'tenant_id' => $this->tenant->id,
            'endpoint' => '/api/external/ping',
            'status_code' => 200,
        ]);

        // usage_count আপডেট হয়েছে
        $apiKey = ApiKey::where('tenant_id', $this->tenant->id)->first();
        $this->assertGreaterThanOrEqual(2, $apiKey->usage_count);
        $this->assertNotNull($apiKey->last_used_at);
    }

    public function test_api_key_rotate(): void
    {
        $oldPlainKey = $this->makeKey('read_write');

        $apiKey = ApiKey::where('tenant_id', $this->tenant->id)->first();

        $rotate = $this->postJson("/api/settings/api-keys/{$apiKey->id}/rotate", [
            'grace_hours' => 48,
        ], $this->headers())
            ->assertOk();

        $newPlainKey = $rotate->json('data.key');
        $this->assertStringStartsWith('eps_', $newPlainKey);
        $this->assertNotSame($oldPlainKey, $newPlainKey);

        // পুরোনো key grace period এ এখনো কাজ করে
        $this->getJson('/api/external/ping', ['X-Api-Key' => $oldPlainKey])->assertOk();

        // নতুন key ও কাজ করে
        $this->getJson('/api/external/ping', ['X-Api-Key' => $newPlainKey])->assertOk();
    }

    public function test_api_analytics_endpoint(): void
    {
        $plainKey = $this->makeKey('read_only');

        $middleware = app(ApiKeyAuthentication::class);
        $request = Request::create('/api/external/ping');
        $request->headers->set('X-Api-Key', $plainKey);
        $response = $middleware->handle($request, fn () => new Response('{}', 200));
        $middleware->terminate($request, $response);

        $this->getJson('/api/settings/api-analytics?days=7', $this->headers())
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonStructure(['data' => ['total_calls', 'error_rate', 'avg_response_time_ms', 'top_endpoints', 'daily_trend']]);
    }

    // ── ৮. Webhooks ───────────────────────────────────────────────────

    public function test_webhook_https_enforced(): void
    {
        $this->postJson('/api/settings/webhooks', [
            'name' => 'Insecure Hook',
            'endpoint_url' => 'http://example.com/hook',
            'events' => ['student.admitted'],
        ], $this->headers())->assertStatus(422);
    }

    public function test_webhook_create_secret_shown_once(): void
    {
        $create = $this->postJson('/api/settings/webhooks', [
            'name' => 'ERP Sync',
            'endpoint_url' => 'https://erp.example.com/hooks/eps',
            'events' => ['fee.payment.received', 'student.admitted'],
        ], $this->headers())
            ->assertStatus(201);

        $secret = $create->json('data.secret');
        $this->assertStringStartsWith('whsec_', $secret);

        // List এ secret আসবে না
        $list = $this->getJson('/api/settings/webhooks', $this->headers())->assertOk();
        $this->assertStringNotContainsString($secret, $list->getContent());
    }

    public function test_webhook_test_delivery_with_signature(): void
    {
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $webhook = Webhook::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Test Hook',
            'endpoint_url' => 'https://example.com/hook',
            'events' => [],
            'secret' => 'whsec_testsecret',
            'is_active' => true,
            'created_by' => $this->user->id,
        ]);

        $this->postJson("/api/settings/webhooks/{$webhook->id}/test", [], $this->headers())
            ->assertOk()
            ->assertJsonPath('status', 'success');

        // HMAC signature header সহ POST গেছে
        Http::assertSent(function ($request) {
            return str_contains($request->url(), 'example.com')
                && $request->hasHeader('X-Signature');
        });

        $this->assertDatabaseHas('webhook_deliveries', [
            'webhook_id' => $webhook->id,
            'event_key' => 'webhook.test',
            'status' => WebhookDelivery::STATUS_SENT,
        ]);
    }

    // ── Authentication audit (authevent middleware) ────────────────────

    public function test_login_records_login_attempt_and_audit(): void
    {
        $user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'phone' => '01711111111',
        ]);

        // AuthController — role ছাড়া login 422 দেয়, তাই role assign করা হচ্ছে
        $schoolAdmin = Role::where('slug', 'school_admin')->first();
        if ($schoolAdmin) {
            DB::table('user_roles')->insert([
                'id' => (string) Str::uuid(),
                'user_id' => $user->id,
                'role_id' => $schoolAdmin->id,
                'scope_type' => 'tenant',
                'scope_id' => $this->tenant->id,
                'assigned_at' => now(),
                'status' => 'active',
            ]);
        }

        // HTTP login কাজ করে
        $this->postJson('/api/auth/login', [
            'phone' => '01711111111',
            'password' => 'password',
        ])->assertOk()->assertJsonStructure(['data' => ['token']]);

        // Middleware terminate সরাসরি চালিয়ে login attempt ও audit log verify
        $middleware = app(RecordAuthEvent::class);

        $request = Request::create('/api/auth/login', 'POST', ['phone' => '01711111111', 'password' => 'password']);
        $request->headers->set('User-Agent', 'PHPUnit');
        $request->server->set('REMOTE_ADDR', '127.0.0.1');

        $response = $middleware->handle($request, fn () => new Response('{"status":"success","data":{"token":"x"}}', 200, ['Content-Type' => 'application/json']), 'login');
        $middleware->terminate($request, $response);

        $this->assertDatabaseHas('login_attempts', [
            'identifier' => '01711111111',
            'success' => true,
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'action' => 'login',
            'module' => 'auth',
            'entity_type' => 'User',
            'user_id' => $user->id,
        ]);

        // Successful login এ last_login_at আপডেট
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'last_login_ip' => '127.0.0.1',
        ]);
    }

    public function test_failed_login_records_attempt_and_counts(): void
    {
        $user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'phone' => '01722222222',
        ]);

        $middleware = app(RecordAuthEvent::class);

        $request = Request::create('/api/auth/login', 'POST', ['phone' => '01722222222', 'password' => 'wrong']);
        $request->server->set('REMOTE_ADDR', '127.0.0.1');

        $response = $middleware->handle($request, fn () => new Response('{"message":"The provided credentials are incorrect."}', 422, ['Content-Type' => 'application/json']), 'login');
        $middleware->terminate($request, $response);

        $this->assertDatabaseHas('login_attempts', [
            'identifier' => '01722222222',
            'success' => false,
            'failure_reason' => 'invalid_credentials',
        ]);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'login_failed',
            'module' => 'auth',
        ]);

        $this->assertSame(1, $user->fresh()->failed_login_count);
    }

    public function test_third_party_app_register_approve_revoke(): void
    {
        // Register — pending approval
        $register = $this->postJson('/api/settings/third-party-apps', [
            'app_name' => 'Result Portal BD',
            'developer_name' => 'Dev Team',
            'developer_email' => 'dev@resultportal.bd',
            'purpose' => 'Fetch published results',
            'required_permissions' => ['results'],
            'webhook_url' => 'https://resultportal.bd/hooks/eps',
        ], $this->headers())
            ->assertStatus(201);

        $appId = $register->json('data.id');
        $this->assertSame('pending', $register->json('data.approval_status'));

        // Approve — API key issue হয় (একবার দেখানো হয়)
        $approve = $this->postJson("/api/settings/third-party-apps/{$appId}/approve", [], $this->headers())
            ->assertOk();

        $plainKey = $approve->json('data.api_key');
        $this->assertStringStartsWith('eps_', $plainKey);

        $apiKeyId = DB::table('api_keys')
            ->where('tenant_id', $this->tenant->id)
            ->where('name', 'TPA: Result Portal BD')
            ->value('id');

        $this->assertNotNull($apiKeyId);

        // Issued key কাজ করে
        $this->getJson('/api/external/ping', ['X-Api-Key' => $plainKey])
            ->assertOk();

        // Reject — already approved হওয়ায় আর pending না
        $this->postJson("/api/settings/third-party-apps/{$appId}/reject", [
            'reason' => 'Not needed',
        ], $this->headers())->assertStatus(422);

        // Revoke — tokens invalid হয়ে যায়
        $this->postJson("/api/settings/third-party-apps/{$appId}/revoke", [], $this->headers())
            ->assertOk();

        $this->assertDatabaseHas('api_keys', [
            'id' => $apiKeyId,
            'revoke_reason' => 'Third-party app access revoked',
        ]);

        // Revoked key আর কাজ করে না
        $this->getJson('/api/external/ping', ['X-Api-Key' => $plainKey])
            ->assertStatus(401);
    }

    public function test_sms_balance_when_not_configured(): void
    {
        $this->getJson('/api/settings/notification/sms-balance', $this->headers())
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.configured', false);
    }

    // ── Helpers ───────────────────────────────────────────────────────

    private function makeKey(string $type, array $overrides = []): string
    {
        $plainKey = 'eps_'.Str::lower(Str::random(40));

        ApiKey::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Test Key '.$type,
            'key_hash' => hash('sha256', $plainKey),
            'key_prefix' => substr($plainKey, 0, 10),
            'key_type' => $type,
            'allowed_modules' => $overrides['allowed_modules'] ?? [],
            'allowed_ips' => $overrides['allowed_ips'] ?? [],
            'rate_limit_per_min' => $overrides['rate_limit'] ?? 60,
            'expires_at' => null,
            'created_by' => $this->user->id,
        ]);

        return $plainKey;
    }
}
