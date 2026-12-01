<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 入库单（采购入库 / 其他入库 / 调整入库）（《开发要求》4.4）。
 *
 * 状态机：DRAFT → CONFIRMED / CANCELLED，确认后不可修改，只能冲正。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbound_order', function (Blueprint $table) {
            $table->id();
            $table->string('order_no', 32)->unique()->comment('入库单号');
            $table->enum('type', ['PURCHASE', 'RETURN_IN', 'ADJUST_IN'])->default('PURCHASE');
            $table->foreignId('warehouse_id')->constrained('warehouse')->cascadeOnDelete();
            $table->enum('status', ['DRAFT', 'CONFIRMED', 'CANCELLED'])->default('DRAFT');
            $table->foreignId('supplier_id')->nullable()->constrained('supplier')->nullOnDelete();
            $table->foreignId('project_id')->nullable()->constrained('project')->nullOnDelete();
            $table->unsignedBigInteger('purchase_order_id')->nullable()->comment('采购到货登记生成的入库单');
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete()->comment('创建人');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index(['warehouse_id', 'status']);
            $table->index(['type', 'created_at']);
        });

        Schema::create('inbound_order_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('inbound_order')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('material')->cascadeOnDelete();
            $table->decimal('qty', 14, 3)->default(0);
            $table->decimal('unit_price', 14, 2)->nullable();
            $table->unsignedBigInteger('location_id')->default(0);
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('material_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbound_order_item');
        Schema::dropIfExists('inbound_order');
    }
};
