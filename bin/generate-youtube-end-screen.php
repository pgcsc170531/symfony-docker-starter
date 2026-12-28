<?php

/**
 * Draws the YouTube end screen for the Edus advert.
 *
 *     php bin/generate-youtube-end-screen.php
 *
 * Output: public/images/brand/youtube-end-screen.png — 1920 × 1080 (16:9, the
 * largest frame the player draws), under 2 MB.
 *
 * YouTube's end-screen elements (subscribe, "watch next", a link) are placed on
 * top of the last 5–20 seconds of the video, so the brand sits in the LEFT
 * column and the right half is left clear for those elements. Keep the maker
 * line above the last 80 px — the player's progress bar lives there.
 *
 * Same language as the advert's end card (A-21) and the OG image: ink field,
 * accent glow, serif wordmark closed with an accent full stop.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$output = $root . '/public/images/brand/youtube-end-screen.png';

$width = 1920;
$height = 1080;

$fontDir = $root . '/vendor/dompdf/dompdf/lib/fonts/';
$sansBold = $fontDir . 'DejaVuSans-Bold.ttf';
$sans = $fontDir . 'DejaVuSans.ttf';
$serifBold = $fontDir . 'DejaVuSerif-Bold.ttf';

foreach ([$sansBold, $sans, $serifBold] as $font) {
    if (!is_file($font)) {
        fwrite(STDERR, "Missing font: {$font}\n");
        exit(1);
    }
}

$image = imagecreatetruecolor($width, $height);

$cnv = static function (int $r, int $g, int $b) use ($image): int {
    return (int) imagecolorallocate($image, $r, $g, $b);
};
$ink900 = $cnv(17, 24, 39);      // #111827
$ink400 = $cnv(156, 163, 175);   // #9CA3AF
$ink300 = $cnv(209, 213, 219);   // #D1D5DB
$white = $cnv(255, 255, 255);
$accent = $cnv(37, 99, 235);     // #2563EB

imagefilledrectangle($image, 0, 0, $width, $height, $ink900);

// Soft accent glow, top left — the same "light from above" as the video.
for ($i = 0; $i < 30; $i++) {
    $radius = 460 - ($i * 14);
    $alpha = min(127, 100 + $i);
    imagefilledellipse(
        $image,
        210,
        60,
        $radius * 2,
        $radius * 2,
        imagecolorallocatealpha($image, 37, 99, 235, $alpha)
    );
}

// Accent edge.
imagefilledrectangle($image, 0, 0, 16, $height, $accent);

$x = 120;

// Wordmark — serif, bold, closed with an accent full stop.
$markSize = 132;
imagettftext($image, $markSize, 0, $x, 330, $white, $serifBold, 'Edus');
$box = imagettfbbox($markSize, 0, $serifBold, 'Edus');
$dotR = 15;
imagefilledellipse(
    $image,
    $x + (int) ($box[2] - $box[0]) + 40,
    330 - 22,
    $dotR * 2,
    $dotR * 2,
    $accent
);

imagettftext($image, 46, 0, $x, 430, $ink300, $sans, 'The school operating system');
imagefilledrectangle($image, $x, 490, $x + 150, 496, $accent);

// The promise, on the left where the end-screen elements never go.
imagettftext($image, 46, 0, $x, 596, $white, $sans, 'Pupils, fees, results,');
imagettftext($image, 46, 0, $x, 662, $white, $sans, 'parents and staff — in one place.');

// Call to action.
$cta = 'Try a Term';
$ctaSize = 48;
$pb = imagettfbbox($ctaSize, 0, $sansBold, $cta);
$padX = 52;
$pillW = (int) ($pb[2] - $pb[0]) + ($padX * 2);
$pillH = 108;
$pillX = $x;
$pillY = 742;
imagefilledrectangle($image, $pillX, $pillY, $pillX + $pillW, $pillY + $pillH, $accent);
imagefilledellipse($image, $pillX, $pillY + (int) ($pillH / 2), $pillH, $pillH, $accent);
imagefilledellipse($image, $pillX + $pillW, $pillY + (int) ($pillH / 2), $pillH, $pillH, $accent);
imagettftext($image, $ctaSize, 0, $pillX + $padX, $pillY + 70, $white, $sansBold, $cta);

// Domain beside the pill.
imagettftext($image, 48, 0, $pillX + $pillW + 44, $pillY + 70, $white, $sansBold, 'edus.ng');

// Maker line — the other side of the same footer row, as on the site.
imagettftext($image, 28, 0, $x, 950, $ink400, $sans, "Powered by Mu'ammil Web Services Limited");

if (!imagepng($image, $output, 9)) {
    fwrite(STDERR, "Could not write {$output}\n");
    exit(1);
}

imagedestroy($image);

printf(
    "Wrote %s (%d × %d, %s)\n",
    $output,
    $width,
    $height,
    number_format(filesize($output) / 1024, 1) . ' KB'
);
