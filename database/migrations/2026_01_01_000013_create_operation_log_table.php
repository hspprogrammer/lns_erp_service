<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 操作审计日志（《开发要求》9.3）。
 *
 * 关键操作：出库确认、退库确认、BOM 发布、库存调整、主数据变更、用户与角色变更。
 * 库存流水本身就是审计依据，不可删除；本表记录"谁在什么时候用什么参数做了什么"。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operation_log', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('operator_id')->nullable()->index()->comment('操作人');
            $table->string('operator_name', 64)->nullable();
            $table->string('biz_type', 64)->comment('业务类型，如 outbound.confirm');
            $table->unsignedBigInteger('biz_id')->nullable()->comment('业务主键');
            $table->string('biz_no', 32)->nullable()->comment('业务单号');
            $table->string('method', 10)->nullable();
            $table->string('path', 255)->nullable();
            $table->json('payload')->nullable()->comment('请求参数（已剔除敏感字段）');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->integer('response_code')->nullable()->comment('业务返回码');
            $table->tinyInteger('status')->default(1)->comment('1成功 0失败');
            $table->timestamps();

            $table->index(['biz_type', 'biz_id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('operation_log');
    }
};
