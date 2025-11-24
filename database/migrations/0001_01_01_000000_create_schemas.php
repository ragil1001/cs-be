<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS mst');
        DB::statement('CREATE SCHEMA IF NOT EXISTS opr');
        DB::statement('CREATE SCHEMA IF NOT EXISTS trx');
        DB::statement('CREATE SCHEMA IF NOT EXISTS sys');
    }

    public function down(): void
    {
        DB::statement('DROP SCHEMA IF EXISTS sys CASCADE');
        DB::statement('DROP SCHEMA IF EXISTS trx CASCADE');
        DB::statement('DROP SCHEMA IF EXISTS opr CASCADE');
        DB::statement('DROP SCHEMA IF EXISTS mst CASCADE');
    }
};