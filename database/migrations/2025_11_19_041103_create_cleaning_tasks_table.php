<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Table untuk cleaning tasks
        Schema::create('opr.cleaning_tasks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('cleaning_object_id');
            $table->unsignedBigInteger('project_id');
            $table->unsignedBigInteger('location_id'); // Denormalisasi untuk performa
            $table->date('task_date');
            $table->string('shift_code', 20);
            $table->enum('frequency_type', ['daily', 'weekly', 'monthly', 'flexible']);
            $table->enum('status', ['pending', 'in_progress', 'completed'])->default('pending');
            $table->integer('completion_count')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            // Foreign keys
            $table->foreign('employee_id')->references('id')->on('mst.employees')->onDelete('cascade');
            $table->foreign('cleaning_object_id')->references('id')->on('opr.cleaning_objects')->onDelete('cascade');
            $table->foreign('project_id')->references('id')->on('mst.projects')->onDelete('cascade');
            $table->foreign('location_id')->references('id')->on('opr.locations')->onDelete('cascade');

            // Indexes untuk performa optimal
            $table->index(['employee_id', 'task_date', 'shift_code'], 'idx_employee_date_shift');
            $table->index(['project_id', 'task_date', 'shift_code'], 'idx_project_date_shift');
            $table->index(['location_id', 'task_date'], 'idx_location_date');
            $table->index(['frequency_type', 'task_date'], 'idx_frequency_date');
            $table->index(['status', 'task_date'], 'idx_status_date');
            $table->index('task_date');

            // Unique constraint
            $table->unique(['employee_id', 'cleaning_object_id', 'task_date', 'shift_code'], 'unique_employee_task');
        });

        // Table untuk work sessions (before/after groups)
        Schema::create('opr.task_work_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cleaning_task_id');
            $table->integer('session_number');
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->enum('status', ['in_progress', 'completed'])->default('in_progress');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('cleaning_task_id')->references('id')->on('opr.cleaning_tasks')->onDelete('cascade');

            $table->index(['cleaning_task_id', 'session_number'], 'idx_task_session');
            $table->index(['cleaning_task_id', 'status'], 'idx_task_session_status');
            $table->index('started_at');
        });

        // Table untuk foto
        Schema::create('opr.task_photos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('work_session_id');
            $table->enum('type', ['before', 'after']);
            $table->string('file_path', 500);
            $table->string('file_name');
            $table->integer('file_size'); // dalam bytes
            $table->string('mime_type', 50);
            $table->integer('original_width')->nullable();
            $table->integer('original_height')->nullable();
            $table->integer('compressed_width')->nullable();
            $table->integer('compressed_height')->nullable();

            // EXIF data (sesuai dengan yang sudah ada)
            $table->timestamp('photo_taken_at')->nullable();
            $table->string('device_model')->nullable();
            $table->string('camera_iso', 50)->nullable();
            $table->string('shutter_speed', 50)->nullable();
            $table->string('aperture', 50)->nullable();
            $table->decimal('gps_latitude', 10, 8)->nullable();
            $table->decimal('gps_longitude', 11, 8)->nullable();

            $table->timestamp('uploaded_at');
            $table->timestamps();

            $table->foreign('work_session_id')->references('id')->on('opr.task_work_sessions')->onDelete('cascade');

            $table->index(['work_session_id', 'type'], 'idx_session_type');
            $table->index('uploaded_at');
            $table->index(['work_session_id', 'created_at'], 'idx_session_created');
        });

        // Create partial index untuk pending tasks (PostgreSQL specific)
        DB::statement('CREATE INDEX idx_pending_tasks ON opr.cleaning_tasks (employee_id, task_date) WHERE status = \'pending\'');

        // Create partial index untuk in_progress tasks
        DB::statement('CREATE INDEX idx_inprogress_tasks ON opr.cleaning_tasks (employee_id, task_date) WHERE status = \'in_progress\'');
    }

    public function down(): void
    {
        Schema::dropIfExists('opr.task_photos');
        Schema::dropIfExists('opr.task_work_sessions');
        Schema::dropIfExists('opr.cleaning_tasks');
    }
};
