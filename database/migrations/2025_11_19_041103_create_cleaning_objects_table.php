<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opr.cleaning_objects', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('location_id');
            $table->string('name');
            $table->text('work_description');
            $table->json('shift_type');
            $table->enum('frequency_type', ['daily', 'weekly', 'monthly', 'flexible']);
            $table->json('frequency_days')->nullable();
            $table->timestamps();

            $table->foreign('location_id')->references('id')->on('opr.locations')->onDelete('cascade');
            $table->index('location_id');
            $table->index(['location_id', 'frequency_type']);
            $table->index(['location_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opr.cleaning_objects');
    }
};
