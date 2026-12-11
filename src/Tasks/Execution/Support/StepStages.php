<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Progress\SimpleStageReporter;
use App\Core\Progress\StageSnapshot;

/**
 * The stage checklist of a system task that does its steps one after another. Ending a step starts
 * the next, so one progress event shows both. {@see SimpleStageReporter} is the checklist.
 */
final class StepStages
{
    private readonly SimpleStageReporter $stages;
    private int $step = 0;

    /** @var list<array{label: string, value: int}> */
    private array $metrics = [];

    /** @param list<string> $labels */
    private function __construct(array $labels)
    {
        $this->stages = SimpleStageReporter::declare(array_map(
            static fn(int $index, string $label): array => ['id' => self::key($index), 'label' => $label],
            array_keys($labels),
            $labels,
        ));
        $this->stages->activate(self::key(0));
    }

    /**
     * Declares the steps, starts the first, and makes the reporter carry the checklist.
     *
     * @param list<string> $labels
     */
    public static function declare(array $labels, TaskProgressReporter $reporter): self
    {
        $steps = new self($labels);
        $reporter->setStageSnapshotProvider($steps->snapshot(...));

        return $steps;
    }

    /** The step that runs has counted so far, and what it is at. */
    public function advance(int $done, int $total, string $note = ''): void
    {
        $this->stages->advance(self::key($this->step), $done, $total, $note);
    }

    public function done(string $note = ''): void
    {
        $this->stages->complete(self::key($this->step), $note);
        $this->next();
    }

    /** Ends a step that finished and left part of its work undone, such as an account it could not read, which the note says. */
    public function doneWithErrors(string $note): void
    {
        $this->stages->completeWithErrors(self::key($this->step), $note);
        $this->next();
    }

    /** Ends a step that had nothing to do, which the note says. */
    public function leftOut(string $note): void
    {
        $this->stages->skip(self::key($this->step), $note);
        $this->next();
    }

    /** Ends a step whose work was not done, such as a server that did not answer, which the note says. */
    public function failed(string $note): void
    {
        $this->stages->fail(self::key($this->step), $note);
        $this->next();
    }

    /** @param list<array{label: string, value: int}> $metrics What the run has counted, shown under the steps. */
    public function count(array $metrics): void
    {
        $this->metrics = $metrics;
    }

    public function snapshot(): StageSnapshot
    {
        return new StageSnapshot($this->stages->snapshot()->stages, '', $this->metrics);
    }

    private function next(): void
    {
        $this->step++;
        $this->stages->activate(self::key($this->step));
    }

    private static function key(int $index): string
    {
        return 'step-' . $index;
    }
}
