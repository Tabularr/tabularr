<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The check boxes of a finished dry run's list of what it would change, which choose the files
 * Run for Real on the files it found takes. Each box is checked as the dry run listed its row,
 * and a person clears one to leave that file, or that season or title, out. A change is stored
 * at once, so the footer's count follows it and a box keeps its state across pages, tabs, and a
 * second open of the monitor.
 */
final readonly class FoundFilesChoice
{
    /**
     * @param array<int, true> $leftOutFiles The left-out file rows, keyed by their place in the run.
     * @param array<int, true> $leftOutUnits The left-out season and title rows, keyed by their id.
     */
    private function __construct(
        public int $jobId,
        private array $leftOutFiles,
        private array $leftOutUnits,
    ) {}

    /** @param array{files: list<int>, units: list<int>} $leftOut */
    public static function of(int $jobId, array $leftOut): self
    {
        return new self($jobId, array_fill_keys($leftOut['files'], true), array_fill_keys($leftOut['units'], true));
    }

    /** The check box of a file row the dry run would change, named by its place in the run. */
    public function fileBoxHtml(int $seq, string $name): string
    {
        return $this->box(['row' => (string) $seq], !isset($this->leftOutFiles[$seq]), $name);
    }

    /** The check box of a season or title row that holds a file the dry run would change. */
    public function unitBoxHtml(int $unitId, string $name): string
    {
        return $this->box(['unit' => (string) $unitId], !isset($this->leftOutUnits[$unitId]), $name);
    }

    /** @param array<string, string> $row */
    private function box(array $row, bool $checked, string $name): string
    {
        return '<label class="checkbox-hit-area">'
            . '<input type="checkbox" name="checked" value="1"' . ($checked ? ' checked' : '')
            . ' aria-label="' . ViewEscape::escape('Run for Real on ' . $name) . '"'
            . ' hx-post="/ui/tasks/' . $this->jobId . '/found-files" hx-trigger="change" hx-swap="none"'
            . ' hx-vals="' . ViewEscape::jsonAttribute($row) . '"'
            . ' data-hx-after-request="task-monitor.found-file-chosen">'
            . '<span class="checkbox-hit-area__ring"></span></label>';
    }
}
