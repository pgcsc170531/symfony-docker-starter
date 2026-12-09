<?php

namespace App\Service\Results;

/**
 * The PDF engine is swappable from day one.
 *
 * Dompdf is the v1 renderer (RESULT-CARD-DESIGN.md §8). If the design later needs
 * true flex/grid, a Gotenberg-backed implementation replaces this one class and
 * the print template keeps working with minor CSS changes.
 */
interface ReportPdfRendererInterface
{
    /**
     * @param array<string, mixed> $sheet the structure returned by ResultSheetBuilder::build()
     */
    public function render(array $sheet): string;

    /**
     * A whole class on paper: one report card per page, in the same layout the
     * school selected for the single card.
     *
     * @param list<array<string, mixed>> $sheets structures returned by ResultSheetBuilder::build()
     */
    public function renderClass(array $sheets): string;

    /**
     * The class print template selected by the school's layout.
     *
     * @param list<array<string, mixed>> $sheets
     */
    public function classTemplateFor(array $sheets): string;

    /**
     * The complete context for the class template: one card context per pupil.
     *
     * @param list<array<string, mixed>> $sheets
     * @return array<string, mixed>
     */
    public function classContext(array $sheets): array;

    /**
     * The print template the school's layout selects. Public so a `?format=html`
     * proof renders the exact same file the PDF is built from.
     *
     * @param array<string, mixed> $sheet
     */
    public function templateFor(array $sheet): string;

    /**
     * The complete template context — sheet, term, embedded logo, verification.
     * Built once, used by both the PDF and the HTML proof.
     *
     * @param array<string, mixed> $sheet
     * @return array<string, mixed>
     */
    public function context(array $sheet): array;
}
