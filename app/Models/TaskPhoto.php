<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class TaskPhoto extends Model
{
    protected $table = 'opr.task_photos';
    protected $connection = 'pgsql';

    protected $fillable = [
        'work_session_id',
        'type',
        'file_path',
        'file_name',
        'file_size',
        'mime_type',
        'original_width',
        'original_height',
        'compressed_width',
        'compressed_height',
        'photo_taken_at',
        'device_model',
        'camera_iso',
        'shutter_speed',
        'aperture',
        'gps_latitude',
        'gps_longitude',
        'uploaded_at'
    ];

    protected $casts = [
        'file_size' => 'integer',
        'original_width' => 'integer',
        'original_height' => 'integer',
        'compressed_width' => 'integer',
        'compressed_height' => 'integer',
        'photo_taken_at' => 'datetime',
        'uploaded_at' => 'datetime',
        'gps_latitude' => 'decimal:8',
        'gps_longitude' => 'decimal:8'
    ];

    protected $appends = ['file_url', 'formatted_size'];

    // Relationships
    public function workSession(): BelongsTo
    {
        return $this->belongsTo(TaskWorkSession::class, 'work_session_id');
    }

    // Accessors
    public function getFileUrlAttribute(): ?string
    {
        if (!$this->file_path) {
            return null;
        }

        // Generate temporary signed URL (expires in 1 hour)
        return route('mobile.tasks.photo', ['photo' => $this->id]);
    }

    public function getFormattedSizeAttribute(): string
    {
        $bytes = $this->file_size;

        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2) . ' GB';
        } elseif ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 2) . ' KB';
        }

        return $bytes . ' bytes';
    }

    // Methods
    public function getContent(): ?string
    {
        return Storage::disk('local')->get($this->file_path);
    }

    public function delete(): ?bool
    {
        // Delete physical file
        if ($this->file_path && Storage::disk('local')->exists($this->file_path)) {
            Storage::disk('local')->delete($this->file_path);
        }

        return parent::delete();
    }

    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($photo) {
            // Ensure file is deleted when model is deleted
            if ($photo->file_path && Storage::disk('local')->exists($photo->file_path)) {
                Storage::disk('local')->delete($photo->file_path);
            }
        });
    }
}
