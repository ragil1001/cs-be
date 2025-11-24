<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mst.employees', function (Blueprint $table) {
            $table->text('fcm_token')->nullable()->after('password');
            $table->index('fcm_token');
        });
    }

    public function down(): void
    {
        Schema::table('mst.employees', function (Blueprint $table) {
            $table->dropIndex(['fcm_token']);
            $table->dropColumn('fcm_token');
        });
    }
};
