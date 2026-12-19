<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Logging\LogThreshold;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * The Settings Logs viewer toolbar: which files it can open, and which levels it can
 * filter by.
 *
 * Both lists depend on state the page does not own, the log directory's contents and
 * `minimum_log_level`, so both go stale the moment either changes. Built inline in the
 * view they stay stale, because the page's Refresh button re-renders the file table and
 * nothing else, so a level lowered to Debug still offers Debug as unselectable and a log
 * file created after the page loaded never appears in the File dropdown until a full
 * reload.
 *
 * They live here so that the first paint, in
 * {@see \App\Web\Controllers\SettingsLogsController::index()}, and the refresh the viewer
 * performs while open, in {@see \App\Web\Controllers\SettingsLogsController::state()},
 * build the same two lists from the same code. A refresh cannot then describe the toolbar
 * differently from the way it was first rendered.
 */
final class LogViewerToolbar
{
    /**
     * The levels the viewer can filter by, least to most severe.
     *
     * Derived from {@see LogThreshold} rather than listed, so a new threshold reaches the
     * filter without a second edit. Not every case: `silent` is a write-side threshold
     * that admits nothing, never a level a line can carry, so it is not a filter floor
     * either. The order and membership mirror `LEVELS` in
     * `web/assets/js/app/log-lines.js`, which ranks the lines already on screen.
     *
     * @return list<string>
     */
    private static function levels(): array
    {
        $cases = array_values(array_filter(
            LogThreshold::cases(),
            static fn(LogThreshold $threshold): bool => $threshold !== LogThreshold::Silent,
        ));
        usort($cases, static fn(LogThreshold $a, LogThreshold $b): int => $a->rank() <=> $b->rank());

        return array_map(
            static fn(LogThreshold $threshold): string => strtoupper($threshold->value),
            $cases,
        );
    }

    /**
     * @param list<string> $liveNames Tailable (non-archive) log file names, in listing order.
     * @param string       $mainLogName Basename of the app's main log, the preferred default.
     * @param LogThreshold $floor The configured `minimum_log_level`.
     *
     * @return array{
     *     files: list<array{value: string, label: string}>,
     *     levels: list<array{value: string, label: string, disabled: bool, title: string}>,
     *     defaultFile: string,
     *     defaultLevel: string,
     *     minLevel: string
     * }
     */
    public function state(array $liveNames, string $mainLogName, LogThreshold $floor): array
    {
        return [
            'files'        => $this->fileOptions($liveNames),
            'levels'       => $this->levelOptions($floor),
            'defaultFile'  => $this->defaultFile($liveNames, $mainLogName),
            'defaultLevel' => $this->defaultLevel($floor),
            'minLevel'     => $floor->value,
        ];
    }

    /**
     * @param list<string> $liveNames
     * @return list<array{value: string, label: string}>
     */
    private function fileOptions(array $liveNames): array
    {
        return array_map(
            static fn(string $name): array => ['value' => $name, 'label' => $name],
            $liveNames,
        );
    }

    /**
     * A level below the write-side threshold cannot select anything the file does not
     * already hold, so it is offered but not selectable, with the reason on the option
     * itself. The rank comes from {@see LogThreshold} so the two orderings cannot drift.
     *
     * @return list<array{value: string, label: string, disabled: bool, title: string}>
     */
    private function levelOptions(LogThreshold $floor): array
    {
        $label = ucfirst($floor->value);

        return array_map(
            static function (string $level) use ($floor, $label): array {
                $threshold = LogThreshold::tryFromName($level);
                $belowFloor = $threshold !== null && $threshold->rank() < $floor->rank();

                return [
                    'value'    => $level,
                    'label'    => ucfirst(strtolower($level)),
                    'disabled' => $belowFloor,
                    'title'    => $belowFloor
                        ? 'Nothing is written at this level — logging is set to "' . $label
                          . '" under ' . NameMark::of(SettingsPath::Logs->value) . '.'
                        : '',
                ];
            },
            self::levels(),
        );
    }

    /**
     * The viewer opens at the lowest level the log actually carries, so the first thing
     * shown is everything there is rather than a floor that filters nothing.
     */
    private function defaultLevel(LogThreshold $floor): string
    {
        foreach (self::levels() as $level) {
            $threshold = LogThreshold::tryFromName($level);
            if ($threshold !== null && $threshold->rank() >= $floor->rank()) {
                return $level;
            }
        }

        // Only reachable at `silent`, which outranks every filterable level: nothing is
        // being written, so the least restrictive floor is the honest one to open at.
        return self::levels()[0];
    }

    /** @param list<string> $liveNames */
    private function defaultFile(array $liveNames, string $mainLogName): string
    {
        return in_array($mainLogName, $liveNames, true) ? $mainLogName : ($liveNames[0] ?? '');
    }
}
