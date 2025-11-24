<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opr.cleaning_tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('cleaning_object_id');
            $table->unsignedBigInteger('project_id');
            $table->date('task_date');
            $table->string('shift_code', 20);
            $table->enum('status', ['pending', 'in_progress', 'completed'])->default('pending');
            $table->integer('completion_count')->default(0); // Berapa kali task ini dikerjakan
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            // Foreign keys
            $table->foreign('employee_id')->references('id')->on('mst.employees')->onDelete('cascade');
            $table->foreign('cleaning_object_id')->references('id')->on('opr.cleaning_objects')->onDelete('cascade');
            $table->foreign('project_id')->references('id')->on('mst.projects')->onDelete('cascade');

            // Indexes untuk performance
            $table->index(['employee_id', 'task_date', 'shift_code']);
            $table->index(['project_id', 'task_date']);
            $table->index(['cleaning_object_id', 'task_date']);
            $table->index('status');
            $table->index('task_date');

            // Unique constraint: 1 task per employee per object per date per shift
            $table->unique(['employee_id', 'cleaning_object_id', 'task_date', 'shift_code'], 'unique_employee_task');
        });

        // Table untuk work sessions (before/after)
        Schema::create('opr.task_work_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cleaning_task_id');
            $table->integer('session_number'); // 1, 2, 3, dst
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->enum('status', ['in_progress', 'completed'])->default('in_progress');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('cleaning_task_id')->references('id')->on('opr.cleaning_tasks')->onDelete('cascade');

            $table->index(['cleaning_task_id', 'session_number']);
            $table->index('status');
        });

        // Table untuk foto (before/after)
        Schema::create('opr.task_photos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('work_session_id');
            $table->enum('type', ['before', 'after']);
            $table->string('file_path');
            $table->string('file_name');
            $table->integer('file_size');
            $table->string('mime_type', 50);
            $table->timestamp('uploaded_at');
            $table->timestamps();

            $table->foreign('work_session_id')->references('id')->on('opr.task_work_sessions')->onDelete('cascade');

            $table->index(['work_session_id', 'type']);
            $table->index('uploaded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opr.task_photos');
        Schema::dropIfExists('opr.task_work_sessions');
        Schema::dropIfExists('opr.cleaning_tasks');
    }
};
