<?php

declare(strict_types=1);

namespace App\Core\Progress;

use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;

/**
 * A stage checklist for a task whose steps are a plain list.
 *
 * The scan builds its snapshot from {@see \App\Library\ValueObjects\ScanPlan}, because
 * its stage list is a domain object carrying weights and percent arithmetic. Most tasks have
 * a list of things to do and do them in order, and asking each to invent a plan type would
 * make adopting the checklist cost more than it is worth. This is the other producer:
 * declare the stages, then say which one is running.
 *
 * ```php
 * $stages = SimpleStageReporter::declare([
 *     ['id' => 'movies', 'label' => 'Movies'],
 *     ['id' => 'shows',  'label' => 'TV Shows'],
 * ]);
 * $reporter->setStageSnapshotProvider(static fn() => $stages->snapshot());
 * // …then, as the work proceeds:
 * $stages->activate('movies');
 * $stages->advance('movies', 3, 10);
 * $stages->complete('movies');
 * ```
 *
 * It is mutable per-run state that a provider reads, so it is never shared between two runs
 * on a long-lived worker.
 */
final class SimpleStageReporter
{
    /** @var list<array{key: string, label: string, state: StageState, done: ?int, total: ?int, note: string, startedAt: ?float, elapsed: ?float}> */
    private array $stages = [];

    /**
     * The default is the real clock, and it is stated here rather than at the call site so
     * there is one answer to what this object times itself with.
     *
     * The parameter is optional for a second reason. This object is per-run live state built
     * by hand at the top of a task body, and a required class-typed dependency would make it
     * look like a container service, which it is not.
     */
    private function __construct(private readonly MonotonicClock $clock = new SystemMonotonicClock()) {}

    /**
     * Declares the whole list up front, which is the only way a checklist can show what has
     * not happened yet.
     *
     * @param list<array{id: string, label: string}> $stages
     * @param ?MonotonicClock $clock An override for the constructor's default clock;
     *        a test passes a fake to make the durations deterministic.
     */
    public static function declare(array $stages, ?MonotonicClock $clock = null): self
    {
        // Two spellings rather than `?? new SystemMonotonicClock()`, so the constructor
        // states the default once and this method only forwards an override.
        $reporter = $clock === null ? new self() : new self($clock);
        foreach ($stages as $stage) {
            $key = trim($stage['id']);
            if ($key === '') {
                continue;
            }
            $reporter->stages[] = [
                'key'       => $key,
                'label'     => $stage['label'],
                'state'     => StageState::Pending,
                'done'      => null,
                'total'     => null,
                'note'      => '',
                'startedAt' => null,
                'elapsed'   => null,
            ];
        }

        return $reporter;
    }

    public function activate(string $key, string $note = ''): void
    {
        $startedAt = $this->clock->now();
        $this->mutate($key, static function (array $stage) use ($note, $startedAt): array {
            $stage['state'] = StageState::Active;
            $stage['note'] = $note;
            // The start is never overwritten. A stage reactivated by a retry or a second
            // pass started when it first started, and its duration is how long the step has
            // been open rather than how long since it was last mentioned.
            $stage['startedAt'] ??= $startedAt;
            return $stage;
        });
    }

    public function advance(string $key, int $done, int $total, string $note = ''): void
    {
        $this->mutate($key, static function (array $stage) use ($done, $total, $note): array {
            $stage['state'] = StageState::Active;
            $stage['done'] = max(0, $done);
            $stage['total'] = $total > 0 ? $total : null;
            if ($note !== '') {
                $stage['note'] = $note;
            }
            return $stage;
        });
    }

    public function complete(string $key, string $note = ''): void
    {
        $now = $this->clock->now();
        $this->mutate($key, static function (array $stage) use ($note, $now): array {
            $stage['state'] = StageState::Done;
            // The final counter remains visible beside the completed state.
            $stage['note'] = $note;
            $stage['elapsed'] = self::elapsedSince($stage['startedAt'], $now);
            return $stage;
        });
    }

    /**
     * Ran and finished, and left part of its work undone, which the note says. It is never the
     * same as {@see complete()}, whose check mark says every part was done.
     */
    public function completeWithErrors(string $key, string $note): void
    {
        $now = $this->clock->now();
        $this->mutate($key, static function (array $stage) use ($note, $now): array {
            $stage['state'] = StageState::Partial;
            $stage['note'] = $note;
            $stage['elapsed'] = self::elapsedSince($stage['startedAt'], $now);
            return $stage;
        });
    }

    /** Reached, and had nothing to do. It is never the same as {@see complete()}. */
    public function skip(string $key, string $note = ''): void
    {
        $now = $this->clock->now();
        $this->mutate($key, static function (array $stage) use ($note, $now): array {
            $stage['state'] = StageState::Skipped;
            $stage['done'] = null;
            $stage['total'] = null;
            $stage['note'] = $note;
            $stage['elapsed'] = self::elapsedSince($stage['startedAt'], $now);
            return $stage;
        });
    }

    /** Reached, and its work was not done, which the note says. It is never the same as {@see skip()}. */
    public function fail(string $key, string $note = ''): void
    {
        $now = $this->clock->now();
        $this->mutate($key, static function (array $stage) use ($note, $now): array {
            $stage['state'] = StageState::Failed;
            $stage['done'] = null;
            $stage['total'] = null;
            $stage['note'] = $note;
            $stage['elapsed'] = self::elapsedSince($stage['startedAt'], $now);
            return $stage;
        });
    }

    /**
     * Seconds between a recorded start and now, or null when the step never started.
     *
     * A stage can be skipped without being activated, which is the normal shape for a step
     * that was reached with nothing to do. Reporting 0s about it would claim it ran
     * instantly rather than not at all.
     */
    private static function elapsedSince(?float $startedAt, float $now): ?float
    {
        return $startedAt === null ? null : max(0.0, $now - $startedAt);
    }

    public function snapshot(): StageSnapshot
    {
        $now = $this->clock->now();
        $stages = [];
        foreach ($this->stages as $stage) {
            // The figure is live while the step is open and frozen once recorded, so the
            // running row ticks and a finished row keeps the figure it ended on.
            $elapsed = $stage['elapsed']
                ?? ($stage['state'] === StageState::Active ? self::elapsedSince($stage['startedAt'], $now) : null);

            $stages[] = new Stage(
                $stage['key'],
                $stage['label'],
                $stage['state'],
                $stage['done'],
                $stage['total'],
                $stage['note'],
                $elapsed === null ? null : (int) round($elapsed * 1000),
            );
        }

        return new StageSnapshot($stages);
    }

    /**
     * @param callable(array{key: string, label: string, state: StageState, done: ?int, total: ?int, note: string, startedAt: ?float, elapsed: ?float}): array{key: string, label: string, state: StageState, done: ?int, total: ?int, note: string, startedAt: ?float, elapsed: ?float} $change
     */
    private function mutate(string $key, callable $change): void
    {
        foreach ($this->stages as $index => $stage) {
            if ($stage['key'] === $key) {
                $this->stages[$index] = $change($stage);
                return;
            }
        }
        // An unknown key is ignored rather than appended. The list is declared up front,
        // and growing it mid-run would make rows appear under a reader's eyes.
    }
}
