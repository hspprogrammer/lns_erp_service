<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\MaterialCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 物料分类工厂（《开发要求》4.1）。
 *
 * @extends Factory<MaterialCategory>
 */
class MaterialCategoryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'parent_id' => 0,
            'name' => fake()->unique()->words(2, true),
            'sort' => fake()->numberBetween(0, 100),
        ];
    }

    /**
     * 挂到指定父分类下（二级分类）。
     */
    public function under(MaterialCategory|int $parent): static
    {
        return $this->state(fn (): array => [
            'parent_id' => $parent instanceof MaterialCategory ? $parent->id : $parent,
        ]);
    }

    /**
     * 自动创建父分类。
     */
    public function child(): static
    {
        return $this->state(fn (): array => ['parent_id' => MaterialCategory::factory()]);
    }
}
