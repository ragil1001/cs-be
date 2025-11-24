<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mst.employees', function (Blueprint $table) {
            $table->id();
            $table->string('nik', 50)->unique();
            $table->string('name');
            $table->string('phone', 20);
            $table->enum('gender', ['laki-laki', 'perempuan']);
            $table->string('birth_place', 100);
            $table->date('birth_date');
            $table->date('join_date');
            $table->date('exit_date')->nullable();
            $table->string('username', 50)->unique();
            $table->string('password');
            $table->enum('status', ['aktif', 'tidak aktif'])->default('aktif');
            $table->softDeletes();
            $table->timestamps();

            $table->index('nik');
            $table->index('name');
            $table->index('status');
            $table->index(['status', 'deleted_at']);
            $table->index('join_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mst.employees');
    }
};