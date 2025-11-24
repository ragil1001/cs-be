<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ImportLog extends Model
{
    protected $table = 'sys.import_logs';
    protected $connection = 'pgsql';

    protected $fillable = [
        'type',
        'filename',
        'total_rows',
        'success_rows',
        'failed_rows',
        'errors',
        'status',
        'started_at',
        'completed_at',
        'imported_by'
    ];

    protected $casts = [
        'errors' => 'array',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function getDurationAttribute()
    {
        if ($this->started_at && $this->completed_at) {
            return $this->started_at->diffInSeconds($this->completed_at);
        }
        return null;
    }

    public function getSuccessRateAttribute()
    {
        if ($this->total_rows > 0) {
            return round(($this->success_rows / $this->total_rows) * 100, 2);
        }
        return 0;
    }

    public function getStatusLabelAttribute()
    {
        $labels = [
            'menunggu' => 'Menunggu',
            'sedang diproses' => 'Sedang Diproses',
            'selesai' => 'Selesai',
            'gagal' => 'Gagal'
        ];
        return $labels[$this->status] ?? $this->status;
    }
}
