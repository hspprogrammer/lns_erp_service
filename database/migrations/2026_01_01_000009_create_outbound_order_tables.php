<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 领料出库单（《开发要求》4.4 / 5.1）。
 *
 * 状态机：DRAFT → SUBMITTED → APPROVED → CONFIRMED（任一前置状态可 CANCELLED）。
 * 一期单级审批（遗留项 2）：审批人 approve 时可对"超 BOM 领用"手动放行（allow_exceed）。
 * 出库单必须冗余 bom_version_id 用于追溯。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbound_order', function (Blueprint $table) {
            $table->id();
            $table->string('order_no', 32)->unique()->comment('领料单号');
            $table->foreignId('project_id')->constrained('project')->cascadeOnDelete();
            $table->foreignId('bom_version_id')->nullable()->constrained('bom_version')->nullOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouse')->cascadeOnDelete();
            $table->enum('status', ['DRAFT', 'SUBMITTED', 'APPROVED', 'CONFIRMED', 'CANCELLED'])->default('DRAFT');
            $table->foreignId('applicant_id')->nullable()->constrained('users')->nullOnDelete()->comment('申请人');
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->tinyInteger('allow_exceed')->default(0)->comment('1=允许超 BOM 领用（审批放行）');
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index(['project_id', 'status']);
            $table->index(['warehouse_id', 'status']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('outbound_order_item', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('outbound_order')->cascadeOnDelete();
            $table->foreignId('material_id')->constrained('material')->cascadeOnDelete();
            $table->unsignedBigInteger('bom_item_id')->nullable()->comment('来源 BOM 行');
            $table->decimal('apply_qty', 14, 3)->default(0)->comment('申请数量');
            $table->decimal('actual_qty', 14, 3)->nullable()->comment('实发数量');
            $table->tinyInteger('exceed')->default(0)->comment('1=超出剩余可领');
            $table->unsignedBigInteger('location_id')->default(0);
            $table->string('remark', 255)->nullable();
            $table->timestamps();

            $table->index('order_id');
            $table->index(['material_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_order_item');
        Schema::dropIfExists('outbound_order');
    }
};
