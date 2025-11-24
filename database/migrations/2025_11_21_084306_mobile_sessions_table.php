<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sys.mobile_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->string('device_id')->nullable();
            $table->string('device_name')->nullable();
            $table->text('fcm_token')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('last_logout_at')->nullable();
            $table->timestamps();

            $table->foreign('employee_id')->references('id')->on('mst.employees')->onDelete('cascade');
            $table->index('employee_id');
            $table->index('device_id');
            $table->index('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sys.mobile_sessions');
    }
};
