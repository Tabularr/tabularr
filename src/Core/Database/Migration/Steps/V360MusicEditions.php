<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Files\AlbumEditions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v359 to v360: each song of an album has a track of its own when two releases of the album hold a
 * song at the same disc and number, as docs/MEDIA_IDENTITY.md "Two releases in one album folder" says.
 *
 * A disc gets an edition, `media_volumes.edition`, empty for every season, film, and album the version
 * before held, and the unique index `idx_media_volumes_title_number` keeps its name and condition and
 * takes the edition between the title and the number, because two releases of one album each have a
 * disc 1, which the owner allowed by name on 2026-12-19. No index is removed.
 *
 * The version before kept one track for each disc and number of an album, so two songs of different
 * releases at one place shared a track. Each such track that two songs share is decided by
 * {@see AlbumEditions}, which a scan asks too: the song of the release that holds most of the album
 * stays on the track, and each other song gets a track at the same disc and number on its release's
 * edition, named by its MusicBrainz release ID, else by its album tag, with its own tags' title,
 * MusicBrainz IDs, and duration. Its line's link to the shared track is kept in the link history and
 * a link to its own track is added, its side files follow it, and its media server rows follow it,
 * while the Lidarr rows stay on the shared track, which Lidarr reads as the album's own edition. A
 * value the shared track took from the song that left it, such as its title, becomes the staying
 * song's. One transaction covers it, so a failure changes nothing, and a second run finds nothing to
 * change.
 */
final class V360MusicEditions implements MigrationStep
{
    /** The extensions of an audio file, as {@see \App\Core\Files\FileTypeService} named them when the step shipped. */
    private const string AUDIO_EXTENSIONS = "'mp3', 'flac', 'aac', 'ogg', 'opus', 'wav', 'aiff', 'aif', 'alac', 'm4a', 'wma', 'mka', 'oga', 'ra', 'dts', 'ac3',
        'eac3', 'truehd', 'wv', 'mp2', 'mpc', 'spx', 'tak', 'ofr', 'm4b', 'aifc', 'dsf'";

    /** The values of a track a song's tags give, and the column of each. */
    private const array TAG_COLUMNS = [
        'name' => 'track_title',
        'duration' => 'duration',
        'musicbrainz_recording_id' => 'mb_recording',
        'musicbrainz_track_id' => 'mb_track',
        'musicbrainz_work_id' => 'mb_work',
    ];

    public function targetVersion(): int
    {
        return 360;
    }

    public function describe(): string
    {
        return 'Giving each song of another release of an album a track of its own';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $ddl->addColumnIfMissing('media_volumes', 'edition', "TEXT NOT NULL DEFAULT ''");
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin giving each song its track: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $done = $this->applyInTransaction($db, $logger);
        if ($done->isFailure()) {
            $db->exec('ROLLBACK');

            return $done;
        }
        if ($db->exec('COMMIT') === false) {
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not keep the tracks of the songs: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $logger->info('Each song of another release of an album has a track of its own: ' . (Json::encodeDisplayValue($done->getValue()) ?? ''), $category);

        return Result::success('Each song of another release of an album has a track of its own.', LogLevel::Debug)->withCategory($category);
    }

    /** @return Result<array<string, int>> */
    private function applyInTransaction(SqliteConnection $db, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach ([
            'DROP INDEX IF EXISTS idx_media_volumes_title_number',
            'CREATE UNIQUE INDEX idx_media_volumes_title_number ON media_volumes(media_title_id, edition, number) WHERE number IS NOT NULL',
        ] as $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not give each disc its edition in its key: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        $runner = new SqliteStatementRunner($db, $logger);
        // The read keeps only the IDs of the albums with a shared track, a number each.
        /** @var list<int> $titleIds */
        $titleIds = [];
        $albums = $runner->fetchUntil(
            "SELECT DISTINCT l.media_title_id AS title_id
               FROM media_entry_items l
               JOIN media_titles t ON t.id = l.media_title_id AND t.kind = 'album'
               JOIN media_files f ON f.media_item_id = l.media_item_id AND f.deleted_at IS NULL
                AND lower(f.file_extension) IN (" . self::AUDIO_EXTENSIONS . ")
              GROUP BY l.media_entry_id
             HAVING COUNT(DISTINCT l.media_item_id) > 1",
            [],
            'V360MusicEditions albums with a shared track',
            function (array $row) use (&$titleIds): bool {
                $titleIds[] = RowCast::int($row['title_id'] ?? null);

                return true;
            },
            $category,
        );
        if ($albums->isFailure()) {
            return $albums;
        }
        $now = DbClock::now();
        $counts = ['albums_read' => 0, 'songs_given_their_track' => 0, 'tracks_made' => 0, 'discs_made' => 0];
        foreach ($titleIds as $titleId) {
            $counts['albums_read']++;
            $album = $this->splitAlbum($db, $runner, $titleId, $now, $counts);
            if ($album->isFailure()) {
                return $album;
            }
        }

        return Result::successWithArray($counts);
    }

    /**
     * Decides one album and gives each song that leaves the album's own edition its track.
     *
     * @param array<string, int> $counts
     * @return Result<null>
     */
    private function splitAlbum(SqliteConnection $db, SqliteStatementRunner $runner, int $titleId, string $now, array &$counts): Result
    {
        $category = LogCategory::forClass(self::class);
        // A song is a live audio file with tags, the only one of its line, whose line links one track;
        // a whole album in one file links every track of its cue sheet and is no song here.
        $read = $runner->fetchAll(
            'SELECT f.id AS file_id, f.media_item_id AS item_id, l.media_entry_id AS entry_id, l.position AS position,
                    e.number AS track, v.number AS disc, v.name AS disc_name, tags.musicbrainz_release_id AS release_id, tags.album AS album,
                    tags.track_title AS track_title, tags.disc_subtitle AS disc_subtitle, tags.musicbrainz_recording_id AS mb_recording,
                    tags.musicbrainz_track_id AS mb_track, tags.musicbrainz_work_id AS mb_work,
                    CASE WHEN g.duration > 0 THEN g.duration END AS duration
               FROM media_items i
               JOIN media_files f ON f.media_item_id = i.id AND f.deleted_at IS NULL AND lower(f.file_extension) IN (' . self::AUDIO_EXTENSIONS . ')
               JOIN mediainfo_music_tags tags ON tags.media_file_id = f.id
               LEFT JOIN mediainfo_general_tracks g ON g.media_file_id = f.id
               JOIN media_entry_items l ON l.media_item_id = i.id
               JOIN media_entries e ON e.id = l.media_entry_id
               JOIN media_volumes v ON v.id = e.media_volume_id
              WHERE i.media_title_id = :title
                AND (SELECT COUNT(*) FROM media_entry_items o WHERE o.media_item_id = i.id) = 1
                AND (SELECT COUNT(*) FROM media_files o WHERE o.media_item_id = i.id AND o.deleted_at IS NULL
                        AND lower(o.file_extension) IN (' . self::AUDIO_EXTENSIONS . ')) = 1
              ORDER BY f.id',
            [':title' => [$titleId, SQLITE3_INTEGER]],
            'V360MusicEditions songs of an album',
            $category,
        );
        if ($read->isFailure()) {
            return $read;
        }
        /** @var array<int, array<string, mixed>> $songs */
        $songs = [];
        /** @var array<int, list<int>> $places */
        $places = [];
        foreach ($read->getValue() as $row) {
            $fileId = RowCast::int($row['file_id'] ?? null);
            $songs[$fileId] = $row;
            $places[RowCast::int($row['entry_id'] ?? null)][] = $fileId;
        }
        $editions = AlbumEditions::decide(
            array_map(static fn(array $row): array => ['release' => RowCast::nullableString($row['release_id'] ?? null), 'album' => RowCast::nullableString($row['album'] ?? null)], $songs),
            array_values($places),
        );
        foreach ($editions as $fileId => $edition) {
            $song = $songs[$fileId];
            $sharedId = RowCast::int($song['entry_id'] ?? null);
            $entryId = $this->trackOnEdition($db, $runner, $titleId, $edition, $song, $now, $counts);
            if ($entryId->isFailure()) {
                return $entryId;
            }
            $moved = $this->moveSong($runner, $song, $sharedId, $entryId->getValue(), $now);
            if ($moved->isFailure()) {
                return $moved;
            }
            $staying = null;
            foreach ($places[$sharedId] as $otherId) {
                if (!isset($editions[$otherId])) {
                    $staying = $songs[$otherId];
                    break;
                }
            }
            if ($staying !== null) {
                $taken = $this->takeBackWhatTheSongLeft($runner, $sharedId, $song, $staying, $now);
                if ($taken->isFailure()) {
                    return $taken;
                }
            }
            $counts['songs_given_their_track']++;
        }

        return Result::success('Album decided.', LogLevel::Debug);
    }

    /**
     * The track at the song's disc and number on the edition, made with the song's tags where there is none.
     *
     * @param array<string, mixed> $song
     * @param array<string, int> $counts
     * @return Result<int>
     */
    private function trackOnEdition(SqliteConnection $db, SqliteStatementRunner $runner, int $titleId, string $edition, array $song, string $now, array &$counts): Result
    {
        $disc = RowCast::nullableInt($song['disc'] ?? null);
        $track = RowCast::int($song['track'] ?? null);
        $volume = $runner->fetchOne(
            'SELECT id FROM media_volumes WHERE media_title_id = :title AND edition = :edition AND number IS :disc',
            [':title' => [$titleId, SQLITE3_INTEGER], ':edition' => [$edition, SQLITE3_TEXT], ':disc' => [$disc, $disc === null ? SQLITE3_NULL : SQLITE3_INTEGER]],
            'V360MusicEditions disc of an edition',
        );
        if ($volume->isFailure()) {
            return $volume;
        }
        $volumeId = RowCast::int($volume->getValue()['id'] ?? null);
        if ($volumeId < 1) {
            $name = RowCast::nullableString($song['disc_subtitle'] ?? null);
            $made = $runner->execute(
                'INSERT INTO media_volumes (media_title_id, number, name, edition, created_at, updated_at) VALUES (:title, :disc, :name, :edition, :now, :now)',
                [
                    ':title' => [$titleId, SQLITE3_INTEGER],
                    ':disc' => [$disc, $disc === null ? SQLITE3_NULL : SQLITE3_INTEGER],
                    ':name' => [$name, $name === null ? SQLITE3_NULL : SQLITE3_TEXT],
                    ':edition' => [$edition, SQLITE3_TEXT],
                    ':now' => [$now, SQLITE3_TEXT],
                ],
                'V360MusicEditions make the disc of an edition',
            );
            if ($made->isFailure()) {
                return $made;
            }
            $volumeId = $db->lastInsertRowID();
            $counts['discs_made']++;
        }
        $entry = $runner->fetchOne(
            'SELECT id FROM media_entries WHERE media_volume_id = :volume AND number = :track',
            [':volume' => [$volumeId, SQLITE3_INTEGER], ':track' => [$track, SQLITE3_INTEGER]],
            'V360MusicEditions track of an edition',
        );
        if ($entry->isFailure()) {
            return $entry;
        }
        $entryId = RowCast::int($entry->getValue()['id'] ?? null);
        if ($entryId > 0) {
            return Result::successWithInt($entryId);
        }
        $duration = RowCast::nullableFloat($song['duration'] ?? null);
        $made = $runner->execute(
            'INSERT INTO media_entries (media_volume_id, media_title_id, number, name, duration, musicbrainz_recording_id, musicbrainz_track_id,
                    musicbrainz_work_id, created_at, updated_at)
             VALUES (:volume, :title, :track, :name, :duration, :mb_recording, :mb_track, :mb_work, :now, :now)',
            [
                ':volume' => [$volumeId, SQLITE3_INTEGER],
                ':title' => [$titleId, SQLITE3_INTEGER],
                ':track' => [$track, SQLITE3_INTEGER],
                ':duration' => [$duration, $duration === null ? SQLITE3_NULL : SQLITE3_FLOAT],
                ':now' => [$now, SQLITE3_TEXT],
                ...self::textBindings($song, [':name' => 'track_title', ':mb_recording' => 'mb_recording', ':mb_track' => 'mb_track', ':mb_work' => 'mb_work']),
            ],
            'V360MusicEditions make the track of an edition',
        );
        if ($made->isFailure()) {
            return $made;
        }
        $counts['tracks_made']++;

        return Result::successWithInt($db->lastInsertRowID());
    }

    /**
     * Keeps the links of the song's line and of its side files' lines to the shared track in the link
     * history, points them at the song's own track at the same position, and moves its media server rows.
     *
     * @param array<string, mixed> $song
     * @return Result<null>
     */
    private function moveSong(SqliteStatementRunner $runner, array $song, int $sharedId, int $entryId, string $now): Result
    {
        $itemId = RowCast::int($song['item_id'] ?? null);
        $bindings = [
            ':item' => [$itemId, SQLITE3_INTEGER],
            ':shared' => [$sharedId, SQLITE3_INTEGER],
            ':entry' => [$entryId, SQLITE3_INTEGER],
            ':file' => [RowCast::int($song['file_id'] ?? null), SQLITE3_INTEGER],
            ':now' => [$now, SQLITE3_TEXT],
        ];
        foreach ([
            'keep the links' => 'INSERT INTO media_entry_item_spans (media_entry_id, media_item_id, position, started_at, ended_at)
                 SELECT media_entry_id, media_item_id, position, created_at, :now FROM media_entry_items
                  WHERE media_entry_id = :shared AND (media_item_id = :item OR media_item_id IN (SELECT c.id FROM media_items c WHERE c.video_item_id = :item))',
            'move the links' => 'UPDATE media_entry_items SET media_entry_id = :entry, created_at = :now
                  WHERE media_entry_id = :shared AND (media_item_id = :item OR media_item_id IN (SELECT c.id FROM media_items c WHERE c.video_item_id = :item))',
            'move the server rows' => 'UPDATE mediaserver_entries SET media_entry_id = :entry
                  WHERE media_entry_id IS NOT :entry
                    AND (connection_id, remote_id) IN (SELECT connection_id, remote_id FROM mediaserver_files
                                                        WHERE media_file_id = :file AND remote_id IS NOT NULL)',
        ] as $what => $sql) {
            $used = array_filter($bindings, static fn(string $name): bool => str_contains($sql, $name), ARRAY_FILTER_USE_KEY);
            $done = $runner->execute($sql, $used, 'V360MusicEditions ' . $what);
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('Song moved.', LogLevel::Debug);
    }

    /**
     * Gives the shared track the staying song's value of each tag the track took from the song that
     * left it, such as the title, where the staying song has one.
     *
     * @param array<string, mixed> $left
     * @param array<string, mixed> $staying
     * @return Result<null>
     */
    private function takeBackWhatTheSongLeft(SqliteStatementRunner $runner, int $entryId, array $left, array $staying, string $now): Result
    {
        $sets = [];
        $bindings = [':entry' => [$entryId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]];
        foreach (self::TAG_COLUMNS as $column => $field) {
            $leftValue = $left[$field] ?? null;
            $stayingValue = $staying[$field] ?? null;
            if ($leftValue === null || $stayingValue === null || $leftValue === $stayingValue) {
                continue;
            }
            $type = $column === 'duration' ? SQLITE3_FLOAT : SQLITE3_TEXT;
            $sets[] = $column . ' = CASE WHEN ' . $column . ' IS :left_' . $column . ' THEN :staying_' . $column . ' ELSE ' . $column . ' END';
            $bindings[':left_' . $column] = [$leftValue, $type];
            $bindings[':staying_' . $column] = [$stayingValue, $type];
        }
        if ($sets === []) {
            return Result::success('Nothing to take back.', LogLevel::Debug);
        }

        /* sql-identifier: each column name comes from TAG_COLUMNS, a literal */
        $taken = $runner->execute(
            'UPDATE media_entries SET ' . implode(', ', $sets) . ', updated_at = :now WHERE id = :entry',
            $bindings,
            'V360MusicEditions take back the shared track',
        );

        return $taken->isFailure() ? $taken : Result::success('Shared track taken back.', LogLevel::Debug);
    }

    /**
     * @param array<string, mixed> $song
     * @param array<string, string> $names
     * @return array<string, array{?string, int}>
     */
    private static function textBindings(array $song, array $names): array
    {
        $bindings = [];
        foreach ($names as $name => $field) {
            $value = RowCast::nullableString($song[$field] ?? null);
            $bindings[$name] = [$value, $value === null ? SQLITE3_NULL : SQLITE3_TEXT];
        }

        return $bindings;
    }
}
