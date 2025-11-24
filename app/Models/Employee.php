<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\HasApiTokens;
use Carbon\Carbon;

class Employee extends Authenticatable
{
    use SoftDeletes, HasApiTokens;

    protected $table = 'mst.employees';
    protected $connection = 'pgsql';

    protected $fillable = [
        'nik',
        'name',
        'phone',
        'gender',
        'birth_place',
        'birth_date',
        'join_date',
        'exit_date',
        'username',
        'password',
        'status',
        'fcm_token'
    ];

    protected $hidden = [
        'password',
        'fcm_token'
    ];

    protected $casts = [
        'birth_date' => 'date',
        'join_date' => 'date',
        'exit_date' => 'date',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($employee) {
            if (empty($employee->username)) {
                $employee->username = $employee->nik;
            }
            if (empty($employee->password)) {
                $birthDate = $employee->birth_date instanceof Carbon
                    ? $employee->birth_date
                    : Carbon::parse($employee->birth_date);
                $employee->password = Hash::make($birthDate->format('dmY'));
            }
        });

        static::deleting(function ($employee) {
            $employee->exit_date = now();
            $employee->status = 'tidak aktif';
            $employee->saveQuietly();

            $employee->employeeProjects()->active()->each(function ($assignment) {
                $assignment->deactivate();
            });

            $employee->tokens()->delete();
        });
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(
            Project::class,
            'trx.employee_projects',
            'employee_id',
            'project_id'
        )->withTimestamps()->withPivot(['assigned_at', 'status', 'ended_at']);
    }

    public function employeeProjects(): HasMany
    {
        return $this->hasMany(EmployeeProject::class, 'employee_id');
    }

    public function activeProjects(): BelongsToMany
    {
        return $this->projects()->wherePivot('status', 'aktif');
    }

    public function projectHistory(): BelongsToMany
    {
        return $this->projects()->wherePivot('status', 'tidak aktif');
    }

    public function currentProject()
    {
        return $this->activeProjects()
            ->where('mst.projects.status', 'aktif')
            ->first();
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'aktif')->whereNull('deleted_at');
    }

    public function scopeInactive($query)
    {
        return $query->where('status', 'tidak aktif');
    }

    public function scopeSearch($query, $search)
    {
        return $query->when($search, function ($q) use ($search) {
            $q->where(function ($subQuery) use ($search) {
                $subQuery->where('nik', 'ilike', "%{$search}%")
                    ->orWhere('name', 'ilike', "%{$search}%");
            });
        });
    }

    public function scopeFilterStatus($query, $status)
    {
        return $query->when($status, function ($q) use ($status) {
            $q->where('status', $status);
        });
    }

    public function scopeFilterProject($query, $projectId)
    {
        return $query->when($projectId, function ($q) use ($projectId) {
            if ($projectId === 'none') {
                $q->whereDoesntHave('employeeProjects', function ($subQuery) {
                    $subQuery->where('status', 'aktif');
                });
            } else {
                $q->whereHas('employeeProjects', function ($subQuery) use ($projectId) {
                    $subQuery->where('project_id', $projectId)
                        ->where('status', 'aktif');
                });
            }
        });
    }

    public function reactivate()
    {
        $this->update([
            'status' => 'aktif',
            'exit_date' => null
        ]);
        $this->restore();
    }

    public function resetPassword()
    {
        $birthDate = $this->birth_date instanceof Carbon
            ? $this->birth_date
            : Carbon::parse($this->birth_date);
        $this->update([
            'password' => Hash::make($birthDate->format('dmY'))
        ]);
    }

    public function assignToProject($projectId)
    {
        $existingActive = $this->employeeProjects()
            ->where('project_id', $projectId)
            ->active()
            ->first();

        if (!$existingActive) {
            $this->employeeProjects()->create([
                'project_id' => $projectId,
                'assigned_at' => now(),
                'status' => 'aktif'
            ]);
        }
    }

    public function removeFromProject($projectId)
    {
        $this->employeeProjects()
            ->where('project_id', $projectId)
            ->active()
            ->each(function ($assignment) {
                $assignment->deactivate();
            });
    }

    public function switchProject($oldProjectId, $newProjectId)
    {
        $this->removeFromProject($oldProjectId);
        $this->assignToProject($newProjectId);
    }
}
