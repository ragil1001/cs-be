<?php

namespace App\Services;

use App\Models\CleaningTask;
use App\Models\EmployeeSchedule;
use App\Models\CleaningObject;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class TaskGenerationService
{
    /**
     * Generate tasks untuk tanggal dan project tertentu
     */
    public function generateTasksForDate(int $projectId, Carbon $date): int
    {
        $tasksCreated = 0;

        try {
            DB::beginTransaction();

            // Get schedules untuk tanggal ini
            $schedules = EmployeeSchedule::where('project_id', $projectId)
                ->where('schedule_date', $date->format('Y-m-d'))
                ->whereNotNull('shift_value')
                ->where('shift_value', '!=', 'L') // Skip libur
                ->with('employee')
                ->get();

            if ($schedules->isEmpty()) {
                DB::commit();
                return 0;
            }

            // Get cleaning objects untuk project ini
            $cleaningObjects = CleaningObject::whereHas('location', function ($q) use ($projectId) {
                $q->where('project_id', $projectId);
            })->with('location')->get();

            foreach ($schedules as $schedule) {
                foreach ($cleaningObjects as $object) {
                    // Check apakah object dijadwalkan untuk hari dan shift ini
                    if ($this->isObjectScheduled($object, $date, $schedule->shift_value)) {
                        // Check apakah task sudah ada
                        $exists = CleaningTask::where('employee_id', $schedule->employee_id)
                            ->where('cleaning_object_id', $object->id)
                            ->where('task_date', $date->format('Y-m-d'))
                            ->where('shift_code', $schedule->shift_value)
                            ->exists();

                        if (!$exists) {
                            CleaningTask::create([
                                'employee_id' => $schedule->employee_id,
                                'cleaning_object_id' => $object->id,
                                'project_id' => $projectId,
                                'location_id' => $object->location_id,
                                'task_date' => $date->format('Y-m-d'),
                                'shift_code' => $schedule->shift_value,
                                'frequency_type' => $object->frequency_type,
                                'status' => 'pending'
                            ]);

                            $tasksCreated++;
                        }
                    }
                }
            }

            DB::commit();

            Log::info('Tasks generated successfully', [
                'project_id' => $projectId,
                'date' => $date->format('Y-m-d'),
                'tasks_created' => $tasksCreated
            ]);

            return $tasksCreated;
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Task generation failed', [
                'project_id' => $projectId,
                'date' => $date->format('Y-m-d'),
                'error' => $e->getMessage()
            ]);

            throw $e;
        }
    }

    /**
     * Check apakah object dijadwalkan untuk tanggal dan shift tertentu
     */
    protected function isObjectScheduled(CleaningObject $object, Carbon $date, string $shiftCode): bool
    {
        // Check shift type
        if (!in_array($shiftCode, $object->shift_type)) {
            return false;
        }

        $dayOfWeek = $date->dayOfWeekIso; // 1=Monday, 7=Sunday
        $weekOfMonth = ceil($date->day / 7);

        switch ($object->frequency_type) {
            case 'daily':
                return true;

            case 'weekly':
                return in_array($dayOfWeek, $object->frequency_days ?? []);

            case 'monthly':
                if (empty($object->frequency_days)) {
                    return false;
                }

                foreach ($object->frequency_days as $schedule) {
                    if (isset($schedule['week']) && isset($schedule['days'])) {
                        if ($schedule['week'] == $weekOfMonth && in_array($dayOfWeek, $schedule['days'])) {
                            return true;
                        }
                    }
                }
                return false;

            case 'flexible':
                return false; // Flexible tidak auto-generate

            default:
                return false;
        }
    }

    /**
     * Generate tasks untuk range tanggal
     */
    public function generateTasksForDateRange(int $projectId, Carbon $startDate, Carbon $endDate): array
    {
        $result = [
            'total_days' => 0,
            'total_tasks' => 0,
            'by_date' => []
        ];

        $currentDate = $startDate->copy();

        while ($currentDate <= $endDate) {
            $tasksCreated = $this->generateTasksForDate($projectId, $currentDate);

            $result['by_date'][$currentDate->format('Y-m-d')] = $tasksCreated;
            $result['total_tasks'] += $tasksCreated;
            $result['total_days']++;

            $currentDate->addDay();
        }

        return $result;
    }
}
