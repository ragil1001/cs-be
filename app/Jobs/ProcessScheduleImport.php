<?php

namespace App\Jobs;

use App\Models\EmployeeSchedule;
use App\Models\Employee;
use App\Models\Project;
use App\Models\ImportLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Carbon\Carbon;

class ProcessScheduleImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 600;
    public $tries = 3;

    protected $filePath;
    protected $importLogId;
    protected $projectId;
    protected $period;
    protected $projectStartDate;

    public function __construct($filePath, $importLogId, $projectId, $period, $projectStartDate)
    {
        $this->filePath = $filePath;
        $this->importLogId = $importLogId;
        $this->projectId = $projectId;
        $this->period = $period;
        $this->projectStartDate = $projectStartDate;
    }

    public function handle()
    {
        $importLog = ImportLog::find($this->importLogId);
        if (!$importLog) return;

        $importLog->update([
            'status' => 'sedang diproses',
            'started_at' => now()
        ]);

        try {
            $fullPath = Storage::path($this->filePath);
            $spreadsheet = IOFactory::load($fullPath);
            $worksheet = $spreadsheet->getActiveSheet();

            $project = Project::with('shifts')->findOrFail($this->projectId);
            $validShifts = $project->shifts->pluck('shift_code')->toArray();

            $headerRow = 6;
            $dates = [];
            $col = 'D';

            while (true) {
                $cellValue = $worksheet->getCell($col . $headerRow)->getValue();
                if (empty($cellValue)) break;

                $date = $this->parseDate($cellValue);
                if ($date) {
                    $dates[$col] = $date->format('Y-m-d');
                }
                $col = $this->incrementColumn($col);
            }

            $employeesCache = Employee::whereHas('employeeProjects', function ($q) {
                $q->where('project_id', $this->projectId)
                    ->where('status', 'aktif');
            })->pluck('id', 'nik')->toArray();

            [$startDate, $endDate] = $this->getPeriodDates($this->period, $this->projectStartDate);

            $today = Carbon::today();

            $existingSchedules = EmployeeSchedule::where('project_id', $this->projectId)
                ->where('period', $this->period)
                ->whereBetween('schedule_date', [$startDate, $endDate])
                ->get()
                ->groupBy(function ($item) {
                    return $item->employee_id . '_' . $item->schedule_date->format('Y-m-d');
                });

            $totalRows = 0;
            $successRows = 0;
            $failedRows = 0;
            $errors = [];
            $lockedCount = 0;

            $dataRow = 8;
            $batchSize = 500;
            $scheduleData = [];
            $scheduleUpdates = [];

            while (true) {
                $nik = trim($worksheet->getCell('A' . $dataRow)->getValue());
                if (empty($nik)) break;

                $totalRows++;

                try {
                    if (!isset($employeesCache[$nik])) {
                        $failedRows++;
                        $errors[] = "Baris {$dataRow}: Karyawan dengan NIK {$nik} tidak terdaftar di project ini";
                        $dataRow++;
                        continue;
                    }

                    $employeeId = $employeesCache[$nik];

                    foreach ($dates as $colLetter => $dateStr) {
                        $scheduleDate = Carbon::parse($dateStr);
                        $isPastDate = $scheduleDate->lt($today);

                        $existingKey = $employeeId . '_' . $dateStr;
                        $hasExisting = $existingSchedules->has($existingKey);

                        if ($isPastDate && $hasExisting) {
                            $lockedCount++;
                            continue;
                        }

                        $shiftValue = trim($worksheet->getCell($colLetter . $dataRow)->getValue());

                        if (empty($shiftValue)) {
                            if ($hasExisting && !$isPastDate) {
                                $scheduleUpdates[] = [
                                    'key' => $existingKey,
                                    'shift_value' => null
                                ];
                            }
                            continue;
                        }

                        $shiftValue = strtoupper($shiftValue);

                        if ($shiftValue === 'L') {
                            $scheduleData[] = [
                                'employee_id' => $employeeId,
                                'project_id' => $this->projectId,
                                'schedule_date' => $dateStr,
                                'shift_value' => 'L',
                                'period' => $this->period,
                                'created_at' => now(),
                                'updated_at' => now()
                            ];
                        } else {
                            if (!in_array($shiftValue, $validShifts)) {
                                $errors[] = "Baris {$dataRow}, Kolom {$colLetter}: Shift '{$shiftValue}' tidak valid";
                                continue;
                            }

                            $scheduleData[] = [
                                'employee_id' => $employeeId,
                                'project_id' => $this->projectId,
                                'schedule_date' => $dateStr,
                                'shift_value' => $shiftValue,
                                'period' => $this->period,
                                'created_at' => now(),
                                'updated_at' => now()
                            ];
                        }
                    }

                    $successRows++;

                    if (count($scheduleData) >= $batchSize) {
                        $this->insertBatch($scheduleData, $today);
                        $scheduleData = [];
                    }
                } catch (\Exception $e) {
                    $failedRows++;
                    $errors[] = "Baris {$dataRow}: " . $e->getMessage();
                }

                $dataRow++;
            }

            if (!empty($scheduleData)) {
                $this->insertBatch($scheduleData, $today);
            }

            if (!empty($scheduleUpdates)) {
                $this->updateNullSchedules($scheduleUpdates, $existingSchedules);
            }

            if ($lockedCount > 0) {
                $errors[] = "INFO: {$lockedCount} jadwal yang sudah lewat tidak diubah";
            }

            $importLog->update([
                'status' => 'selesai',
                'total_rows' => $totalRows,
                'success_rows' => $successRows,
                'failed_rows' => $failedRows,
                'errors' => !empty($errors) ? $errors : null,
                'completed_at' => now()
            ]);
        } catch (\Exception $e) {
            $importLog->update([
                'status' => 'gagal',
                'errors' => ['Error: ' . $e->getMessage()],
                'completed_at' => now()
            ]);
        } finally {
            if (Storage::exists($this->filePath)) {
                Storage::delete($this->filePath);
            }
        }
    }

    protected function insertBatch($scheduleData, $today)
    {
        if (empty($scheduleData)) return;

        DB::beginTransaction();
        try {
            foreach (array_chunk($scheduleData, 100) as $chunk) {
                foreach ($chunk as $schedule) {
                    DB::table('opr.employee_schedules')
                        ->where('employee_id', $schedule['employee_id'])
                        ->where('project_id', $schedule['project_id'])
                        ->where('schedule_date', $schedule['schedule_date'])
                        ->where('schedule_date', '>=', $today)
                        ->delete();
                }

                DB::table('opr.employee_schedules')->insert($chunk);
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    protected function updateNullSchedules($scheduleUpdates, $existingSchedules)
    {
        DB::beginTransaction();
        try {
            foreach ($scheduleUpdates as $update) {
                $existing = $existingSchedules->get($update['key']);
                if ($existing && $existing->isNotEmpty()) {
                    $existing->first()->update(['shift_value' => null]);
                }
            }
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    protected function parseDate($value)
    {
        if (empty($value)) return null;

        if (is_numeric($value)) {
            return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($value);
        }

        try {
            if (strpos($value, '/') !== false) {
                return Carbon::createFromFormat('d/m/Y', $value);
            }
            return Carbon::parse($value);
        } catch (\Exception $e) {
            return null;
        }
    }

    protected function getPeriodDates($period, $projectStartDate)
    {
        $projectStart = Carbon::parse($projectStartDate);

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

        return [
            $periodStart->format('Y-m-d'),
            $periodEnd->format('Y-m-d')
        ];
    }

    protected function incrementColumn($column)
    {
        $length = strlen($column);
        $column = strtoupper($column);

        for ($i = $length - 1; $i >= 0; $i--) {
            if ($column[$i] !== 'Z') {
                $column[$i] = chr(ord($column[$i]) + 1);
                return $column;
            }
            $column[$i] = 'A';
        }

        return 'A' . $column;
    }
}
