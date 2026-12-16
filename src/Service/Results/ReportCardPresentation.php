<?php

namespace App\Service\Results;

use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\School;

/**
 * The school's answers about how a report card looks, resolved per pupil.
 *
 * Three questions, three different kinds of answer:
 *
 *   • **Position** is a policy that changes by class level — many schools print
 *     a rank for JSS 2 and refuse to print one for Nursery 1. The school sets a
 *     mode; this service decides what that mode means for one classroom.
 *   • **Layout** is a taste, one answer for the whole school.
 *   • **Watermark** is not a choice at all: a school that has uploaded a logo
 *     gets that logo behind the marks, generated once as a faint asset.
 *
 * Deliberately dependency-free: it reads the School entity and the classroom's
 * YearGroup, so the report sheet builder, the PDF renderer and the settings
 * screen cannot disagree about whether a position is allowed.
 *
 * ⚠️ Level detection is heuristic on purpose. `year_group.level` is free text
 * ("Nursery", "Primary", "Secondary") and many schools leave it blank, so the
 * group name and the class name are read too. An unrecognised class is treated
 * as *not* nursery/primary — a school that meant to hide a rank must say so,
 * and a wrong belief that a card is hidden is worse than printing one.
 */
final class ReportCardPresentation
{
    public const LEVEL_NURSERY = 'nursery';
    public const LEVEL_PRIMARY = 'primary';
    public const LEVEL_SECONDARY = 'secondary';
    public const LEVEL_UNKNOWN = '';

    /** @return array<string, string> choice labels for the settings form */
    public static function positionModes(): array
    {
        return [
            'Show in every class' => School::REPORT_POSITION_ALWAYS,
            'Hide for Nursery / Early Years' => School::REPORT_POSITION_HIDE_NURSERY,
            'Hide for Nursery and Primary' => School::REPORT_POSITION_HIDE_NURSERY_PRIMARY,
            'Never show' => School::REPORT_POSITION_NEVER,
        ];
    }

    /** @return array<string, string> */
    public static function layouts(): array
    {
        return [
            'Classic — full subject grid with every CA column' => School::REPORT_LAYOUT_CLASSIC,
            'Compact — subject, total, grade and remark only' => School::REPORT_LAYOUT_COMPACT,
        ];
    }

    /** @return array<string, string> */
    public static function attendanceModes(): array
    {
        return [
            'Registers — days school opened, present, absent, rate' => School::REPORT_ATTENDANCE_REGISTER,
            'Manual totals — teacher enters days present and absent (×2 sessions)' => School::REPORT_ATTENDANCE_MANUAL,
            'Days in the term — how many school days the term held' => School::REPORT_ATTENDANCE_SCHOOL_DAYS,
            'Nothing — leave attendance off the card' => School::REPORT_ATTENDANCE_OFF,
        ];
    }

    public function positionMode(?School $school): string
    {
        return $school?->getReportPositionMode() ?? School::REPORT_POSITION_ALWAYS;
    }

    /**
     * May a class position be printed for this pupil's class?
     *
     * Two answers have to agree: the school's master switch (on unless the
     * admin turned it off) and the level rule. An unknown level never hides
     * anything: the "hide" modes are opt-in and must match a recognisable
     * Nursery/Primary class to take effect.
     */
    public function showsPosition(?School $school, ?Classroom $classroom): bool
    {
        if ($school !== null && !$school->isReportShowPosition()) {
            return false;
        }

        return match ($this->positionMode($school)) {
            School::REPORT_POSITION_NEVER => false,
            School::REPORT_POSITION_HIDE_NURSERY => $this->level($classroom) !== self::LEVEL_NURSERY,
            School::REPORT_POSITION_HIDE_NURSERY_PRIMARY => !in_array(
                $this->level($classroom),
                [self::LEVEL_NURSERY, self::LEVEL_PRIMARY],
                true
            ),
            default => true,
        };
    }

    /**
     * The stage a classroom belongs to, from its year group first and its name
     * second. Empty string when nothing recognisable is set.
     */
    public function level(?Classroom $classroom): string
    {
        if ($classroom === null) {
            return self::LEVEL_UNKNOWN;
        }

        $group = $classroom->getYearGroup();
        $haystack = mb_strtolower(trim(implode(' ', array_filter([
            $group?->getLevel(),
            $group?->getName(),
            $classroom->getName(),
        ]))));

        if ($haystack === '') {
            return self::LEVEL_UNKNOWN;
        }

        if (preg_match('/\b(nursery|pre-?school|creche|kindergarten|early years|playgroup|prep)\b/', $haystack)) {
            return self::LEVEL_NURSERY;
        }

        // "Basic 7–9" is junior secondary; check before the primary "basic 1–6".
        if (preg_match('/\bbasic\s*[7-9]\b/', $haystack)
            || preg_match('/\b(secondary|senior|junior|high school|jss|sss)\b/', $haystack)
            || preg_match('/\bss[1-3]\b/', $haystack)) {
            return self::LEVEL_SECONDARY;
        }

        if (preg_match('/\b(primary|pry|elementary)\b/', $haystack)
            || preg_match('/\bbasic\s*[1-6]\b/', $haystack)) {
            return self::LEVEL_PRIMARY;
        }

        return self::LEVEL_UNKNOWN;
    }

    public function layout(?School $school): string
    {
        return $school?->getReportLayout() ?? School::REPORT_LAYOUT_CLASSIC;
    }

    public function attendanceMode(?School $school): string
    {
        return $school?->getReportAttendanceMode() ?? School::REPORT_ATTENDANCE_REGISTER;
    }

    /**
     * A card is watermark-free unless the school uploaded a picture for it.
     *
     * A logo is a letterhead mark, not a watermark: the card used to tile its
     * outline behind the marks, and that is gone (9 Dec 2026). Nothing else is
     * drawn behind a card, so `true` here means exactly "there is an uploaded
     * watermark image on disk".
     */
    public function hasWatermark(?School $school): bool
    {
        return $school !== null && $school->getReportWatermarkFilename() !== null;
    }

    /**
     * Everything a template needs, in one array. Put on the report sheet so the
     * screen, the share page and the PDF read the same answers.
     *
     * @return array{show_position: bool, level: string, layout: string, watermark: bool, position_mode: string, attendance_mode: string}
     */
    public function forClassroom(?School $school, ?Classroom $classroom): array
    {
        return [
            'show_position' => $this->showsPosition($school, $classroom),
            'level' => $this->level($classroom),
            'layout' => $this->layout($school),
            'watermark' => $this->hasWatermark($school),
            'position_mode' => $this->positionMode($school),
            'attendance_mode' => $this->attendanceMode($school),
        ];
    }
}
