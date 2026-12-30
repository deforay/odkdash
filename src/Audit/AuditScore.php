<?php

declare(strict_types=1);

namespace App\Audit;

/**
 * An audit's percentage score as the SPI-RT and SPI-RRT checklists record
 * it: a whole number. Part C of each checklist sets the levels on whole
 * percentages: level 0 below 40, level 1 from 40 to 59, level 2 from 60 to
 * 79, level 3 from 80 to 89, level 4 from 90. A score such as 89.5 rounds
 * to 90, so it is level 4.
 *
 * Compare the rounded score with 40, 60, 80 and 90 wherever a level is
 * decided, in PHP with percent() and in SQL with sql(). Show the score as
 * stored.
 */
final class AuditScore
{
    /**
     * The percentage to store for an audit. A form that sends no percentage
     * still sends its points, so work it out as the checklist does: points
     * scored divided by points expected, times 100.
     *
     * @return mixed The worked out percentage when the form sent none and the
     *         points allow it. Otherwise the percentage as the form sent it.
     */
    public static function stored(mixed $percentage, mixed $points, mixed $maxPoints): mixed
    {
        if (trim((string) $percentage, ' ') !== '') {
            return $percentage;
        }
        $points = trim((string) $points, ' ');
        $maxPoints = trim((string) $maxPoints, ' ');
        // The same pattern as migration 1.2.14.
        $number = '/^([0-9]{1,9}[.]?[0-9]{0,20}|[.][0-9]{1,20})$/D';
        if (!preg_match($number, $points) || !preg_match($number, $maxPoints) || (float) $maxPoints <= 0) {
            return $percentage;
        }
        return 100 * (float) $points / (float) $maxPoints;
    }

    /** The score rounded to a whole number, half up. A blank score is 0. */
    public static function percent(mixed $score): float
    {
        return round(is_numeric($score) ? (float) $score : 0.0);
    }

    /**
     * The same rounding in SQL. MySQL's ROUND() can round 88.5 down to 88
     * on a float, and the score column is text, so add 0.5 and floor it.
     */
    public static function sql(string $column): string
    {
        return "FLOOR($column + 0.5)";
    }
}
