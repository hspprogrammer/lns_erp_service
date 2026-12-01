<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 项目物料消耗汇总表（《开发要求》4.5）。
 *
 * 报表只读本表，禁止实时 SUM(inventory_txn)。
 * net_consumed 为 MySQL 生成列（STORED）：issued_qty - returned_qty。
 * 增量维护：出库/退库/直发确认后通过队列 Job 更新；BOM 发布后重算 planned_qty。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_material_summary', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('project')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('material')->cascadeOnDelete();
            $table->decimal('planned_qty', 14, 3)->default(0)->comment('当前 EFFECTIVE BOM 需求');
            $table->decimal('issued_qty', 14, 3)->default(0)->comment('累计出库');
            $table->decimal('returned_qty', 14, 3)->default(0)->comment('累计退库（良品）');
            $table->decimal('scrap_qty', 14, 3)->default(0)->comment('累计报废');
            $table->decimal('direct_qty', 14, 3)->default(0)->comment('采购直发消耗');
            $table->timestamps();

            $table->unique(['project_id', 'material_id'], 'uk_summary_project_material');
            $table->index('material_id');
        });

        // 生成列单独建，避免与 unique 索引创建顺序冲突
        Schema::table('project_material_summary', function (Blueprint $table) {
            $table->decimal('net_consumed', 14, 3)
                ->storedAs('issued_qty - returned_qty')
                ->comment('净消耗 = 累计出库 - 累计退库')
                ->after('direct_qty');
        });
    }

    public function down(): void
    {
        Schema::table('project_material_summary', function (Blueprint $table) {
            $table->dropColumn('net_consumed');
        });

        Schema::dropIfExists('project_material_summary');
    }
};
