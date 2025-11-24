<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE opr.project_shifts RENAME COLUMN shift_number TO shift_code');
        DB::statement('ALTER TABLE opr.project_shifts ALTER COLUMN shift_code TYPE VARCHAR(20)');

        DB::statement('ALTER TABLE opr.employee_schedules RENAME COLUMN shift_number TO shift_value');
        DB::statement('ALTER TABLE opr.employee_schedules ALTER COLUMN shift_value TYPE VARCHAR(20)');
        DB::statement('ALTER TABLE opr.employee_schedules ALTER COLUMN shift_value DROP NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE opr.project_shifts ALTER COLUMN shift_code TYPE INTEGER USING shift_code::integer');
        DB::statement('ALTER TABLE opr.project_shifts RENAME COLUMN shift_code TO shift_number');

        DB::statement('ALTER TABLE opr.employee_schedules ALTER COLUMN shift_value TYPE INTEGER USING shift_value::integer');
        DB::statement('ALTER TABLE opr.employee_schedules ALTER COLUMN shift_value SET NOT NULL');
        DB::statement('ALTER TABLE opr.employee_schedules RENAME COLUMN shift_value TO shift_number');
    }
};
