<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trx.employee_projects', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id');
            $table->timestamp('assigned_at')->useCurrent();
            $table->enum('status', ['aktif', 'tidak aktif'])->default('aktif')->after('assigned_at');
            $table->timestamp('ended_at')->nullable()->after('status');
            $table->timestamps();

            $table->foreign('employee_id')->references('id')->on('mst.employees')->onDelete('cascade');
            $table->foreign('project_id')->references('id')->on('mst.projects')->onDelete('cascade');
            $table->unique(['employee_id', 'project_id']);
            $table->index('employee_id');
            $table->index('project_id');
            $table->index('assigned_at');
            $table->index('status');
            $table->index(['employee_id', 'status']);
            $table->index(['project_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trx.employee_projects');
    }
};