<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 项目主数据（《开发要求》4.3）。
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique()->comment('项目编码');
            $table->string('name', 128)->comment('项目名称');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete()->comment('项目负责人');
            $table->enum('status', ['PLANNING', 'RUNNING', 'CLOSING', 'CLOSED'])->default('PLANNING');
            $table->date('start_at')->nullable();
            $table->date('end_at')->nullable();
            $table->string('remark', 255)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project');
    }
};
