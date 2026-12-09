<?php

namespace App\Service\Results;

use App\Entity\Tenant\Term;

/**
 * How many days the school was open in a term.
 *
 * Some schools do not keep a register they trust, and the number a parent wants
 * to see is simply how long the term was. That figure is arithmetic, not data:
 * every weekday from the first day to the last day of the term, inclusive.
 *
 * Two honest limits, both deliberate:
 *
 *  • **Weekends are excluded, public holidays are not.** The platform has no
 *    holiday calendar a school maintains (SchoolEvent is free text), so
 *    inventing one would make every card disagree with the wall chart in the
 *    staff room. A school that closes for a mid-term break sees that week
 *    counted, which is why the card labels the figure "days school opened in
 *    the term" rather than "days taught".
 *  • **A term without both dates returns null**, and the card says so instead of
 *    printing a zero that looks like a second opinion about the term.
 *
 * This is *not* the register count used by AttendanceSummary: `opened` there is
 * how many registers were taken. The two numbers must never be confused, so the
 * card never shows both.
 */
final class SchoolDays
{
    /** @var array<int, int|null> counted terms, keyed by term id */
    private array $cache = [];

    public function inTerm(?Term $term): ?int
    {
        if ($term === null) {
            return null;
        }

        $id = (int) ($term->getId() ?? 0);
        if ($id > 0 && array_key_exists($id, $this->cache)) {
            return $this->cache[$id];
        }

        $count = $this->count($term->getStartDate(), $term->getEndDate());

        if ($id > 0) {
            $this->cache[$id] = $count;
        }

        return $count;
    }

    /**
     * Weekdays between two dates, inclusive. Null when a date is missing or the
     * range runs backwards.
     */
    public function count(?\DateTimeInterface $from, ?\DateTimeInterface $to): ?int
    {
        if ($from === null || $to === null) {
            return null;
        }

        $start = \DateTimeImmutable::createFromInterface($from)->setTime(0, 0);
        $end = \DateTimeImmutable::createFromInterface($to)->setTime(0, 0);

        if ($end < $start) {
            return null;
        }

        $days = 0;
        for ($day = $start; $day <= $end; $day = $day->modify('+1 day')) {
            if ((int) $day->format('N') <= 5) {
                $days++;
            }
        }

        return $days;
    }
}
