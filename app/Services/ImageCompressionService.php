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
     * Compress and resize image
     */
    public function compress(string $filePath, array $options = []): array
    {
        $maxWidth = $options['max_width'] ?? $this->maxWidth;
        $maxHeight = $options['max_height'] ?? $this->maxHeight;
        $quality = $options['quality'] ?? $this->quality;

        try {
            // PENTING: Extract EXIF SEBELUM kompresi karena proses kompresi akan menghilangkan EXIF
            $originalFileSize = filesize($filePath);

            $image = $this->manager->read($filePath);

            // Get original dimensions
            $originalWidth = $image->width();
            $originalHeight = $image->height();

            // Calculate new dimensions maintaining aspect ratio
            if ($originalWidth > $maxWidth || $originalHeight > $maxHeight) {
                if ($originalWidth > $originalHeight) {
                    $newWidth = $maxWidth;
                    $newHeight = (int) ($originalHeight * ($maxWidth / $originalWidth));
                } else {
                    $newHeight = $maxHeight;
                    $newWidth = (int) ($originalWidth * ($maxHeight / $originalHeight));
                }

                $image->scale($newWidth, $newHeight);
            } else {
                $newWidth = $originalWidth;
                $newHeight = $originalHeight;
            }

            // Encode with quality
            $encoded = $image->toJpeg($quality);

            // Save compressed image
            file_put_contents($filePath, $encoded);

            $compressedFileSize = filesize($filePath);

            Log::info('Image compressed', [
                'original_size' => $originalFileSize,
                'compressed_size' => $compressedFileSize,
                'compression_ratio' => round((1 - ($compressedFileSize / $originalFileSize)) * 100, 2) . '%'
            ]);

            return [
                'original_width' => $originalWidth,
                'original_height' => $originalHeight,
                'compressed_width' => $newWidth,
                'compressed_height' => $newHeight,
                'file_size' => $compressedFileSize
            ];
        } catch (\Exception $e) {
            Log::error('Image compression failed', [
                'file' => $filePath,
                'error' => $e->getMessage()
            ]);

            throw $e;
        }
    }

    /**
     * Extract EXIF data from image
     * HARUS dipanggil SEBELUM compress() karena kompresi akan menghilangkan EXIF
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
            if (!function_exists('exif_read_data')) {
                Log::warning('EXIF functions not available');
                return $exifData;
            }

            // Read EXIF with all sections
            $exif = @exif_read_data($filePath, 0, true);

            if ($exif === false || empty($exif)) {
                Log::info('No EXIF data found in image', ['file' => basename($filePath)]);
                return $exifData;
            }

            // Photo taken date - prioritas dari berbagai section
            $exifData['photo_taken_at'] = $this->getExifDate($exif);

            // Device info - gabungan Make dan Model
            $exifData['device_model'] = $this->getDeviceModel($exif);

            // Camera settings
            $exifData['camera_iso'] = $this->getCameraISO($exif);
            $exifData['shutter_speed'] = $this->getShutterSpeed($exif);
            $exifData['aperture'] = $this->getAperture($exif);

            // GPS coordinates
            $gps = $this->extractGpsCoordinates($exif);
            $exifData['gps_latitude'] = $gps['latitude'] ?? null;
            $exifData['gps_longitude'] = $gps['longitude'] ?? null;

            // Log hasil ekstraksi
            Log::info('EXIF data extracted', [
                'file' => basename($filePath),
                'has_datetime' => !empty($exifData['photo_taken_at']),
                'has_device' => !empty($exifData['device_model']),
                'has_gps' => !empty($exifData['gps_latitude']),
                'sections_found' => array_keys($exif)
            ]);
        } catch (\Exception $e) {
            Log::warning('EXIF extraction failed', [
                'file' => $filePath,
                'error' => $e->getMessage()
            ]);
        }

        return $exifData;
    }

    /**
     * Get photo taken date from various EXIF sections
     */
    protected function getExifDate(array $exif): ?string
    {
        // Prioritas pencarian tanggal
        $dateFields = [
            ['section' => 'EXIF', 'field' => 'DateTimeOriginal'],
            ['section' => 'EXIF', 'field' => 'DateTimeDigitized'],
            ['section' => 'IFD0', 'field' => 'DateTime'],
            ['section' => null, 'field' => 'DateTimeOriginal'],
            ['section' => null, 'field' => 'DateTime'],
        ];

        foreach ($dateFields as $dateField) {
            $value = null;

            if ($dateField['section']) {
                $value = $exif[$dateField['section']][$dateField['field']] ?? null;
            } else {
                $value = $exif[$dateField['field']] ?? null;
            }

            if ($value && !empty($value)) {
                try {
                    // Format EXIF date: "2024:11:19 10:30:45"
                    $dateStr = str_replace(':', '-', substr($value, 0, 10)) . substr($value, 10);
                    $timestamp = strtotime($dateStr);

                    if ($timestamp !== false) {
                        return date('Y-m-d H:i:s', $timestamp);
                    }
                } catch (\Exception $e) {
                    continue;
                }
            }
        }

        return null;
    }

    /**
     * Get device model (Make + Model)
     */
    protected function getDeviceModel(array $exif): ?string
    {
        $make = null;
        $model = null;

        // Try IFD0 section first (most common)
        if (isset($exif['IFD0'])) {
            $make = $exif['IFD0']['Make'] ?? null;
            $model = $exif['IFD0']['Model'] ?? null;
        }

        // Fallback to root level
        if (!$make) $make = $exif['Make'] ?? null;
        if (!$model) $model = $exif['Model'] ?? null;

        // Clean up values
        $make = trim((string) $make);
        $model = trim((string) $model);

        if ($make && $model) {
            // Avoid duplication if model already contains make
            if (stripos($model, $make) === false) {
                return $make . ' ' . $model;
            }
            return $model;
        }

        return $model ?: $make ?: null;
    }

    /**
     * Get camera ISO
     */
    protected function getCameraISO(array $exif): ?string
    {
        // Check EXIF section
        if (isset($exif['EXIF']['ISOSpeedRatings'])) {
            $iso = $exif['EXIF']['ISOSpeedRatings'];
            return is_array($iso) ? implode(', ', $iso) : (string) $iso;
        }

        // Check root level
        if (isset($exif['ISOSpeedRatings'])) {
            $iso = $exif['ISOSpeedRatings'];
            return is_array($iso) ? implode(', ', $iso) : (string) $iso;
        }

        return null;
    }

    /**
     * Get shutter speed
     */
    protected function getShutterSpeed(array $exif): ?string
    {
        $exposureTime = null;

        // Check EXIF section
        if (isset($exif['EXIF']['ExposureTime'])) {
            $exposureTime = $exif['EXIF']['ExposureTime'];
        } elseif (isset($exif['ExposureTime'])) {
            $exposureTime = $exif['ExposureTime'];
        }

        if ($exposureTime) {
            // Convert fraction to readable format
            if (is_string($exposureTime) && strpos($exposureTime, '/') !== false) {
                return $exposureTime . 's';
            }
            return $exposureTime . 's';
        }

        return null;
    }

    /**
     * Get aperture value
     */
    protected function getAperture(array $exif): ?string
    {
        // Try FNumber first (more accurate)
        if (isset($exif['EXIF']['FNumber'])) {
            $fNumber = $exif['EXIF']['FNumber'];
            $value = $this->evaluateFraction($fNumber);
            return 'f/' . number_format($value, 1);
        }

        if (isset($exif['FNumber'])) {
            $fNumber = $exif['FNumber'];
            $value = $this->evaluateFraction($fNumber);
            return 'f/' . number_format($value, 1);
        }

        // Fallback to ApertureValue
        if (isset($exif['EXIF']['ApertureValue'])) {
            $apertureValue = $exif['EXIF']['ApertureValue'];
            $value = $this->evaluateFraction($apertureValue);
            // Convert APEX value to f-number: f = 2^(value/2)
            $fNumber = pow(2, $value / 2);
            return 'f/' . number_format($fNumber, 1);
        }

        return null;
    }

    /**
     * Extract GPS coordinates
     */
    protected function extractGpsCoordinates(array $exif): array
    {
        $coordinates = [];

        if (!isset($exif['GPS'])) {
            return $coordinates;
        }

        $gps = $exif['GPS'];

        // Latitude
        if (isset($gps['GPSLatitude']) && isset($gps['GPSLatitudeRef'])) {
            $lat = $this->convertGpsToDecimal($gps['GPSLatitude'], $gps['GPSLatitudeRef']);
            if ($lat !== null) {
                $coordinates['latitude'] = $lat;
            }
        }

        // Longitude
        if (isset($gps['GPSLongitude']) && isset($gps['GPSLongitudeRef'])) {
            $lon = $this->convertGpsToDecimal($gps['GPSLongitude'], $gps['GPSLongitudeRef']);
            if ($lon !== null) {
                $coordinates['longitude'] = $lon;
            }
        }

        return $coordinates;
    }

    /**
     * Convert GPS coordinate to decimal
     */
    protected function convertGpsToDecimal(array $coordinate, string $ref): ?float
    {
        try {
            $degrees = count($coordinate) > 0 ? $this->evaluateFraction($coordinate[0]) : 0;
            $minutes = count($coordinate) > 1 ? $this->evaluateFraction($coordinate[1]) : 0;
            $seconds = count($coordinate) > 2 ? $this->evaluateFraction($coordinate[2]) : 0;

            $decimal = $degrees + ($minutes / 60) + ($seconds / 3600);

            // Apply direction
            if (in_array($ref, ['S', 'W'])) {
                $decimal *= -1;
            }

            return round($decimal, 8);
        } catch (\Exception $e) {
            Log::warning('GPS conversion failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Evaluate fraction string (e.g., "1/60" -> 0.0167)
     */
    protected function evaluateFraction($value): float
    {
        if (is_string($value) && strpos($value, '/') !== false) {
            $parts = explode('/', $value);
            if (count($parts) === 2 && $parts[1] != 0) {
                return (float) $parts[0] / (float) $parts[1];
            }
        }

        return (float) $value;
    }
}
