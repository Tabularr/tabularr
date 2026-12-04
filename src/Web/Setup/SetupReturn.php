<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;

/**
 * Where Exit Setup goes: the page of Tabularr that opened Setup, or the media page.
 *
 * A link that opens Setup names its page in {@see SetupStep::RETURN_QUERY}, such as the Setup
 * link of the settings sidebar, and every link inside Setup carries that page on, so Exit Setup
 * returns there from any step. Only the address of a page of Tabularr itself is taken, compared
 * whole with the address of each page, so an address of another site, a path with a query, or
 * a page that does not exist returns to the media page.
 */
final class SetupReturn
{
    /** The media page, where Exit Setup goes when Setup was opened from no other page. */
    public const string MEDIA_PAGE = '/';

    /**
     * The page `$raw` names when it is the address of a page of Tabularr other than Setup, or ''
     * for the media page.
     */
    public static function accepted(string $raw): string
    {
        return in_array($raw, self::pages(), true) ? $raw : '';
    }

    /** Where Exit Setup goes for a page {@see accepted()} took. */
    public static function exitUrl(string $returnTo): string
    {
        return $returnTo === '' ? self::MEDIA_PAGE : $returnTo;
    }

    /** @return list<string> The address of every page of Tabularr that may open Setup. */
    private static function pages(): array
    {
        return [
            ...array_map(static fn(SettingsDestination $page): string => AppLink::url($page), SettingsDestination::cases()),
            ...array_map(
                static fn(AppDestination $page): string => AppLink::url($page),
                array_values(array_filter(AppDestination::cases(), static fn(AppDestination $page): bool => $page !== AppDestination::Setup)),
            ),
        ];
    }
}
