<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 供应商（文档 4.4 单据中引用 supplier_id，但未给出表结构，这里补齐）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique()->comment('供应商编码');
            $table->string('name', 128)->comment('供应商名称');
            $table->string('contact', 64)->nullable()->comment('联系人');
            $table->string('phone', 32)->nullable();
            $table->string('address', 255)->nullable();
            $table->tinyInteger('status')->default(1)->comment('1启用 0停用');
            $table->string('remark', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier');
    }
};
