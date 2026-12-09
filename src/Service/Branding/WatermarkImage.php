<?php

namespace App\Service\Branding;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * The school's own watermark image, faded once at upload time.
 *
 * Dompdf's CSS support stops well short of `opacity`, so the fade is baked into
 * the pixels here, once, instead of being asked of the renderer at print time.
 * The file this returns is already the faint version: whatever draws it cannot
 * accidentally draw it dark.
 *
 * **The paper is knocked out.** A watermark is almost always a picture exported
 * on a white background (a crest render, a photo, a logo on a card). Fading that
 * as a whole leaves a faint *rectangle* over the marks — a veil, not a
 * watermark. So near-white pixels become fully transparent and the subject lands
 * on the page on its own. The ramp between "still paper" and "still subject" is
 * soft, so a drop shadow or an anti-aliased edge does not turn into a hard
 * cut-out. Nothing else is ever drawn behind a card: no uploaded picture means
 * no watermark at all.
 */
final class WatermarkImage
{
    public const DIRECTORY = 'uploads/watermarks';

    /** How much of the original image survives the fade — the requested 45%. */
    private const OPACITY = 0.45;

    /** Bigger than the sheet needs, small enough to embed in every PDF. */
    private const MAX_WIDTH = 1600;

    /** GD alpha: 127 is fully transparent. */
    private const CLEAR = 127;

    /** At or above this lightness a pixel is paper; at or below it, subject. */
    private const PAPER_MIN = 250;
    private const PAPER_MAX = 236;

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
                $current = ($rgba >> 24) & 0x7F;

                // Already transparent (a cut-out, a soft edge): leave it alone
                // rather than painting over someone's own transparency.
                if ($current >= self::CLEAR - 4) {
                    continue;
                }

                $lightness = min(($rgba >> 16) & 0xFF, ($rgba >> 8) & 0xFF, $rgba & 0xFF);
                $subject = self::CLEAR - (int) round(self::CLEAR * self::OPACITY);

                if ($lightness >= self::PAPER_MIN) {
                    $target = self::CLEAR;
                } elseif ($lightness <= self::PAPER_MAX) {
                    $target = $subject;
                } else {
                    $t = ($lightness - self::PAPER_MAX) / (self::PAPER_MIN - self::PAPER_MAX);
                    $target = (int) round($subject + $t * (self::CLEAR - $subject));
                }

                imagesetpixel($faded, $x, $y, ($rgba & 0xFFFFFF) | (max(0, min(127, $target)) << 24));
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
