<?php

namespace App\Http\Controllers\Mobile;

use App\Http\Controllers\Controller;
use App\Models\CleaningTask;
use App\Models\TaskWorkSession;
use App\Models\TaskPhoto;
use App\Models\EmployeeSchedule;
use App\Jobs\ProcessTaskPhotoUpload;
use App\Services\ImageCompressionService;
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

    public function uploadPhotos(Request $request, int $sessionId, ImageCompressionService $compressionService)
    {
        try {
            $validated = $request->validate([
                'type' => 'required|in:before,after',
                'photos' => 'required|array|min:1|max:10',
                'photos.*' => [
                    'required',
                    'file',
                    'mimes:jpeg,jpg,png,heic,heif,webp',
                    'max:20480' // 20MB
                ]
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
                return response()->json([
                    'success' => false,
                    'message' => $validated['type'] === 'after'
                        ? 'Anda harus mengupload foto before terlebih dahulu'
                        : 'Sesi ini sudah selesai'
                ], 422);
            }

            $uploadedPhotos = [];
            $failedUploads = [];

            DB::beginTransaction();

            foreach ($request->file('photos') as $index => $file) {
                try {
                    // Process each file SYNCHRONOUSLY
                    $uploadResult = $this->processPhotoSync(
                        $file,
                        $session,
                        $validated['type'],
                        $compressionService
                    );

                    $uploadedPhotos[] = $uploadResult;

                    // Free memory
                    unset($file);
                } catch (\Exception $e) {
                    $failedUploads[] = [
                        'index' => $index,
                        'file_name' => $file->getClientOriginalName(),
                        'error' => $e->getMessage()
                    ];

                    Log::error('Photo upload failed', [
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
            cache()->forget("task:detail:{$task->id}:employee:{$employee->id}");

            $response = [
                'success' => true,
                'message' => count($uploadedPhotos) . ' foto berhasil diproses',
                'data' => [
                    'uploaded_count' => count($uploadedPhotos),
                    'failed_count' => count($failedUploads),
                    'photos' => $uploadedPhotos
                ]
            ];

            if (!empty($failedUploads)) {
                $response['data']['failed_uploads'] = $failedUploads;
                $response['message'] .= ', ' . count($failedUploads) . ' gagal';
            }

            return response()->json($response, 201);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Upload photos failed', [
                'session_id' => $sessionId,
                'employee_id' => $request->user()->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal mengupload foto: ' . $e->getMessage(),
                'error_code' => 'SERVER_ERROR'
            ], 500);
        }
    }

    protected function processPhotoSync(
        $file,
        TaskWorkSession $session,
        string $type,
        ImageCompressionService $compressionService
    ): array {
        $task = $session->cleaningTask;
        $startTime = microtime(true);

        // Generate unique filename
        $timestamp = now()->format('YmdHis');
        $random = substr(md5(uniqid(mt_rand(), true)), 0, 8);
        $originalExtension = strtolower($file->getClientOriginalExtension());
        $filename = "task_{$task->id}_session_{$session->id}_{$type}_{$timestamp}_{$random}.{$originalExtension}";

        // Define path
        $date = $task->task_date->format('Y/m');
        $storagePath = "task_photos/{$date}";
        $relativePath = "{$storagePath}/{$filename}";

        // Get original file info
        $originalSize = $file->getSize();
        $originalName = $file->getClientOriginalName();

        // Save to temp location first
        $tempFilename = "temp_{$filename}";
        Storage::disk('local')->putFileAs('temp', $file, $tempFilename);
        $tempPath = Storage::disk('local')->path("temp/{$tempFilename}");

        Log::info('Starting photo processing', [
            'file' => $originalName,
            'size' => number_format($originalSize / 1024, 2) . ' KB',
            'format' => $originalExtension
        ]);

        try {
            // STEP 1: Convert to JPEG (with EXIF preservation)
            $conversionResult = $compressionService->convertToJpeg($tempPath, false);

            if ($conversionResult['converted']) {
                $tempPath = $conversionResult['new_path'];
                Log::info('Image converted to JPEG', [
                    'reencoded' => $conversionResult['reencoded'] ?? false
                ]);
            }

            // STEP 2: Extract EXIF (BEFORE compression)
            $exifData = $compressionService->extractExif($tempPath);

            Log::info('EXIF extracted', [
                'has_datetime' => !empty($exifData['photo_taken_at']),
                'has_device' => !empty($exifData['device_model']),
                'has_gps' => !empty($exifData['gps_latitude'])
            ]);

            // STEP 3: Compress image
            $compressionResult = $compressionService->compress($tempPath, [
                'max_width' => 1920,
                'max_height' => 1920,
                'quality' => 80
            ]);

            // STEP 4: Move to final location
            Storage::disk('local')->makeDirectory($storagePath);
            $finalPath = Storage::disk('local')->path($relativePath);

            // Ensure .jpeg extension
            if (!str_ends_with($finalPath, '.jpeg')) {
                $finalPath = preg_replace('/\.[^.]+$/', '.jpeg', $finalPath);
                $relativePath = preg_replace('/\.[^.]+$/', '.jpeg', $relativePath);
            }

            rename($tempPath, $finalPath);

            // STEP 5: Create photo record with complete data
            $photo = TaskPhoto::create([
                'work_session_id' => $session->id,
                'type' => $type,
                'file_path' => $relativePath,
                'file_name' => $originalName,
                'file_size' => $compressionResult['file_size'],
                'mime_type' => 'image/jpeg',

                // Dimensions
                'original_width' => $compressionResult['original_width'],
                'original_height' => $compressionResult['original_height'],
                'compressed_width' => $compressionResult['compressed_width'],
                'compressed_height' => $compressionResult['compressed_height'],

                // EXIF Data
                'photo_taken_at' => $exifData['photo_taken_at'],
                'device_model' => $exifData['device_model'],
                'camera_iso' => $exifData['camera_iso'],
                'shutter_speed' => $exifData['shutter_speed'],
                'aperture' => $exifData['aperture'],
                'gps_latitude' => $exifData['gps_latitude'],
                'gps_longitude' => $exifData['gps_longitude'],

                'uploaded_at' => now()
            ]);

            $processingTime = round((microtime(true) - $startTime) * 1000, 2);

            Log::info('Photo processed successfully', [
                'photo_id' => $photo->id,
                'processing_time_ms' => $processingTime,
                'compression_ratio' => $compressionResult['compression_ratio'] . '%'
            ]);

            // Return complete result
            return [
                'id' => $photo->id,
                'file_name' => $photo->file_name,
                'type' => $photo->type,

                // File info
                'original_size' => number_format($originalSize / 1024, 2) . ' KB',
                'compressed_size' => $photo->formatted_size,
                'compression_ratio' => $compressionResult['compression_ratio'] . '%',

                // Dimensions
                'original_dimensions' => "{$photo->original_width}x{$photo->original_height}",
                'compressed_dimensions' => "{$photo->compressed_width}x{$photo->compressed_height}",

                // EXIF Data (if available)
                'exif' => [
                    'photo_taken_at' => $photo->photo_taken_at?->format('Y-m-d H:i:s'),
                    'device_model' => $photo->device_model,
                    'camera_iso' => $photo->camera_iso,
                    'shutter_speed' => $photo->shutter_speed,
                    'aperture' => $photo->aperture,
                    'gps_latitude' => $photo->gps_latitude,
                    'gps_longitude' => $photo->gps_longitude,
                    'has_exif' => !empty($photo->photo_taken_at) || !empty($photo->device_model)
                ],

                'uploaded_at' => $photo->uploaded_at->format('Y-m-d H:i:s'),
                'processing_time_ms' => $processingTime,
                'status' => 'completed'
            ];
        } catch (\Exception $e) {
            // Cleanup on error
            if (file_exists($tempPath)) {
                unlink($tempPath);
            }

            Log::error('Photo processing failed', [
                'file' => $originalName,
                'error' => $e->getMessage()
            ]);

            throw new \Exception("Gagal memproses foto: {$e->getMessage()}");
        }
    }


    public function checkPhotoStatus(Request $request, int $photoId)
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

            return response()->json([
                'success' => true,
                'data' => [
                    'id' => $photo->id,
                    'status' => 'completed',
                    'file_name' => $photo->file_name,
                    'file_size' => $photo->formatted_size,
                    'dimensions' => "{$photo->compressed_width}x{$photo->compressed_height}",

                    // EXIF Data
                    'exif' => [
                        'photo_taken_at' => $photo->photo_taken_at?->format('Y-m-d H:i:s'),
                        'device_model' => $photo->device_model,
                        'camera_iso' => $photo->camera_iso,
                        'shutter_speed' => $photo->shutter_speed,
                        'aperture' => $photo->aperture,
                        'gps_latitude' => $photo->gps_latitude,
                        'gps_longitude' => $photo->gps_longitude,
                        'has_exif' => !empty($photo->photo_taken_at) || !empty($photo->device_model)
                    ],

                    'uploaded_at' => $photo->uploaded_at->format('Y-m-d H:i:s')
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Check photo status failed', [
                'photo_id' => $photoId,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal memeriksa status foto'
            ], 500);
        }
    }

    public function checkPhotosStatus(Request $request)
    {
        try {
            $validated = $request->validate([
                'photo_ids' => 'required|array|min:1|max:50',
                'photo_ids.*' => 'required|integer'
            ]);

            $employee = $request->user();

            $photos = TaskPhoto::with('workSession.cleaningTask')
                ->whereIn('id', $validated['photo_ids'])
                ->get();

            $results = [];
            foreach ($photos as $photo) {
                // Verify ownership
                if ($photo->workSession->cleaningTask->employee_id !== $employee->id) {
                    continue;
                }

                $isProcessing = 'Processing...';
                $isCompressed = !empty($photo->compressed_width);

                $status = 'completed';
                if ($isProcessing || !$isCompressed) {
                    $status = 'processing';
                } else {
                    $status = 'failed';
                }

                $results[] = [
                    'id' => $photo->id,
                    'status' => $status,
                    'is_compressed' => $isCompressed
                ];
            }

            return response()->json([
                'success' => true,
                'data' => $results
            ]);
        } catch (\Exception $e) {
            Log::error('Batch check photo status failed', [
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Gagal memeriksa status foto'
            ], 500);
        }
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
