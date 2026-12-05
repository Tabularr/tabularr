<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * The names of a link's direction and what each one a person can choose does, in the words the
 * sync settings and the tag editor use, for the Title Tags page's Direction column and menus.
 */
final class TagLinkDirections
{
    /** The directions a person can set on a link, in the order the menus offer them. */
    public const array CHOICES = ['inbound', 'bidirectional'];

    /** The name of a direction as the Direction column shows it. */
    public static function label(?string $direction): string
    {
        return match ($direction) {
            'bidirectional' => 'Both Ways',
            'outbound' => 'Push',
            default => 'Pull',
        };
    }

    /** What choosing a direction does to the links of one connection. */
    public static function description(string $direction, string $connectionName): string
    {
        return $direction === 'bidirectional'
            ? 'Also adds the tag in ' . $connectionName . ' to each of its titles that has it here from you, a rule, or another connection.'
            : 'Reads the tag from ' . $connectionName . '.';
    }

    /**
     * What a direction change did, for the notice above the Imported list. One link is named by
     * the connection's tag it links.
     *
     * @param string|null $onlyName the connection's tag of the one link selected, or null when several were
     */
    public static function changedNotice(int $changed, ?string $onlyName, string $direction, string $connectionName): string
    {
        $both = $direction === 'bidirectional';
        if ($changed === 0) {
            $verb = $both ? 'sync' : 'pull';

            return $onlyName === null
                ? 'The selected links already ' . $verb . self::towards($both, $connectionName)
                : 'The ' . $onlyName . ' link already ' . $verb . 's' . self::towards($both, $connectionName);
        }
        if ($changed === 1) {
            return ($onlyName === null ? '1 link' : 'The ' . $onlyName . ' link') . ' now ' . ($both ? 'syncs' : 'pulls') . self::towards($both, $connectionName);
        }

        return CountFormatter::withNoun($changed, 'link', 'links') . ' now ' . ($both ? 'sync' : 'pull') . self::towards($both, $connectionName);
    }

    private static function towards(bool $both, string $connectionName): string
    {
        return ($both ? ' both ways with ' : ' from ') . $connectionName . '.';
    }
}
