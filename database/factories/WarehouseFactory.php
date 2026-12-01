<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\WarehouseType;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 仓库工厂（《开发要求》4.1）。
 *
 * @extends Factory<Warehouse>
 */
class WarehouseFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $type = fake()->randomElement(WarehouseType::cases());

        return [
            'code' => fake()->unique()->bothify('WH-####'),
            'name' => $type->label().fake()->unique()->numberBetween(1, 999),
            'type' => $type->value,
            'status' => 1,
            'remark' => null,
        ];
    }

    /**
     * 原料仓。方法名不能叫 raw()，会与 Laravel Factory::raw() 冲突（PHP 致命错误）。
     */
    public function rawType(): static
    {
        return $this->state(fn (): array => ['type' => WarehouseType::RAW->value]);
    }

    public function semi(): static
    {
        return $this->state(fn (): array => ['type' => WarehouseType::SEMI->value]);
    }

    public function finished(): static
    {
        return $this->state(fn (): array => ['type' => WarehouseType::FINISHED->value]);
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['status' => 0]);
    }
}
