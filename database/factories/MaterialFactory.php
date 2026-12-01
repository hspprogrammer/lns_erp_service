<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ManageType;
use App\Models\Material;
use App\Models\MaterialCategory;
use App\Support\ShortCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 物料工厂（《开发要求》4.1 / 6.1）。
 *
 * code 唯一；qr_code 用 ShortCode::uniqueForMaterial() 生成 8 位不重复短码。
 *
 * @extends Factory<Material>
 */
class MaterialFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('MAT-####-??')),
            'name' => fake()->words(2, true),
            'spec' => fake()->bothify('??-####-??'),
            'unit' => fake()->randomElement(['PCS', 'SET', 'M', 'KG', 'BOX']),
            'category_id' => MaterialCategory::factory(),
            'manage_type' => ManageType::QTY->value,
            'qr_code' => ShortCode::uniqueForMaterial(),
            'safety_qty' => (string) fake()->randomFloat(3, 0, 20),
            'purchase_price' => (string) fake()->randomFloat(2, 1, 500),
            'status' => 1,
            'remark' => null,
        ];
    }

    public function disabled(): static
    {
        return $this->state(fn (): array => ['status' => 0]);
    }

    /**
     * 批次 / 序列号管理（一期预留，遗留项 1）。
     */
    public function batch(): static
    {
        return $this->state(fn (): array => ['manage_type' => ManageType::BATCH->value]);
    }

    public function serial(): static
    {
        return $this->state(fn (): array => ['manage_type' => ManageType::SERIAL->value]);
    }

    /**
     * 未生成短码（测试"先建档后打码"流程）。
     */
    public function withoutQrCode(): static
    {
        return $this->state(fn (): array => ['qr_code' => null]);
    }

    public function uncategorized(): static
    {
        return $this->state(fn (): array => ['category_id' => null]);
    }

    /**
     * 指定安全库存（低库存预警测试）。
     */
    public function safetyQty(string|float|int $qty): static
    {
        return $this->state(fn (): array => ['safety_qty' => (string) $qty]);
    }
}
