<?php

declare(strict_types=1);

namespace Tests\Feature\Project;

use App\Enums\ProjectStatus;
use App\Models\BomItem;
use App\Models\BomVersion;
use App\Models\Material;
use App\Models\Project;
use App\Services\InventoryService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 2026-11-30 需求变更：project_manager 角色权限矩阵（app/Enums/Permission、docs/CONVENTIONS.md 4.1）。
 *
 * PM：建项目/改状态/看消耗/审批领料；elec_design：无 project.create/update（40300），
 * 保留 project.view 与 BOM 维护；warehouse：无 outbound.approve（40300）。
 */
class ProjectManagerRoleTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
    }

    public function test_project_manager_can_create_update_project_and_view_consumption(): void
    {
        $this->actingAsRole('project_manager');

        // 建项目（project.create）
        $data = $this->assertOkData($this->apiPost('/api/v1/projects', [
            'code' => 'PRJ-PM-001',
            'name' => '项目经理创建的项目',
            'status' => ProjectStatus::PLANNING->value,
        ]));
        $this->assertSame('PRJ-PM-001', $data['code']);
        $this->assertSame(ProjectStatus::PLANNING->value, $data['status']);
        $this->assertDatabaseHas('project', ['code' => 'PRJ-PM-001', 'status' => ProjectStatus::PLANNING->value]);

        // 改状态 PLANNING → RUNNING（project.update）
        $data = $this->assertOkData($this->apiPut("/api/v1/projects/{$data['id']}", [
            'status' => ProjectStatus::RUNNING->value,
        ]));
        $this->assertSame(ProjectStatus::RUNNING->value, $data['status']);

        // 查看项目消耗（report.consumption.view）
        $consumption = $this->assertOkData($this->apiGet("/api/v1/projects/{$data['id']}/consumption"));
        $this->assertSame('material', $consumption['group_by']);
        $this->assertArrayHasKey('summary', $consumption);
    }

    public function test_elec_design_loses_project_write_but_keeps_view_and_bom(): void
    {
        $project = Project::factory()->create();
        $this->actingAsRole('elec_design');

        // 不再持有 project.create → 40300
        $this->assertBusinessCode(40300, $this->apiPost('/api/v1/projects', [
            'code' => 'PRJ-ELEC-001',
            'name' => '设计创建的项目',
        ]));

        // 不再持有 project.update → 40300
        $this->assertBusinessCode(40300, $this->apiPut("/api/v1/projects/{$project->id}", ['name' => '改名']));

        // project.view 保留：列表可查
        $list = $this->assertOkData($this->apiGet('/api/v1/projects'));
        $this->assertSame(1, $list['total']);

        // BOM 维护保留（bom.draft）：创建电气专业草稿
        $draft = $this->assertOkData($this->apiPost("/api/v1/projects/{$project->id}/bom/versions", [
            'discipline' => 'ELEC',
            'change_reason' => '初始 BOM',
        ]));
        $this->assertSame('DRAFT', $draft['status']);
        $this->assertSame(1, $draft['version_no']);
        $this->assertDatabaseHas('bom_version', [
            'project_id' => $project->id,
            'discipline' => 'ELEC',
            'status' => 'DRAFT',
        ]);
    }

    public function test_outbound_approve_is_restricted_to_admin_and_project_manager(): void
    {
        $warehouse = $this->makeWarehouse();
        $material = Material::factory()->create();
        $project = Project::factory()->running()->create();
        $bom = BomVersion::factory()->effective()->forProject($project)->create();
        BomItem::factory()->forVersion($bom)->forMaterial($material)->qty('10')->create();
        app(InventoryService::class)->increase($material->id, $warehouse->id, '100');

        // 设计创建并提交领料单 → SUBMITTED
        $this->actingAsRole('elec_design', [$warehouse->id]);
        $data = $this->assertOkData($this->apiPost('/api/v1/outbound-orders', [
            'project_id' => $project->id,
            'warehouse_id' => $warehouse->id,
            'bom_version_id' => $bom->id,
            'items' => [['material_id' => $material->id, 'apply_qty' => '4']],
        ]));
        $submitted = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$data['id']}/submit"));
        $this->assertSame('SUBMITTED', $submitted['status']);

        // elec_design 无 outbound.approve → 40300
        $this->assertBusinessCode(40300, $this->apiPost("/api/v1/outbound-orders/{$data['id']}/approve"));

        // warehouse 无 outbound.approve → 40300（审批权只在 admin + PM）
        $this->actingAsRole('warehouse', [$warehouse->id]);
        $this->assertBusinessCode(40300, $this->apiPost("/api/v1/outbound-orders/{$data['id']}/approve"));
        $this->assertDatabaseHas('outbound_order', ['id' => $data['id'], 'status' => 'SUBMITTED']);

        // PM 持 outbound.approve → 200 且 approver_id=PM
        $pm = $this->actingAsRole('project_manager', [$warehouse->id]);
        $approved = $this->assertOkData($this->apiPost("/api/v1/outbound-orders/{$data['id']}/approve"));
        $this->assertSame('APPROVED', $approved['status']);
        $this->assertSame($pm->id, $approved['approver_id']);
        $this->assertNotNull($approved['approved_at']);
        $this->assertDatabaseHas('outbound_order', [
            'id' => $data['id'],
            'status' => 'APPROVED',
            'approver_id' => $pm->id,
        ]);
    }
}
