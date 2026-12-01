<?php

namespace Database\Factories;

use App\Models\FeeHead;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

class FeeHeadFactory extends Factory
{
    protected $model = FeeHead::class;

    private static int $counter = 0;

    public function definition(): array
    {
        self::$counter++;

        return [
            'tenant_id' => Tenant::factory(),
            'head_code' => 'FH-'.str_pad((string) self::$counter, 4, '0', STR_PAD_LEFT),
            'head_name' => 'Tuition Fee',
            'head_name_bn' => 'টিউশন ফি',
            'head_type' => 'tuition',
            'frequency' => 'monthly',
            'is_refundable' => false,
            'is_taxable' => false,
            'is_mandatory' => true,
            'is_active' => true,
        ];
    }

    public function tuition(): static
    {
        return $this->state(fn (array $attributes) => [
            'head_name' => 'Tuition Fee',
            'head_type' => 'tuition',
            'frequency' => 'monthly',
        ]);
    }

    public function admission(): static
    {
        return $this->state(fn (array $attributes) => [
            'head_name' => 'Security Deposit',
            'head_type' => 'admission',
            'frequency' => 'one_time',
            'is_refundable' => true,
        ]);
    }

    public function withTenant(Tenant $tenant): static
    {
        return $this->state(fn (array $attributes) => [
            'tenant_id' => $tenant->id,
        ]);
    }
}
