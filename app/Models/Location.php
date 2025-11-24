<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Location extends Model
{
    protected $table = 'opr.locations';
    protected $connection = 'pgsql';

    protected $fillable = [
        'project_id',
        'name'
    ];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function cleaningObjects(): HasMany
    {
        return $this->hasMany(CleaningObject::class);
    }

    public function scopeByProject($query, $projectId)
    {
        return $query->when($projectId, function ($q) use ($projectId) {
            $q->where('project_id', $projectId);
        });
    }

    public function scopeSearch($query, $search)
    {
        return $query->when($search, function ($q) use ($search) {
            $q->where('name', 'ilike', "%{$search}%");
        });
    }
}
