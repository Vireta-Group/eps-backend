<?php

namespace Tests\Feature\Api;

use App\Models\AcademicYear;
use App\Models\FeeHead;
use App\Models\FeeSetting;
use App\Models\FeeStructure;
use App\Models\FeeStructureItem;
use App\Models\LateFineSetting;
use App\Models\Role;
use App\Models\Student;
use App\Models\StudentFeeBill;
use App\Models\Tenant;
use App\Models\User;
use Database\Factories\StudentFeeBillFactory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class FeeManagementTest extends TestCase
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

    private function createStudent(): Student
    {
        return Student::factory()->withTenant($this->tenant)->create([
            'admission_date' => now()->subMonths(6)->toDateString(),
        ]);
    }

    /**
     * @return array{0: FeeStructure, 1: Student}
     */
    private function setupPublishedStructure(): array
    {
        $year = AcademicYear::factory()->withTenant($this->tenant)->current()->create();

        $head = FeeHead::factory()->tuition()->withTenant($this->tenant)->create();

        $structure = FeeStructure::factory()->withTenant($this->tenant)->withYear($year)->create();

        $student = Student::factory()->withTenant($this->tenant)->create([
            'admission_date' => now()->subMonths(6)->toDateString(),
        ]);
        $classId = $student->currentAcademic->school_class_id;

        FeeStructureItem::create([
            'tenant_id' => $this->tenant->id,
            'fee_structure_id' => $structure->id,
            'fee_head_id' => $head->id,
            'school_class_id' => $classId,
            'amount' => 800,
        ]);

        $structure->update([
            'status' => FeeStructure::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        return [$structure->fresh(), $student];
    }

    // ── Fee Heads & Structures ─────────────────────────────────────────

    public function test_create_fee_head(): void
    {
        $response = $this->postJson('/api/fees/heads', [
            'head_code' => 'TUITION',
            'head_name' => 'Monthly Tuition Fee',
            'head_type' => 'tuition',
            'frequency' => 'monthly',
        ], $this->headers());

        $response->assertStatus(201)
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseHas('fee_heads', [
            'tenant_id' => $this->tenant->id,
            'head_code' => 'TUITION',
        ]);
    }

    public function test_fee_head_code_unique_per_tenant(): void
    {
        FeeHead::factory()->withTenant($this->tenant)->create(['head_code' => 'TUITION']);

        $response = $this->postJson('/api/fees/heads', [
            'head_code' => 'TUITION',
            'head_name' => 'Duplicate',
            'head_type' => 'tuition',
        ], $this->headers());

        $response->assertStatus(422);
    }

    public function test_structure_publish_requires_items(): void
    {
        $structure = FeeStructure::factory()->withTenant($this->tenant)->create();

        $response = $this->postJson("/api/fees/structures/{$structure->id}/publish", [], $this->headers());

        $response->assertStatus(422);
    }

    public function test_only_one_published_structure_per_year(): void
    {
        [$structure] = $this->setupPublishedStructure();

        $duplicate = FeeStructure::factory()
            ->withTenant($this->tenant)
            ->withYear($structure->academicYear)
            ->create();

        $response = $this->postJson("/api/fees/structures/{$duplicate->id}/publish", [], $this->headers());

        $response->assertStatus(422);
    }

    // ── Bill Generation ────────────────────────────────────────────────

    public function test_bill_generation_and_preview(): void
    {
        [, $student] = $this->setupPublishedStructure();

        $year = now()->year;
        $month = now()->month;

        // Preview first
        $preview = $this->postJson('/api/fees/bills/generate-preview', [
            'year' => $year,
            'month' => $month,
        ], $this->headers());

        $preview->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertEquals(1, $preview->json('data.total_students'));
        $this->assertEquals(800, $preview->json('data.total_amount'));

        // Generate
        $generate = $this->postJson('/api/fees/bills/generate', [
            'year' => $year,
            'month' => $month,
        ], $this->headers());

        $generate->assertOk()
            ->assertJson(['status' => 'success']);

        $this->assertDatabaseHas('student_fee_bills', [
            'tenant_id' => $this->tenant->id,
            'student_id' => $student->id,
            'bill_year' => $year,
            'bill_month' => $month,
            'subtotal' => 800,
            'total_amount' => 800,
            'due_amount' => 800,
            'status' => 'issued',
        ]);

        // Second generation skips existing bill
        $regen = $this->postJson('/api/fees/bills/generate', [
            'year' => $year,
            'month' => $month,
        ], $this->headers());

        $regen->assertOk();
        $this->assertEquals(0, $regen->json('data.generated'));
    }

    // ── Payments ───────────────────────────────────────────────────────

    public function test_counter_payment_generates_receipt(): void
    {
        [, $student] = $this->setupPublishedStructure();

        $year = now()->year;
        $month = now()->month;

        $this->postJson('/api/fees/bills/generate', [
            'year' => $year,
            'month' => $month,
        ], $this->headers());

        $bill = StudentFeeBill::where('tenant_id', $this->tenant->id)
            ->where('student_id', $student->id)
            ->first();

        $response = $this->postJson('/api/fees/payments/counter', [
            'student_id' => $student->id,
            'amount' => 800,
            'payment_method' => 'cash',
            'cash_tendered' => 1000,
            'bill_ids' => [$bill->id],
        ], $this->headers());

        $response->assertStatus(201)
            ->assertJson(['status' => 'success']);

        $this->assertEquals(200, $response->json('data.receipt.payment.change_given'));

        $this->assertDatabaseHas('student_fee_bills', [
            'id' => $bill->id,
            'paid_amount' => 800,
            'due_amount' => 0,
            'status' => 'paid',
        ]);

        $receipt = $this->getJson("/api/fees/payments/{$response->json('data.payment.id')}/receipt", $this->headers());
        $receipt->assertOk()
            ->assertJsonPath('status', 'success');
        $this->assertNotNull($receipt->json('data.receipt_number'));
        $this->assertNotNull($receipt->json('data.qr_verify_token'));
    }

    public function test_partial_payment_marks_bill_partially_paid(): void
    {
        [, $student] = $this->setupPublishedStructure();

        $this->postJson('/api/fees/bills/generate', [
            'year' => now()->year,
            'month' => now()->month,
        ], $this->headers());

        $bill = StudentFeeBill::where('student_id', $student->id)->first();

        $response = $this->postJson('/api/fees/payments/counter', [
            'student_id' => $student->id,
            'amount' => 300,
            'payment_method' => 'cash',
            'bill_ids' => [$bill->id],
        ], $this->headers());

        $response->assertStatus(201);

        $this->assertDatabaseHas('student_fee_bills', [
            'id' => $bill->id,
            'paid_amount' => 300,
            'due_amount' => 500,
            'status' => 'partially_paid',
        ]);
    }

    public function test_payment_cancel_reverses_bill(): void
    {
        [, $student] = $this->setupPublishedStructure();

        $this->postJson('/api/fees/bills/generate', [
            'year' => now()->year,
            'month' => now()->month,
        ], $this->headers());

        $bill = StudentFeeBill::where('student_id', $student->id)->first();

        $payment = $this->postJson('/api/fees/payments/counter', [
            'student_id' => $student->id,
            'amount' => 800,
            'payment_method' => 'cash',
            'bill_ids' => [$bill->id],
        ], $this->headers());

        $paymentId = $payment->json('data.payment.id');

        $cancel = $this->postJson("/api/fees/payments/{$paymentId}/cancel", [
            'reason' => 'Wrong amount entered',
        ], $this->headers());

        $cancel->assertOk();

        $this->assertDatabaseHas('student_fee_bills', [
            'id' => $bill->id,
            'paid_amount' => 0,
            'due_amount' => 800,
            'status' => 'issued',
        ]);
    }

    public function test_online_payment_confirm_flow(): void
    {
        [, $student] = $this->setupPublishedStructure();

        $this->postJson('/api/fees/bills/generate', [
            'year' => now()->year,
            'month' => now()->month,
        ], $this->headers());

        $bill = StudentFeeBill::where('student_id', $student->id)->first();

        $payment = $this->postJson('/api/fees/payments/online', [
            'student_id' => $student->id,
            'amount' => 800,
            'payment_method' => 'bkash',
            'transaction_id' => 'BKS-12345',
            'bill_ids' => [$bill->id],
        ], $this->headers());

        $payment->assertStatus(201);

        $this->assertDatabaseHas('fee_payments', [
            'id' => $payment->json('data.id'),
            'status' => 'pending',
        ]);

        $confirm = $this->postJson("/api/fees/payments/{$payment->json('data.id')}/confirm", [], $this->headers());

        $confirm->assertOk();

        $this->assertDatabaseHas('fee_payments', [
            'id' => $payment->json('data.id'),
            'status' => 'confirmed',
        ]);

        $this->assertDatabaseHas('student_fee_bills', [
            'id' => $bill->id,
            'status' => 'paid',
        ]);
    }

    // ── Late Fine ──────────────────────────────────────────────────────

    public function test_late_fine_calculation_and_waive(): void
    {
        $student = $this->createStudent();

        $bill = StudentFeeBillFactory::new()
            ->forMonth(now()->subMonth()->year, now()->subMonth()->month)
            ->create([
                'tenant_id' => $this->tenant->id,
                'student_id' => $student->id,
            ]);

        $bill->update(['due_date' => now()->subDays(15)->toDateString()]);

        LateFineSetting::create([
            'tenant_id' => $this->tenant->id,
            'calc_type' => 'fixed_daily',
            'daily_rate' => 10,
            'grace_period_days' => 3,
            'count_weekends' => true,
            'cap_type' => 'fixed',
            'cap_value' => 500,
        ]);

        $response = $this->postJson('/api/fees/fines/recalculate', [
            'year' => now()->subMonth()->year,
            'month' => now()->subMonth()->month,
        ], $this->headers());

        $response->assertOk();

        $bill = $bill->fresh();
        // 15 days overdue - 3 grace = 12 days × ৳10 = 120
        $this->assertEquals(120, (float) $bill->fine_amount);
        $this->assertEquals(1120, (float) $bill->total_amount);

        // Waive partial fine
        $waive = $this->postJson('/api/fees/fines/waive', [
            'bill_id' => $bill->id,
            'waive_type' => 'partial',
            'amount' => 50,
            'reason' => 'Medical emergency',
        ], $this->headers());

        $waive->assertStatus(201);

        $bill = $bill->fresh();
        $this->assertEquals(70, (float) $bill->fine_amount);
        $this->assertDatabaseHas('fine_waivers', [
            'bill_id' => $bill->id,
            'amount' => 50,
            'reason' => 'Medical emergency',
        ]);
    }

    // ── Blocks ─────────────────────────────────────────────────────────

    public function test_fee_block_and_override(): void
    {
        $student = $this->createStudent();

        // 3 months of overdue unpaid bills
        for ($i = 3; $i >= 1; $i--) {
            $date = now()->subMonths($i);
            StudentFeeBillFactory::new()
                ->forMonth($date->year, $date->month)
                ->create([
                    'tenant_id' => $this->tenant->id,
                    'student_id' => $student->id,
                    'due_date' => $date->copy()->addDays(10)->toDateString(),
                ]);
        }

        FeeSetting::firstOrCreate(
            ['tenant_id' => $this->tenant->id],
            ['result_block_months' => 2]
        );

        $check = $this->getJson("/api/fees/blocks/students/{$student->student_id}", $this->headers());

        $check->assertOk();
        $this->assertTrue($check->json('data.result_blocked'));
        $this->assertTrue($check->json('data.report_card_blocked'));

        $blockId = collect($check->json('data.blocks'))
            ->firstWhere('block_type', 'result')['id'];

        // Override
        $override = $this->postJson("/api/fees/blocks/{$blockId}/override", [
            'reason' => 'Special permission from principal',
            'valid_days' => 7,
            'scope' => 'single',
        ], $this->headers());

        $override->assertOk();

        $check2 = $this->getJson("/api/fees/blocks/students/{$student->student_id}", $this->headers());
        $this->assertFalse($check2->json('data.result_blocked'));
    }

    // ── Refunds ────────────────────────────────────────────────────────

    public function test_overpayment_refund_flow(): void
    {
        $student = $this->createStudent();

        $bill = StudentFeeBillFactory::new()->create([
            'tenant_id' => $this->tenant->id,
            'student_id' => $student->id,
            'subtotal' => 500,
            'total_amount' => 500,
            'due_amount' => 500,
        ]);

        // Overpay: 700 against 500 bill → 200 credit balance
        $this->postJson('/api/fees/payments/counter', [
            'student_id' => $student->id,
            'amount' => 700,
            'payment_method' => 'cash',
            'bill_ids' => [$bill->id],
        ], $this->headers())->assertStatus(201);

        $refund = $this->postJson('/api/fees/refunds/overpayment', [
            'student_id' => $student->id,
        ], $this->headers());

        $refund->assertStatus(201);
        $this->assertEquals(200, $refund->json('data.credit_balance'));

        $refundId = $refund->json('data.refund.id');

        $approve = $this->postJson("/api/fees/refunds/{$refundId}/approve", [], $this->headers());
        $approve->assertOk();

        $pay = $this->postJson("/api/fees/refunds/{$refundId}/pay", [
            'payment_method' => 'bkash',
            'payment_reference' => 'BKS-REF-1',
        ], $this->headers());

        $pay->assertOk();
        $this->assertNotNull($pay->json('data.receipt_number'));
    }

    // ── Reports ────────────────────────────────────────────────────────

    public function test_collection_and_outstanding_reports(): void
    {
        $student = $this->createStudent();

        StudentFeeBillFactory::new()->create([
            'tenant_id' => $this->tenant->id,
            'student_id' => $student->id,
        ]);

        $collection = $this->getJson('/api/fees/reports/collection', $this->headers());
        $collection->assertOk()
            ->assertJson(['status' => 'success']);

        $outstanding = $this->getJson('/api/fees/reports/outstanding', $this->headers());
        $outstanding->assertOk();
        $this->assertEquals(1000, $outstanding->json('data.total_outstanding'));

        $summary = $this->getJson('/api/fees/reports/financial-summary', $this->headers());
        $summary->assertOk();
    }

    // ── Waivers ────────────────────────────────────────────────────────

    public function test_waiver_application_and_review(): void
    {
        $student = $this->createStudent();

        $application = $this->postJson('/api/fees/waivers', [
            'student_id' => $student->id,
            'waiver_type' => 'temporary',
            'waiver_percentage' => 50,
            'waiver_months' => [now()->format('Y-m')],
            'reason' => 'Father lost his job',
        ], $this->headers());

        $application->assertStatus(201);

        $waiverId = $application->json('data.id');

        $reject = $this->postJson("/api/fees/waivers/{$waiverId}/review", [
            'decision' => 'rejected',
            'rejection_reason' => 'Insufficient documentation',
        ], $this->headers());

        $reject->assertOk();

        $this->assertDatabaseHas('fee_waivers', [
            'id' => $waiverId,
            'status' => 'rejected',
        ]);
    }

    // ── Auth ───────────────────────────────────────────────────────────

    public function test_fee_routes_require_authentication(): void
    {
        $this->getJson('/api/fees/settings')->assertStatus(401);
    }
}
