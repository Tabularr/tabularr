<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Core\Utils\NameMark;
use App\Core\Utils\ListWords;

/**
 * What Settings, Status, the Events page, Restore Watch History, and the Add to Plex dialog say about
 * a library whose agent has Tabularr as its primary provider, and about one with Tabularr dragged above
 * Plex Series or Plex Movie. Every surface takes its sentences from here, so they agree.
 *
 * What each sentence promises was measured on Plex Media Server 1.43.3, which the guide's fold on
 * agents describes.
 */
final class ProviderPrimaryWords
{
    /** Where in Plex a library's agent is changed. */
    public const string WHERE_IN_PLEX = 'In Plex, choose Manage Library and then Edit Library in the library\'s menu, open Advanced, and set Agent to Plex Series, or to Plex Movie for a library of movies, or to the agent Tabularr Metadata Provider (TV Shows) or Tabularr Metadata Provider (Movies) that Add to Plex made, which has one of them as its primary provider.';

    /** What a library on such an agent loses until it is moved back. */
    private const string COST = 'Until the library is moved back, chosen posters and the IMDb, TMDB, and TVDB IDs are gone, the same series in another library shows no watched marks, and ' . NameMark::OPEN . 'Restore Watch History' . NameMark::CLOSE . ' has to wait.';

    /**
     * The title of the warning on Settings, Status.
     *
     * @param list<string> $libraries
     */
    public static function title(string $server, array $libraries): string
    {
        return count($libraries) === 1
            ? $libraries[0] . ' on ' . $server . ' has Tabularr as its primary provider'
            : count($libraries) . ' libraries on ' . $server . ' have Tabularr as their primary provider';
    }

    /**
     * The warning on Settings, Status and on the Events page, which names the libraries and says what to do.
     *
     * @param list<string> $libraries
     */
    public static function warning(string $server, array $libraries): string
    {
        return sprintf(
            'The agent of %s on %s has Tabularr as its primary provider, so Plex matched every item in %s again under Tabularr\'s IDs. %s %s',
            ListWords::joined($libraries),
            $server,
            count($libraries) === 1 ? 'it' : 'them',
            self::COST,
            self::WHERE_IN_PLEX,
        );
    }

    /**
     * Why Restore Watch History refuses to write.
     *
     * @param list<string> $libraries
     */
    public static function restoreWaits(string $server, array $libraries): string
    {
        return sprintf(
            'Nothing was restored, because the agent of %s on %s has Tabularr as its primary provider. Plex matches every item again when the library is moved back, so marks restored now would count twice. In Plex, move %s back to Plex Series, or to Plex Movie for a library of movies, and then restore.',
            ListWords::joined($libraries),
            $server,
            count($libraries) === 1 ? 'it' : 'them',
        );
    }

    /**
     * Why Restore Watch History refuses to write when the server's libraries could not be read, so
     * nobody knows whether one of them has Tabularr as its primary provider.
     */
    public static function restoreCannotTell(string $server, string $reason): string
    {
        return sprintf(
            'Nothing was restored, because Tabularr could not read the agents of the libraries on %s. %s A restore made while a library\'s agent has Tabularr as its primary provider counts every mark twice, so run it again once Plex answers.',
            $server,
            rtrim($reason),
        );
    }

    /** The line on the Events page once a library has Plex Series or Plex Movie as its primary provider again. */
    public static function movedBack(string $server, string $library): string
    {
        return $library . ' on ' . $server . NameMark::fromStars(' no longer has Tabularr as its primary provider, so *Restore Watch History* can run.');
    }

    /** The warning beside a library in the Add to Plex dialog whose agent has Tabularr as its primary provider. */
    public static function besideLibrary(string $agent): string
    {
        return 'The agent ' . $agent . ' has Tabularr as its primary provider, so Plex matched every item in this library again under Tabularr\'s IDs. ' . self::COST . ' ' . self::WHERE_IN_PLEX;
    }

    /**
     * The note beside a library whose agent keeps Plex Series, or Plex Movie for a library of movies,
     * as its primary provider with Tabularr dragged above it.
     */
    public static function draggedAbove(bool $movies): string
    {
        return $movies
            ? NameMark::fromStars('Tabularr stands above *Plex Movie* in this agent, so the text that Tabularr sends replaces Plex\'s in this library. Nothing else changes.')
            : NameMark::fromStars('Tabularr stands above *Plex Series* in this agent, so the text that Tabularr sends, and the still images of episodes, replace Plex\'s in this library. Nothing else changes.');
    }
}
