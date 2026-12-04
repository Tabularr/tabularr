<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

/**
 * The order every list of task categories shows them in, such as the task picker's side list and
 * the type cards of the schedule and preset dialogs.
 *
 * The categories run in alphabetical order, except that Connections comes right after Manage,
 * because its tasks were Manage's until they were split off and a person looks for them there. A
 * category that is not listed, such as one a script task declares, comes after these in
 * alphabetical order.
 */
final class TaskCategories
{
    /** @var list<string> */
    public const array ORDER = [
        'audio',
        'check',
        'convert',
        'edit',
        'export',
        'find',
        'fix',
        'general',
        'manage',
        'connections',
        'metadata',
        'rename',
        'report',
        'subtitles',
        'system',
    ];

    /** A category's place in {@see ORDER}, or the place after every listed one. */
    public static function rank(string $category): int
    {
        $rank = array_search($category, self::ORDER, true);

        return $rank === false ? count(self::ORDER) : $rank;
    }

    /** Sorts two categories by {@see rank()}, and two unlisted ones by name. */
    public static function compare(string $a, string $b): int
    {
        return [self::rank($a), $a] <=> [self::rank($b), $b];
    }
}
