<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 库存汇总 + 库存流水（《开发要求》4.2）。
 *
 * inventory 只是冗余汇总，inventory_txn 是唯一真相来源：任何变动必须双写，流水只增不改、禁止软删除。
 * location_id：一期不启用库位，统一写 0（文档为 NULL；MySQL 唯一索引对 NULL 不去重，
 *             为保证 UNIQUE(material_id, warehouse_id, location_id) 生效，改为 NOT NULL DEFAULT 0）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_id')->constrained('material')->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouse')->cascadeOnDelete();
            $table->unsignedBigInteger('location_id')->default(0)->comment('库位，0=未启用');
            $table->decimal('qty', 14, 3)->default(0)->comment('现有数量');
            $table->decimal('locked_qty', 14, 3)->default(0)->comment('锁定数量');
            $table->unsignedInteger('version')->default(0)->comment('乐观锁版本');
            $table->timestamps();

            $table->unique(['material_id', 'warehouse_id', 'location_id'], 'uk_inventory_material_warehouse_location');
            $table->index(['warehouse_id', 'material_id']);
        });

        Schema::create('inventory_txn', function (Blueprint $table) {
            $table->id();
            $table->enum('biz_type', [
                'PURCHASE_IN', 'OUT', 'RETURN', 'TRANSFER', 'ADJUST', 'SCRAP', 'DIRECT_OUT',
            ])->comment('业务类型');
            $table->string('biz_no', 32)->nullable()->comment('关联单据号');
            $table->foreignId('material_id')->constrained('material')->cascadeOnDelete();
            // 直发（DIRECT_OUT）不经过仓库，允许为空；其余类型必填
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouse')->nullOnDelete();
            $table->unsignedBigInteger('location_id')->default(0);
            $table->decimal('change_qty', 14, 3)->comment('变动数量，正入负出');
            $table->decimal('before_qty', 14, 3)->default(0);
            $table->decimal('after_qty', 14, 3)->default(0);
            $table->foreignId('project_id')->nullable()->constrained('project')->nullOnDelete()->comment('项目相关流水必填');
            $table->foreignId('bom_version_id')->nullable()->constrained('bom_version')->nullOnDelete()->comment('出库时按哪版 BOM');
            $table->unsignedBigInteger('related_txn_id')->nullable()->comment('退库指向原出库流水');
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index(['material_id', 'warehouse_id', 'created_at'], 'idx_txn_material_warehouse_time');
            $table->index(['project_id', 'biz_type'], 'idx_txn_project_biztype');
            $table->index('biz_no');
            $table->index('related_txn_id');
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_txn');
        Schema::dropIfExists('inventory');
    }
};
