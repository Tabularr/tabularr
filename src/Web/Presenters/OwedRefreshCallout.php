<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Utils\ResultHandler;
use App\Library\OwedRefreshes\OpenOwedRefreshes;
use App\Library\OwedRefreshes\OwedRefreshReader;
use App\Tasks\Execution\TaskRegistry;

/**
 * The groups the owed refreshes callout on Settings → Libraries renders, one per preset.
 *
 * A group is heavy when any of its rows is, and it owes the union of its rows' libraries,
 * which is what its Run starts the preset on. See
 * `partials/settings/libraries/owed-refreshes.php`.
 *
 * @phpstan-type OwedRefreshRowView array{key: string, title: string, benefit: string, prerequisite: string|null, libraries: list<string>}
 * @phpstan-type OwedRefreshGroupView array{preset: string, label: string, heavy: bool, library_ids: list<int>, all_libraries: bool, rows: list<OwedRefreshRowView>}
 */
final class OwedRefreshCallout
{
    /** The Libraries menu's own label for Re-read Names, which no scan task carries. */
    private const string REREAD_NAMES_LABEL = 'Re-read Names';

    public function __construct(
        private readonly OwedRefreshReader $reader,
        private readonly TaskRegistry      $taskRegistry,
        private readonly ResultHandler     $resultHandler,
    ) {}

    /**
     * The groups to render, or none when nothing is owed or the read failed.
     *
     * @return list<OwedRefreshGroupView>
     */
    public function groups(): array
    {
        $openResult = $this->reader->open()->log($this->resultHandler, __METHOD__);
        if ($openResult->isFailure()) {
            return [];
        }

        return self::groupsOf($openResult->getValue(), $this->labelOf(...));
    }

    /**
     * @param \Closure(string): string $labelOf the name of a preset's run
     * @return list<OwedRefreshGroupView>
     */
    public static function groupsOf(OpenOwedRefreshes $open, \Closure $labelOf): array
    {
        $groups = [];
        foreach ($open->refreshes as $owed) {
            $preset = $owed->refresh->preset;
            $groups[$preset] ??= [
                'preset'        => $preset,
                'label'         => $labelOf($preset),
                'heavy'         => false,
                'library_ids'   => [],
                'all_libraries' => false,
                'rows'          => [],
            ];
            $groups[$preset]['heavy'] = $groups[$preset]['heavy'] || $owed->refresh->cost === OwedRefreshCost::Heavy;
            $groups[$preset]['library_ids'] = array_values(array_unique([
                ...$groups[$preset]['library_ids'],
                ...array_keys($owed->libraries),
            ]));
            $groups[$preset]['rows'][] = [
                'key'          => $owed->refresh->key,
                'title'        => $owed->refresh->title,
                'benefit'      => $owed->refresh->benefit,
                'prerequisite' => $owed->refresh->prerequisite,
                'libraries'    => array_values($owed->libraries),
            ];
        }

        foreach ($groups as &$group) {
            sort($group['library_ids']);
            $group['all_libraries'] = array_diff($open->libraryIds, $group['library_ids']) === [];
        }
        unset($group);

        return array_values($groups);
    }

    private function labelOf(string $preset): string
    {
        if ($preset === OwedRefresh::REREAD_NAMES) {
            return self::REREAD_NAMES_LABEL;
        }

        return $this->taskRegistry->scanTaskFor($preset)?->getLabel() ?? $preset;
    }
}
