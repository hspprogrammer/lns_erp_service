<?php

declare(strict_types=1);

namespace Tests\Feature\Material;

use App\Models\Material;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 二维码测试：单个二维码（裸 base64 PNG）、批量标签 PDF（application/pdf）、上限与不存在物料。
 */
class MaterialQrcodeTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->actingAsRole('admin');
    }

    public function test_single_qrcode_returns_bare_base64_png(): void
    {
        $material = Material::factory()->create();

        $data = $this->assertOkData($this->apiGet("/api/v1/materials/{$material->id}/qrcode"));

        $this->assertSame((int) $material->id, $data['material_id']);
        $this->assertSame($material->qr_code, $data['short_code']);
        $this->assertStringContainsString('/s/'.$material->qr_code, $data['url']);
        $this->assertSame('image/png', $data['mime']);
        $this->assertStringNotContainsString('data:', $data['image'], 'image 必须是裸 base64，不带 data: 前缀');

        $binary = base64_decode($data['image'], true);
        $this->assertIsString($binary);
        $this->assertStringStartsWith("\x89PNG", $binary);
    }

    public function test_batch_qrcode_returns_pdf_stream(): void
    {
        $m1 = Material::factory()->create();
        $m2 = Material::factory()->create();

        $response = $this->apiPost('/api/v1/materials/qrcode/batch', [
            'items' => [
                ['material_id' => $m1->id, 'copies' => 2],
                ['material_id' => $m2->id],
            ],
        ]);

        $response->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));

        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringContainsString('material-labels-', $disposition);
        $this->assertStringContainsString('.pdf', $disposition);
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_batch_over_max_batch_40001(): void
    {
        config(['wms.label.max_batch' => 2]);
        $material = Material::factory()->create();

        $response = $this->apiPost('/api/v1/materials/qrcode/batch', [
            'items' => [['material_id' => $material->id, 'copies' => 3]],
        ]);

        $response->assertStatus(422);
        $this->assertBusinessCode(40001, $response);
    }

    public function test_batch_unknown_material_40400(): void
    {
        $response = $this->apiPost('/api/v1/materials/qrcode/batch', [
            'items' => [['material_id' => 999999, 'copies' => 1]],
        ]);

        $response->assertStatus(404);
        $this->assertBusinessCode(40400, $response);
    }
}
