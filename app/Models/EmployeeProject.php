<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeProject extends Model
{
    protected $table = 'trx.employee_projects';
    protected $connection = 'pgsql';

    protected $fillable = [
        'employee_id',
        'project_id',
        'assigned_at',
        'status',
        'ended_at'
    ];

    protected $casts = [
        'assigned_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'aktif');
    }

    public function scopeInactive($query)
    {
        return $query->where('status', 'tidak aktif');
    }

    public function deactivate()
    {
        $this->update([
            'status' => 'tidak aktif',
            'ended_at' => now()
        ]);
    }

    public function reactivate()
    {
        $this->update([
            'status' => 'aktif',
            'ended_at' => null
        ]);
    }
}
