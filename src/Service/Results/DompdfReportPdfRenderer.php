<?php

namespace App\Service\Results;

use App\Entity\Tenant\School;
use App\Entity\Tenant\Student;
use App\Entity\Tenant\Term;
use App\Service\Branding\LogoWatermark;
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
    public function __construct(
        private A4PdfRenderer $pdf,
        private ReportVerificationService $verifications,
        private QrCodeRenderer $qr,
        private UrlGeneratorInterface $urls,
        private LogoWatermark $watermarks,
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
            'watermark' => $this->watermark($school),
            'centreWatermark' => $this->centreWatermark($school),
            'showWatermark' => (bool) ($first['presentation']['watermark'] ?? false),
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
            'watermark' => $this->watermark($school),
            'centreWatermark' => $this->centreWatermark($school),
            'verification' => $this->verification($sheet['student'] ?? null, $sheet['term'] ?? null),
        ];
    }

    /**
     * The school's own watermark picture, faded once at upload time
     * (App\Service\Branding\WatermarkImage) and embedded so the PDF stays
     * self-contained.
     */
    private function centreWatermark(?School $school): ?string
    {
        $filename = $school?->getReportWatermarkFilename();

        if ($filename === null || $this->uploadedWatermarks->path($filename) === null) {
            return null;
        }

        return $this->pdf->uploadedImageDataUri($filename, WatermarkImage::DIRECTORY);
    }

    /** The generated faint mark, embedded so the PDF stays self-contained. */
    private function watermark(?School $school): ?string
    {
        $filename = $this->watermarks->filenameFor($school?->getLogoFilename());

        // Dompdf cannot read SVG; the service returns null for one and the card
        // prints without a watermark rather than silently losing it.
        return $filename === null ? null : $this->pdf->uploadedImageDataUri($filename);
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
