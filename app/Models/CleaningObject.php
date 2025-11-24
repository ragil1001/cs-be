<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CleaningObject extends Model
{
    protected $table = 'cleaning_objects';
    protected $connection = 'pgsql';

    protected $fillable = [
        'location_id',
        'name',
        'work_description',
        'shift_type',
        'frequency_type',
        'frequency_days'
    ];

    protected $casts = [
        'shift_type' => 'array',
        'frequency_days' => 'array',
    ];

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function cleaningTasks(): HasMany
    {
        return $this->hasMany(CleaningTask::class);
    }

    public function scopeByLocation($query, $locationId)
    {
        return $query->when($locationId, function ($q) use ($locationId) {
            $q->where('location_id', $locationId);
        });
    }

    public function scopeByFrequency($query, $frequency)
    {
        return $query->when($frequency, function ($q) use ($frequency) {
            $q->where('frequency_type', $frequency);
        });
    }

    public function scopeSearch($query, $search)
    {
        return $query->when($search, function ($q) use ($search) {
            $q->where('name', 'ilike', "%{$search}%")
                ->orWhere('work_description', 'ilike', "%{$search}%");
        });
    }

    public function isScheduledForDate($date, $shiftCode)
    {
        $dayOfWeek = date('N', strtotime($date));
        $weekOfMonth = ceil(date('j', strtotime($date)) / 7);

        if (!in_array($shiftCode, $this->shift_type)) {
            return false;
        }

        switch ($this->frequency_type) {
            case 'daily':
                return true;

            case 'weekly':
                return in_array($dayOfWeek, $this->frequency_days ?? []);

            case 'monthly':
                if (empty($this->frequency_days)) {
                    return false;
                }

                foreach ($this->frequency_days as $schedule) {
                    if ($schedule['week'] == $weekOfMonth && in_array($dayOfWeek, $schedule['days'] ?? [])) {
                        return true;
                    }
                }
                return false;

            case 'flexible':
                return false;

            default:
                return false;
        }
    }
}
