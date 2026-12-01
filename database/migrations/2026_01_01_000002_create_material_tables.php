<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 物料主数据 + 物料分类（《开发要求》4.1）。
 *
 * qr_code：8 位 Base32 短码（去掉易混淆字符 0/O/1/I），二维码内容为 https://{domain}/s/{shortCode}
 * manage_type：一期只落地 QTY（数量管理），BATCH/SERIAL 预留（遗留项 1）
 * safety_qty / purchase_price 为文档之外的扩展字段：低库存预警、采购角色维护物料价格
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_category', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('parent_id')->default(0)->comment('父分类，0为顶级');
            $table->string('name', 64)->comment('分类名称');
            $table->integer('sort')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index('parent_id');
        });

        Schema::create('material', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique()->comment('SKU 物料编码');
            $table->string('name', 128)->comment('物料名称');
            $table->string('spec', 255)->nullable()->comment('规格型号');
            $table->string('unit', 16)->default('PCS')->comment('计量单位');
            $table->foreignId('category_id')->nullable()->constrained('material_category')->nullOnDelete();
            $table->enum('manage_type', ['QTY', 'BATCH', 'SERIAL'])->default('QTY')->comment('管理方式');
            $table->char('qr_code', 8)->nullable()->unique()->comment('二维码短码');
            $table->decimal('safety_qty', 14, 3)->default(0)->comment('安全库存（低库存预警）');
            $table->decimal('purchase_price', 14, 2)->nullable()->comment('采购单价');
            $table->tinyInteger('status')->default(1)->comment('1启用 0停用');
            $table->string('remark', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('category_id');
            $table->index('status');
            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material');
        Schema::dropIfExists('material_category');
    }
};
