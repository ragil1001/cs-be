<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;

class ImageCompressionService
{
    protected ImageManager $manager;
    protected int $maxWidth = 1920;
    protected int $maxHeight = 1920;
    protected int $quality = 80;

    public function __construct()
    {
        $this->manager = new ImageManager(new Driver());
    }

    /**
     * Copy EXIF metadata using ExifTool
     */
    public function copyExifUsingExiftool(string $original, string $target): bool
    {
        $original = escapeshellarg($original);
        $target = escapeshellarg($target);

        $cmd = "exiftool -overwrite_original -TagsFromFile {$original} {$target} 2>&1";
        exec($cmd, $output, $status);

        Log::info("ExifTool executed", [
            'cmd' => $cmd,
            'status' => $status,
            'output' => $output
        ]);

        return $status === 0;
    }

    /**
     * Convert image to JPEG while preserving EXIF
     */
    public function convertToJpeg(string $filePath, bool $forceRencode = false): array
    {
        try {
            $mimeType = mime_content_type($filePath);
            $fileSize = filesize($filePath);

            Log::info('Starting conversion to JPEG', [
                'file' => basename($filePath),
                'original_mime' => $mimeType,
                'original_size' => number_format($fileSize / 1024, 2) . ' KB',
                'force_rencode' => $forceRencode
            ]);

            $isJpeg = in_array($mimeType, ['image/jpeg', 'image/jpg']);
            $needsRencode = false;

            if ($isJpeg && !$forceRencode) {
                $hasExif = false;
                if (extension_loaded('exif')) {
                    $exifTest = @exif_read_data($filePath, null, true);
                    $hasExif = $exifTest !== false && !empty($exifTest);
                }

                if (!$hasExif) {
                    Log::info('JPEG has no EXIF, re-encoding…');
                    $needsRencode = true;
                } else {
                    return [
                        'converted' => false,
                        'mime_type' => $mimeType,
                        'file_size' => $fileSize
                    ];
                }
            }

            if ($isJpeg && !$needsRencode && !$forceRencode) {
                return [
                    'converted' => false,
                    'mime_type' => $mimeType,
                    'file_size' => $fileSize
                ];
            }

            $image = $this->manager->read($filePath);
            $width = $image->width();
            $height = $image->height();

            if ($mimeType === 'image/png') {
                $canvas = $this->manager->create($width, $height);
                $canvas->fill('ffffff');
                $canvas->place($image, 'top-left');
                $image = $canvas;
            }

            $encoded = $image->toJpeg(95);

            $pathInfo = pathinfo($filePath);

            $newFilePath = $pathInfo['dirname'] . '/' . $pathInfo['filename'] . '.jpeg';

            file_put_contents($newFilePath, $encoded);

            // 🔥 COPY EXIF — ExifTool
            $this->copyExifUsingExiftool($filePath, $newFilePath);

            if ($filePath !== $newFilePath && file_exists($filePath)) {
                unlink($filePath);
            }

            $newFileSize = filesize($newFilePath);

            return [
                'converted' => true,
                'reencoded' => $needsRencode,
                'old_path' => $filePath,
                'new_path' => $newFilePath,
                'mime_type' => 'image/jpeg',
                'file_size' => $newFileSize,
                'width' => $width,
                'height' => $height
            ];
        } catch (\Exception $e) {
            Log::error('JPEG conversion failed', [
                'file' => basename($filePath),
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Extract EXIF data
     */
    public function extractExif(string $filePath): array
    {
        $exifData = [
            'photo_taken_at' => null,
            'device_model' => null,
            'camera_iso' => null,
            'shutter_speed' => null,
            'aperture' => null,
            'gps_latitude' => null,
            'gps_longitude' => null
        ];

        try {
            if (!extension_loaded('exif')) {
                return $exifData;
            }

            if (!file_exists($filePath)) {
                return $exifData;
            }

            $mimeType = mime_content_type($filePath);

            if (!in_array($mimeType, ['image/jpeg', 'image/jpg'])) {
                return $exifData;
            }

            $exif = @exif_read_data($filePath, null, true);

            if ($exif === false || empty($exif)) {
                return $exifData;
            }

            $exifData['photo_taken_at'] = $this->getExifDate($exif);
            $exifData['device_model'] = $this->getDeviceModel($exif);
            $exifData['camera_iso'] = $this->getCameraISO($exif);
            $exifData['shutter_speed'] = $this->getShutterSpeed($exif);
            $exifData['aperture'] = $this->getAperture($exif);

            $gps = $this->extractGpsCoordinates($exif);
            $exifData['gps_latitude'] = $gps['latitude'] ?? null;
            $exifData['gps_longitude'] = $gps['longitude'] ?? null;
        } catch (\Exception $e) {
            Log::error('EXIF extraction failed', [
                'file' => basename($filePath),
                'error' => $e->getMessage()
            ]);
        }

        return $exifData;
    }

    /**
     * Compress image and PRESERVE EXIF using ExifTool
     */
    public function compress(string $filePath, array $options = []): array
    {
        $maxWidth = $options['max_width'] ?? $this->maxWidth;
        $maxHeight = $options['max_height'] ?? $this->maxHeight;
        $quality = $options['quality'] ?? $this->quality;

        try {
            $originalFileSize = filesize($filePath);
            $tempOriginal = $filePath . '.orig_tmp';

            // 🔥 Backup original (untouched EXIF)
            copy($filePath, $tempOriginal);

            $image = $this->manager->read($filePath);

            $originalWidth = $image->width();
            $originalHeight = $image->height();

            $newWidth = $originalWidth;
            $newHeight = $originalHeight;

            if ($originalWidth > $maxWidth || $originalHeight > $maxHeight) {
                $ratio = min($maxWidth / $originalWidth, $maxHeight / $originalHeight);
                $newWidth = (int) round($originalWidth * $ratio);
                $newHeight = (int) round($originalHeight * $ratio);
                $image->scale($newWidth, $newHeight);
            }

            $encoded = $image->toJpeg($quality);

            file_put_contents($filePath, $encoded);

            // 🔥 Restore EXIF → ke file hasil kompresi
            $this->copyExifUsingExiftool($tempOriginal, $filePath);

            unlink($tempOriginal);

            $compressedFileSize = filesize($filePath);
            $compressionRatio = round((1 - ($compressedFileSize / $originalFileSize)) * 100, 2);

            return [
                'original_width' => $originalWidth,
                'original_height' => $originalHeight,
                'compressed_width' => $newWidth,
                'compressed_height' => $newHeight,
                'file_size' => $compressedFileSize,
                'original_file_size' => $originalFileSize,
                'compression_ratio' => $compressionRatio,
                'final_path' => $filePath
            ];
        } catch (\Exception $e) {
            Log::error('Compression failed', [
                'file' => basename($filePath),
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    // Helpers (unchanged)
    protected function getExifDate(array $exif): ?string
    {
        $dateFields = [
            ['section' => 'EXIF', 'field' => 'DateTimeOriginal'],
            ['section' => 'EXIF', 'field' => 'DateTimeDigitized'],
            ['section' => 'IFD0', 'field' => 'DateTime'],
        ];

        foreach ($dateFields as $dateField) {
            $value = $exif[$dateField['section']][$dateField['field']] ?? null;
            if ($value) {
                $dateStr = str_replace(':', '-', substr($value, 0, 10)) . substr($value, 10);
                $timestamp = strtotime($dateStr);
                if ($timestamp !== false) {
                    return date('Y-m-d H:i:s', $timestamp);
                }
            }
        }
        return null;
    }

    protected function getDeviceModel(array $exif): ?string
    {
        $make = $exif['IFD0']['Make'] ?? null;
        $model = $exif['IFD0']['Model'] ?? null;

        if ($make && $model) {
            if (stripos($model, $make) === false) {
                return trim($make . ' ' . $model);
            }
            return trim($model);
        }
        return $model ?: $make ?: null;
    }

    protected function getCameraISO(array $exif): ?string
    {
        $iso = $exif['EXIF']['ISOSpeedRatings'] ?? null;
        return $iso ? (is_array($iso) ? implode(', ', $iso) : (string) $iso) : null;
    }

    protected function getShutterSpeed(array $exif): ?string
    {
        $exposure = $exif['EXIF']['ExposureTime'] ?? null;
        return $exposure ? "{$exposure}s" : null;
    }

    protected function getAperture(array $exif): ?string
    {
        if (isset($exif['EXIF']['FNumber'])) {
            $value = $this->evaluateFraction($exif['EXIF']['FNumber']);
            return 'f/' . number_format($value, 1);
        }
        return null;
    }

    protected function extractGpsCoordinates(array $exif): array
    {
        $gps = $exif['GPS'] ?? null;
        if (!$gps) return [];

        $coords = [];

        if (isset($gps['GPSLatitude'], $gps['GPSLatitudeRef'])) {
            $coords['latitude'] = $this->convertGpsToDecimal($gps['GPSLatitude'], $gps['GPSLatitudeRef']);
        }

        if (isset($gps['GPSLongitude'], $gps['GPSLongitudeRef'])) {
            $coords['longitude'] = $this->convertGpsToDecimal($gps['GPSLongitude'], $gps['GPSLongitudeRef']);
        }

        return $coords;
    }

    protected function convertGpsToDecimal(array $coord, string $ref): ?float
    {
        try {
            $degrees = $this->evaluateFraction($coord[0] ?? 0);
            $minutes = $this->evaluateFraction($coord[1] ?? 0);
            $seconds = $this->evaluateFraction($coord[2] ?? 0);

            $decimal = $degrees + ($minutes / 60) + ($seconds / 3600);
            if ($ref === 'S' || $ref === 'W') {
                $decimal *= -1;
            }

            return round($decimal, 6);
        } catch (\Exception $e) {
            return null;
        }
    }

    protected function evaluateFraction($value): float
    {
        if (is_string($value) && strpos($value, '/') !== false) {
            [$num, $den] = explode('/', $value);
            return (float) $num / (float) $den;
        }
        return (float) $value;
    }
}
