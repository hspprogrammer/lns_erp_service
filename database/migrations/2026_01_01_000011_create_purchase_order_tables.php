<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 采购单（一期仅做到货登记，《开发要求》4.4 / 5.4）。
 *
 * 到货登记两种方式：
 *  - mode=WAREHOUSE：生成入库单 PURCHASE 并增加库存；
 *  - mode=DIRECT：直发项目现场，不经过 inventory，写 DIRECT_OUT 流水并计入 direct_qty。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order', function (Blueprint $table) {
            $table->id();
            $table->string('order_no', 32)->unique()->comment('采购单号');
            $table->foreignId('supplier_id')->nullable()->constrained('supplier')->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained('project')->nullOnDelete()->comment('直发项目');
            $table->enum('status', ['DRAFT', 'ORDERED', 'PARTIAL', 'RECEIVED', 'CANCELLED'])->default('DRAFT');
            $table->date('ordered_at')->nullable()->comment('下单日期');
            $table->date('expected_at')->nullable()->comment('预计到货日期');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('supplier_id');
        });

        Schema::create('purchase_order_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('purchase_order')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('material')->cascadeOnDelete();
            $table->decimal('qty', 14, 3)->default(0)->comment('采购数量');
            $table->decimal('received_qty', 14, 3)->default(0)->comment('累计到货数量');
            $table->decimal('unit_price', 14, 2)->nullable();
            $table->enum('source', ['WAREHOUSE', 'PURCHASE'])->default('WAREHOUSE')->comment('入库 / 直发');
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('material_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_item');
        Schema::dropIfExists('purchase_order');
    }
};
