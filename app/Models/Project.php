<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Project extends Model
{
    protected $table = 'mst.projects';
    protected $connection = 'pgsql';

    protected $fillable = [
        'name',
        'start_date',
        'end_date',
        'status'
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($project) {
            if ($project->end_date && $project->end_date <= now()) {
                $project->status = 'tidak aktif';
            }
        });
    }

    public function shifts(): HasMany
    {
        return $this->hasMany(ProjectShift::class)->orderBy('shift_code');
    }

    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(
            Employee::class,
            'trx.employee_projects',
            'project_id',
            'employee_id'
        )->withTimestamps()->withPivot('assigned_at');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'aktif');
    }

    public function scopeInactive($query)
    {
        return $query->where('status', 'tidak aktif');
    }

    public function scopeSearch($query, $search)
    {
        return $query->when($search, function ($q) use ($search) {
            $q->where('name', 'ilike', "%{$search}%");
        });
    }

    public function scopeFilterStatus($query, $status)
    {
        return $query->when($status, function ($q) use ($status) {
            $q->where('status', $status);
        });
    }

    public function deactivate()
    {
        $this->update([
            'status' => 'tidak aktif',
            'end_date' => $this->end_date ?? now()
        ]);
    }
}
