<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opr.employee_schedules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('project_id');
            $table->date('schedule_date');
            $table->integer('shift_number');
            $table->text('period');
            $table->timestamps();

            $table->foreign('employee_id')->references('id')->on('mst.employees')->onDelete('cascade');
            $table->foreign('project_id')->references('id')->on('mst.projects')->onDelete('cascade');
            $table->unique(['employee_id', 'project_id', 'schedule_date'], 'unique_employee_project_date');
            $table->index('employee_id');
            $table->index('project_id');
            $table->index('schedule_date');
            $table->index('period');
            $table->index(['project_id', 'period']);
            $table->index(['project_id', 'schedule_date']);
            $table->index(['employee_id', 'schedule_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opr.employee_schedules');
    }
};
