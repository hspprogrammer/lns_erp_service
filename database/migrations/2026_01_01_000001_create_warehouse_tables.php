<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 仓库主数据（《开发要求》4.1）。
 *
 * type: RAW 原料仓 / SEMI 半成品仓 / FINISHED 成品仓
 * status: 1 启用 / 0 停用
 * warehouse_location 一期建表不启用（遗留项 4：一期是否启用库位 → 暂不启用，字段与表已预留）
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique()->comment('仓库编码');
            $table->string('name', 64)->comment('仓库名称');
            $table->enum('type', ['RAW', 'SEMI', 'FINISHED'])->default('RAW')->comment('仓库类型');
            $table->tinyInteger('status')->default(1)->comment('1启用 0停用');
            $table->string('remark', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
        });

        Schema::create('warehouse_location', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouse')->cascadeOnDelete();
            $table->string('code', 32)->comment('库位编码');
            $table->string('name', 64)->nullable();
            $table->tinyInteger('status')->default(1)->comment('1启用 0停用');
            $table->timestamps();

            $table->unique(['warehouse_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_location');
        Schema::dropIfExists('warehouse');
    }
};
