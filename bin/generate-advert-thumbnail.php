<?php

/**
 * Composes the YouTube thumbnail for the Edus advert.
 *
 *     php bin/generate-advert-thumbnail.php [path-to-screenshot]
 *
 * Input : var/advert/dashboard-main-scrolled.png — the <main> column of the
 *         demo proprietor dashboard, 2× device scale, no cursor, no wrapper.
 * Output: public/images/brand/advert-thumbnail.png — 1280 × 720, the 16:9 size
 *         YouTube asks for (well under its 2 MB limit).
 *
 * Layout: dark ink canvas with the accent glow, the headline on the left and the
 * dashboard card on the right. The sidebar is deliberately not in the shot —
 * it carries its own Edus. wordmark and would fight with the one we draw.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$shot = $argv[1] ?? $root . '/var/advert/dashboard-main-scrolled.png';
$output = $root . '/public/images/brand/advert-thumbnail.png';

$width = 1280;
$height = 720;

if (!is_file($shot)) {
    fwrite(STDERR, "Missing screenshot: {$shot}\n");
    fwrite(STDERR, "Capture it first: Playwright, 1440 × 900 @2x, /dashboard, <main>.screenshot().\n");
    exit(1);
}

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
$ink300 = $cnv(209, 213, 219);   // #D1D5DB
$white = $cnv(255, 255, 255);
$accent = $cnv(37, 99, 235);     // #2563EB

imagefilledrectangle($image, 0, 0, $width, $height, $ink900);

// Soft accent glow, top left — the same "light from above" as the OG image.
for ($i = 0; $i < 26; $i++) {
    $radius = 300 - ($i * 10);
    $alpha = min(127, 104 + $i);
    imagefilledellipse(
        $image,
        150,
        40,
        $radius * 2,
        $radius * 2,
        imagecolorallocatealpha($image, 37, 99, 235, $alpha)
    );
}

// Accent edge, identical to the site and the OG image.
imagefilledrectangle($image, 0, 0, 12, $height, $accent);

// ── The dashboard card, right ────────────────────────────────────────────────
$source = imagecreatefrompng($shot);
$sw = imagesx($source);
$sh = imagesy($source);
$cropTop = (int) round($sh * 0.105);       // start just above "Your work" — nothing half-cut
$cropH = (int) round($sh * 0.86) - $cropTop; // and the washed-out footer strip
$panelW = 760;
$panelH = (int) round($panelW * $cropH / $sw);
$panelX = 500;
$panelY = (int) round(($height - $panelH) / 2);

// A hairline edge so the white card reads as a card, not a hole in the canvas.
imagefilledrectangle(
    $image,
    $panelX - 2, $panelY - 2, $panelX + $panelW + 2, $panelY + $panelH + 2,
    $cnv(51, 65, 85)
);
imagecopyresampled(
    $image, $source,
    $panelX, $panelY, 0, $cropTop,
    $panelW, $panelH, $sw, $cropH
);
imagedestroy($source);

// ── The words, left ─────────────────────────────────────────────────────────
$textX = 56;
$maxTextW = $panelX - $textX - 46;

/** Largest size at which the string fits the column. */
$fit = static function (string $font, string $text, int $size, int $maxW): int {
    while ($size > 12) {
        $b = imagettfbbox($size, 0, $font, $text);
        if ((int) ($b[2] - $b[0]) <= $maxW) {
            break;
        }
        $size -= 1;
    }

    return $size;
};

// Wordmark — serif, bold, closed with an accent full stop.
$markSize = 54;
imagettftext($image, $markSize, 0, $textX, 132, $white, $serifBold, 'Edus');
$box = imagettfbbox($markSize, 0, $serifBold, 'Edus');
$dotR = 7;
imagefilledellipse(
    $image,
    $textX + (int) ($box[2] - $box[0]) + 16,
    132 - 10,
    $dotR * 2, $dotR * 2,
    $accent
);

// Headline — shrunk until both lines fit the column.
$headSize = 68;
do {
    $b1 = imagettfbbox($headSize, 0, $serifBold, 'One school.');
    $b2 = imagettfbbox($headSize, 0, $serifBold, 'One screen.');
    $widest = (int) max($b1[2] - $b1[0], $b2[2] - $b2[0]);
    if ($widest <= $maxTextW) {
        break;
    }
    $headSize -= 2;
} while ($headSize > 30);

$line2 = 268 + (int) ($headSize * 1.18);
imagettftext($image, $headSize, 0, $textX - 3, 268, $white, $serifBold, 'One school.');
imagettftext($image, $headSize, 0, $textX - 3, $line2, $white, $serifBold, 'One screen.');

$subY = $line2 + 62;
$sub1 = 'Pupils  ·  Fees  ·  Results  ·  Parents';
$sub2 = '762 pupils, 19 classes — demo school';
$subSize = min($fit($sans, $sub1, 22, $maxTextW), $fit($sans, $sub2, 22, $maxTextW));
imagettftext($image, $subSize, 0, $textX, $subY, $ink300, $sans, $sub1);
imagettftext($image, $subSize, 0, $textX, $subY + 34, $ink300, $sans, $sub2);

// Call to action pill.
$pillText = '4-minute tour';
$pillSize = 24;
$pb = imagettfbbox($pillSize, 0, $sansBold, $pillText);
$pillPad = 24;
$pillW = (int) ($pb[2] - $pb[0]) + ($pillPad * 2);
$pillH = 56;
$pillX = $textX;
$pillY = $subY + 62;
imagefilledrectangle($image, $pillX, $pillY, $pillX + $pillW, $pillY + $pillH, $accent);
imagefilledellipse($image, $pillX, $pillY + (int) ($pillH / 2), $pillH, $pillH, $accent);
imagefilledellipse($image, $pillX + $pillW, $pillY + (int) ($pillH / 2), $pillH, $pillH, $accent);
imagettftext($image, $pillSize, 0, $pillX + $pillPad, $pillY + 38, $white, $sansBold, $pillText);

// Domain, bottom left.
imagefilledrectangle($image, $textX, 652, $textX + 110, 656, $accent);
imagettftext($image, 24, 0, $textX, 698, $white, $sansBold, 'edus.ng');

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
