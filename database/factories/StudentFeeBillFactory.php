<?php

namespace Database\Factories;

use App\Models\BillItem;
use App\Models\FeeHead;
use App\Models\Student;
use App\Models\StudentFeeBill;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

class StudentFeeBillFactory extends Factory
{
    protected $model = StudentFeeBill::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'bill_number' => 'BILL-'.now()->format('Ym').'-'.$this->faker->unique()->numerify('####'),
            'student_id' => Student::factory(),
            'academic_year_id' => \App\Models\AcademicYear::factory(),
            'bill_month' => now()->month,
            'bill_year' => now()->year,
            'subtotal' => 1000,
            'discount_amount' => 0,
            'fine_amount' => 0,
            'carry_forward_amount' => 0,
            'total_amount' => 1000,
            'paid_amount' => 0,
            'due_amount' => 1000,
            'due_date' => now()->addDays(10)->toDateString(),
            'status' => StudentFeeBill::STATUS_ISSUED,
            'is_locked' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (StudentFeeBill $bill) {
            $head = FeeHead::where('tenant_id', $bill->tenant_id)->first()
                ?? FeeHead::factory()->withTenant($bill->tenant)->create();

            BillItem::create([
                'tenant_id' => $bill->tenant_id,
                'bill_id' => $bill->id,
                'fee_head_id' => $head->id,
                'description' => $head->head_name,
                'item_type' => BillItem::TYPE_FEE,
                'amount' => (float) $bill->subtotal,
            ]);
        });
    }

    public function paid(): static
    {
        return $this->state(fn (array $attributes) => [
            'paid_amount' => $attributes['total_amount'] ?? 1000,
            'due_amount' => 0,
            'status' => StudentFeeBill::STATUS_PAID,
        ]);
    }

    public function overdue(): static
    {
        return $this->state(fn (array $attributes) => [
            'due_date' => now()->subDays(30)->toDateString(),
        ]);
    }

    public function forMonth(int $year, int $month): static
    {
        return $this->state(fn (array $attributes) => [
            'bill_year' => $year,
            'bill_month' => $month,
        ]);
    }
}
