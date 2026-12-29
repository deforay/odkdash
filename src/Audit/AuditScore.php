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
 * An audit without a score has no level and no part in an average. It is not
 * level 0. The score columns are text, and text that is not a number is no
 * score.
 *
 * Decide a level with level() in PHP and with filter() or counts() in SQL.
 */
final class AuditScore
{
    /** The choice in the score level filter that lists the audits without a score. */
    public const string NO_SCORE = 'none';

    /**
     * A number, as PHP and MySQL both read it. The limits on its length keep it
     * finite. It has no question mark, which stands for a bound value in SQL.
     */
    private const string NUMBER = '^[-+]{0,1}([0-9]{1,30}[.]{0,1}[0-9]{0,30}|[.][0-9]{1,30})([eE][-+]{0,1}[0-9]{1,2}){0,1}$';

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

    /** The score to two decimals, or null for an audit without a score. */
    public static function shown(mixed $score): ?float
    {
        $number = self::number($score);
        return $number === null ? null : round($number, 2);
    }

    /** The level of a score, 0 to 4, or null for an audit without a score. */
    public static function level(mixed $score): ?int
    {
        $number = self::number($score);
        if ($number === null) {
            return null;
        }
        $percent = round($number);
        return match (true) {
            $percent < 40 => 0,
            $percent < 60 => 1,
            $percent < 80 => 2,
            $percent < 90 => 3,
            default => 4,
        };
    }

    /** The score as it is stored, or null for an audit without a score. */
    public static function number(mixed $score): ?float
    {
        $score = trim((string) $score, ' ');
        return preg_match('/' . self::NUMBER . '/D', $score) ? (float) $score : null;
    }

    /** number() in SQL. The second pattern refuses a line break at the end, which $ allows. */
    private static function numberSql(string $column): string
    {
        return "IF(TRIM($column) REGEXP '" . self::NUMBER . "' AND TRIM($column) NOT REGEXP '[^-+.0-9eE]', TRIM($column), NULL)";
    }

    /**
     * The rounded score in SQL, or NULL for an audit without a score. MySQL's
     * ROUND() can round 88.5 down to 88 on a float, and the score column is
     * text, so add 0.5 and floor it.
     */
    public static function sql(string $column): string
    {
        return 'FLOOR(' . self::numberSql($column) . ' + 0.5)';
    }

    /**
     * The SQL condition of the score level filter: '0' to '4', or NO_SCORE.
     * Null for any other choice, which filters nothing.
     */
    public static function filter(string $column, mixed $choice): ?string
    {
        $percent = self::sql($column);
        return match ((string) $choice) {
            '0' => "$percent < 40",
            '1' => "$percent >= 40 AND $percent < 60",
            '2' => "$percent >= 60 AND $percent < 80",
            '3' => "$percent >= 80 AND $percent < 90",
            '4' => "$percent >= 90",
            self::NO_SCORE => "$percent IS NULL",
            default => null,
        };
    }

    /** The SQL columns that ScoreSummary::fromRow() reads: scoreTotal and those of counts(). */
    public static function summary(string $column): string
    {
        return 'SUM(' . self::numberSql($column) . ') AS scoreTotal, ' . self::counts($column);
    }

    /** SQL columns level0 to level4 and noScore: the number of audits in each group. */
    public static function counts(string $column): string
    {
        $counts = [];
        foreach (['0', '1', '2', '3', '4', self::NO_SCORE] as $choice) {
            $name = $choice === self::NO_SCORE ? 'noScore' : 'level' . $choice;
            $counts[] = 'SUM(IF(' . self::filter($column, $choice) . ", 1, 0)) AS $name";
        }
        return implode(', ', $counts);
    }

    /** The colour of a level in the charts. */
    public static function chartColour(?int $level): string
    {
        return $level === null ? '#999999' : ['#FF0000', '#FFA500', '#FFFF00', '#8DD63E', '#528A16'][$level];
    }

    /** The image in assets/img/map-points that marks an audit of a level. */
    public static function mapPoint(?int $level): string
    {
        return $level === null ? 'grey.png' : ['red.png', 'orange.png', 'yellow.png', 'light-green.png', 'dark-green.png'][$level];
    }
}
