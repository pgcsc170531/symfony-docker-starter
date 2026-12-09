<?php

namespace App\Service\Branding;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Turns an uploaded school logo into a repeating watermark tile for the report card.
 *
 * The card carries the logo twice: small in the masthead, and as a **tiny
 * repeating outline** across the whole page — a security texture rather than a
 * big stamp that fights the subject table. The tile is generated from the upload,
 * so it follows a logo change without a settings switch.
 *
 * The outline is produced with GD's edge filter: the solid badge becomes thin
 * grey contours on a transparent background. That survives being printed at
 * ~24 mm across and, unlike a filled image, never competes with the marks.
 *
 * ⚠️ Dompdf cannot read SVG uploads. For an SVG logo the service returns null and
 * the template falls back to a typed school-name pattern — the card still has a
 * security texture, it is just made of words.
 */
final class LogoWatermark
{
    /** Source is inspected at this size; the printed tile is much smaller. */
    private const MAX_SOURCE_PIXELS = 700;

    /** The tile repeats at ~25 mm on A4 (96 px at 96 dpi). */
    private const TILE_PIXELS = 96;

    private readonly string $logoDir;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        string $projectDir,
    ) {
        $this->logoDir = rtrim($projectDir, '/') . '/public/uploads/logos';
    }

    /**
     * The filename (inside `/public/uploads/logos`) of the watermark generated
     * from this logo. Generates it on first use; null when the upload is SVG or
     * unreadable.
     */
    public function filenameFor(?string $logoFilename): ?string
    {
        $logoFilename = $this->clean($logoFilename);
        if ($logoFilename === null) {
            return null;
        }

        $source = $this->logoDir . '/' . $logoFilename;
        if (!is_file($source)) {
            return null;
        }

        // Versioned so a change to the outline algorithm never reuses an old tile.
        $watermark = pathinfo($logoFilename, PATHINFO_FILENAME) . '-watermark-v8.png';
        $target = $this->logoDir . '/' . $watermark;

        if (is_file($target) && filemtime($target) >= filemtime($source)) {
            return $watermark;
        }

        return $this->generate($source, $target) ? $watermark : null;
    }

    private function clean(?string $logoFilename): ?string
    {
        $logoFilename = $logoFilename === null ? '' : basename(trim($logoFilename));

        return $logoFilename === '' ? null : $logoFilename;
    }

    private function generate(string $source, string $target): bool
    {
        $info = @getimagesize($source);
        if (!is_array($info)) {
            return false;
        }

        $image = match ($info['mime'] ?? '') {
            'image/png' => @imagecreatefrompng($source),
            'image/jpeg' => @imagecreatefromjpeg($source),
            'image/gif' => @imagecreatefromgif($source),
            'image/webp' => @imagecreatefromwebp($source),
            default => null,
        };

        if (!$image instanceof \GdImage) {
            return false;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        if ($width < 1 || $height < 1) {
            imagedestroy($image);

            return false;
        }

        $scale = min(1.0, self::MAX_SOURCE_PIXELS / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($w, $h);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 255, 255, 255, 127));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $width, $height);
        imagefilter($canvas, IMG_FILTER_GRAYSCALE);

        // The edge filter leaves a flat ~#7F7F7F background; only the brighter
        // contours above that floor are kept, so a filled badge becomes line art.
        $edge = imagecreatetruecolor($w, $h);
        imagecopy($edge, $canvas, 0, 0, 0, 0, $w, $h);
        imagefilter($edge, IMG_FILTER_EDGEDETECT);

        $outline = imagecreatetruecolor($w, $h);
        imagealphablending($outline, false);
        imagesavealpha($outline, true);
        imagefill($outline, 0, 0, imagecolorallocatealpha($outline, 255, 255, 255, 127));

        for ($x = 0; $x < $w; $x++) {
            for ($y = 0; $y < $h; $y++) {
                $value = imagecolorat($edge, $x, $y) & 0xFF;
                if ($value < 170) {
                    continue;
                }

                // ~0–17 % opacity in a light grey-blue: one step softer than v7.
                $alpha = 127 - min(22, (int) round(($value - 170) * 0.27));
                imagesetpixel($outline, $x, $y, imagecolorallocatealpha($outline, 120, 136, 156, $alpha));
            }
        }

        $tile = imagecreatetruecolor(self::TILE_PIXELS, self::TILE_PIXELS);
        imagealphablending($tile, false);
        imagesavealpha($tile, true);
        imagefill($tile, 0, 0, imagecolorallocatealpha($tile, 255, 255, 255, 127));

        $fit = min(self::TILE_PIXELS / $w, self::TILE_PIXELS / $h) * 0.9;
        $tw = max(1, (int) round($w * $fit));
        $th = max(1, (int) round($h * $fit));
        imagecopyresampled(
            $tile,
            $outline,
            (int) round((self::TILE_PIXELS - $tw) / 2),
            (int) round((self::TILE_PIXELS - $th) / 2),
            0,
            0,
            $tw,
            $th,
            $w,
            $h
        );

        $ok = @imagepng($tile, $target, 6);

        imagedestroy($tile);
        imagedestroy($outline);
        imagedestroy($edge);
        imagedestroy($canvas);
        imagedestroy($image);

        if (!$ok) {
            return false;
        }

        // The generated file is served from the same public folder as the logo.
        @chmod($target, 0664);

        return true;
    }
}
