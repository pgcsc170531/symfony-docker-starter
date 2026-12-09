<?php

namespace App\Tests\Service\Results;

use App\Entity\Tenant\Term;
use App\Service\Results\SchoolDays;
use PHPUnit\Framework\TestCase;

/**
 * "How many days was school open?" is arithmetic on the term, and the failure
 * this guards against is a card that quietly says 0 (or 365) because one date
 * was missing or the cursor was left on a Sunday.
 */
final class SchoolDaysTest extends TestCase
{
    private SchoolDays $days;

    protected function setUp(): void
    {
        $this->days = new SchoolDays();
    }

    public function testCountsWeekdaysInclusive(): void
    {
        // Mon 5 Jan 2026 .. Fri 9 Jan 2026
        self::assertSame(5, $this->days->count(
            new \DateTimeImmutable('2026-01-05'),
            new \DateTimeImmutable('2026-01-09'),
        ));
    }

    public function testSkipsSaturdaysAndSundays(): void
    {
        // Fri 2 Jan .. Mon 5 Jan 2026 → Fri + Mon = 2
        self::assertSame(2, $this->days->count(
            new \DateTimeImmutable('2026-01-02'),
            new \DateTimeImmutable('2026-01-05'),
        ));
    }

    public function testAWholeTerm(): void
    {
        // 12 Jan 2026 (Mon) .. 27 Mar 2026 (Fri): 11 whole weeks.
        self::assertSame(55, $this->days->count(
            new \DateTimeImmutable('2026-01-12'),
            new \DateTimeImmutable('2026-03-27'),
        ));
    }

    public function testASingleWeekday(): void
    {
        $day = new \DateTimeImmutable('2026-02-11'); // Wednesday

        self::assertSame(1, $this->days->count($day, $day));
    }

    public function testAMissingDateIsNotZero(): void
    {
        self::assertNull($this->days->count(null, new \DateTimeImmutable('2026-01-09')));
        self::assertNull($this->days->count(new \DateTimeImmutable('2026-01-05'), null));
    }

    public function testABackwardsRangeIsNotANegativeTerm(): void
    {
        self::assertNull($this->days->count(
            new \DateTimeImmutable('2026-03-27'),
            new \DateTimeImmutable('2026-01-12'),
        ));
    }

    public function testATermWithoutDatesHasNoCount(): void
    {
        self::assertNull($this->days->inTerm(new Term()));
        self::assertNull($this->days->inTerm(null));
    }

    public function testDatesWithATimeStillCountWholeDays(): void
    {
        self::assertSame(2, $this->days->count(
            new \DateTimeImmutable('2026-01-05 15:45:12'),
            new \DateTimeImmutable('2026-01-06 08:05:00'),
        ));
    }
}
