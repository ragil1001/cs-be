<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TaskWorkSession extends Model
{
    protected $table = 'opr.task_work_sessions';
    protected $connection = 'pgsql';

    protected $fillable = [
        'cleaning_task_id',
        'session_number',
        'started_at',
        'completed_at',
        'status',
        'notes'
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'session_number' => 'integer'
    ];

    // Relationships
    public function cleaningTask(): BelongsTo
    {
        return $this->belongsTo(CleaningTask::class, 'cleaning_task_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(TaskPhoto::class, 'work_session_id');
    }

    public function beforePhotos(): HasMany
    {
        return $this->photos()->where('type', 'before')->orderBy('uploaded_at');
    }

    public function afterPhotos(): HasMany
    {
        return $this->photos()->where('type', 'after')->orderBy('uploaded_at');
    }

    // Accessors
    public function getHasBeforePhotosAttribute(): bool
    {
        return $this->photos()->where('type', 'before')->exists();
    }

    public function getHasAfterPhotosAttribute(): bool
    {
        return $this->photos()->where('type', 'after')->exists();
    }

    public function getIsCompleteAttribute(): bool
    {
        return $this->has_before_photos && $this->has_after_photos;
    }

    // Methods
    public function canAddPhotos(string $type): bool
    {
        if ($this->status === 'completed') {
            return false;
        }

        // Bisa upload before kapan saja selama session belum completed
        if ($type === 'before') {
            return true;
        }

        // After hanya bisa diupload jika sudah ada before
        if ($type === 'after') {
            return $this->has_before_photos;
        }

        return false;
    }
}
