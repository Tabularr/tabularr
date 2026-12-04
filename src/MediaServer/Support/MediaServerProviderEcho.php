<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionProperty;
use App\Connections\Registry\ConnectionTypes;
use App\MediaServer\MediaServerService;

/**
 * Whether a media server row repeats what Tabularr's own metadata provider sent the server, as SQL.
 *
 * Plex asks Tabularr's provider for a show's, a season's, an episode's, and a movie's text when the
 * agent of the library holds the provider, and shows what it answered. Plex's sync then reads that text
 * back, so it would count as Plex's and outlive the source Tabularr took it from. A library's agent is
 * read with the server's libraries, and the connection keeps the ids of the libraries whose agent holds
 * the provider as {@see ConnectionProperty::ProviderAgentLibraries}. In such a library the merge reads
 * none of the row's fields the provider sends, as Tabularr reads nothing of an NFO file it wrote, see
 * {@see MediaServerNfoEcho}. The row's ids, ratings, and other fields still count, because the provider
 * sends none of them, and the agent's primary provider, Plex Series or Plex Movie, matched the item.
 *
 * Plex cannot say which of a field's values came from Tabularr and which from its other providers, so a
 * value Plex's own provider gave for a field Tabularr left out does not count either.
 *
 * The fragments are static SQL text over a caller's literal aliases, with no bound value.
 */
final class MediaServerProviderEcho
{
    /** The merge's fields of a title that the provider sends and a media server holds. */
    public const array TITLE_FIELDS = ['title', 'original_title', 'release_date', 'release_year', 'summary_id', 'tagline', 'certification', 'genres_json', 'studio', 'collection'];

    /** The merge's fields of a season that the provider sends. */
    public const array VOLUME_FIELDS = ['name', 'summary_id'];

    /** The merge's fields of an episode that the provider sends. */
    public const array ENTRY_FIELDS = ['name', 'release_date', 'summary_id'];

    /**
     * Whether a server's libraries can have an agent that holds Tabularr's provider, which is so of a
     * server whose library agents Tabularr can change, and of no other.
     */
    public static function applies(MediaServerService $service): bool
    {
        return in_array(ConnectionChange::LibraryAgents, ConnectionTypes::find($service->value)->changes ?? [], true);
    }

    /**
     * A LEFT JOIN that finds the row's connection under `$echoAlias` only where the row's library is one
     * whose agent holds the provider, so `$echoAlias.id IS NULL` says the row is no echo. The join finds
     * one row at most, because it joins the connection by its key.
     */
    public static function join(string $echoAlias, string $rowAlias): string
    {
        return "\n                LEFT JOIN connections " . $echoAlias . ' ON ' . $echoAlias . '.id = ' . $rowAlias . '.connection_id AND ' . self::holds($echoAlias . '.properties_json', $rowAlias . '.remote_library_id');
    }

    /** The SQL boolean that the row under `$alias` is in a library whose agent holds the provider. */
    public static function predicate(string $alias): string
    {
        return 'EXISTS (SELECT 1 FROM connections pec WHERE pec.id = ' . $alias . '.connection_id AND ' . self::holds('pec.properties_json', $alias . '.remote_library_id') . ')';
    }

    /**
     * The column of a media server row, or NULL where the row is an echo.
     *
     * @param string $value The column as the select reads it.
     */
    public static function column(string $value, string $echoAlias): string
    {
        return 'CASE WHEN ' . $echoAlias . '.id IS NULL THEN ' . $value . ' END';
    }

    private static function holds(string $properties, string $libraryId): string
    {
        return "EXISTS (SELECT 1 FROM json_each(CASE WHEN json_valid(" . $properties . ") THEN " . $properties . " ELSE '{}' END, '$.\"" . ConnectionProperty::ProviderAgentLibraries->value . "\"') pel"
            . ' WHERE pel.value = ' . $libraryId . ')';
    }
}
