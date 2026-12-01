<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BomStatus;
use App\Enums\Discipline;
use App\Models\BomVersion;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * BOM 版本工厂（《开发要求》4.3 / 5.3）。
 *
 * 默认 DRAFT：EFFECTIVE 版本只读，测试编辑流程从草稿开始。
 * 唯一键 (project_id, discipline, version_no)，同项目同专业多版本请用 version() 指定。
 *
 * @extends Factory<BomVersion>
 */
class BomVersionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'discipline' => Discipline::ELEC->value,
            'version_no' => 1,
            'status' => BomStatus::DRAFT->value,
            'change_reason' => null,
            'created_by' => null,
            'effective_at' => null,
        ];
    }

    public function mech(): static
    {
        return $this->state(fn (): array => ['discipline' => Discipline::MECH->value]);
    }

    public function elec(): static
    {
        return $this->state(fn (): array => ['discipline' => Discipline::ELEC->value]);
    }

    public function version(int $versionNo): static
    {
        return $this->state(fn (): array => ['version_no' => $versionNo]);
    }

    /**
     * 已发布版本（只读）。
     */
    public function effective(): static
    {
        return $this->state(fn (): array => [
            'status' => BomStatus::EFFECTIVE->value,
            'effective_at' => now(),
        ]);
    }

    public function obsolete(): static
    {
        return $this->state(fn (): array => ['status' => BomStatus::OBSOLETE->value]);
    }

    public function withChangeReason(string $reason = '设计变更'): static
    {
        return $this->state(fn (): array => ['change_reason' => $reason]);
    }

    public function forProject(Project|int $project): static
    {
        return $this->state(fn (): array => [
            'project_id' => $project instanceof Project ? $project->id : $project,
        ]);
    }
}
