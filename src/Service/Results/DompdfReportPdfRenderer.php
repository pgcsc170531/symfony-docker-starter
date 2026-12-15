<?php

namespace App\Service\Results;

use App\Entity\Tenant\School;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\Term;
use App\Service\Branding\WatermarkImage;
use App\Service\Pdf\A4PdfRenderer;
use App\Service\Pdf\QrCodeRenderer;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Dompdf implementation of the report-card renderer.
 *
 * The PDF deliberately does **not** reuse the screen template: the screen uses
 * Tailwind utilities with flex/grid, which Dompdf cannot lay out. The print
 * template is plain CSS and tables, and it can be rendered with no network access
 * (Dompdf ships DejaVu Sans/Serif, and the logo is embedded as a data URI).
 *
 * Paper, fonts and page geometry come from {@see A4PdfRenderer} — the report card
 * must be the same physical size as every other document the school prints.
 */
final class DompdfReportPdfRenderer implements ReportPdfRendererInterface
{
    /** @var array<string, array{data: string, width: float, height: float}|null> */
    private array $signatureCache = [];

    public function __construct(
        private A4PdfRenderer $pdf,
        private ReportVerificationService $verifications,
        private QrCodeRenderer $qr,
        private UrlGeneratorInterface $urls,
        private WatermarkImage $uploadedWatermarks,
    ) {
    }

    public function render(array $sheet): string
    {
        return $this->pdf->render($this->templateFor($sheet), $this->context($sheet));
    }

    /**
     * A whole class in one PDF, one card per page. Each page is built from the
     * same per-pupil context as the single card, so the class set and the copy a
     * parent receives can never disagree.
     *
     * @param list<array<string, mixed>> $sheets
     */
    public function renderClass(array $sheets): string
    {
        if ($sheets === []) {
            throw new \InvalidArgumentException('A class PDF needs at least one report card.');
        }

        return $this->pdf->render($this->classTemplateFor($sheets), $this->classContext($sheets));
    }

    /**
     * @param list<array<string, mixed>> $sheets
     */
    public function classTemplateFor(array $sheets): string
    {
        $first = $sheets[0] ?? null;
        $layout = is_array($first)
            ? ($first['presentation']['layout'] ?? School::REPORT_LAYOUT_CLASSIC)
            : School::REPORT_LAYOUT_CLASSIC;

        return $layout === School::REPORT_LAYOUT_COMPACT
            ? 'tenant/reports/pdf/class.compact.pdf.twig'
            : 'tenant/reports/pdf/class.pdf.twig';
    }

    /**
     * @param list<array<string, mixed>> $sheets
     * @return array<string, mixed>
     */
    public function classContext(array $sheets): array
    {
        $cards = array_map(fn (array $sheet): array => $this->context($sheet), array_values($sheets));
        $first = $cards[0]['sheet'] ?? null;
        $school = $first['school'] ?? null;

        return [
            'cards' => $cards,
            'school' => $school,
            'centreWatermark' => $this->centreWatermark($school),
        ];
    }

    /**
     * The layout is the school's choice, resolved once on the sheet by
     * ResultSheetBuilder. Both templates share the masthead, the paper size and
     * the verification footer; only the middle of the page differs.
     *
     * @param array<string, mixed> $sheet
     */
    public function templateFor(array $sheet): string
    {
        $layout = $sheet['presentation']['layout'] ?? School::REPORT_LAYOUT_CLASSIC;

        return $layout === School::REPORT_LAYOUT_COMPACT
            ? 'tenant/reports/pdf/card.compact.pdf.twig'
            : 'tenant/reports/pdf/card.pdf.twig';
    }

    /**
     * @param array<string, mixed> $sheet
     * @return array<string, mixed>
     */
    public function context(array $sheet): array
    {
        $school = $sheet['school'] ?? null;

        return [
            'sheet' => $sheet,
            'term' => $sheet['term'] ?? null,
            'logo' => $this->pdf->uploadedImageDataUri($school?->getLogoFilename()),
            // The head of section's signature, uploaded on the school profile
            // (SettingsController writes it to uploads/signatures — not the logo
            // directory), with the size it should be drawn at: Dompdf ignores
            // max-width on an image and would print it at its natural pixels.
            'signature' => $this->signatureBlock($school),
            'centreWatermark' => $this->centreWatermark($school),
            'verification' => $this->verification($sheet['student'] ?? null, $sheet['term'] ?? null),
        ];
    }

    /**
     * The signature picture plus the size to draw it at, fitted to the remark
     * column (about 30pt tall, never wider than 100pt). Null when the school has
     * not uploaded one — the card simply signs by name.
     *
     * @return array{data: string, width: float, height: float}|null
     */
    private function signatureBlock(?School $school): ?array
    {
        $filename = $school?->getPrincipalSignatureFilename();
        if ($filename === null) {
            return null;
        }

        if (array_key_exists($filename, $this->signatureCache)) {
            return $this->signatureCache[$filename];
        }

        $data = $this->pdf->uploadedImageDataUri($filename, 'uploads/signatures');
        $size = $this->pdf->uploadedImageSize($filename, 'uploads/signatures');

        if ($data === null || $size === null) {
            return $this->signatureCache[$filename] = null;
        }

        $data = $this->emboldenSignature($data);

        $maxWidth = 62.0;
        $maxHeight = 18.0;
        $scale = min($maxWidth / $size['width'], $maxHeight / $size['height']);

        return $this->signatureCache[$filename] = [
            'data' => $data,
            'width' => round($size['width'] * $scale, 1),
            'height' => round($size['height'] * $scale, 1),
        ];
    }

    /**
     * Thicken the strokes of an uploaded signature.
     *
     * A scan or phone picture carries a signature a few pixels wide; drawn at
     * 18pt tall that stroke falls below a printed pixel and lands as a faint
     * grey hairline. A separable max filter (dilate the dark ink) widens the
     * stroke before Dompdf downsamples it, and turns the picture into black ink
     * on a transparent ground so it sits cleanly over the watermark.
     */
    private function emboldenSignature(string $dataUri): string
    {
        if (
            !function_exists('imagecreatefromstring')
            || !preg_match('#^data:image/[^;]+;base64,(.+)$#', $dataUri, $m)
        ) {
            return $dataUri;
        }

        $binary = base64_decode($m[1], true);
        $src = $binary !== false ? @imagecreatefromstring($binary) : false;
        if ($src === false) {
            return $dataUri;
        }

        $w = imagesx($src);
        $h = imagesy($src);
        $mask = [];
        for ($y = 0; $y < $h; ++$y) {
            $row = [];
            for ($x = 0; $x < $w; ++$x) {
                $c = imagecolorat($src, $x, $y);
                $alpha = ($c >> 24) & 0x7F;
                $r = ($c >> 16) & 0xFF;
                $g = ($c >> 8) & 0xFF;
                $b = $c & 0xFF;
                $lum = ($r * 299 + $g * 587 + $b * 114) / 1000;
                $row[] = $alpha < 80 && $lum < 170;
            }
            $mask[] = $row;
        }
        imagedestroy($src);

        $radius = max(1, (int) round($w / 200));

        // Horizontal pass: mark every pixel within $radius of ink in its row.
        $horizontal = [];
        for ($y = 0; $y < $h; ++$y) {
            $row = array_fill(0, $w, false);
            for ($x = 0; $x < $w; ++$x) {
                if (!$mask[$y][$x]) {
                    continue;
                }
                $x0 = max(0, $x - $radius);
                $x1 = min($w - 1, $x + $radius);
                for ($i = $x0; $i <= $x1; ++$i) {
                    $row[$i] = true;
                }
            }
            $horizontal[] = $row;
        }

        // Vertical pass: expand those marks into the output mask.
        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        $clear = imagecolorallocatealpha($out, 0, 0, 0, 127);
        $ink = imagecolorallocatealpha($out, 17, 24, 39, 0);
        imagefill($out, 0, 0, $clear);

        for ($x = 0; $x < $w; ++$x) {
            for ($y = 0; $y < $h; ++$y) {
                if (!$horizontal[$y][$x]) {
                    continue;
                }
                $y0 = max(0, $y - $radius);
                $y1 = min($h - 1, $y + $radius);
                for ($j = $y0; $j <= $y1; ++$j) {
                    imagesetpixel($out, $x, $j, $ink);
                }
            }
        }

        ob_start();
        imagepng($out);
        $png = (string) ob_get_clean();
        imagedestroy($out);

        return 'data:image/png;base64,'.base64_encode($png);
    }

    /**
     * The school's own watermark picture, faded at upload time
     * (App\Service\Branding\WatermarkImage) and embedded so the PDF stays
     * self-contained.
     *
     * Null is the normal case: a card is watermark-free unless the school
     * uploaded a picture for it.
     */
    private function centreWatermark(?School $school): ?string
    {
        $filename = $school?->getReportWatermarkFilename();

        if ($filename === null || $this->uploadedWatermarks->path($filename) === null) {
            return null;
        }

        return $this->pdf->uploadedImageDataUri($filename, WatermarkImage::DIRECTORY);
    }

    /**
     * @return array{code: string, url: string, qr: string}|null
     */
    private function verification(?Student $student, ?Term $term): ?array
    {
        if (!$student || !$term) {
            return null;
        }

        $code = $this->verifications->codeFor($student, $term);
        $url = $this->urls->generate(
            'app_tenant_verify',
            ['code' => $code],
            UrlGeneratorInterface::ABSOLUTE_URL
        );

        return ['code' => $code, 'url' => $url, 'qr' => $this->qr->dataUri($url)];
    }
}
