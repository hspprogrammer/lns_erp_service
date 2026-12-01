<?php

declare(strict_types=1);

namespace Tests\Feature\Project;

use App\Enums\BizType;
use App\Enums\ProjectStatus;
use App\Models\InventoryTxn;
use App\Models\Material;
use App\Models\Project;
use App\Models\ProjectMaterialSummary;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 项目 CRUD 与状态机（《开发要求》4.3，docs/CONVENTIONS.md 7.1 C 组）。
 */
class ProjectCrudTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    /**
     * ApiTestHelpers::seedPermissions() 用静态标记只灌一次，与 RefreshDatabase 的事务回滚冲突
     * （共享文件问题，已在报告提出）：这里每个测试都在事务内重新灌角色权限。
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_admin_can_list_projects_with_pagination(): void
    {
        $this->actingAsRole('admin');
        Project::factory()->count(3)->create();

        $data = $this->assertOkData($this->apiGet('/api/v1/projects', ['page' => 1, 'size' => 2]));

        $this->assertSame(3, $data['total']);
        $this->assertSame(1, $data['page']);
        $this->assertSame(2, $data['size']);
        $this->assertCount(2, $data['list']);
        $this->assertSame(ProjectStatus::RUNNING->value, $data['list'][0]['status']);
        $this->assertSame('进行中', $data['list'][0]['status_label']);
        $this->assertArrayHasKey('owner_name', $data['list'][0]);
    }

    public function test_project_code_must_be_unique(): void
    {
        $this->actingAsRole('admin');
        $project = Project::factory()->create(['code' => 'PRJ-DUP-001']);

        $response = $this->apiPost('/api/v1/projects', [
            'code' => 'PRJ-DUP-001',
            'name' => '重复编码项目',
        ]);

        $this->assertBusinessCode(40001, $response);
        $response->assertStatus(422);
        $this->assertSame(1, Project::query()->where('code', $project->code)->count());
    }

    public function test_admin_can_create_project(): void
    {
        $this->actingAsRole('admin');

        $data = $this->assertOkData($this->apiPost('/api/v1/projects', [
            'code' => 'PRJ-NEW-001',
            'name' => '新产线改造',
            'status' => ProjectStatus::PLANNING->value,
            'start_at' => '2026-01-01',
            'end_at' => '2026-12-31',
            'remark' => '测试创建',
        ]));

        $this->assertSame('PRJ-NEW-001', $data['code']);
        $this->assertSame(ProjectStatus::PLANNING->value, $data['status']);
        $this->assertSame('2026-01-01', $data['start_at']);
        $this->assertDatabaseHas('project', ['code' => 'PRJ-NEW-001', 'status' => 'PLANNING']);
    }

    public function test_status_can_only_move_forward_one_step(): void
    {
        $this->actingAsRole('admin');
        $project = Project::factory()->create(['status' => ProjectStatus::PLANNING->value]);

        // 非法：PLANNING → CLOSED
        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/projects/{$project->id}", [
            'status' => ProjectStatus::CLOSED->value,
        ]));

        // 合法：PLANNING → RUNNING → CLOSING → CLOSED
        foreach ([ProjectStatus::RUNNING, ProjectStatus::CLOSING, ProjectStatus::CLOSED] as $status) {
            $data = $this->assertOkData($this->apiPut("/api/v1/projects/{$project->id}", ['status' => $status->value]));
            $this->assertSame($status->value, $data['status']);
        }

        $this->assertSame(ProjectStatus::CLOSED->value, $project->refresh()->status->value);
    }

    public function test_closed_project_is_readonly(): void
    {
        $this->actingAsRole('admin');
        $project = Project::factory()->create([
            'name' => '原名不变',
            'status' => ProjectStatus::CLOSED->value,
        ]);

        $this->assertBusinessCode(40900, $this->apiPut("/api/v1/projects/{$project->id}", ['name' => '改名']));
        $this->assertSame('原名不变', $project->refresh()->name);
    }

    public function test_project_with_consumption_cannot_be_deleted(): void
    {
        $this->actingAsRole('admin');
        $project = Project::factory()->create();
        $material = Material::factory()->create();

        ProjectMaterialSummary::query()->create([
            'project_id' => $project->id,
            'material_id' => $material->id,
            'planned_qty' => '10.000',
            'issued_qty' => '4.000',
        ]);

        $this->assertBusinessCode(40900, $this->apiDelete("/api/v1/projects/{$project->id}"));
        $this->assertDatabaseHas('project', ['id' => $project->id, 'deleted_at' => null]);
    }

    public function test_project_with_txn_history_cannot_be_deleted(): void
    {
        $this->actingAsRole('admin');
        $project = Project::factory()->create();
        $material = Material::factory()->create();

        InventoryTxn::query()->create([
            'biz_type' => BizType::DIRECT_OUT->value,
            'material_id' => $material->id,
            'warehouse_id' => null,
            'change_qty' => '-1.000',
            'before_qty' => '0.000',
            'after_qty' => '0.000',
            'project_id' => $project->id,
            'biz_no' => 'PO202601010001',
        ]);

        $this->assertBusinessCode(40900, $this->apiDelete("/api/v1/projects/{$project->id}"));
    }

    public function test_project_without_consumption_can_be_deleted(): void
    {
        $this->actingAsRole('admin');
        $project = Project::factory()->create();

        $this->assertOkData($this->apiDelete("/api/v1/projects/{$project->id}"));
        $this->assertSoftDeleted('project', ['id' => $project->id]);
    }

    public function test_show_returns_project_detail(): void
    {
        $this->actingAsRole('admin');

        $project = Project::factory()->create(['code' => 'PRJ-SHOW-1', 'name' => '展示项目']);

        $data = $this->assertOkData($this->apiGet("/api/v1/projects/{$project->id}"));

        $this->assertSame($project->id, $data['id']);
        $this->assertSame('PRJ-SHOW-1', $data['code']);
        $this->assertSame('展示项目', $data['name']);
        $this->assertSame('RUNNING', $data['status']);
        $this->assertTrue($data['allows_business']);
        $this->assertNotNull($data['owner_name']);
        $this->assertArrayHasKey('created_at', $data);
    }

    public function test_unknown_project_returns_40400(): void
    {
        $this->actingAsRole('admin');

        $this->assertBusinessCode(40400, $this->apiGet('/api/v1/projects/999999'));
    }

    public function test_role_without_project_view_is_forbidden(): void
    {
        $this->actingAsRole('warehouse');

        $this->assertBusinessCode(40300, $this->apiGet('/api/v1/projects'));
    }
}
