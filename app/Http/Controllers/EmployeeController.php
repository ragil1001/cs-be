<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\ImportLog;
use App\Jobs\ProcessEmployeeImport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class EmployeeController extends Controller
{
    public function index(Request $request)
    {
        $query = Employee::with(['activeProjects' => function ($q) {
            $q->select('projects.id', 'projects.name', 'projects.status')
                ->where('projects.status', 'aktif');
        }])
            ->search($request->search)
            ->filterStatus($request->status)
            ->filterProject($request->project);

        if ($request->sort_by) {
            $direction = $request->sort_direction === 'desc' ? 'desc' : 'asc';
            $query->orderBy($request->sort_by, $direction);
        } else {
            $query->latest();
        }

        $employees = $request->per_page
            ? $query->paginate($request->per_page)
            : $query->get();

        return response()->json([
            'success' => true,
            'data' => $employees
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nik' => 'required|string|max:50|unique:employees,nik',
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'gender' => 'required|in:laki-laki,perempuan',
            'birth_place' => 'required|string|max:100',
            'birth_date' => 'required|date',
            'join_date' => 'required|date',
            'project_id' => 'nullable|exists:projects,id'
        ]);

        DB::beginTransaction();
        try {
            $employee = Employee::create($validated);

            if (!empty($validated['project_id'])) {
                $employee->assignToProject($validated['project_id']);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Data karyawan berhasil ditambahkan',
                'data' => $employee->load('activeProjects')
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function show($id)
    {
        $employee = Employee::with(['activeProjects', 'projectHistory'])->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $employee
        ]);
    }

    public function update(Request $request, $id)
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'nik' => ['required', 'string', 'max:50', Rule::unique('employees')->ignore($employee->id)],
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:20',
            'gender' => 'required|in:laki-laki,perempuan',
            'birth_place' => 'required|string|max:100',
            'birth_date' => 'required|date',
            'join_date' => 'required|date',
            'exit_date' => 'nullable|date|after_or_equal:join_date',
            'project_id' => 'nullable|exists:projects,id'
        ]);

        DB::beginTransaction();
        try {
            if (!empty($validated['exit_date'])) {
                $validated['status'] = 'tidak aktif';

                $employee->employeeProjects()->active()->each(function ($assignment) {
                    $assignment->deactivate();
                });
            }

            $employee->update($validated);

            if (isset($validated['project_id'])) {
                $currentActiveProjects = $employee->employeeProjects()
                    ->active()
                    ->pluck('project_id')
                    ->toArray();

                if (!empty($validated['project_id'])) {
                    foreach ($currentActiveProjects as $projectId) {
                        if ($projectId != $validated['project_id']) {
                            $employee->removeFromProject($projectId);
                        }
                    }

                    $employee->assignToProject($validated['project_id']);
                } else {
                    foreach ($currentActiveProjects as $projectId) {
                        $employee->removeFromProject($projectId);
                    }
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Data karyawan berhasil diperbarui',
                'data' => $employee->fresh()->load('activeProjects')
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function destroy($id)
    {
        $employee = Employee::findOrFail($id);
        $employee->delete();

        return response()->json([
            'success' => true,
            'message' => 'Karyawan berhasil dinonaktifkan'
        ]);
    }

    public function reactivate($id)
    {
        $employee = Employee::withTrashed()->findOrFail($id);
        $employee->reactivate();

        return response()->json([
            'success' => true,
            'message' => 'Karyawan berhasil diaktifkan kembali',
            'data' => $employee->fresh()
        ]);
    }

    public function resetPassword($id)
    {
        $employee = Employee::findOrFail($id);
        $employee->resetPassword();

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil direset ke pengaturan awal'
        ]);
    }

    public function import(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:xlsx,xls|max:51200'
        ]);

        $file = $request->file('file');
        $filename = time() . '_' . $file->getClientOriginalName();
        $filePath = $file->storeAs('imports/employees', $filename, 'local');
        $importLog = ImportLog::create([
            'type' => 'karyawan',
            'filename' => $filename,
            'status' => 'menunggu',
            'imported_by' => Auth::id()
        ]);

        ProcessEmployeeImport::dispatch($filePath, $importLog->id);

        return response()->json([
            'success' => true,
            'message' => 'Proses import dimulai',
            'data' => [
                'import_id' => $importLog->id
            ]
        ], 202);
    }

    public function importStatus($importId)
    {
        $importLog = ImportLog::findOrFail($importId);

        return response()->json([
            'success' => true,
            'data' => $importLog
        ]);
    }

    public function importHistory(Request $request)
    {
        $query = ImportLog::where('type', 'karyawan')
            ->orderBy('created_at', 'desc');

        $imports = $request->per_page
            ? $query->paginate($request->per_page)
            : $query->limit(50)->get();

        return response()->json([
            'success' => true,
            'data' => $imports
        ]);
    }

    public function assignProject(Request $request, $id)
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id'
        ]);

        $employee->assignToProject($validated['project_id']);

        return response()->json([
            'success' => true,
            'message' => 'Karyawan berhasil ditugaskan ke project',
            'data' => $employee->fresh()->load('activeProjects')
        ]);
    }

    public function removeProject(Request $request, $id)
    {
        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id'
        ]);

        $employee->removeFromProject($validated['project_id']);

        return response()->json([
            'success' => true,
            'message' => 'Karyawan berhasil dihapus dari project',
            'data' => $employee->fresh()->load('activeProjects')
        ]);
    }

    public function projectHistory($id)
    {
        $employee = Employee::findOrFail($id);

        $history = $employee->employeeProjects()
            ->with('project')
            ->orderBy('assigned_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $history
        ]);
    }

    public function downloadTemplate()
    {
        $templatePath = storage_path('app/templates/template_import_karyawan.xlsx');

        if (!file_exists($templatePath)) {
            return response()->json([
                'success' => false,
                'message' => 'File template tidak ditemukan'
            ], 404);
        }

        return response()->download($templatePath, 'template_import_karyawan.xlsx');
    }
}
