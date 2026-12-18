<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Core\Utils\PathNormalizer;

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

    /**
     * The label of the unit row `$key` names in two parts: the name of its title folder or file, which
     * a row too narrow for the label shortens, and the rest, where the unit is and its season, as " in
     * Anime Shows Dual: Season 01", which the row keeps whole so two units of one title never read the
     * same. A label that does not start with that name, such as one a task wrote itself, is one part.
     *
     * @return array{string, string} the head and the tail, which is '' when the label is one part
     */
    public static function nameParts(string $key, string $label): array
    {
        $bar = strrpos($key, '|');
        $named = $bar !== false && str_ends_with($label, ': ' . substr($key, $bar + 1)) ? substr($key, 0, $bar) : $key;
        $head = basename(PathNormalizer::toUnix($named));
        if ($head === '' || strlen($label) <= strlen($head) || !str_starts_with($label, $head)) {
            return [$label, ''];
        }

        return [$head, substr($label, strlen($head))];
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
