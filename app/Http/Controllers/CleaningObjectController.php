<?php

namespace App\Http\Controllers;

use App\Models\CleaningObject;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CleaningObjectController extends Controller
{
    public function index(Request $request)
    {
        $query = CleaningObject::with(['location.project:id,name'])
            ->byLocation($request->location_id)
            ->byFrequency($request->frequency_type)
            ->search($request->search);

        if ($request->sort_by) {
            $direction = $request->sort_direction === 'desc' ? 'desc' : 'asc';
            $query->orderBy($request->sort_by, $direction);
        } else {
            $query->latest();
        }

        $objects = $request->per_page
            ? $query->paginate($request->per_page)
            : $query->get();

        return response()->json([
            'success' => true,
            'data' => $objects
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'location_id' => 'required|exists:locations,id',
            'name' => 'required|string|max:255',
            'work_description' => 'required|string',
            'shift_type' => 'required|array|min:1',
            'shift_type.*' => 'required|string|max:20',
            'frequency_type' => 'required|in:daily,weekly,monthly,flexible',
            'frequency_days' => 'nullable|array',
        ]);

        $location = Location::with('project.shifts')->findOrFail($validated['location_id']);
        $validShiftCodes = $location->project->shifts->pluck('shift_code')->toArray();

        foreach ($validated['shift_type'] as $shiftCode) {
            if (!in_array($shiftCode, $validShiftCodes)) {
                return response()->json([
                    'success' => false,
                    'message' => "Shift '{$shiftCode}' tidak tersedia di project ini"
                ], 422);
            }
        }

        if ($validated['frequency_type'] === 'daily' || $validated['frequency_type'] === 'flexible') {
            $validated['frequency_days'] = null;
        }

        if ($validated['frequency_type'] === 'weekly') {
            $this->validateWeeklyFrequency($validated);
        }

        if ($validated['frequency_type'] === 'monthly') {
            $this->validateMonthlyFrequency($validated);
        }

        $object = CleaningObject::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Objek cleaning berhasil ditambahkan',
            'data' => $object->load('location.project:id,name')
        ], 201);
    }

    public function show($id)
    {
        $object = CleaningObject::with(['location.project:id,name'])
            ->findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $object
        ]);
    }

    public function update(Request $request, $id)
    {
        $object = CleaningObject::findOrFail($id);

        $validated = $request->validate([
            'location_id' => 'required|exists:locations,id',
            'name' => 'required|string|max:255',
            'work_description' => 'required|string',
            'shift_type' => 'required|array|min:1',
            'shift_type.*' => 'required|string|max:20',
            'frequency_type' => 'required|in:daily,weekly,monthly,flexible',
            'frequency_days' => 'nullable|array',
        ]);

        $location = Location::with('project.shifts')->findOrFail($validated['location_id']);
        $validShiftCodes = $location->project->shifts->pluck('shift_code')->toArray();

        foreach ($validated['shift_type'] as $shiftCode) {
            if (!in_array($shiftCode, $validShiftCodes)) {
                return response()->json([
                    'success' => false,
                    'message' => "Shift '{$shiftCode}' tidak tersedia di project ini"
                ], 422);
            }
        }

        if ($validated['frequency_type'] === 'daily' || $validated['frequency_type'] === 'flexible') {
            $validated['frequency_days'] = null;
        }

        if ($validated['frequency_type'] === 'weekly') {
            $this->validateWeeklyFrequency($validated);
        }

        if ($validated['frequency_type'] === 'monthly') {
            $this->validateMonthlyFrequency($validated);
        }

        $object->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Objek cleaning berhasil diperbarui',
            'data' => $object->fresh()->load('location.project:id,name')
        ]);
    }

    public function destroy($id)
    {
        $object = CleaningObject::findOrFail($id);

        DB::beginTransaction();
        try {
            $object->delete();
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Objek cleaning berhasil dihapus'
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Gagal menghapus objek cleaning: ' . $e->getMessage()
            ], 500);
        }
    }

    public function byLocation($locationId)
    {
        $objects = CleaningObject::where('location_id', $locationId)
            ->select('id', 'name', 'frequency_type')
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $objects
        ]);
    }

    protected function validateWeeklyFrequency(&$validated)
    {
        if (empty($validated['frequency_days']) || !is_array($validated['frequency_days'])) {
            throw new \Illuminate\Validation\ValidationException(
                validator([], []),
                response()->json([
                    'success' => false,
                    'message' => 'Untuk tipe weekly, harus memilih minimal 1 hari'
                ], 422)
            );
        }

        $validDays = [1, 2, 3, 4, 5, 6, 7];
        foreach ($validated['frequency_days'] as $day) {
            if (!in_array($day, $validDays)) {
                throw new \Illuminate\Validation\ValidationException(
                    validator([], []),
                    response()->json([
                        'success' => false,
                        'message' => 'Hari tidak valid. Gunakan 1-7 (1=Senin, 7=Minggu)'
                    ], 422)
                );
            }
        }
    }

    protected function validateMonthlyFrequency(&$validated)
    {
        if (empty($validated['frequency_days']) || !is_array($validated['frequency_days'])) {
            throw new \Illuminate\Validation\ValidationException(
                validator([], []),
                response()->json([
                    'success' => false,
                    'message' => 'Untuk tipe monthly, harus mengisi jadwal minggu dan hari'
                ], 422)
            );
        }

        $validWeeks = [1, 2, 3, 4, 5];
        $validDays = [1, 2, 3, 4, 5, 6, 7];

        foreach ($validated['frequency_days'] as $schedule) {
            if (!isset($schedule['week']) || !isset($schedule['days'])) {
                throw new \Illuminate\Validation\ValidationException(
                    validator([], []),
                    response()->json([
                        'success' => false,
                        'message' => 'Format jadwal monthly tidak valid. Harus memiliki week dan days'
                    ], 422)
                );
            }

            if (!in_array($schedule['week'], $validWeeks)) {
                throw new \Illuminate\Validation\ValidationException(
                    validator([], []),
                    response()->json([
                        'success' => false,
                        'message' => 'Minggu tidak valid. Gunakan 1-5'
                    ], 422)
                );
            }

            if (!is_array($schedule['days']) || empty($schedule['days'])) {
                throw new \Illuminate\Validation\ValidationException(
                    validator([], []),
                    response()->json([
                        'success' => false,
                        'message' => 'Harus memilih minimal 1 hari untuk setiap minggu'
                    ], 422)
                );
            }

            foreach ($schedule['days'] as $day) {
                if (!in_array($day, $validDays)) {
                    throw new \Illuminate\Validation\ValidationException(
                        validator([], []),
                        response()->json([
                            'success' => false,
                            'message' => 'Hari tidak valid. Gunakan 1-7 (1=Senin, 7=Minggu)'
                        ], 422)
                    );
                }
            }
        }
    }
}
