<?php

namespace App\Http\Controllers;

use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProjectController extends Controller
{
    public function index(Request $request)
    {
        $query = Project::with('shifts')
            ->search($request->search)
            ->filterStatus($request->status);

        if ($request->sort_by) {
            $direction = $request->sort_direction === 'desc' ? 'desc' : 'asc';
            $query->orderBy($request->sort_by, $direction);
        } else {
            $query->latest();
        }

        $projects = $request->per_page
            ? $query->paginate($request->per_page)
            : $query->get();

        return response()->json([
            'success' => true,
            'data' => $projects
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'start_date' => 'required|date',
            'shifts' => 'required|array|min:1',
            'shifts.*.shift_code' => 'required|string|max:20',
            'shifts.*.start_time' => 'required|date_format:H:i',
            'shifts.*.end_time' => 'required|date_format:H:i',
        ]);

        DB::beginTransaction();
        try {
            $project = Project::create([
                'name' => $validated['name'],
                'start_date' => $validated['start_date'],
                'status' => 'aktif'
            ]);

            foreach ($validated['shifts'] as $shift) {
                $project->shifts()->create([
                    'shift_code' => $shift['shift_code'],
                    'start_time' => $shift['start_time'],
                    'end_time' => $shift['end_time']
                ]);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Project berhasil ditambahkan',
                'data' => $project->load('shifts')
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function show($id)
    {
        $project = Project::with('shifts')->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $project
        ]);
    }

    public function update(Request $request, $id)
    {
        $project = Project::findOrFail($id);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'shifts' => 'required|array|min:1',
            'shifts.*.id' => 'nullable|integer',
            'shifts.*.shift_code' => 'required|string|max:20',
            'shifts.*.start_time' => 'required|date_format:H:i',
            'shifts.*.end_time' => 'required|date_format:H:i',
        ]);

        DB::beginTransaction();
        try {
            $project->update([
                'name' => $validated['name'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'] ?? null,
            ]);

            $existingShiftIds = [];
            foreach ($validated['shifts'] as $shift) {
                if (!empty($shift['id'])) {
                    $projectShift = $project->shifts()->find($shift['id']);
                    if ($projectShift) {
                        $projectShift->update([
                            'shift_code' => $shift['shift_code'],
                            'start_time' => $shift['start_time'],
                            'end_time' => $shift['end_time']
                        ]);
                        $existingShiftIds[] = $shift['id'];
                    }
                } else {
                    $newShift = $project->shifts()->create([
                        'shift_code' => $shift['shift_code'],
                        'start_time' => $shift['start_time'],
                        'end_time' => $shift['end_time']
                    ]);
                    $existingShiftIds[] = $newShift->id;
                }
            }

            $project->shifts()->whereNotIn('id', $existingShiftIds)->delete();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Project berhasil diperbarui',
                'data' => $project->fresh()->load('shifts')
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function destroy($id)
    {
        $project = Project::findOrFail($id);

        $project->deactivate();

        return response()->json([
            'success' => true,
            'message' => 'Project berhasil dinonaktifkan'
        ]);
    }

    public function activeProjects()
    {
        $projects = Project::active()->select('id', 'name')->get();

        return response()->json([
            'success' => true,
            'data' => $projects
        ]);
    }

    public function getByName($name)
    {
        $project = Project::where('name', $name)
            ->active()
            ->first();

        if (!$project) {
            return response()->json([
                'success' => false,
                'message' => 'Project tidak ditemukan atau tidak aktif'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $project
        ]);
    }
}
