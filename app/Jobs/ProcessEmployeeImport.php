<?php

namespace App\Jobs;

use App\Models\Employee;
use App\Models\Project;
use App\Models\ImportLog;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Carbon\Carbon;

class ProcessEmployeeImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 600;
    public $tries = 3;

    protected $filePath;
    protected $importLogId;

    public function __construct($filePath, $importLogId)
    {
        $this->filePath = $filePath;
        $this->importLogId = $importLogId;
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
            $highestRow = $worksheet->getHighestRow();

            $totalRows = 0;
            $successRows = 0;
            $failedRows = 0;
            $errors = [];

            $projectsCache = Project::where('status', 'aktif')->pluck('id', 'name')->toArray();
            $existingNiks = Employee::withTrashed()->pluck('id', 'nik')->toArray();

            $batchSize = 100;
            $employeesData = [];
            $assignmentsData = [];

            for ($row = 1; $row <= $highestRow; $row++) {
                $totalRows++;

                try {
                    $nik = $this->getCellValue($worksheet, 23, $row);
                    if (empty($nik)) {
                        $failedRows++;
                        $errors[] = "Baris {$row}: NIK wajib diisi";
                        continue;
                    }

                    $name = $this->getCellValue($worksheet, 8, $row);
                    $phone = $this->getCellValue($worksheet, 37, $row);
                    $genderRaw = strtoupper(trim($this->getCellValue($worksheet, 14, $row)));
                    $birthPlace = $this->getCellValue($worksheet, 19, $row);
                    $birthDate = $this->parseDate($this->getCellValue($worksheet, 20, $row));
                    $joinDate = $this->parseDate($this->getCellValue($worksheet, 3, $row));
                    $exitDateRaw = $this->getCellValue($worksheet, 12, $row);
                    $statusRaw = strtolower(trim($this->getCellValue($worksheet, 11, $row)));
                    $projectName = trim($this->getCellValue($worksheet, 18, $row));

                    if (empty($name) || empty($birthDate) || empty($joinDate)) {
                        $failedRows++;
                        $errors[] = "Baris {$row}: Data wajib tidak lengkap (nama, tanggal lahir, tanggal bergabung)";
                        continue;
                    }

                    $gender = $genderRaw === 'L' ? 'laki-laki' : ($genderRaw === 'P' ? 'perempuan' : 'laki-laki');

                    $status = 'aktif';
                    $exitDate = null;
                    if ($statusRaw === 'resign') {
                        $status = 'tidak aktif';
                        $exitDate = $this->parseDate($exitDateRaw);
                    }

                    $password = Hash::make($birthDate->format('dmY'));

                    $employeeData = [
                        'nik' => $nik,
                        'name' => $name,
                        'phone' => $phone ?? '',
                        'gender' => $gender,
                        'birth_place' => $birthPlace ?? '',
                        'birth_date' => $birthDate,
                        'join_date' => $joinDate,
                        'exit_date' => $exitDate,
                        'username' => $nik,
                        'password' => $password,
                        'status' => $status,
                        'created_at' => now(),
                        'updated_at' => now()
                    ];

                    if (isset($existingNiks[$nik])) {
                        DB::table('mst.employees')
                            ->where('id', $existingNiks[$nik])
                            ->update(array_merge($employeeData, ['updated_at' => now()]));
                        $employeeId = $existingNiks[$nik];
                    } else {
                        $employeesData[] = $employeeData;
                        $employeeId = null;
                    }

                    if (!empty($projectName) && isset($projectsCache[$projectName])) {
                        $assignmentsData[] = [
                            'employee_nik' => $nik,
                            'project_id' => $projectsCache[$projectName],
                            'is_active' => $status === 'aktif'
                        ];
                    } elseif (!empty($projectName) && !isset($projectsCache[$projectName])) {
                        $errors[] = "Baris {$row}: Project '{$projectName}' tidak ditemukan atau tidak aktif";
                    }

                    $successRows++;

                    if (count($employeesData) >= $batchSize) {
                        $this->insertBatch($employeesData, $assignmentsData, $existingNiks);
                        $employeesData = [];
                        $assignmentsData = [];
                    }
                } catch (\Exception $e) {
                    $failedRows++;
                    $errors[] = "Baris {$row}: " . $e->getMessage();
                }
            }

            if (!empty($employeesData)) {
                $this->insertBatch($employeesData, $assignmentsData, $existingNiks);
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

    protected function insertBatch($employeesData, $assignmentsData, &$existingNiks)
    {
        if (empty($employeesData)) return;

        DB::beginTransaction();
        try {
            DB::table('mst.employees')->insert($employeesData);

            $newEmployees = Employee::whereIn('nik', array_column($employeesData, 'nik'))
                ->pluck('id', 'nik')
                ->toArray();

            $existingNiks = array_merge($existingNiks, $newEmployees);

            foreach ($assignmentsData as $assignment) {
                if (isset($existingNiks[$assignment['employee_nik']])) {
                    $employeeId = $existingNiks[$assignment['employee_nik']];

                    $existingAssignment = DB::table('trx.employee_projects')
                        ->where('employee_id', $employeeId)
                        ->where('project_id', $assignment['project_id'])
                        ->where('status', 'aktif')
                        ->first();

                    if (!$existingAssignment) {
                        DB::table('trx.employee_projects')->insert([
                            'employee_id' => $employeeId,
                            'project_id' => $assignment['project_id'],
                            'assigned_at' => now(),
                            'status' => $assignment['is_active'] ? 'aktif' : 'tidak aktif',
                            'ended_at' => !$assignment['is_active'] ? now() : null,
                            'created_at' => now(),
                            'updated_at' => now()
                        ]);
                    }
                }
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    protected function getCellValue($worksheet, $column, $row)
    {
        $value = $worksheet->getCellByColumnAndRow($column, $row)->getValue();
        return is_string($value) ? trim($value) : $value;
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
            return new \DateTime($value);
        } catch (\Exception $e) {
            return null;
        }
    }
}
