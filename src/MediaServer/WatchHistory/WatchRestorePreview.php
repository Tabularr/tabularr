<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

use App\Core\Utils\Cast;

/**
 * What a dry run of a restore found: the counts of every account, and the first lines of each group.
 *
 * It says what people watched, so it is kept in the save's folder under the same permissions and
 * goes with the save.
 *
 * @phpstan-import-type Counts from WatchRestoreReport
 */
final class WatchRestorePreview
{
    /** The lines kept of each group. The counts are always of all of them. */
    public const int LINES = 200;
    /** The lines kept of what is taken away, which a person reads before anything goes. */
    public const int LOSSES = 5000;
    /** A change that clears or lowers something, as {@see WatchRestoreDecision::takesAway()} has it. */
    public const string LOSE = 'lose';

    public const string CHANGE = 'change';

    public const string LEFT = 'left';

    public const string MISSING = 'missing';

    /** @var array<string, list<WatchRestoreLine>> by group */
    private array $lines = [self::LOSE => [], self::CHANGE => [], self::LEFT => [], self::MISSING => []];
    private int $losses = 0;

    private WatchRestoreReport $report;

    /**
     * @param int $jobId The run that found it, which tells a dialog whether it is the one it asked for.
     */
    public function __construct(
        public readonly int $jobId,
        public readonly int $madeAt,
        public readonly WatchRestoreRequest $request,
    ) {
        $this->report = new WatchRestoreReport();
    }

    public function add(WatchRestoreLine $line): void
    {
        $group = self::groupOf($line);
        $this->losses += (int) ($group === self::LOSE);
        if (count($this->lines[$group]) < ($group === self::LOSE ? self::LOSSES : self::LINES)) {
            $this->lines[$group][] = $line;
        }
    }

    public function finish(WatchRestoreReport $report): void
    {
        $this->report = $report;
    }

    public function report(): WatchRestoreReport
    {
        return $this->report;
    }

    /** @return list<WatchRestoreLine> */
    public function lines(string $group): array
    {
        return $this->lines[$group] ?? [];
    }

    /** How many lines a group has, kept or not. */
    public function total(string $group): int
    {
        return match ($group) {
            self::LOSE    => $this->losses,
            self::CHANGE  => $this->report->total('changed') - $this->losses,
            self::MISSING => $this->report->total('not_found'),
            default       => $this->report->total('played_since') + $this->report->total('already_more') + $this->report->total('outside') + $this->report->total('failed'),
        };
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'job'      => $this->jobId,
            'made_at'  => $this->madeAt,
            'accounts' => $this->request->accountIds,
            'titles'   => $this->request->titleIds,
            'exact'    => $this->request->exact,
            'losses'   => $this->losses,
            'report'   => $this->report->toArray(),
            'lines'    => array_map(static fn(array $lines): array => array_map(static fn(WatchRestoreLine $line): array => $line->toArray(), $lines), $this->lines),
        ];
    }

    /** @param array<array-key, mixed> $row */
    public static function fromArray(array $row): self
    {
        $preview = new self(
            Cast::toInt($row['job'] ?? 0),
            Cast::toInt($row['made_at'] ?? 0),
            new WatchRestoreRequest(
                Cast::toNonEmptyStringList($row['accounts'] ?? null),
                Cast::toPositiveIntList($row['titles'] ?? null),
                Cast::toBool($row['exact'] ?? false),
                true,
            ),
        );
        foreach (Cast::toStringKeyedArray($row['lines'] ?? null) as $lines) {
            foreach (Cast::toList($lines) as $line) {
                $preview->add(WatchRestoreLine::fromArray(Cast::toStringKeyedArray($line)));
            }
        }
        $preview->losses = Cast::toInt($row['losses'] ?? 0);
        $preview->finish(WatchRestoreReport::fromArray(Cast::toStringKeyedArray($row['report'] ?? null)));

        return $preview;
    }

    private static function groupOf(WatchRestoreLine $line): string
    {
        return match (true) {
            $line->action === null                        => self::MISSING,
            $line->action === WatchRestoreAction::Change && $line->problem === '' => $line->now !== null && $line->want !== null && WatchRestoreDecision::takesAway($line->now, $line->want)
                ? self::LOSE
                : self::CHANGE,
            default                                       => self::LEFT,
        };
    }
}
