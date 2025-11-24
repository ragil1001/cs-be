<?php

namespace App\Jobs;

use App\Models\TaskPhoto;
use App\Services\ImageCompressionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ProcessTaskPhotoUpload implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $timeout = 120;
    public $maxExceptions = 3;

    protected string $filePath;  // Changed from tempPath to filePath (final location)
    protected int $photoId;

    public function __construct(string $filePath, int $photoId)
    {
        $this->filePath = $filePath;
        $this->photoId = $photoId;
    }

    public function handle(ImageCompressionService $compressionService): void
    {
        try {
            $photo = TaskPhoto::find($this->photoId);

            if (!$photo) {
                Log::warning('Photo not found for processing', ['photo_id' => $this->photoId]);
                return;
            }

            $fullPath = Storage::disk('local')->path($this->filePath);

            if (!file_exists($fullPath)) {
                Log::error('Photo file not found', [
                    'photo_id' => $this->photoId,
                    'path' => $fullPath
                ]);
                return;
            }

            // STEP 1: Extract EXIF SEBELUM kompresi (PENTING!)
            Log::info('Extracting EXIF data', [
                'photo_id' => $this->photoId,
                'file' => basename($fullPath)
            ]);

            $exifData = $compressionService->extractExif($fullPath);

            // STEP 2: Compress image (ini akan menghilangkan EXIF)
            Log::info('Compressing image', [
                'photo_id' => $this->photoId,
                'file' => basename($fullPath)
            ]);

            $compressionResult = $compressionService->compress($fullPath, [
                'max_width' => 1920,
                'max_height' => 1920,
                'quality' => 80
            ]);

            // STEP 3: Update photo record dengan data EXIF dan kompresi
            $updateData = array_merge($compressionResult, $exifData);

            $photo->update($updateData);

            Log::info('Photo processed successfully', [
                'photo_id' => $photo->id,
                'original_size' => $compressionResult['original_width'] . 'x' . $compressionResult['original_height'],
                'compressed_size' => $compressionResult['compressed_width'] . 'x' . $compressionResult['compressed_height'],
                'file_size' => number_format($compressionResult['file_size'] / 1024, 2) . ' KB',
                'has_exif_date' => !empty($exifData['photo_taken_at']),
                'has_exif_device' => !empty($exifData['device_model']),
                'has_gps' => !empty($exifData['gps_latitude']),
                'exif_data' => [
                    'photo_taken_at' => $exifData['photo_taken_at'],
                    'device_model' => $exifData['device_model'],
                    'camera_iso' => $exifData['camera_iso'],
                    'shutter_speed' => $exifData['shutter_speed'],
                    'aperture' => $exifData['aperture'],
                    'gps_latitude' => $exifData['gps_latitude'],
                    'gps_longitude' => $exifData['gps_longitude']
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Photo processing failed', [
                'photo_id' => $this->photoId,
                'file_path' => $this->filePath,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            throw $e;
        }
    }

    public function failed(\Throwable $exception): void
    {
        Log::error('Photo processing job failed permanently', [
            'photo_id' => $this->photoId,
            'file_path' => $this->filePath,
            'error' => $exception->getMessage()
        ]);

        // Optionally delete the photo record if processing failed after all retries
        try {
            $photo = TaskPhoto::find($this->photoId);
            if ($photo) {
                // Mark as failed instead of deleting
                $photo->update([
                    'notes' => 'Processing failed: ' . $exception->getMessage()
                ]);

                Log::warning('Photo marked as failed', ['photo_id' => $this->photoId]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to mark photo as failed', [
                'photo_id' => $this->photoId,
                'error' => $e->getMessage()
            ]);
        }
    }
}
