<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ProjectStatus;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * 项目工厂（《开发要求》4.3）。
 *
 * 默认 RUNNING：领料 / 退库 / BOM 发布等业务都要求项目未关闭，测试直接用更省事。
 *
 * @extends Factory<Project>
 */
class ProjectFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => strtoupper(fake()->unique()->bothify('PRJ-####-??')),
            'name' => fake()->words(3, true).'项目',
            'owner_id' => User::factory(),
            'status' => ProjectStatus::RUNNING->value,
            'start_at' => now()->subMonths(2)->toDateString(),
            'end_at' => now()->addMonths(4)->toDateString(),
            'remark' => null,
        ];
    }

    public function planning(): static
    {
        return $this->state(fn (): array => ['status' => ProjectStatus::PLANNING->value]);
    }

    public function running(): static
    {
        return $this->state(fn (): array => ['status' => ProjectStatus::RUNNING->value]);
    }

    public function closing(): static
    {
        return $this->state(fn (): array => ['status' => ProjectStatus::CLOSING->value]);
    }

    /**
     * 已关闭：业务应被拒绝（Project::allowsBusiness() = false）。
     */
    public function closed(): static
    {
        return $this->state(fn (): array => ['status' => ProjectStatus::CLOSED->value]);
    }

    public function ownerless(): static
    {
        return $this->state(fn (): array => ['owner_id' => null]);
    }
}
