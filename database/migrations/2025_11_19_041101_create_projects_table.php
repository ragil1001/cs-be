<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('opr.project_shifts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('project_id');
            $table->integer('shift_number');
            $table->time('start_time');
            $table->time('end_time');
            $table->timestamps();

            $table->foreign('project_id')->references('id')->on('mst.projects')->onDelete('cascade');
            $table->index('project_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('opr.project_shifts');
    }
};