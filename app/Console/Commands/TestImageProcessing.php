<?php

namespace App\Console\Commands;

use App\Services\ImageCompressionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class TestImageProcessing extends Command
{
    protected $signature = 'test:image-processing {file_path}';
    protected $description = 'Test image conversion, EXIF extraction, and compression';

    public function handle(ImageCompressionService $compressionService)
    {
        $filePath = $this->argument('file_path');

        if (!File::exists($filePath)) {
            $this->error("File not found: {$filePath}");
            return 1;
        }

        $mimeType = mime_content_type($filePath);
        if (!str_starts_with($mimeType, 'image/')) {
            $this->error("File is not an image. MIME type: {$mimeType}");
            return 1;
        }

        $this->info("Testing OPTIMIZED image processing for: {$filePath}");
        $this->info("MIME Type: {$mimeType}");
        $this->info("Original Size: " . number_format(filesize($filePath) / 1024, 2) . " KB");
        $this->newLine();

        // Test PHP extensions
        $this->info("=== PHP Extensions Check ===");
        $this->info("GD Extension: " . (extension_loaded('gd') ? '✓ Loaded' : '✗ Not Loaded'));
        $this->info("EXIF Extension: " . (extension_loaded('exif') ? '✓ Loaded' : '✗ Not Loaded'));
        $this->info("GD JPEG Support: " . (function_exists('imagecreatefromjpeg') ? '✓ Yes' : '✗ No'));
        $this->info("GD PNG Support: " . (function_exists('imagecreatefrompng') ? '✓ Yes' : '✗ No'));
        $this->newLine();

        // Create temp copy
        $tempPath = storage_path('app/temp/test_' . basename($filePath));
        File::ensureDirectoryExists(dirname($tempPath));
        File::copy($filePath, $tempPath);

        try {
            $originalSize = filesize($tempPath);

            // STEP 1: Convert to JPEG (if needed)
            $this->info("=== Step 1: Converting to JPEG ===");

            // First, try to read EXIF before conversion
            $hasExifBefore = false;
            if (function_exists('exif_read_data')) {
                $exifTest = @exif_read_data($tempPath, null, true);
                $hasExifBefore = $exifTest !== false && !empty($exifTest);

                if ($hasExifBefore) {
                    $this->info("✓ Original file has EXIF data");
                } else {
                    $this->warn("⚠ Original file has NO EXIF data");
                }
            }

            // STEP 1: Converting to JPEG
            $this->info("=== Step 1: Converting to JPEG ===");

            $conversionResult = $compressionService->convertToJpeg($tempPath);

            if ($conversionResult['converted']) {

                $this->info("✓ Image processed: JPEG conversion done");
                $this->info("New file: " . basename($conversionResult['new_path']));

                // ⬇⬇ SAVE RESULT TO public/processed ⬇⬇
                $publicDir = storage_path('app/public/processed');
                File::ensureDirectoryExists($publicDir);

                $publicConvertedPath = $publicDir . '/' . basename($conversionResult['new_path']);
                File::copy($conversionResult['new_path'], $publicConvertedPath);

                $this->info("✓ Converted JPEG saved to public: {$publicConvertedPath}");
                // ⬆⬆ END SAVE ⬆⬆

                $tempPath = $conversionResult['new_path'];
            } else {
                $this->info("✓ Image already in valid JPEG format with EXIF");
            }
            $this->newLine();

            // STEP 2: Extract EXIF from JPEG
            $this->info("=== Step 2: Extracting EXIF Data ===");
            $exifData = $compressionService->extractExif($tempPath);

            if (empty(array_filter($exifData))) {
                $this->warn("⚠ No EXIF data found");
            } else {
                $this->info("✓ EXIF data extracted successfully:");
                $this->table(
                    ['Field', 'Value'],
                    [
                        ['Photo Taken At', $exifData['photo_taken_at'] ?? 'N/A'],
                        ['Device Model', $exifData['device_model'] ?? 'N/A'],
                        ['Camera ISO', $exifData['camera_iso'] ?? 'N/A'],
                        ['Shutter Speed', $exifData['shutter_speed'] ?? 'N/A'],
                        ['Aperture', $exifData['aperture'] ?? 'N/A'],
                        ['GPS Latitude', $exifData['gps_latitude'] ?? 'N/A'],
                        ['GPS Longitude', $exifData['gps_longitude'] ?? 'N/A'],
                    ]
                );
            }
            $this->newLine();

            // STEP 3: Compress image
            $this->info("=== Step 3: Compressing Image ===");
            $sizeBeforeCompression = filesize($tempPath);

            $compressionResult = $compressionService->compress($tempPath, [
                'max_width' => 1920,
                'max_height' => 1920,
                'quality' => 80
            ]);

            $compressedSize = filesize($tempPath);

            $this->info("✓ Compression completed:");
            $this->table(
                ['Metric', 'Before', 'After'],
                [
                    [
                        'Dimensions',
                        "{$compressionResult['original_width']}x{$compressionResult['original_height']}",
                        "{$compressionResult['compressed_width']}x{$compressionResult['compressed_height']}"
                    ],
                    [
                        'File Size',
                        number_format($sizeBeforeCompression / 1024, 2) . ' KB',
                        number_format($compressedSize / 1024, 2) . ' KB'
                    ],
                    [
                        'Reduction',
                        '-',
                        $compressionResult['compression_ratio'] . '%'
                    ],
                    [
                        'Saved Space',
                        '-',
                        number_format(($sizeBeforeCompression - $compressedSize) / 1024, 2) . ' KB'
                    ]
                ]
            );
            $this->newLine();

            // STEP 4: Verify EXIF removed
            $this->info("=== Step 4: Verifying EXIF After Compression ===");
            if (function_exists('exif_read_data')) {
                $exifAfter = @exif_read_data($tempPath, null, true);
                if ($exifAfter && !empty($exifAfter)) {
                    $this->warn("⚠ EXIF data still present (unexpected)");
                } else {
                    $this->info("✓ EXIF data removed after compression (expected)");
                }
            }
            $this->newLine();

            // Summary
            $this->info("=== Summary ===");
            $this->info("✓ Format conversion: " . ($conversionResult['converted'] ? 'Yes' : 'Not needed'));
            $this->info("✓ EXIF extraction: " . (empty(array_filter($exifData)) ? 'No data' : 'Success'));
            $this->info("✓ Compression: {$compressionResult['compression_ratio']}% reduction");
            $this->info("✓ Total size reduction: " .
                number_format(($originalSize - $compressedSize) / 1024, 2) . " KB (" .
                round((1 - ($compressedSize / $originalSize)) * 100, 2) . "%)");
            $this->info("✓ Final format: JPEG");
            $this->newLine();

            // Cleanup
            File::delete($tempPath);

            $this->info("Test completed successfully!");
            return 0;
        } catch (\Exception $e) {
            $this->error("Error: " . $e->getMessage());
            $this->error("Trace: " . $e->getTraceAsString());

            if (File::exists($tempPath)) {
                File::delete($tempPath);
            }

            return 1;
        }
    }
}
