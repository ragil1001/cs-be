<?php

namespace App\Http\Controllers;

use App\Models\EmployeeSchedule;
use App\Models\Project;
use App\Models\Employee;
use App\Models\ImportLog;
use App\Jobs\ProcessScheduleImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Color;

class EmployeeScheduleController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->project_id) {
            return response()->json([
                'success' => false,
                'message' => 'Project harus dipilih'
            ], 422);
        }

        $project = Project::with('shifts')->findOrFail($request->project_id);
        $period = $request->period ?? $this->getCurrentPeriod($project->start_date);

        [$startDate, $endDate] = $this->getPeriodDates($period, $project->start_date);

        $schedules = EmployeeSchedule::with('employee:id,nik,name,phone')
            ->byProject($request->project_id)
            ->byPeriod($period)
            ->byDateRange($startDate, $endDate)
            ->orderBy('schedule_date')
            ->get()
            ->groupBy('employee_id');

        $employees = Employee::whereHas('employeeProjects', function ($q) use ($request) {
            $q->where('project_id', $request->project_id)
                ->where('status', 'aktif');
        })->orderBy('name')->get();

        $dates = [];
        $currentDate = Carbon::parse($startDate);
        while ($currentDate <= Carbon::parse($endDate)) {
            $dates[] = [
                'date' => $currentDate->format('Y-m-d'),
                'day' => $currentDate->locale('id')->isoFormat('dd'),
                'day_number' => $currentDate->day
            ];
            $currentDate->addDay();
        }

        $scheduleData = [];
        foreach ($employees as $employee) {
            $employeeSchedules = $schedules->get($employee->id, collect())->keyBy(function ($item) {
                return $item->schedule_date->format('Y-m-d');
            });

            $shifts = [];
            foreach ($dates as $dateInfo) {
                $schedule = $employeeSchedules->get($dateInfo['date']);
                $shifts[$dateInfo['date']] = $schedule ? $schedule->shift_value : null;
            }

            $scheduleData[] = [
                'employee_id' => $employee->id,
                'nik' => $employee->nik,
                'name' => $employee->name,
                'phone' => $employee->phone,
                'shifts' => $shifts
            ];
        }

        return response()->json([
            'success' => true,
            'data' => [
                'project' => [
                    'id' => $project->id,
                    'name' => $project->name,
                    'shifts' => $project->shifts
                ],
                'period' => $period,
                'dates' => $dates,
                'schedules' => $scheduleData
            ]
        ]);
    }

    public function downloadTemplate(Request $request)
    {
        $request->validate([
            'project_id' => 'required|exists:projects,id',
            'period' => 'required|string'
        ]);

        $project = Project::with('shifts')->findOrFail($request->project_id);
        [$startDate, $endDate] = $this->getPeriodDates($request->period, $project->start_date);

        $employees = Employee::whereHas('employeeProjects', function ($q) use ($request) {
            $q->where('project_id', $request->project_id)
                ->where('status', 'aktif');
        })->orderBy('name')->get();

        if ($employees->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada karyawan yang terdaftar di project ini'
            ], 422);
        }

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setCellValue('A1', 'JADWAL KARYAWAN');
        $sheet->setCellValue('A2', 'Project: ' . $project->name);
        $sheet->setCellValue('A3', 'Periode: ' . $request->period);
        $sheet->setCellValue('A4', 'Tanggal: ' . Carbon::parse($startDate)->format('d/m/Y') . ' - ' . Carbon::parse($endDate)->format('d/m/Y'));

        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A2:A4')->getFont()->setSize(10);

        $currentDate = Carbon::parse($startDate);
        $dates = [];
        while ($currentDate <= Carbon::parse($endDate)) {
            $dates[] = [
                'date' => $currentDate->format('d/m/Y'),
                'day' => $currentDate->locale('id')->isoFormat('ddd')
            ];
            $currentDate->addDay();
        }

        $headerRow = 6;
        $sheet->setCellValue('A' . $headerRow, 'NIK');
        $sheet->setCellValue('B' . $headerRow, 'NAMA');
        $sheet->setCellValue('C' . $headerRow, 'NO TELP');

        $col = 'D';
        foreach ($dates as $dateInfo) {
            $sheet->setCellValue($col . $headerRow, $dateInfo['date']);
            $sheet->setCellValue($col . ($headerRow + 1), $dateInfo['day']);
            $col = $this->incrementColumn($col);
        }

        $lastCol = $this->decrementColumn($col);

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '4472C4']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]]
        ];

        $sheet->getStyle('A' . $headerRow . ':' . $lastCol . ($headerRow + 1))
            ->applyFromArray($headerStyle);

        $sheet->getRowDimension($headerRow)->setRowHeight(25);
        $sheet->getRowDimension($headerRow + 1)->setRowHeight(20);

        $sheet->getColumnDimension('A')->setWidth(15);
        $sheet->getColumnDimension('B')->setWidth(30);
        $sheet->getColumnDimension('C')->setWidth(15);

        $currentCol = 'D';
        while ($currentCol <= $lastCol) {
            $sheet->getColumnDimension($currentCol)->setWidth(8);
            $currentCol = $this->incrementColumn($currentCol);
        }

        $dataRow = $headerRow + 2;
        foreach ($employees as $employee) {
            $sheet->setCellValue('A' . $dataRow, $employee->nik);
            $sheet->setCellValue('B' . $dataRow, $employee->name);
            $sheet->setCellValue('C' . $dataRow, $employee->phone);

            $sheet->getStyle('A' . $dataRow . ':' . $lastCol . $dataRow)
                ->applyFromArray([
                    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]],
                    'alignment' => ['vertical' => Alignment::VERTICAL_CENTER]
                ]);

            $sheet->getStyle('D' . $dataRow . ':' . $lastCol . $dataRow)
                ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $dataRow++;
        }

        $infoRow = $dataRow + 2;
        $sheet->setCellValue('A' . $infoRow, 'Keterangan:');
        $sheet->setCellValue('A' . ($infoRow + 1), 'Isi dengan kode shift sesuai yang ada di project (contoh: ' . implode(', ', $project->shifts->pluck('shift_code')->toArray()) . ')');
        $sheet->setCellValue('A' . ($infoRow + 2), 'Isi dengan "L" untuk libur');
        $sheet->setCellValue('A' . ($infoRow + 3), 'Kosongkan jika belum ada jadwal');
        $sheet->setCellValue('A' . ($infoRow + 4), 'PENTING: Jadwal yang sudah lewat tidak dapat diubah saat import ulang');

        $sheet->getStyle('A' . $infoRow)->getFont()->setBold(true);
        $sheet->getStyle('A' . ($infoRow + 4))->getFont()->setBold(true)->setColor(new Color('FF0000'));

        $filename = 'jadwal_' . str_replace(' ', '_', strtolower($project->name)) . '_' . str_replace(['/', ' '], '_', $request->period) . '.xlsx';
        $tempPath = storage_path('app/temp/' . $filename);

        if (!file_exists(storage_path('app/temp'))) {
            mkdir(storage_path('app/temp'), 0755, true);
        }

        $writer = new Xlsx($spreadsheet);
        $writer->save($tempPath);

        return response()->download($tempPath, $filename)->deleteFileAfterSend(true);
    }

    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls|max:51200',
            'project_id' => 'required|exists:projects,id',
            'period' => 'required|string'
        ]);

        $project = Project::findOrFail($request->project_id);

        $file = $request->file('file');
        $filename = time() . '_' . $file->getClientOriginalName();
        $filePath = $file->storeAs('imports/schedules', $filename, 'local');

        $importLog = ImportLog::create([
            'type' => 'jadwal',
            'filename' => $filename,
            'status' => 'menunggu',
            'imported_by' => Auth::id()
        ]);

        ProcessScheduleImport::dispatch($filePath, $importLog->id, $request->project_id, $request->period, $project->start_date->format('Y-m-d'));

        return response()->json([
            'success' => true,
            'message' => 'Proses import jadwal dimulai',
            'data' => [
                'import_id' => $importLog->id
            ]
        ], 202);
    }

    public function getPeriods(Request $request)
    {
        $request->validate([
            'project_id' => 'required|exists:projects,id'
        ]);

        $project = Project::findOrFail($request->project_id);
        $startDate = Carbon::parse($project->start_date);
        $currentDate = Carbon::now();

        $periods = [];
        $periodStart = $startDate->copy();

        for ($i = 0; $i < 24; $i++) {
            $periodEnd = $periodStart->copy()->addMonth()->subDay();

            if ($periodStart > $currentDate->copy()->addMonths(12)) {
                break;
            }

            $periodLabel = $periodStart->locale('id')->isoFormat('MMMM YYYY') . ' - ' . $periodEnd->locale('id')->isoFormat('MMMM YYYY');

            $periods[] = [
                'value' => $periodLabel,
                'label' => $periodLabel,
                'start_date' => $periodStart->format('Y-m-d'),
                'end_date' => $periodEnd->format('Y-m-d')
            ];

            $periodStart = $periodEnd->copy()->addDay();
        }

        return response()->json([
            'success' => true,
            'data' => $periods
        ]);
    }

    public function deleteSchedule(Request $request)
    {
        $request->validate([
            'project_id' => 'required|exists:projects,id',
            'period' => 'required|string'
        ]);

        $project = Project::findOrFail($request->project_id);
        [$startDate, $endDate] = $this->getPeriodDates($request->period, $project->start_date);

        EmployeeSchedule::byProject($request->project_id)
            ->byPeriod($request->period)
            ->byDateRange($startDate, $endDate)
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Jadwal berhasil dihapus'
        ]);
    }

    protected function getCurrentPeriod($startDate)
    {
        $projectStart = Carbon::parse($startDate);
        $now = Carbon::now();

        $monthsDiff = $projectStart->diffInMonths($now);
        $periodStart = $projectStart->copy()->addMonths($monthsDiff);
        $periodEnd = $periodStart->copy()->addMonth()->subDay();

        return $periodStart->locale('id')->isoFormat('MMMM YYYY') . ' - ' . $periodEnd->locale('id')->isoFormat('MMMM YYYY');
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

    protected function decrementColumn($column)
    {
        $column = strtoupper($column);

        if ($column === 'A') {
            return 'A';
        }

        $length = strlen($column);

        for ($i = $length - 1; $i >= 0; $i--) {
            if ($column[$i] !== 'A') {
                $column[$i] = chr(ord($column[$i]) - 1);
                return $column;
            }
            $column[$i] = 'Z';
        }

        return substr($column, 1);
    }
}
