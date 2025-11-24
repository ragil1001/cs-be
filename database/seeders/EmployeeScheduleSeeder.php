<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use App\Models\Project;
use App\Models\Employee;
use App\Models\EmployeeSchedule;

class EmployeeScheduleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Ambil semua project yang aktif
        $projects = Project::with('shifts')
            ->where('status', 'aktif')
            ->get();

        if ($projects->isEmpty()) {
            $this->command->info('Tidak ada project aktif.');
            return;
        }

        foreach ($projects as $project) {
            $this->command->info("Processing project: {$project->name}");

            // Ambil karyawan yang aktif di project ini
            $employees = Employee::whereHas('employeeProjects', function ($q) use ($project) {
                $q->where('project_id', $project->id)
                    ->where('status', 'aktif');
            })->get();

            if ($employees->isEmpty()) {
                $this->command->warn("  - Tidak ada karyawan aktif di project {$project->name}");
                continue;
            }

            // Ambil shift codes yang tersedia dan reindex array
            $shifts = array_values($project->shifts->pluck('shift_code')->toArray());

            if (empty($shifts)) {
                $this->command->warn("  - Tidak ada shift di project {$project->name}");
                continue;
            }

            $this->command->info("  - Shifts tersedia: " . implode(', ', $shifts));

            // Tentukan periode saat ini
            $currentPeriod = $this->getCurrentPeriod($project->start_date);
            [$startDate, $endDate] = $this->getPeriodDates($currentPeriod, $project->start_date);

            // Mulai dari hari ini, bukan dari awal periode
            $today = Carbon::today();
            $actualStartDate = $startDate->lt($today) ? $today : $startDate;

            $this->command->info("  - Periode: {$currentPeriod}");
            $this->command->info("  - Tanggal: {$actualStartDate->format('d/m/Y')} - {$endDate->format('d/m/Y')}");
            $this->command->info("  - Jumlah karyawan: " . $employees->count());

            // Hapus jadwal yang sudah ada untuk periode ini (hanya untuk tanggal >= hari ini)
            EmployeeSchedule::where('project_id', $project->id)
                ->where('period', $currentPeriod)
                ->where('schedule_date', '>=', $actualStartDate)
                ->where('schedule_date', '<=', $endDate)
                ->delete();

            $scheduleData = [];
            $currentDate = $actualStartDate->copy();
            $employeeIndex = 0;
            $totalDays = $actualStartDate->diffInDays($endDate) + 1;

            // Generate jadwal untuk setiap hari dalam periode
            while ($currentDate <= $endDate) {
                foreach ($employees as $index => $employee) {
                    // Random shift atau libur
                    // 20% chance untuk libur, 80% untuk shift
                    $randomValue = rand(1, 100);

                    if ($randomValue <= 20) {
                        // 20% libur
                        $shiftValue = 'L';
                    } else {
                        // 80% dapat shift random
                        $randomShiftIndex = array_rand($shifts);
                        $shiftValue = $shifts[$randomShiftIndex];
                    }

                    // Override: setiap hari Minggu libur untuk semua
                    if ($currentDate->dayOfWeek === Carbon::SUNDAY) {
                        $shiftValue = 'L';
                    }

                    $scheduleData[] = [
                        'employee_id' => $employee->id,
                        'project_id' => $project->id,
                        'schedule_date' => $currentDate->format('Y-m-d'),
                        'shift_value' => $shiftValue,
                        'period' => $currentPeriod,
                        'created_at' => now(),
                        'updated_at' => now()
                    ];

                    // Insert dalam batch untuk performa
                    if (count($scheduleData) >= 500) {
                        DB::table('opr.employee_schedules')->insert($scheduleData);
                        $scheduleData = [];
                    }
                }

                $currentDate->addDay();
            }

            // Insert sisa data
            if (!empty($scheduleData)) {
                DB::table('opr.employee_schedules')->insert($scheduleData);
            }

            $totalSchedules = $employees->count() * $totalDays;
            $this->command->info("  - ✓ Berhasil generate {$totalSchedules} jadwal");
            $this->command->line('');
        }

        $this->command->info('Selesai! Semua jadwal berhasil di-generate.');
    }

    /**
     * Dapatkan periode saat ini berdasarkan project start date
     */
    protected function getCurrentPeriod($startDate)
    {
        $projectStart = Carbon::parse($startDate);
        $now = Carbon::now();

        $monthsDiff = $projectStart->diffInMonths($now);
        $periodStart = $projectStart->copy()->addMonths($monthsDiff);
        $periodEnd = $periodStart->copy()->addMonth()->subDay();

        return $periodStart->locale('id')->isoFormat('MMMM YYYY') . ' - ' . $periodEnd->locale('id')->isoFormat('MMMM YYYY');
    }

    /**
     * Parse periode string menjadi start date dan end date
     */
    protected function getPeriodDates($period, $projectStartDate)
    {
        $projectStart = Carbon::parse($projectStartDate);

        // Parse format: "Januari 2024 - Februari 2024"
        preg_match('/(\w+)\s+(\d{4})\s*-\s*(\w+)\s+(\d{4})/', $period, $matches);

        if (count($matches) < 5) {
            throw new \Exception('Format periode tidak valid');
        }

        $startMonth = $matches[1];
        $startYear = $matches[2];

        $monthMap = [
            'Januari' => 1,
            'Februari' => 2,
            'Maret' => 3,
            'April' => 4,
            'Mei' => 5,
            'Juni' => 6,
            'Juli' => 7,
            'Agustus' => 8,
            'September' => 9,
            'Oktober' => 10,
            'November' => 11,
            'Desember' => 12
        ];

        $startMonthNum = $monthMap[$startMonth] ?? 1;

        $periodStart = Carbon::create($startYear, $startMonthNum, $projectStart->day);
        $periodEnd = $periodStart->copy()->addMonth()->subDay();

        return [$periodStart, $periodEnd];
    }
}
