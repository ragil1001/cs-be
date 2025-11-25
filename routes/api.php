<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\CleaningObjectController;
use App\Http\Controllers\EmployeeScheduleController;
use App\Http\Controllers\Mobile\MobileAuthController;
use App\Http\Controllers\Mobile\MobileTaskController;
use App\Http\Middleware\CheckTokenAbility;

Route::prefix('admin')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/change-password', [AuthController::class, 'changePassword']);

        Route::prefix('projects')->group(function () {
            Route::get('/', [ProjectController::class, 'index']);
            Route::post('/', [ProjectController::class, 'store']);
            Route::get('/active', [ProjectController::class, 'activeProjects']);
            Route::get('/by-name/{name}', [ProjectController::class, 'getByName']);
            Route::get('/{id}', [ProjectController::class, 'show']);
            Route::put('/{id}', [ProjectController::class, 'update']);
            Route::delete('/{id}', [ProjectController::class, 'destroy']);
        });

        Route::prefix('employees')->group(function () {
            Route::get('/', [EmployeeController::class, 'index']);
            Route::post('/', [EmployeeController::class, 'store']);
            Route::get('/download-template', [EmployeeController::class, 'downloadTemplate']);
            Route::post('/import', [EmployeeController::class, 'import']);
            Route::get('/import-history', [EmployeeController::class, 'importHistory']);
            Route::get('/import-status/{importId}', [EmployeeController::class, 'importStatus']);
            Route::get('/{id}', [EmployeeController::class, 'show']);
            Route::get('/{id}/project-history', [EmployeeController::class, 'projectHistory']);
            Route::put('/{id}', [EmployeeController::class, 'update']);
            Route::delete('/{id}', [EmployeeController::class, 'destroy']);
            Route::post('/{id}/reactivate', [EmployeeController::class, 'reactivate']);
            Route::post('/{id}/reset-password', [EmployeeController::class, 'resetPassword']);
            Route::post('/{id}/assign-project', [EmployeeController::class, 'assignProject']);
            Route::post('/{id}/remove-project', [EmployeeController::class, 'removeProject']);
        });

        Route::prefix('locations')->group(function () {
            Route::get('/', [LocationController::class, 'index']);
            Route::post('/', [LocationController::class, 'store']);
            Route::get('/by-project/{projectId}', [LocationController::class, 'byProject']);
            Route::get('/{id}', [LocationController::class, 'show']);
            Route::put('/{id}', [LocationController::class, 'update']);
            Route::delete('/{id}', [LocationController::class, 'destroy']);
        });

        Route::prefix('cleaning-objects')->group(function () {
            Route::get('/', [CleaningObjectController::class, 'index']);
            Route::post('/', [CleaningObjectController::class, 'store']);
            Route::get('/by-location/{locationId}', [CleaningObjectController::class, 'byLocation']);
            Route::get('/{id}', [CleaningObjectController::class, 'show']);
            Route::put('/{id}', [CleaningObjectController::class, 'update']);
            Route::delete('/{id}', [CleaningObjectController::class, 'destroy']);
        });

        Route::prefix('schedules')->group(function () {
            Route::get('/', [EmployeeScheduleController::class, 'index']);
            Route::get('/periods', [EmployeeScheduleController::class, 'getPeriods']);
            Route::get('/download-template', [EmployeeScheduleController::class, 'downloadTemplate']);
            Route::post('/import', [EmployeeScheduleController::class, 'import']);
            Route::delete('/delete', [EmployeeScheduleController::class, 'deleteSchedule']);
        });
    });
});

Route::prefix('mobile')->group(function () {
    Route::post('/login', [MobileAuthController::class, 'login']);

    Route::middleware(['auth:sanctum', CheckTokenAbility::class . ':mobile:access'])->group(function () {
        Route::post('/logout', [MobileAuthController::class, 'logout']);
        Route::get('/me', [MobileAuthController::class, 'me']);
        Route::post('/change-password', [MobileAuthController::class, 'changePassword']);
        Route::post('/update-fcm-token', [MobileAuthController::class, 'updateFcmToken']);
        Route::get('/check-status', [MobileAuthController::class, 'checkStatus']);

        Route::prefix('tasks')->group(function () {
            // Schedule info
            Route::get('/schedule/today', [MobileTaskController::class, 'getTodaySchedule']);

            // Tasks by frequency
            Route::get('/frequency/{frequencyType}', [MobileTaskController::class, 'getTasksByFrequency'])
                ->where('frequencyType', 'daily|weekly|monthly');

            // Task detail
            Route::get('/{taskId}', [MobileTaskController::class, 'getTaskDetail']);

            // Task statistics
            Route::get('/statistics/summary', [MobileTaskController::class, 'getTaskStatistics']);

            // Work session management
            Route::post('/{taskId}/sessions/start', [MobileTaskController::class, 'startWorkSession']);
            Route::post('/sessions/{sessionId}/complete', [MobileTaskController::class, 'completeWorkSession']);

            // Photo upload (OPTIMIZED)
            Route::post('/sessions/{sessionId}/photos', [MobileTaskController::class, 'uploadPhotos']);

            // NEW: Check photo processing status
            Route::get('/photos/{photoId}/status', [MobileTaskController::class, 'checkPhotoStatus']);
            Route::post('/photos/check-status', [MobileTaskController::class, 'checkPhotosStatus']);

            // Get photo (authenticated)
            Route::get('/photos/{photo}', [MobileTaskController::class, 'getPhoto'])
                ->name('mobile.tasks.photo');
        });
    });
});

Route::fallback(function () {
    return response()->json([
        'success' => false,
        'message' => 'Not authorized'
    ], 401);
});
