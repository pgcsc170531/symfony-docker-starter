<?php

namespace App\Service\Results;

use App\Entity\Tenant\Term;
use App\Service\SchoolLife\SchoolCalendar;

/**
 * How many days the school was open in a term.
 *
 * A school day is a weekday inside the term that is not covered by a holiday
 * or closure on the school calendar (the holidays can be added as custom ranges
 * on the academic calendar). The count comes from SchoolCalendar so the report
 * card and the form teacher's attendance screen cannot disagree.
 *
 * A term without both dates returns null, and the card says so instead of
 * printing a zero that looks like a second opinion about the term. This is
 * *not* the register count used by AttendanceSummary: `opened` there is how
 * many attendance sessions were recorded.
 */
final class SchoolDays
{
    /** @var array<int, int|null> counted terms, keyed by term id */
    private array $cache = [];

    public function __construct(private readonly ?SchoolCalendar $calendar = null)
    {
    }

    public function inTerm(?Term $term): ?int
    {
        if ($term === null || !$term->getStartDate() || !$term->getEndDate()) {
            return null;
        }

        $id = (int) ($term->getId() ?? 0);
        if ($id > 0 && array_key_exists($id, $this->cache)) {
            return $this->cache[$id];
        }

        $count = $this->calendar !== null
            ? count($this->calendar->schoolDays($term))
            : $this->count($term->getStartDate(), $term->getEndDate());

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
