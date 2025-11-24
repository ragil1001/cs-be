<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Project;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LocationController extends Controller
{
    public function index(Request $request)
    {
        $query = Location::with(['project:id,name', 'cleaningObjects'])
            ->byProject($request->project_id)
            ->search($request->search);

        if ($request->sort_by) {
            $direction = $request->sort_direction === 'desc' ? 'desc' : 'asc';
            $query->orderBy($request->sort_by, $direction);
        } else {
            $query->latest();
        }

        $locations = $request->per_page
            ? $query->paginate($request->per_page)
            : $query->get();

        return response()->json([
            'success' => true,
            'data' => $locations
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'name' => 'required|string|max:255',
        ]);

        $project = Project::findOrFail($validated['project_id']);

        if ($project->status !== 'aktif') {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat menambahkan lokasi pada project yang tidak aktif'
            ], 422);
        }

        $location = Location::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Lokasi berhasil ditambahkan',
            'data' => $location->load('project:id,name')
        ], 201);
    }

    public function show($id)
    {
        $location = Location::with(['project:id,name', 'cleaningObjects'])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $location
        ]);
    }

    public function update(Request $request, $id)
    {
        $location = Location::findOrFail($id);

        $validated = $request->validate([
            'project_id' => 'required|exists:projects,id',
            'name' => 'required|string|max:255',
        ]);

        $project = Project::findOrFail($validated['project_id']);

        if ($project->status !== 'aktif') {
            return response()->json([
                'success' => false,
                'message' => 'Tidak dapat memindahkan lokasi ke project yang tidak aktif'
            ], 422);
        }

        $location->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Lokasi berhasil diperbarui',
            'data' => $location->fresh()->load('project:id,name')
        ]);
    }

    public function destroy($id)
    {
        $location = Location::findOrFail($id);

        DB::beginTransaction();
        try {
            $location->delete();
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Lokasi berhasil dihapus'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus lokasi: ' . $e->getMessage()
            ], 500);
        }
    }

    public function byProject($projectId)
    {
        $locations = Location::where('project_id', $projectId)
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $locations
        ]);
    }
}
