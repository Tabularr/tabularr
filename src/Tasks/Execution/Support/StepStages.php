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

    /** The most rows the list of what failed holds, which a run with thousands of failures would otherwise store in every progress write. */
    public const int FAILED_ROWS = 200;

    /** @var list<array{label: string, value: int}> */
    private array $metrics = [];

    /** @var array{title: string, columns: list<string>, rows: list<list<string>>, more: int}|array{} */
    private array $failedList = [];

    /** How many items the running step listed as failed, which {@see done()} reads. */
    private int $failedNow = 0;

    /** What the running step counted last: how many it went through, and of how many. */
    private int $counted = 0;

    private int $countedOf = 0;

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
        $this->counted = $done;
        $this->countedOf = $total;
        $this->stages->advance(self::key($this->step), $done, $total, $note);
    }

    /**
     * Ends a step that did its work. A step that listed failures through {@see listFailed()} ends
     * with errors instead, because a check mark says every part of the work was done, and its count
     * then says how many of the items it went through did not fail.
     */
    public function done(string $note = ''): void
    {
        if ($this->failedNow > 0) {
            if ($this->countedOf > 0) {
                $this->stages->advance(self::key($this->step), max(0, $this->counted - $this->failedNow), $this->countedOf);
            }
            $this->doneWithErrors($note);

            return;
        }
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

    /**
     * Lists what the run could not do, a row each with a cell for each of `$columns`, under the
     * steps, such as each watch mark a server did not keep. The first {@see FAILED_ROWS} rows are
     * kept and the rest counted. The rows are failures of the step that runs, so it ends with errors.
     *
     * @param list<string> $columns
     * @param list<list<string>> $rows
     */
    public function listFailed(string $title, array $columns, array $rows): void
    {
        $this->failedNow = count($rows);
        $this->failedList = $rows === [] ? [] : [
            'title'   => $title,
            'columns' => $columns,
            'rows'    => array_slice($rows, 0, self::FAILED_ROWS),
            'more'    => max(0, count($rows) - self::FAILED_ROWS),
        ];
    }

    public function snapshot(): StageSnapshot
    {
        return new StageSnapshot($this->stages->snapshot()->stages, '', $this->metrics, $this->failedList);
    }

    private function next(): void
    {
        $this->step++;
        $this->failedNow = 0;
        $this->counted = 0;
        $this->countedOf = 0;
        $this->stages->activate(self::key($this->step));
    }

    private static function key(int $index): string
    {
        return 'step-' . $index;
    }
}
