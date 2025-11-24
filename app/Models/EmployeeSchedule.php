<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeSchedule extends Model
{
    protected $table = 'opr.employee_schedules';
    protected $connection = 'pgsql';

    protected $fillable = [
        'employee_id',
        'project_id',
        'schedule_date',
        'shift_value',
        'period'
    ];

    protected $casts = [
        'schedule_date' => 'date',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function scopeByProject($query, $projectId)
    {
        return $query->when($projectId, function ($q) use ($projectId) {
            $q->where('project_id', $projectId);
        });
    }

    public function scopeByPeriod($query, $period)
    {
        return $query->when($period, function ($q) use ($period) {
            $q->where('period', $period);
        });
    }

    public function scopeByEmployee($query, $employeeId)
    {
        return $query->when($employeeId, function ($q) use ($employeeId) {
            $q->where('employee_id', $employeeId);
        });
    }

    public function scopeByDateRange($query, $startDate, $endDate)
    {
        return $query->whereBetween('schedule_date', [$startDate, $endDate]);
    }
}
