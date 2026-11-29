<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ImageOptimizationService
{
    private const MAX_WIDTH = 1600;
    private const THUMB_WIDTH = 400;
    private const JPEG_QUALITY = 82;

    /**
     * Store an uploaded image with optional thumbnail generation.
     *
     * @return array{path: string, thumb_path: string|null}
     */
    public function storeOptimized(UploadedFile $file, string $directory, string $disk = 'public'): array
    {
        if (!extension_loaded('gd')) {
            $path = $file->store($directory, $disk);

            return ['path' => $path, 'thumb_path' => null];
        }

        $extension = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        if (!in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $extension = 'jpg';
        }

        $filename = uniqid('img_', true).'.'.$extension;
        $thumbFilename = uniqid('thumb_', true).'.'.$extension;
        $path = trim($directory, '/').'/'.$filename;
        $thumbPath = trim($directory, '/').'/thumbs/'.$thumbFilename;

        $source = $this->createImageResource($file->getRealPath(), $extension);
        if (!$source) {
            throw new RuntimeException('Unable to process uploaded image.');
        }

        $optimized = $this->resizeResource($source, self::MAX_WIDTH);
        $this->writeImageResource($optimized, $extension, $disk, $path);
        imagedestroy($optimized);
        imagedestroy($source);

        $thumbSource = $this->createImageResource(Storage::disk($disk)->path($path), $extension);
        if ($thumbSource) {
            $thumb = $this->resizeResource($thumbSource, self::THUMB_WIDTH);
            $this->writeImageResource($thumb, $extension, $disk, $thumbPath);
            imagedestroy($thumb);
            imagedestroy($thumbSource);
        } else {
            $thumbPath = null;
        }

        return ['path' => $path, 'thumb_path' => $thumbPath];
    }

    /**
     * @return resource|\GdImage|false
     */
    private function createImageResource(string $path, string $extension)
    {
        return match ($extension) {
            'png' => @imagecreatefrompng($path),
            'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => @imagecreatefromjpeg($path),
        };
    }

    /**
     * @param  resource|\GdImage  $source
     * @return resource|\GdImage
     */
    private function resizeResource($source, int $maxWidth)
    {
        $width = imagesx($source);
        $height = imagesy($source);

        if ($width <= $maxWidth) {
            $canvas = imagecreatetruecolor($width, $height);
            imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);

            return $canvas;
        }

        $newWidth = $maxWidth;
        $newHeight = (int) round($height * ($maxWidth / $width));
        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $canvas;
    }

    /**
     * @param  resource|\GdImage  $image
     */
    private function writeImageResource($image, string $extension, string $disk, string $path): void
    {
        $fullPath = Storage::disk($disk)->path($path);
        $directory = dirname($fullPath);
        if (!is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        match ($extension) {
            'png' => imagepng($image, $fullPath, 6),
            'webp' => function_exists('imagewebp') ? imagewebp($image, $fullPath, self::JPEG_QUALITY) : imagejpeg($image, $fullPath, self::JPEG_QUALITY),
            default => imagejpeg($image, $fullPath, self::JPEG_QUALITY),
        };
    }
}
