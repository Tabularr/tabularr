<?php

declare(strict_types=1);

namespace App\Web\Query;

use App\Core\Database\BuiltQuery;

/** The statements that find the rows a MusicBrainz id names, each by equality on an index. */
final class GeneralSearchMusicBrainz
{
    private function __construct() {}

    /** The id a query is, or null for any other query. */
    public static function idOf(string $term): ?string
    {
        $trimmed = trim($term);

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $trimmed) === 1
            ? strtolower($trimmed)
            : null;
    }

    public static function titles(string $id): BuiltQuery
    {
        return self::named(
            'SELECT id, title AS name FROM media_titles WHERE musicbrainz_artist_id COLLATE NOCASE = :id
             UNION SELECT id, title FROM media_titles WHERE musicbrainz_release_group_id COLLATE NOCASE = :id
             UNION SELECT id, title FROM media_titles WHERE musicbrainz_release_id COLLATE NOCASE = :id
             UNION SELECT media_title_id, \'\' FROM media_entries WHERE musicbrainz_recording_id COLLATE NOCASE = :id
             UNION SELECT media_title_id, \'\' FROM media_entries WHERE musicbrainz_track_id COLLATE NOCASE = :id
             UNION SELECT media_title_id, \'\' FROM media_entries WHERE musicbrainz_work_id COLLATE NOCASE = :id',
            $id,
        );
    }

    public static function entries(string $id): BuiltQuery
    {
        return self::named(
            'SELECT id, name FROM media_entries WHERE musicbrainz_recording_id COLLATE NOCASE = :id
             UNION SELECT id, name FROM media_entries WHERE musicbrainz_track_id COLLATE NOCASE = :id
             UNION SELECT id, name FROM media_entries WHERE musicbrainz_work_id COLLATE NOCASE = :id',
            $id,
        );
    }

    public static function artists(string $id): BuiltQuery
    {
        return self::named('SELECT id, artist AS name, kind FROM media_titles WHERE musicbrainz_artist_id COLLATE NOCASE = :id', $id);
    }

    public static function people(string $id): BuiltQuery
    {
        return self::named('SELECT id, name FROM people WHERE musicbrainz_artist_id COLLATE NOCASE = :id', $id);
    }

    private static function named(string $sql, string $id): BuiltQuery
    {
        return new BuiltQuery($sql . ' LIMIT 1000', [':id' => [$id, SQLITE3_TEXT]]);
    }
}
