<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

/**
 * One season or title of a run and the files of it the run found, in the run's order.
 *
 * `key` is the unit row's `group_key`: the title folder, the title folder and the season joined by
 * `|`, or the file itself for a file that sits in no title folder. `label` is what the task monitor
 * names the row, the folder's name or the show with its season. `titlePath` and `seasonKey` are the
 * batch's meta, which a task reads in beforeBatch() as it did for title and season batches.
 */
final readonly class ReportUnitGroup
{
    /** @param list<string> $paths */
    public function __construct(
        public string  $key,
        public string  $label,
        public string  $titlePath,
        public ?string $seasonKey,
        public array   $paths,
    ) {}

    /** The group with one more file. */
    public function with(string $path): self
    {
        return new self($this->key, $this->label, $this->titlePath, $this->seasonKey, [...$this->paths, $path]);
    }

    /**
     * The group as one batch for {@see \App\Tasks\Batch\Processors\BatchItemProcessor::processBatchPaths()},
     * in the shape {@see \App\Tasks\Batch\Processors\BatchFileDiscoverer::buildBatches()} yields.
     *
     * @return array{paths: array<int, string>, mode: string, label: string, meta: array<string, string|null>}
     */
    public function batch(ReportUnit $unit): array
    {
        $seasonal = $unit === ReportUnit::Season && $this->seasonKey !== null;

        return [
            'paths' => $this->paths,
            'mode'  => $seasonal ? BatchMode::SEASON : BatchMode::TITLE,
            'label' => $this->label,
            'meta'  => $seasonal
                ? ['titlePath' => $this->titlePath, 'seasonKey' => $this->seasonKey]
                : ['titlePath' => $this->titlePath],
        ];
    }
}
