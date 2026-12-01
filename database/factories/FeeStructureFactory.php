<?php

namespace Database\Factories;

use App\Models\AcademicYear;
use App\Models\FeeStructure;
use App\Models\Tenant;
use Illuminate\Database\Eloquent\Factories\Factory;

class FeeStructureFactory extends Factory
{
    protected $model = FeeStructure::class;

    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'academic_year_id' => AcademicYear::factory(),
            'structure_name' => 'Fee Structure '.$this->faker->year(),
            'status' => FeeStructure::STATUS_DRAFT,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => FeeStructure::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);
    }

    public function withTenant(Tenant $tenant): static
    {
        return $this->state(fn (array $attributes) => [
            'tenant_id' => $tenant->id,
        ]);
    }

    public function withYear(AcademicYear $year): static
    {
        return $this->state(fn (array $attributes) => [
            'academic_year_id' => $year->id,
        ]);
    }
}
