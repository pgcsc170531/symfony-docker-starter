<?php

namespace App\Tests\Service\Results;

use App\Entity\Tenant\Classroom;
use App\Entity\Tenant\School;
use App\Entity\Tenant\YearGroup;
use App\Service\Results\ReportCardPresentation;
use PHPUnit\Framework\TestCase;

/**
 * A school may withhold a class rank for its youngest pupils without losing
 * their marks. The rule is opt-in and level-based, so the failure this guards
 * against is a "hide" mode that silently swallows the rank of a JSS 3 class.
 */
final class ReportCardPresentationTest extends TestCase
{
    private ReportCardPresentation $presentation;

    protected function setUp(): void
    {
        $this->presentation = new ReportCardPresentation();
    }

    private function classroom(string $name, ?string $groupLevel = null, ?string $groupName = null): Classroom
    {
        $classroom = (new Classroom())->setName($name);

        if ($groupLevel !== null || $groupName !== null) {
            $group = new YearGroup();
            if ($groupName !== null) {
                $group->setName($groupName);
            }
            if ($groupLevel !== null) {
                $group->setLevel($groupLevel);
            }
            $classroom->setYearGroup($group);
        }

        return $classroom;
    }

    private function school(string $positionMode, string $layout = School::REPORT_LAYOUT_CLASSIC, ?string $logo = null): School
    {
        return (new School())
            ->setReportPositionMode($positionMode)
            ->setReportLayout($layout)
            ->setLogoFilename($logo);
    }

    public function testAlwaysShowsTheRankEverywhere(): void
    {
        $school = $this->school(School::REPORT_POSITION_ALWAYS);

        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('Nursery 1')));
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('Primary 4')));
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('JSS 2')));
    }

    public function testNeverHidesTheRankEverywhere(): void
    {
        $school = $this->school(School::REPORT_POSITION_NEVER);

        self::assertFalse($this->presentation->showsPosition($school, $this->classroom('JSS 2')));
        self::assertFalse($this->presentation->showsPosition($school, $this->classroom('Primary 1')));
    }

    public function testHideNurseryOnlyTakesTheYoungest(): void
    {
        $school = $this->school(School::REPORT_POSITION_HIDE_NURSERY);

        self::assertFalse($this->presentation->showsPosition($school, $this->classroom('Nursery 2')));
        self::assertFalse($this->presentation->showsPosition($school, $this->classroom('KG', 'Early Years')));
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('Primary 3')));
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('JSS 1')));
    }

    public function testHideNurseryAndPrimaryLeavesSecondaryAlone(): void
    {
        $school = $this->school(School::REPORT_POSITION_HIDE_NURSERY_PRIMARY);

        self::assertFalse($this->presentation->showsPosition($school, $this->classroom('Nursery 1')));
        self::assertFalse($this->presentation->showsPosition($school, $this->classroom('Primary 5')));
        self::assertFalse($this->presentation->showsPosition($school, $this->classroom('Basic 3')));
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('JSS 3')));
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('SS 2')));
        // "Basic 7" is the start of junior secondary in the 9-3-4 system.
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('Basic 7')));
    }

    public function testAnUnknownClassNeverHidesTheRank(): void
    {
        $school = $this->school(School::REPORT_POSITION_HIDE_NURSERY_PRIMARY);

        // No year group, no recognisable name: default to printing, because a
        // school that wanted it hidden would have named the class.
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('Alpha')));
        self::assertSame(ReportCardPresentation::LEVEL_UNKNOWN, $this->presentation->level($this->classroom('Alpha')));
    }

    public function testTheYearGroupLevelBeatsTheClassName(): void
    {
        $classroom = $this->classroom('Gold', 'Primary', 'Lower Basic');

        self::assertSame(ReportCardPresentation::LEVEL_PRIMARY, $this->presentation->level($classroom));
    }

    public function testAStoredGarbageModeDoesNotHideAnything(): void
    {
        $school = (new School())->setReportPositionMode('sideways');

        self::assertSame(School::REPORT_POSITION_ALWAYS, $school->getReportPositionMode());
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('Nursery 1')));
    }

    public function testLayoutComesFromTheSchool(): void
    {
        $compact = $this->school(School::REPORT_POSITION_HIDE_NURSERY_PRIMARY, School::REPORT_LAYOUT_COMPACT, 'school-logo.png');

        self::assertSame(School::REPORT_LAYOUT_COMPACT, $this->presentation->layout($compact));

        $sheet = $this->presentation->forClassroom($compact, $this->classroom('Primary 2'));
        self::assertFalse($sheet['show_position']);
        self::assertSame(School::REPORT_LAYOUT_COMPACT, $sheet['layout']);
        self::assertSame(ReportCardPresentation::LEVEL_PRIMARY, $sheet['level']);
    }

    /**
     * A logo is a letterhead mark, not a watermark. The card tiles nothing behind
     * its marks any more — the only thing that can appear there is a picture the
     * school uploaded for the purpose (9 Dec 2026).
     */
    public function testALogoAloneDoesNotWatermarkTheCard(): void
    {
        $school = $this->school(School::REPORT_POSITION_ALWAYS, School::REPORT_LAYOUT_CLASSIC, 'school-logo.png');

        self::assertFalse($this->presentation->hasWatermark($school));
        self::assertFalse($this->presentation->forClassroom($school, $this->classroom('JSS 1'))['watermark']);
    }

    public function testAnUploadedPictureDoesWatermarkTheCard(): void
    {
        $school = $this->school(School::REPORT_POSITION_ALWAYS)->setReportWatermarkFilename('wm-abc.png');

        self::assertTrue($this->presentation->hasWatermark($school));
        self::assertTrue($this->presentation->forClassroom($school, $this->classroom('JSS 1'))['watermark']);
    }

    public function testNoSchoolMeansNoWatermark(): void
    {
        self::assertFalse($this->presentation->hasWatermark(null));
    }

    public function testDefaultsWhenThereIsNoSchool(): void
    {
        $sheet = $this->presentation->forClassroom(null, $this->classroom('JSS 1'));

        self::assertTrue($sheet['show_position']);
        self::assertSame(School::REPORT_LAYOUT_CLASSIC, $sheet['layout']);
        self::assertFalse($sheet['watermark']);
        self::assertSame(School::REPORT_ATTENDANCE_REGISTER, $sheet['attendance_mode']);
    }

    /**
     * The switch is the admin's answer to "print a rank or not", and it beats a
     * mode that still says "always" — otherwise turning it off would do nothing
     * until somebody also changed a dropdown.
     */
    public function testTheMasterSwitchHidesTheRankEverywhere(): void
    {
        $school = $this->school(School::REPORT_POSITION_ALWAYS)->setReportShowPosition(false);

        self::assertFalse($this->presentation->showsPosition($school, $this->classroom('JSS 2')));
        self::assertFalse($this->presentation->showsPosition($school, $this->classroom('Primary 4')));
        self::assertFalse($this->presentation->forClassroom($school, $this->classroom('JSS 2'))['show_position']);
    }

    public function testPositionIsShownByDefault(): void
    {
        $school = (new School())->setReportPositionMode(School::REPORT_POSITION_ALWAYS);

        self::assertTrue($school->isReportShowPosition());
        self::assertTrue($this->presentation->showsPosition($school, $this->classroom('JSS 1')));
    }

    public function testAttendanceModeComesFromTheSchoolAndFallsBack(): void
    {
        $school = $this->school(School::REPORT_POSITION_ALWAYS);
        self::assertSame(School::REPORT_ATTENDANCE_REGISTER, $this->presentation->attendanceMode($school));

        $school->setReportAttendanceMode(School::REPORT_ATTENDANCE_SCHOOL_DAYS);
        self::assertSame(School::REPORT_ATTENDANCE_SCHOOL_DAYS, $this->presentation->attendanceMode($school));

        $school->setReportAttendanceMode(School::REPORT_ATTENDANCE_OFF);
        self::assertSame('off', $this->presentation->forClassroom($school, $this->classroom('JSS 1'))['attendance_mode']);

        // A value the renderer does not know must not silently hide attendance.
        $school->setReportAttendanceMode('sometimes');
        self::assertSame(School::REPORT_ATTENDANCE_REGISTER, $school->getReportAttendanceMode());
    }

    public function testAnUploadedWatermarkIsAWatermarkWithoutALogo(): void
    {
        $school = $this->school(School::REPORT_POSITION_ALWAYS)->setReportWatermarkFilename('wm-abc.png');

        self::assertTrue($this->presentation->hasWatermark($school));
    }
}
