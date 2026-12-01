<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Inventory;
use App\Models\Material;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 库存工厂（《开发要求》4.2）。
 *
 * 唯一键 (material_id, warehouse_id, location_id)：同一组合重复造数会撞唯一索引，
 * 需要指定物料+仓库时请用 ->forMaterial()->forWarehouse() 且只造一行，
 * 或改用 InventoryService::increase() 走正规双写（会同时产生流水，对账才平）。
 *
 * ⚠️ 直接用工厂造的库存**没有对应 inventory_txn**，仅适合单元测试；
 *    涉及对账（inventory:reconcile）的场景必须用 InventoryService 写入。
 *
 * @extends Factory<Inventory>
 */
class InventoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'material_id' => Material::factory(),
            'warehouse_id' => Warehouse::factory(),
            'location_id' => 0,
            'qty' => (string) fake()->randomFloat(3, 1, 500),
            'locked_qty' => '0.000',
            'version' => 0,
        ];
    }

    public function qty(string|float|int $qty): static
    {
        return $this->state(fn (): array => ['qty' => (string) $qty]);
    }

    public function empty(): static
    {
        return $this->state(fn (): array => ['qty' => '0.000']);
    }

    public function locked(string|float|int $lockedQty): static
    {
        return $this->state(fn (): array => ['locked_qty' => (string) $lockedQty]);
    }

    public function forMaterial(Material|int $material): static
    {
        return $this->state(fn (): array => [
            'material_id' => $material instanceof Material ? $material->id : $material,
        ]);
    }

    public function forWarehouse(Warehouse|int $warehouse): static
    {
        return $this->state(fn (): array => [
            'warehouse_id' => $warehouse instanceof Warehouse ? $warehouse->id : $warehouse,
        ]);
    }
}
