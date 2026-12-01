<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BomItemSource;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\Material;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * BOM 行工厂（《开发要求》4.3）。
 *
 * 唯一键 (bom_version_id, material_id)：同一版本内一个物料只能有一行，
 * 批量造数请用 ->for($bomVersion) 搭配不同物料，或用 material() 指定。
 *
 * @extends Factory<BomItem>
 */
class BomItemFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bom_version_id' => BomVersion::factory(),
            'material_id' => Material::factory(),
            'qty' => (string) fake()->randomFloat(3, 1, 50),
            'source' => BomItemSource::WAREHOUSE->value,
            'status' => 1,
            'remark' => null,
        ];
    }

    /**
     * 采购直发行（《开发要求》5.4，不动库存、计入 direct_qty）。
     */
    public function purchase(): static
    {
        return $this->state(fn (): array => ['source' => BomItemSource::PURCHASE->value]);
    }

    public function warehouseSource(): static
    {
        return $this->state(fn (): array => ['source' => BomItemSource::WAREHOUSE->value]);
    }

    /**
     * 取消行：已发生领料的行不允许物理删除，只能标记取消。
     */
    public function cancelled(): static
    {
        return $this->state(fn (): array => ['status' => 0]);
    }

    public function qty(string|float|int $qty): static
    {
        return $this->state(fn (): array => ['qty' => (string) $qty]);
    }

    public function forVersion(BomVersion|int $version): static
    {
        return $this->state(fn (): array => [
            'bom_version_id' => $version instanceof BomVersion ? $version->id : $version,
        ]);
    }

    public function forMaterial(Material|int $material): static
    {
        return $this->state(fn (): array => [
            'material_id' => $material instanceof Material ? $material->id : $material,
        ]);
    }
}
