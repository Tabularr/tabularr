<?php

declare(strict_types=1);

namespace App\Core\Progress;

use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\RowCast;

/**
 * One row of a run's checklist: what the step is, where it has got to, and how far through
 * it is when it can say so.
 *
 * `done` and `total` are nullable together rather than zeroed, because "no counter" and
 * "zero of zero" are different claims. A stage that cannot cheaply know its total, such as a
 * keyset sweep or a directory walk, reports `total = null` and lets `note` carry a running
 * figure. Inventing a denominator would mean counting the work before doing it, which for a
 * scan is a forbidden second pass over the same tables. See
 * docs/LIBRARY_SCAN_CONTRACT.md.
 */
final readonly class Stage
{
    /**
     * @param string $key Stable identifier, unique within a snapshot. Used as the DOM
     *        patch key by the monitor, so it must not change between emits of one run.
     * @param string $label Human name for the row.
     * @param ?int $done Units finished, or null when this stage does not count.
     * @param ?int $total Units in total, or null when the total is not knowable cheaply.
     * @param string $note What it is doing right now; '' when the counter says enough.
     * @param ?int $elapsedMs How long this step has been running, or ran for; null when
     *        the producer does not time its steps or the step has not started.
     *
     *        It is nullable rather than zeroed for the reason `done` and `total` are: "not
     *        timed" and "took no measurable time" are different claims. A run stores the
     *        figure it last published, so a finished checklist keeps the durations it ended
     *        with, which is what makes a historical job readable.
     * @param string $figure The count of a stage with no total of its own, or ''. A finished
     *        stage keeps what it did there, as in `71 titles, 3,707 files`, and a media server
     *        that walks one library shows that walk's count, as in `149,000 of 296,000 tracks`.
     *        It is drawn in the counter cell, where a counted stage shows `done / total`.
     */
    public function __construct(
        public string     $key,
        public string     $label,
        public StageState $state,
        public ?int       $done = null,
        public ?int       $total = null,
        public string     $note = '',
        public ?int       $elapsedMs = null,
        public string     $figure = '',
    ) {}

    /**
     * The duration for a reader: `<1s`, `42s`, `3m 12s` or `1h 04m`, and `''` when the step
     * was never timed.
     *
     * It lives on the value object rather than in the view because both renderers need it.
     * The server paints the checklist once and task-stage-monitor.js repaints it on every
     * live event, so a duration that reformats itself when the first event arrives would
     * imply the number changed when only the code printing it did. The JS mirror is marked
     * as one, the way the state icons and words are.
     *
     * A sub-second step reports `<1s` rather than `0s` or `0.4s`. A checklist is scanned
     * rather than measured from, `0s` reads as a step that was never timed, and a decimal
     * buys precision nobody acts on.
     */
    public function elapsedLabel(): string
    {
        if ($this->elapsedMs === null) {
            return '';
        }

        return self::durationLabel($this->elapsedMs);
    }

    /** Formats a duration consistently with the task monitor. */
    public static function durationLabel(int $elapsedMs): string
    {
        $seconds = intdiv(max(0, $elapsedMs), 1000);
        if ($seconds < 1) {
            return '<1s';
        }
        if ($seconds < 60) {
            return $seconds . 's';
        }
        if ($seconds < 3600) {
            return intdiv($seconds, 60) . 'm ' . ($seconds % 60) . 's';
        }

        // Minutes past the hour are zero-padded. At this length the figure is compared
        // between rows, and "1h 4m" next to "1h 12m" misreads at a glance.
        return intdiv($seconds, 3600) . 'h ' . str_pad((string) (intdiv($seconds, 60) % 60), 2, '0', STR_PAD_LEFT) . 'm';
    }

    /**
     * A copy carrying `$elapsedMs`.
     *
     * A producer builds a row from its label, state and counts, and times it from the
     * reporter's own clock bookkeeping, which is not part of the row's identity. Threading a
     * seventh argument through every construction site to pass null at most of them would
     * put the timing concern into code that does not know about it.
     */
    public function withElapsedMs(?int $elapsedMs): self
    {
        return new self($this->key, $this->label, $this->state, $this->done, $this->total, $this->note, $elapsedMs, $this->figure);
    }

    /**
     * What the counter cell shows: `done / total` for a counted stage, else the figure.
     *
     * Both renderers need it, so it lives here beside {@see elapsedLabel()}. The mirror is
     * `countFor()` in task-stage-monitor.js.
     */
    public function countLabel(): string
    {
        if ($this->total !== null && $this->total > 0) {
            return CountFormatter::format((int) $this->done) . ' / ' . CountFormatter::format($this->total);
        }

        return $this->figure;
    }

    /** @return array{key: string, label: string, state: string, done: ?int, total: ?int, note: string, elapsed_ms: ?int, figure: string} */
    public function toArray(): array
    {
        return [
            'key'        => $this->key,
            'label'      => $this->label,
            'state'      => $this->state->value,
            'done'       => $this->done,
            'total'      => $this->total,
            'note'       => $this->note,
            'elapsed_ms' => $this->elapsedMs,
            'figure'     => $this->figure,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromArray(array $row): self
    {
        return new self(
            RowCast::string($row['key'] ?? null),
            RowCast::string($row['label'] ?? null),
            StageState::tryFrom(RowCast::string($row['state'] ?? null)) ?? StageState::Pending,
            Cast::toIntOrNull($row['done'] ?? null),
            Cast::toIntOrNull($row['total'] ?? null),
            RowCast::string($row['note'] ?? null),
            // Absent on a checklist written before stages were timed. Null is the reading
            // of that, and the view renders nothing for it.
            Cast::toIntOrNull($row['elapsed_ms'] ?? null),
            // Absent on a checklist written before a finished stage kept a figure.
            RowCast::string($row['figure'] ?? null),
        );
    }
}
