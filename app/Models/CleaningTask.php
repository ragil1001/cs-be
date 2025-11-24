<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

class CleaningTask extends Model
{
    protected $table = 'opr.cleaning_tasks';
    protected $connection = 'pgsql';

    protected $fillable = [
        'employee_id',
        'cleaning_object_id',
        'project_id',
        'location_id',
        'task_date',
        'shift_code',
        'frequency_type',
        'status',
        'completion_count',
        'started_at',
        'completed_at',
        'notes'
    ];

    protected $casts = [
        'task_date' => 'date',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'completion_count' => 'integer'
    ];

    protected $appends = ['is_overdue'];

    // Relationships
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function cleaningObject(): BelongsTo
    {
        return $this->belongsTo(CleaningObject::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function workSessions(): HasMany
    {
        return $this->hasMany(TaskWorkSession::class, 'cleaning_task_id');
    }

    public function latestSession(): HasMany
    {
        return $this->workSessions()->latest('session_number')->limit(1);
    }

    // Scopes
    public function scopeForEmployee($query, $employeeId)
    {
        return $query->where('employee_id', $employeeId);
    }

    public function scopeForDate($query, $date)
    {
        return $query->where('task_date', $date);
    }

    public function scopeForShift($query, $shiftCode)
    {
        return $query->where('shift_code', $shiftCode);
    }

    public function scopeByFrequency($query, $frequencyType)
    {
        return $query->where('frequency_type', $frequencyType);
    }

    public function scopeByLocation($query, $locationId)
    {
        return $query->where('location_id', $locationId);
    }

    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    public function scopeInProgress($query)
    {
        return $query->where('status', 'in_progress');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopeWithBasicRelations($query)
    {
        return $query->with([
            'cleaningObject:id,name,work_description,location_id',
            'location:id,name,project_id',
            'workSessions' => function ($q) {
                $q->with(['photos' => function ($photoQuery) {
                    $photoQuery->select('id', 'work_session_id', 'type', 'file_path', 'uploaded_at')
                        ->orderBy('uploaded_at', 'desc');
                }])->orderBy('session_number', 'desc');
            }
        ]);
    }

    // Accessors
    public function getIsOverdueAttribute(): bool
    {
        if ($this->status === 'completed') {
            return false;
        }

        return $this->task_date->isPast() && !$this->task_date->isToday();
    }

    // Methods
    public function startSession(): TaskWorkSession
    {
        $sessionNumber = $this->workSessions()->max('session_number') + 1;

        $session = $this->workSessions()->create([
            'session_number' => $sessionNumber,
            'started_at' => now(),
            'status' => 'in_progress'
        ]);

        if ($this->status === 'pending') {
            $this->update([
                'status' => 'in_progress',
                'started_at' => $this->started_at ?? now()
            ]);
        }

        $this->clearCache();

        return $session;
    }

    public function completeSession(TaskWorkSession $session): void
    {
        $session->update([
            'completed_at' => now(),
            'status' => 'completed'
        ]);

        $this->increment('completion_count');

        $this->update([
            'status' => 'completed',
            'completed_at' => now()
        ]);

        $this->clearCache();
    }

    public function clearCache(): void
    {
        $cacheKeys = [
            "tasks:employee:{$this->employee_id}:date:{$this->task_date->format('Y-m-d')}",
            "tasks:employee:{$this->employee_id}:date:{$this->task_date->format('Y-m-d')}:daily",
            "tasks:employee:{$this->employee_id}:date:{$this->task_date->format('Y-m-d')}:weekly",
            "tasks:employee:{$this->employee_id}:date:{$this->task_date->format('Y-m-d')}:monthly",
            "task:detail:{$this->id}"
        ];

        foreach ($cacheKeys as $key) {
            Cache::forget($key);
        }
    }
}
