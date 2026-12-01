<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Models\OperationLog;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ApiTestHelpers;
use Tests\TestCase;

/**
 * 操作日志筛选测试：biz_type / status / keyword / operator_id / 时间范围。
 */
class OperationLogTest extends TestCase
{
    use ApiTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_index_filters(): void
    {
        $operator = $this->actingAsRole('admin');

        $logA = OperationLog::query()->create([
            'operator_id' => $operator->id,
            'operator_name' => '张三',
            'biz_type' => 'material.create',
            'method' => 'POST',
            'path' => 'api/v1/materials',
            'payload' => ['code' => 'MAT-1'],
            'ip' => '127.0.0.1',
            'http_status' => 200,
            'response_code' => 0,
            'status' => 1,
        ]);

        $logB = OperationLog::query()->create([
            'operator_id' => $operator->id,
            'operator_name' => '张三',
            'biz_type' => 'outbound.confirm',
            'biz_no' => 'OB20261130001',
            'method' => 'POST',
            'path' => 'api/v1/outbound-orders/1/confirm',
            'ip' => '10.0.0.8',
            'http_status' => 409,
            'response_code' => 40900,
            'status' => 0,
        ]);
        $logB->forceFill(['created_at' => '2026-01-01 10:00:00'])->save();

        // 行字段契约
        $data = $this->assertOkData($this->apiGet('/api/v1/operation-logs'));
        $this->assertSame(2, $data['total']);
        $row = collect($data['list'])->firstWhere('id', $logA->id);
        foreach (['operator_name', 'biz_type', 'biz_id', 'biz_no', 'method', 'path', 'ip', 'http_status', 'response_code', 'status', 'created_at', 'payload'] as $field) {
            $this->assertArrayHasKey($field, $row);
        }

        // biz_type 精确筛选
        $data = $this->assertOkData($this->apiGet('/api/v1/operation-logs', ['biz_type' => 'material.create']));
        $this->assertSame(1, $data['total']);

        // status 筛选（只看失败）
        $data = $this->assertOkData($this->apiGet('/api/v1/operation-logs', ['status' => 0]));
        $this->assertSame(1, $data['total']);
        $this->assertSame($logB->id, $data['list'][0]['id']);

        // method / path / ip 筛选
        $data = $this->assertOkData($this->apiGet('/api/v1/operation-logs', ['method' => 'POST', 'path' => 'outbound-orders', 'ip' => '10.0.0']));
        $this->assertSame(1, $data['total']);

        // keyword：operator_name / path / biz_type
        $data = $this->assertOkData($this->apiGet('/api/v1/operation-logs', ['keyword' => '张三']));
        $this->assertSame(2, $data['total']);
        $data = $this->assertOkData($this->apiGet('/api/v1/operation-logs', ['keyword' => 'material.create']));
        $this->assertSame(1, $data['total']);

        // operator_id + 时间范围
        $data = $this->assertOkData($this->apiGet('/api/v1/operation-logs', [
            'operator_id' => $operator->id,
            'start_date' => '2026-01-01',
            'end_date' => '2026-01-01',
        ]));
        $this->assertSame(1, $data['total']);
        $this->assertSame($logB->id, $data['list'][0]['id']);
    }
}
