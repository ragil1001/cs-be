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
    public $timeout = 180; // Increased for conversion
    public $maxExceptions = 3;

    protected string $filePath;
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
                $photo->update(['notes' => 'File not found during processing']);
                return;
            }

            // STEP 1: Convert to JPEG if not already (preserves potential EXIF)
            Log::info('Step 1: Converting to JPEG', [
                'photo_id' => $this->photoId,
                'file' => basename($fullPath)
            ]);

            $conversionResult = $compressionService->convertToJpeg($fullPath, false);

            // Update path if converted or reencoded
            if ($conversionResult['converted']) {
                $fullPath = $conversionResult['new_path'];

                // Update file_path in storage
                $newRelativePath = str_replace(
                    storage_path('app/'),
                    '',
                    $fullPath
                );

                $this->filePath = $newRelativePath;

                $operation = ($conversionResult['reencoded'] ?? false)
                    ? 'Re-encoded to standard JPEG'
                    : 'Converted to JPEG';

                Log::info($operation, [
                    'photo_id' => $this->photoId,
                    'new_path' => basename($fullPath),
                    'reason' => ($conversionResult['reencoded'] ?? false)
                        ? 'JPEG file had no EXIF or corrupted format'
                        : 'Non-JPEG format'
                ]);
            }

            // STEP 2: Extract EXIF from JPEG file
            Log::info('Step 2: Extracting EXIF data', [
                'photo_id' => $this->photoId,
                'file' => basename($fullPath)
            ]);

            $exifData = $compressionService->extractExif($fullPath);

            // STEP 3: Compress image (this will remove EXIF)
            Log::info('Step 3: Compressing image', [
                'photo_id' => $this->photoId,
                'file' => basename($fullPath)
            ]);

            $compressionResult = $compressionService->compress($fullPath, [
                'max_width' => 1920,
                'max_height' => 1920,
                'quality' => 80
            ]);

            // Update path if it changed during compression
            if (isset($compressionResult['final_path']) && $compressionResult['final_path'] !== $fullPath) {
                $newRelativePath = str_replace(
                    storage_path('app/'),
                    '',
                    $compressionResult['final_path']
                );
                $this->filePath = $newRelativePath;
            }

            // STEP 4: Update photo record
            $updateData = array_merge($compressionResult, $exifData);
            $updateData['file_path'] = $this->filePath;
            $updateData['mime_type'] = 'image/jpeg'; // Always JPEG after processing

            // Remove final_path from update data
            unset($updateData['final_path']);

            $photo->update($updateData);

            Log::info('Photo processed successfully', [
                'photo_id' => $photo->id,
                'dimensions' => "{$compressionResult['compressed_width']}x{$compressionResult['compressed_height']}",
                'file_size' => number_format($compressionResult['file_size'] / 1024, 2) . ' KB',
                'compression' => $compressionResult['compression_ratio'] . '%',
                'has_exif_date' => !empty($exifData['photo_taken_at']),
                'has_device' => !empty($exifData['device_model']),
                'has_gps' => !empty($exifData['gps_latitude'])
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

        try {
            $photo = TaskPhoto::find($this->photoId);
            if ($photo) {
                $photo->update([
                    'notes' => 'Processing failed: ' . substr($exception->getMessage(), 0, 500)
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Failed to mark photo as failed', [
                'photo_id' => $this->photoId,
                'error' => $e->getMessage()
            ]);
        }
    }
}
