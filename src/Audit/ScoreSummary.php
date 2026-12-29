<?php

declare(strict_types=1);

namespace App\Audit;

/**
 * The average score of a set of audits and the number of audits on each
 * level. An audit without a score is counted apart and is not averaged.
 */
final class ScoreSummary
{
    /** @var array<int, int> The number of audits on each level, 0 to 4. */
    public array $levels = [0, 0, 0, 0, 0];
    public int $noScore = 0;
    private float $total = 0.0;

    /**
     * The summary that SQL counted.
     *
     * @param array<string, mixed> $row The columns of AuditScore::summary().
     */
    public static function fromRow(array $row): self
    {
        $summary = new self();
        foreach (array_keys($summary->levels) as $level) {
            $summary->levels[$level] = (int) ($row['level' . $level] ?? 0);
        }
        $summary->noScore = (int) ($row['noScore'] ?? 0);
        $summary->total = (float) ($row['scoreTotal'] ?? 0);
        return $summary;
    }

    /** Counts an audit and returns its level, or null when it has no score. */
    public function add(mixed $score): ?int
    {
        $level = AuditScore::level($score);
        if ($level === null) {
            $this->noScore++;
            return null;
        }
        $this->levels[$level]++;
        $this->total += (float) AuditScore::number($score);
        return $level;
    }

    /** The average of the audits with a score, or null when there are none. */
    public function average(): ?float
    {
        $scored = array_sum($this->levels);
        return $scored > 0 ? round($this->total / $scored, 2) : null;
    }

    /** The figures as the audit lists read them. */
    public function figures(): array
    {
        return [
            'avgAuditScore' => $this->average(),
            'levelZeroCount' => $this->levels[0],
            'levelOneCount' => $this->levels[1],
            'levelTwoCount' => $this->levels[2],
            'levelThreeCount' => $this->levels[3],
            'levelFourCount' => $this->levels[4],
            'noScoreCount' => $this->noScore,
        ];
    }
}
