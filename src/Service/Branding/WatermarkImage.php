<?php

namespace App\Service\Branding;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The school's own watermark image, faded once at upload time.
 *
 * Dompdf's CSS support stops well short of `opacity`, and a full-strength
 * watermark behind printed marks makes a card unreadable — so the fade is baked
 * into the pixels here, once, instead of being asked of the renderer at print
 * time. The file this returns is already the faint version: whatever draws it
 * cannot accidentally draw it dark.
 *
 * Every pixel keeps its original alpha and has its opacity scaled to
 * {@see self::OPACITY}; a transparent PNG therefore stays transparent, and a
 * photo does not become a grey rectangle.
 */
final class WatermarkImage
{
    public const DIRECTORY = 'uploads/watermarks';

    /** How much of the original image survives the fade. */
    private const OPACITY = 0.14;

    /** Bigger than the sheet needs, small enough to embed in every PDF. */
    private const MAX_WIDTH = 1600;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private string $projectDir,
    ) {
    }

    /**
     * Save an uploaded picture as a faded PNG and return its filename, or null
     * when GD cannot read the upload (a corrupt file, an exotic format).
     */
    public function store(UploadedFile $file): ?string
    {
        $contents = @file_get_contents($file->getPathname());
        if ($contents === false) {
            return null;
        }

        $source = @imagecreatefromstring($contents);
        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        if ($width < 1 || $height < 1) {
            imagedestroy($source);

            return null;
        }

        $scale = $width > self::MAX_WIDTH ? self::MAX_WIDTH / $width : 1.0;
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $faded = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($faded, false);
        imagesavealpha($faded, true);
        imagefilledrectangle($faded, 0, 0, $targetWidth, $targetHeight, imagecolorallocatealpha($faded, 255, 255, 255, 127));
        imagecopyresampled($faded, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($source);

        for ($y = 0; $y < $targetHeight; $y++) {
            for ($x = 0; $x < $targetWidth; $x++) {
                $rgba = imagecolorat($faded, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                $scaled = 127 - (int) round((127 - $alpha) * self::OPACITY);
                if ($scaled !== $alpha) {
                    imagesetpixel($faded, $x, $y, ($rgba & 0xFFFFFF) | (max(0, min(127, $scaled)) << 24));
                }
            }
        }

        $directory = $this->projectDir.'/public/'.self::DIRECTORY;
        if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
            imagedestroy($faded);

            return null;
        }

        $filename = 'wm-'.bin2hex(random_bytes(8)).'.png';
        $written = imagepng($faded, $directory.'/'.$filename);
        imagedestroy($faded);

        return $written ? $filename : null;
    }

    /** A stored watermark, or null when the file has gone (restore, re-upload, cleanup). */
    public function path(?string $filename): ?string
    {
        $filename = trim((string) $filename);
        if ($filename === '' || str_contains($filename, '..') || str_contains($filename, '/') || str_contains($filename, '\\')) {
            return null;
        }

        $path = $this->projectDir.'/public/'.self::DIRECTORY.'/'.$filename;

        return is_file($path) ? $path : null;
    }

    public function delete(?string $filename): void
    {
        $path = $this->path($filename);
        if ($path !== null) {
            @unlink($path);
        }
    }
}
