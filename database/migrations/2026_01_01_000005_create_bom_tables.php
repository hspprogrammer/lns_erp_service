<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BOM 版本 + BOM 行（《开发要求》4.3）。
 *
 * 规则：修改 BOM = 复制 EFFECTIVE 版本 → version_no+1 的 DRAFT → 编辑 → 发布。
 * discipline：一期按专业拆分（遗留项 6：电气 ELEC / 机械 MECH）。
 * bom_item.status：1 正常 / 0 取消（已发生领料的行不允许物理删除，只能改数量或标记取消）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bom_version', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('project')->cascadeOnDelete();
            $table->enum('discipline', ['ELEC', 'MECH'])->default('ELEC')->comment('专业维度');
            $table->unsignedInteger('version_no')->default(1)->comment('版本号，项目+专业内自增');
            $table->enum('status', ['DRAFT', 'EFFECTIVE', 'OBSOLETE'])->default('DRAFT');
            $table->string('change_reason', 255)->nullable()->comment('变更原因');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('effective_at')->nullable()->comment('发布时间');
            $table->timestamps();

            $table->unique(['project_id', 'discipline', 'version_no'], 'uk_bom_project_discipline_version');
            $table->index(['project_id', 'status']);
        });

        Schema::create('bom_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bom_version_id')->constrained('bom_version')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('material')->cascadeOnDelete();
            $table->decimal('qty', 14, 3)->default(0)->comment('需求数量');
            $table->enum('source', ['WAREHOUSE', 'PURCHASE'])->default('WAREHOUSE')->comment('仓库领用 / 采购直发');
            $table->tinyInteger('status')->default(1)->comment('1正常 0取消');
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->unique(['bom_version_id', 'material_id'], 'uk_bom_item_version_material');
            $table->index('material_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bom_item');
        Schema::dropIfExists('bom_version');
    }
};
