<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Logging\LogThreshold;

/**
 * The `minimum_log_level` / `task_log_level` dropdown contents, derived from
 * {@see LogThreshold} rather than written out.
 *
 * A dropdown written out as a literal drops a threshold. Notice is a real level, written
 * from a couple of dozen places and offered as a filter on the Settings Logs page, and a
 * literal list that omits it leaves a level a user can read in the viewer and never
 * choose as a floor.
 *
 * Nothing here decides anything. Severity order comes from {@see LogThreshold::rank()},
 * and membership is every case, so adding a threshold puts it in both dropdowns.
 *
 * `Silent` is included, unlike in the viewer's filter, where "silent" is not a level a
 * line can carry. See {@see LogViewerToolbar}. A floor of "write nothing" is a legitimate
 * choice here.
 */
final class LogThresholdOptions
{
    /**
     * Every threshold, least to most restrictive, as combobox options.
     *
     * @return list<array{value: string, label: string}>
     */
    public static function forSelect(): array
    {
        $cases = LogThreshold::cases();
        usort($cases, static fn(LogThreshold $a, LogThreshold $b): int => $a->rank() <=> $b->rank());

        return array_map(
            static fn(LogThreshold $threshold): array => [
                'value' => $threshold->value,
                'label' => ucfirst($threshold->value),
            ],
            $cases,
        );
    }
}
