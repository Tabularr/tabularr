<?php

declare(strict_types=1);

namespace App\Core\Progress;

use App\Core\Utils\Json;

/**
 * The whole checklist for one run, at one moment.
 *
 * A run can publish a checklist because the list is known before the work starts. A library
 * scan predicts its ordered phase list from its gates, in
 * {@see \App\Library\ValueObjects\ScanPlan}, and that prediction is what the percent
 * bar divides itself across. Rendering the same list shows the plan the run was built from,
 * so every stage is on screen from the first second, including the ones that have not
 * started.
 *
 * That is the difference between this and the per-file monitor. A file list is discovered as
 * the work proceeds, so it shows the past, while a stage list is declared up front and shows
 * what is still to come. For a task whose question is whether it is still going, the second
 * shape answers it.
 *
 * The list of what failed names each thing the run could not do, with why, such as each watch mark a
 * server did not keep, so a person sees which ones to look at, because a count of them does not say.
 *
 * The tail is work that belongs to no stage. A scan's final merge runs after every
 * lane has closed and before the group ends, and it can take hours. Re-opening a closed
 * stage to host it would rewind that stage and misstate which step is running, so it gets
 * its own line.
 *
 * The class knows nothing about scans, phases or tasks. A producer maps into it.
 */
final readonly class StageSnapshot
{
    /**
     * @param list<Stage> $stages In execution order.
     * @param list<array{label: string, value: int}> $metrics Counts the task reports for this run.
     * @param array{title: string, columns: list<string>, rows: list<list<string>>, more: int}|array{} $failed
     *        What the run could not do, a row each with a cell for each column, and how many more
     *        there were than the rows it holds, or empty when nothing failed.
     */
    public function __construct(
        public array  $stages,
        public string $tail = '',
        public array $metrics = [],
        public array $failed = [],
    ) {}

    public static function empty(): self
    {
        return new self([]);
    }

    public function isEmpty(): bool
    {
        return $this->stages === [];
    }

    /**
     * The checklist of a run that went back to the queue to wait: every running stage shows as
     * waiting again, without the count, note, figure, and time it had while it ran, and a
     * finished or skipped stage stays as it was. A queued run runs nothing, so a stage that
     * still said "running 1/30" would contradict the Queued its header and footer show, and the
     * stage starts again from its own beginning when the run is claimed again. The tail belongs
     * to the running work too, so it is cleared.
     */
    public function waiting(): self
    {
        return new self(
            array_map(
                static fn(Stage $stage): Stage => $stage->state === StageState::Active
                    ? new Stage($stage->key, $stage->label, StageState::Pending)
                    : $stage,
                $this->stages,
            ),
            '',
            $this->metrics,
            $this->failed,
        );
    }

    /** @return array{stages: list<array<string, mixed>>, tail: string, metrics: list<array{label: string, value: int}>, failed?: array{title: string, columns: list<string>, rows: list<list<string>>, more: int}} */
    public function toArray(): array
    {
        return [
            'stages' => array_map(static fn(Stage $stage): array => $stage->toArray(), $this->stages),
            'tail'   => $this->tail,
            'metrics' => $this->metrics,
        ] + ($this->failed === [] ? [] : ['failed' => $this->failed]);
    }

    /**
     * Rebuilds from a stored payload, tolerating anything that is not the written shape.
     *
     * It parses `jobs.progress_stages_json`, which can hold a row written by an older release,
     * and a monitor that fataled on an unfamiliar payload would take out the page whose job
     * is to show that a long run is healthy. An unreadable snapshot degrades to no
     * checklist, which the caller already handles.
     *
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $rawStages = $payload['stages'] ?? null;
        if (!is_array($rawStages)) {
            return self::empty();
        }

        $stages = [];
        foreach ($rawStages as $rawStage) {
            if (is_array($rawStage)) {
                /** @var array<string, mixed> $rawStage */
                $stages[] = Stage::fromArray($rawStage);
            }
        }

        $tail = $payload['tail'] ?? '';

        $metrics = [];
        foreach (is_array($payload['metrics'] ?? null) ? $payload['metrics'] : [] as $metric) {
            if (!is_array($metric) || !is_string($metric['label'] ?? null) || !is_int($metric['value'] ?? null)) {
                continue;
            }
            $metrics[] = ['label' => $metric['label'], 'value' => $metric['value']];
        }

        return new self($stages, is_string($tail) ? $tail : '', $metrics, self::failedOf($payload['failed'] ?? null));
    }

    /**
     * The stored list of what failed, or empty where the payload holds none or not that shape.
     *
     * @return array{title: string, columns: list<string>, rows: list<list<string>>, more: int}|array{}
     */
    private static function failedOf(mixed $failed): array
    {
        if (!is_array($failed) || !is_string($failed['title'] ?? null) || !is_array($failed['columns'] ?? null) || !is_array($failed['rows'] ?? null)) {
            return [];
        }
        $strings = static fn(array $cells): array => array_values(array_map(static fn(mixed $cell): string => is_scalar($cell) ? (string) $cell : '', $cells));
        $rows = [];
        foreach ($failed['rows'] as $row) {
            if (is_array($row)) {
                $rows[] = $strings($row);
            }
        }

        return ['title' => $failed['title'], 'columns' => $strings($failed['columns']), 'rows' => $rows, 'more' => is_int($failed['more'] ?? null) ? $failed['more'] : 0];
    }

    /** @return self Decoded from stored JSON, or an empty snapshot when unusable. */
    public static function fromJson(?string $json, ?string &$problem): self
    {
        $problem = null;
        if ($json === null || trim($json) === '') {
            return self::empty();
        }

        $decoded = Json::decodeValue($json, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $problem = $jsonError ?? 'Expected an array or object.';
        }
        if (!is_array($decoded)) {
            return self::empty();
        }

        /** @var array<string, mixed> $decoded */
        return self::fromArray($decoded);
    }
}
