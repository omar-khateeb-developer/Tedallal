<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MenuImageOptimizer
{
    private const MAX_EDGE = 1200;
    private const WEBP_QUALITY = 80;

    public function store(UploadedFile $file): string
    {
        if (! function_exists('imagewebp') || ! function_exists('imagecreatefromstring')) {
            return $this->storeOriginal($file);
        }

        $realPath = $file->getRealPath();
        if (! is_string($realPath)) {
            return $this->storeOriginal($file);
        }

        $contents = file_get_contents($realPath);
        $source = $contents === false ? false : @imagecreatefromstring($contents);

        if ($source === false) {
            return $this->storeOriginal($file);
        }

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $scale = min(1, self::MAX_EDGE / max($sourceWidth, $sourceHeight));
        $targetWidth = max(1, (int) round($sourceWidth * $scale));
        $targetHeight = max(1, (int) round($sourceHeight * $scale));
        $target = @imagecreatetruecolor($targetWidth, $targetHeight);
        if ($target === false) {
            imagedestroy($source);

            return $this->storeOriginal($file);
        }

        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);

        ob_start();
        $encoded = imagewebp($target, null, self::WEBP_QUALITY);
        $webp = ob_get_clean();

        imagedestroy($source);
        imagedestroy($target);

        if (! $encoded || ! is_string($webp) || $webp === '') {
            return $this->storeOriginal($file);
        }

        $path = 'menu/' . Str::uuid() . '.webp';
        if (! Storage::disk('public')->put($path, $webp)) {
            throw new \RuntimeException('Unable to store optimized menu image.');
        }

        return '/storage/' . $path;
    }

    private function storeOriginal(UploadedFile $file): string
    {
        $path = $file->store('menu', 'public');
        if (! is_string($path) || $path === '') {
            throw new \RuntimeException('Unable to store menu image.');
        }

        return '/storage/' . $path;
    }
}
