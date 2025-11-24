<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\CleaningTask;
use App\Models\TaskWorkSession;
use App\Models\TaskPhoto;
use App\Models\EmployeeSchedule;
use App\Jobs\ProcessTaskPhotoUpload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class MobileTaskController extends Controller
{
    /**
     * Get schedule info untuk hari ini
     */
    public function getTodaySchedule(Request $request)
    {
        try {
            $employee = $request->user();
            $today = Carbon::today();

            $cacheKey = "schedule:employee:{$employee->id}:date:{$today->format('Y-m-d')}";

            $scheduleInfo = Cache::remember($cacheKey, 300, function () use ($employee, $today) {
                $schedule = EmployeeSchedule::where('employee_id', $employee->id)
                    ->where('schedule_date', $today)
                    ->with('project:id,name')
                    ->first();

                if (!$schedule) {
                    return null;
                }

                // Check jika libur
                if ($schedule->shift_value === 'L' || empty($schedule->shift_value)) {
                    return [
                        'has_schedule' => false,
                        'is_day_off' => true,
                        'message' => 'Anda libur hari ini'
                    ];
                }

                return [
                    'has_schedule' => true,
                    'is_day_off' => false,
                    'shift_code' => $schedule->shift_value,
                    'project' => $schedule->project,
                    'date' => $today->format('Y-m-d')
                ];
            });

            if (!$scheduleInfo) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda belum memiliki jadwal untuk hari ini',
                    'data' => [
                        'has_schedule' => false,
                        'is_day_off' => false
                    ]
                ], 200);
            }

            return response()->json([
                'success' => true,
                'data' => $scheduleInfo
            ], 200);
        } catch (\Exception $e) {
            Log::error('Get today schedule failed', [
                'employee_id' => $request->user()->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil jadwal',
                'error_code' => 'SERVER_ERROR'
            ], 500);
        }
    }

    /**
     * Get tasks berdasarkan frequency type (daily, weekly, monthly)
     */
    public function getTasksByFrequency(Request $request, string $frequencyType)
    {
        try {
            $validated = $request->validate([
                'date' => 'nullable|date'
            ]);

            $employee = $request->user();
            $date = isset($validated['date']) ? Carbon::parse($validated['date']) : Carbon::today();

            // Validate frequency type
            if (!in_array($frequencyType, ['daily', 'weekly', 'monthly'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Frequency type tidak valid'
                ], 422);
            }

            // Check schedule
            $schedule = EmployeeSchedule::where('employee_id', $employee->id)
                ->where('schedule_date', $date->format('Y-m-d'))
                ->first();

            if (!$schedule || empty($schedule->shift_value) || $schedule->shift_value === 'L') {
                return response()->json([
                    'success' => true,
                    'data' => [
                        'has_schedule' => false,
                        'message' => 'Tidak ada jadwal kerja untuk tanggal ini',
                        'tasks' => []
                    ]
                ], 200);
            }

            $cacheKey = "tasks:employee:{$employee->id}:date:{$date->format('Y-m-d')}:{$frequencyType}";

            $result = Cache::remember($cacheKey, 300, function () use ($employee, $date, $schedule, $frequencyType) {
                $tasks = CleaningTask::forEmployee($employee->id)
                    ->forDate($date)
                    ->forShift($schedule->shift_value)
                    ->byFrequency($frequencyType)
                    ->with([
                        'cleaningObject:id,name,work_description,location_id',
                        'location:id,name',
                        'workSessions' => function ($q) {
                            $q->with([
                                'beforePhotos:id,work_session_id,file_path,uploaded_at',
                                'afterPhotos:id,work_session_id,file_path,uploaded_at'
                            ])
                                ->latest('session_number');
                        }
                    ])
                    ->orderBy('status', 'asc') // pending first
                    ->orderBy('location_id', 'asc')
                    ->get();

                // Group by location
                $groupedTasks = $tasks->groupBy('location.name')->map(function ($locationTasks) {
                    return [
                        'location_id' => $locationTasks->first()->location_id,
                        'location_name' => $locationTasks->first()->location->name,
                        'tasks' => $locationTasks->map(function ($task) {
                            return [
                                'id' => $task->id,
                                'object_name' => $task->cleaningObject->name,
                                'work_description' => $task->cleaningObject->work_description,
                                'status' => $task->status,
                                'completion_count' => $task->completion_count,
                                'latest_session' => $task->workSessions->first() ? [
                                    'session_number' => $task->workSessions->first()->session_number,
                                    'before_photos_count' => $task->workSessions->first()->beforePhotos->count(),
                                    'after_photos_count' => $task->workSessions->first()->afterPhotos->count(),
                                    'started_at' => $task->workSessions->first()->started_at,
                                ] : null
                            ];
                        })->values()
                    ];
                })->values();

                return [
                    'has_schedule' => true,
                    'shift_code' => $schedule->shift_value,
                    'date' => $date->format('Y-m-d'),
                    'frequency_type' => $frequencyType,
                    'total_tasks' => $tasks->count(),
                    'pending_tasks' => $tasks->where('status', 'pending')->count(),
                    'in_progress_tasks' => $tasks->where('status', 'in_progress')->count(),
                    'completed_tasks' => $tasks->where('status', 'completed')->count(),
                    'locations' => $groupedTasks
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $result
            ], 200);
        } catch (\Exception $e) {
            Log::error('Get tasks by frequency failed', [
                'employee_id' => $request->user()->id,
                'frequency' => $frequencyType,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil daftar task',
                'error_code' => 'SERVER_ERROR'
            ], 500);
        }
    }

    /**
     * Get task detail
     */
    public function getTaskDetail(Request $request, int $taskId)
    {
        try {
            $employee = $request->user();

            $cacheKey = "task:detail:{$taskId}:employee:{$employee->id}";

            $taskDetail = Cache::remember($cacheKey, 300, function () use ($taskId, $employee) {
                $task = CleaningTask::with([
                    'cleaningObject:id,name,work_description,location_id',
                    'location:id,name',
                    'workSessions' => function ($q) {
                        $q->with([
                            'beforePhotos:id,work_session_id,type,file_path,file_name,file_size,uploaded_at,photo_taken_at',
                            'afterPhotos:id,work_session_id,type,file_path,file_name,file_size,uploaded_at,photo_taken_at'
                        ])->orderBy('session_number', 'desc');
                    }
                ])->findOrFail($taskId);

                // Verify ownership
                if ($task->employee_id !== $employee->id) {
                    throw new \Exception('Unauthorized access to task');
                }

                return $task;
            });

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $taskDetail->id,
                    'task_date' => $taskDetail->task_date->format('Y-m-d'),
                    'shift_code' => $taskDetail->shift_code,
                    'frequency_type' => $taskDetail->frequency_type,
                    'status' => $taskDetail->status,
                    'completion_count' => $taskDetail->completion_count,
                    'started_at' => $taskDetail->started_at,
                    'completed_at' => $taskDetail->completed_at,
                    'is_overdue' => $taskDetail->is_overdue,
                    'cleaning_object' => [
                        'id' => $taskDetail->cleaningObject->id,
                        'name' => $taskDetail->cleaningObject->name,
                        'work_description' => $taskDetail->cleaningObject->work_description
                    ],
                    'location' => [
                        'id' => $taskDetail->location->id,
                        'name' => $taskDetail->location->name
                    ],
                    'work_sessions' => $taskDetail->workSessions->map(function ($session) {
                        return [
                            'id' => $session->id,
                            'session_number' => $session->session_number,
                            'status' => $session->status,
                            'started_at' => $session->started_at,
                            'completed_at' => $session->completed_at,
                            'before_photos' => $session->beforePhotos->map(function ($photo) {
                                return [
                                    'id' => $photo->id,
                                    'file_url' => $photo->file_url,
                                    'file_name' => $photo->file_name,
                                    'file_size' => $photo->formatted_size,
                                    'uploaded_at' => $photo->uploaded_at,
                                    'photo_taken_at' => $photo->photo_taken_at
                                ];
                            }),
                            'after_photos' => $session->afterPhotos->map(function ($photo) {
                                return [
                                    'id' => $photo->id,
                                    'file_url' => $photo->file_url,
                                    'file_name' => $photo->file_name,
                                    'file_size' => $photo->formatted_size,
                                    'uploaded_at' => $photo->uploaded_at,
                                    'photo_taken_at' => $photo->photo_taken_at
                                ];
                            })
                        ];
                    })
                ]
            ], 200);
        } catch (\Exception $e) {
            Log::error('Get task detail failed', [
                'task_id' => $taskId,
                'employee_id' => $request->user()->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() === 'Unauthorized access to task'
                    ? 'Anda tidak memiliki akses ke task ini'
                    : 'Gagal mengambil detail task',
                'error_code' => 'SERVER_ERROR'
            ], $e->getMessage() === 'Unauthorized access to task' ? 403 : 500);
        }
    }

    /**
     * Start new work session
     */
    public function startWorkSession(Request $request, int $taskId)
    {
        try {
            $employee = $request->user();

            DB::beginTransaction();

            $task = CleaningTask::lockForUpdate()->findOrFail($taskId);

            // Verify ownership
            if ($task->employee_id !== $employee->id) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses ke task ini'
                ], 403);
            }

            // Check if there's an ongoing session
            $ongoingSession = $task->workSessions()
                ->where('status', 'in_progress')
                ->first();

            if ($ongoingSession) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Masih ada sesi yang sedang berjalan',
                    'data' => [
                        'session_id' => $ongoingSession->id,
                        'session_number' => $ongoingSession->session_number
                    ]
                ], 422);
            }

            $session = $task->startSession();

            DB::commit();

            // Clear cache
            Cache::forget("task:detail:{$taskId}:employee:{$employee->id}");
            Cache::forget("tasks:employee:{$employee->id}:date:{$task->task_date->format('Y-m-d')}:{$task->frequency_type}");

            return response()->json([
                'success' => true,
                'message' => 'Sesi kerja dimulai',
                'data' => [
                    'session_id' => $session->id,
                    'session_number' => $session->session_number,
                    'started_at' => $session->started_at,
                    'task_status' => $task->fresh()->status
                ]
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Start work session failed', [
                'task_id' => $taskId,
                'employee_id' => $request->user()->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal memulai sesi kerja',
                'error_code' => 'SERVER_ERROR'
            ], 500);
        }
    }

    /**
     * Upload photos (before/after)
     */
    public function uploadPhotos(Request $request, int $sessionId)
    {
        try {
            $validated = $request->validate([
                'type' => 'required|in:before,after',
                'photos' => 'required|array|min:1|max:10',
                'photos.*' => 'required|file|mimes:jpeg,jpg,png|max:10240' // 10MB
            ]);

            $employee = $request->user();

            $session = TaskWorkSession::with('cleaningTask')->findOrFail($sessionId);

            // Verify ownership
            if ($session->cleaningTask->employee_id !== $employee->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses ke sesi ini'
                ], 403);
            }

            // Check if can add photos
            if (!$session->canAddPhotos($validated['type'])) {
                $message = $validated['type'] === 'after'
                    ? 'Anda harus mengupload foto before terlebih dahulu'
                    : 'Sesi ini sudah selesai';

                return response()->json([
                    'success' => false,
                    'message' => $message
                ], 422);
            }

            $uploadedPhotos = [];
            $failedUploads = [];
            $exifWarnings = [];

            DB::beginTransaction();

            foreach ($request->file('photos') as $index => $file) {
                try {
                    $uploadResult = $this->processPhotoUpload($file, $session, $validated['type']);
                    $uploadedPhotos[] = $uploadResult;

                    // Check for EXIF warnings
                    if (isset($uploadResult['exif_warning'])) {
                        $exifWarnings[] = [
                            'file_name' => $uploadResult['file_name'],
                            'warning' => $uploadResult['exif_warning'],
                            'missing_data' => $uploadResult['missing_exif_data'] ?? []
                        ];
                    }
                } catch (\Exception $e) {
                    $failedUploads[] = [
                        'index' => $index,
                        'error' => $e->getMessage()
                    ];

                    Log::warning('Photo upload failed', [
                        'session_id' => $sessionId,
                        'type' => $validated['type'],
                        'index' => $index,
                        'error' => $e->getMessage()
                    ]);
                }
            }

            DB::commit();

            // Clear cache
            $task = $session->cleaningTask;
            Cache::forget("task:detail:{$task->id}:employee:{$employee->id}");

            $response = [
                'success' => true,
                'message' => count($uploadedPhotos) . ' foto berhasil diunggah',
                'data' => [
                    'uploaded_count' => count($uploadedPhotos),
                    'failed_count' => count($failedUploads),
                    'photos' => $uploadedPhotos
                ]
            ];

            if (!empty($failedUploads)) {
                $response['data']['failed_uploads'] = $failedUploads;
            }

            // Add EXIF warnings if any
            if (!empty($exifWarnings)) {
                $response['data']['exif_warnings'] = $exifWarnings;
                $response['warning'] = 'Beberapa foto tidak memiliki data EXIF lengkap. Pastikan foto diambil langsung dari kamera, bukan screenshot atau foto yang sudah diedit.';
            }

            return response()->json($response, 201);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Upload photos failed', [
                'session_id' => $sessionId,
                'employee_id' => $request->user()->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengupload foto',
                'error_code' => 'SERVER_ERROR'
            ], 500);
        }
    }

    /**
     * Process single photo upload
     */
    protected function processPhotoUpload($file, TaskWorkSession $session, string $type): array
    {
        $task = $session->cleaningTask;

        // Generate unique filename
        $timestamp = now()->format('YmdHis');
        $random = substr(md5(uniqid()), 0, 8);
        $extension = $file->getClientOriginalExtension();
        $filename = "task_{$task->id}_session_{$session->id}_{$type}_{$timestamp}_{$random}.{$extension}";

        // Define path
        $date = $task->task_date->format('Y/m');
        $relativePath = "task_photos/{$date}/{$filename}";

        // Store to temp first
        $tempPath = "temp/{$filename}";
        $file->storeAs('temp', $filename, 'local');

        // Get file info
        $fileSize = $file->getSize();
        $mimeType = $file->getMimeType();

        // Quick EXIF check (sebelum processing)
        $fullTempPath = storage_path('app/' . $tempPath);
        $exifValidation = $this->validatePhotoExif($fullTempPath);

        // Create photo record
        $photo = TaskPhoto::create([
            'work_session_id' => $session->id,
            'type' => $type,
            'file_path' => $relativePath,
            'file_name' => $file->getClientOriginalName(),
            'file_size' => $fileSize,
            'mime_type' => $mimeType,
            'uploaded_at' => now()
        ]);

        // Move to final location
        Storage::disk('local')->move($tempPath, $relativePath);

        // Dispatch job untuk compression dan EXIF extraction
        ProcessTaskPhotoUpload::dispatch($relativePath, $photo->id)
            ->onQueue('photos');

        $result = [
            'id' => $photo->id,
            'file_name' => $photo->file_name,
            'file_size' => $photo->formatted_size,
            'type' => $photo->type,
            'uploaded_at' => $photo->uploaded_at,
            'processing' => true,
            'has_exif' => $exifValidation['has_exif']
        ];

        // Add warning if EXIF data incomplete
        if (!$exifValidation['has_exif'] || !empty($exifValidation['missing_data'])) {
            $result['exif_warning'] = $exifValidation['warning'];
            $result['missing_exif_data'] = $exifValidation['missing_data'];
        }

        return $result;
    }

    /**
     * Validate photo EXIF data
     */
    protected function validatePhotoExif(string $filePath): array
    {
        $validation = [
            'has_exif' => false,
            'warning' => null,
            'missing_data' => []
        ];

        try {
            if (!function_exists('exif_read_data')) {
                $validation['warning'] = 'Tidak dapat membaca data EXIF foto';
                return $validation;
            }

            $exif = @exif_read_data($filePath, null, true);

            if ($exif === false || empty($exif)) {
                $validation['warning'] = 'Foto tidak memiliki data EXIF. Pastikan ini foto asli dari kamera, bukan screenshot atau foto yang sudah diedit.';
                $validation['missing_data'] = ['all'];
                return $validation;
            }

            // Check critical EXIF fields
            $criticalFields = [
                'DateTime' => 'Tanggal/waktu pengambilan foto',
                'DateTimeOriginal' => 'Waktu asli foto',
                'Make' => 'Merek perangkat',
                'Model' => 'Model perangkat'
            ];

            $missingCritical = [];
            $hasAnyCritical = false;

            foreach ($criticalFields as $field => $description) {
                $found = false;

                // Check in EXIF section
                if (isset($exif['EXIF'][$field]) && !empty($exif['EXIF'][$field])) {
                    $found = true;
                    $hasAnyCritical = true;
                }

                // Check in IFD0 section for Make/Model
                if (!$found && isset($exif['IFD0'][$field]) && !empty($exif['IFD0'][$field])) {
                    $found = true;
                    $hasAnyCritical = true;
                }

                // Check root level
                if (!$found && isset($exif[$field]) && !empty($exif[$field])) {
                    $found = true;
                    $hasAnyCritical = true;
                }

                if (!$found) {
                    $missingCritical[] = $description;
                }
            }

            if (!$hasAnyCritical) {
                $validation['warning'] = 'Foto tidak memiliki data EXIF yang valid. Kemungkinan ini bukan foto asli dari kamera.';
                $validation['missing_data'] = ['all'];
                return $validation;
            }

            // Check for GPS data (optional but good to have)
            $hasGPS = isset($exif['GPS']) &&
                isset($exif['GPS']['GPSLatitude']) &&
                isset($exif['GPS']['GPSLongitude']);

            if (!$hasGPS) {
                $missingCritical[] = 'Lokasi GPS';
            }

            if (!empty($missingCritical)) {
                $validation['has_exif'] = true; // Ada EXIF tapi tidak lengkap
                $validation['warning'] = 'Foto memiliki data EXIF tidak lengkap';
                $validation['missing_data'] = $missingCritical;
            } else {
                $validation['has_exif'] = true;
            }
        } catch (\Exception $e) {
            Log::warning('EXIF validation failed', [
                'file' => $filePath,
                'error' => $e->getMessage()
            ]);

            $validation['warning'] = 'Tidak dapat memvalidasi data EXIF foto';
        }

        return $validation;
    }

    /**
     * Complete work session
     */
    public function completeWorkSession(Request $request, int $sessionId)
    {
        try {
            $validated = $request->validate([
                'notes' => 'nullable|string|max:1000'
            ]);

            $employee = $request->user();

            DB::beginTransaction();

            $session = TaskWorkSession::with(['cleaningTask', 'beforePhotos', 'afterPhotos'])
                ->lockForUpdate()
                ->findOrFail($sessionId);

            // Verify ownership
            if ($session->cleaningTask->employee_id !== $employee->id) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses ke sesi ini'
                ], 403);
            }

            // Check if already completed
            if ($session->status === 'completed') {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Sesi ini sudah selesai'
                ], 422);
            }

            // Validate photos
            if ($session->beforePhotos->isEmpty()) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Anda harus mengupload minimal 1 foto before'
                ], 422);
            }

            if ($session->afterPhotos->isEmpty()) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Anda harus mengupload minimal 1 foto after'
                ], 422);
            }

            // Update session notes if provided
            if (isset($validated['notes'])) {
                $session->notes = $validated['notes'];
                $session->save();
            }

            // Complete the session and task
            $task = $session->cleaningTask;
            $task->completeSession($session);

            DB::commit();

            // Clear caches
            Cache::forget("task:detail:{$task->id}:employee:{$employee->id}");
            Cache::forget("tasks:employee:{$employee->id}:date:{$task->task_date->format('Y-m-d')}:{$task->frequency_type}");

            return response()->json([
                'success' => true,
                'message' => 'Sesi kerja selesai',
                'data' => [
                    'session_id' => $session->id,
                    'session_number' => $session->session_number,
                    'completed_at' => $session->completed_at,
                    'task_status' => $task->status,
                    'completion_count' => $task->completion_count
                ]
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Complete work session failed', [
                'session_id' => $sessionId,
                'employee_id' => $request->user()->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal menyelesaikan sesi kerja',
                'error_code' => 'SERVER_ERROR'
            ], 500);
        }
    }

    /**
     * Get photo (with authentication check)
     */
    public function getPhoto(Request $request, int $photoId)
    {
        try {
            $employee = $request->user();

            $photo = TaskPhoto::with('workSession.cleaningTask')->findOrFail($photoId);

            // Verify ownership
            if ($photo->workSession->cleaningTask->employee_id !== $employee->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki akses ke foto ini'
                ], 403);
            }

            // Get file content
            if (!Storage::disk('local')->exists($photo->file_path)) {
                return response()->json([
                    'success' => false,
                    'message' => 'File tidak ditemukan'
                ], 404);
            }

            $file = Storage::disk('local')->get($photo->file_path);
            $mimeType = $photo->mime_type ?: 'image/jpeg';

            return response($file, 200)
                ->header('Content-Type', $mimeType)
                ->header('Cache-Control', 'public, max-age=31536000');
        } catch (\Exception $e) {
            Log::error('Get photo failed', [
                'photo_id' => $photoId,
                'employee_id' => $request->user()->id ?? null,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil foto'
            ], 500);
        }
    }

    /**
     * Get task statistics
     */
    public function getTaskStatistics(Request $request)
    {
        try {
            $validated = $request->validate([
                'date' => 'nullable|date'
            ]);

            $employee = $request->user();
            $date = isset($validated['date']) ? Carbon::parse($validated['date']) : Carbon::today();

            $cacheKey = "task:stats:employee:{$employee->id}:date:{$date->format('Y-m-d')}";

            $stats = Cache::remember($cacheKey, 300, function () use ($employee, $date) {
                $tasks = CleaningTask::forEmployee($employee->id)
                    ->forDate($date)
                    ->get();

                return [
                    'date' => $date->format('Y-m-d'),
                    'total_tasks' => $tasks->count(),
                    'pending' => $tasks->where('status', 'pending')->count(),
                    'in_progress' => $tasks->where('status', 'in_progress')->count(),
                    'completed' => $tasks->where('status', 'completed')->count(),
                    'by_frequency' => [
                        'daily' => $tasks->where('frequency_type', 'daily')->count(),
                        'weekly' => $tasks->where('frequency_type', 'weekly')->count(),
                        'monthly' => $tasks->where('frequency_type', 'monthly')->count()
                    ],
                    'completion_rate' => $tasks->count() > 0
                        ? round(($tasks->where('status', 'completed')->count() / $tasks->count()) * 100, 2)
                        : 0
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $stats
            ], 200);
        } catch (\Exception $e) {
            Log::error('Get task statistics failed', [
                'employee_id' => $request->user()->id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengambil statistik task',
                'error_code' => 'SERVER_ERROR'
            ], 500);
        }
    }
}
