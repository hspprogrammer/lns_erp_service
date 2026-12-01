<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Supplier;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 供应商工厂（《开发要求》4.4 采购 / 入库引用）。
 *
 * @extends Factory<Supplier>
 */
class SupplierFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('SUP-#####')),
            'name' => fake()->company(),
            'contact' => fake()->name(),
            'phone' => fake()->numerify('1##########'),
            'address' => fake()->address(),
            'status' => 1,
            'remark' => null,
        ];
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['status' => 0]);
    }
}
