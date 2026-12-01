<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 项目退库单（《开发要求》4.4 / 5.2）。
 *
 * 状态机：DRAFT → CONFIRMED / CANCELLED。
 * outbound_order_id 可为空（遗留项 3：退库不强制关联原领料单，但关联后可精确回填 related_txn_id）。
 * 确认时良品 good_qty 入库（biz_type=RETURN），报废 scrap_qty 只写流水（biz_type=SCRAP）不动库存。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('return_order', function (Blueprint $table) {
            $table->id();
            $table->string('order_no', 32)->unique()->comment('退库单号');
            $table->foreignId('project_id')->constrained('project')->cascadeOnDelete();
            $table->foreignId('outbound_order_id')->nullable()->constrained('outbound_order')->nullOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouse')->cascadeOnDelete();
            $table->enum('status', ['DRAFT', 'CONFIRMED', 'CANCELLED'])->default('DRAFT');
            $table->foreignId('operator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
            $table->index(['warehouse_id', 'status']);
        });

        Schema::create('return_order_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('return_order')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('material')->cascadeOnDelete();
            $table->decimal('qty', 14, 3)->default(0)->comment('退库数量 = 良品 + 报废');
            $table->decimal('good_qty', 14, 3)->default(0)->comment('良品入库');
            $table->decimal('scrap_qty', 14, 3)->default(0)->comment('报废');
            $table->unsignedBigInteger('location_id')->default(0);
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index('material_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('return_order_item');
        Schema::dropIfExists('return_order');
    }
};
