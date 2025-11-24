<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trx.task_photos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('cleaning_task_id');
            $table->enum('type', ['before', 'after']);
            $table->string('photo_path', 500);
            $table->timestamp('uploaded_at')->useCurrent();
            $table->timestamp('photo_taken_at');
            $table->string('device_model')->nullable();
            $table->string('camera_iso', 50)->nullable();
            $table->string('shutter_speed', 50)->nullable();
            $table->string('aperture', 50)->nullable();
            $table->decimal('gps_latitude', 10, 8)->nullable();
            $table->decimal('gps_longitude', 11, 8)->nullable();
            $table->timestamps();

            $table->foreign('cleaning_task_id')->references('id')->on('trx.cleaning_tasks')->onDelete('cascade');
            $table->index('cleaning_task_id');
            $table->index(['cleaning_task_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trx.task_photos');
    }
};