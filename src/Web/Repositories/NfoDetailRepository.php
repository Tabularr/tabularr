<?php

declare(strict_types=1);

namespace App\Web\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;
use App\Nfo\Source\NfoWinningRow;

/**
 * What the Sources tab says of a title's NFO files: the file of the title, the one of the video that
 * is shown, how many of a series' episodes have one, and whom the one of an album's artist joined.
 */
class NfoDetailRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The title's own file, the one that speaks for it first, with its values. A release's text file
     * that is no NFO is left out, because nothing is wrong.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function titleFile(int $mediaTitleId): Result
    {
        return $this->runner->fetchOne(
            "SELECT t.*, f.file_path, f.file_name, f.status_json, f.state_kind, f.problem_kind, f.problem_line, f.read_at, f.role_kind,
                    COALESCE(t.is_winner, 0) AS speaks,
                    (SELECT value FROM shared_strings WHERE id = t.summary_id) AS summary,
                    (SELECT mf.id FROM media_files mf WHERE mf.file_path = f.file_path AND mf.deleted_at IS NULL) AS media_file_id
               FROM nfo_files f LEFT JOIN nfo_titles t ON t.nfo_file_id = f.id
              WHERE f.media_title_id = :id AND f.role_kind IN ('movie', 'series', 'album') AND f.deleted_at IS NULL
                AND f.state_kind IS NOT NULL AND f.state_kind <> 'not_nfo'
              ORDER BY COALESCE(t.is_winner, 0) DESC, f.file_path",
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'nfoTitleFile',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The NFO file of a series' video. `blocks` holds each block's season, episode, last episode,
     * whether the video holds it, and the entry it speaks of, and `episodes` holds the season, the
     * number, and the entry of each episode of the video, both as JSON lists in order.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function episodeFile(int $mediaFileId): Result
    {
        return $this->runner->fetchOne(
            /* sql-identifier: NfoWinningRow builds the subquery from the alias alone */
            "SELECT f.file_name, f.status_json, f.state_kind, f.problem_kind, f.problem_line,
                    (SELECT json_group_array(json_array(b.volume_number, b.entry_number, b.last_entry_number, b.numbers_fit, b.media_entry_id))
                       FROM (SELECT e.* FROM nfo_entries e WHERE e.nfo_file_id = f.id ORDER BY e.position) b) AS blocks,
                    (SELECT json_group_array(json_array(h.season, h.number, h.id))
                       FROM (SELECT mv.number AS season, me.number, me.id
                               FROM media_entry_items mei
                               JOIN media_entries me ON me.id = mei.media_entry_id
                               JOIN media_volumes mv ON mv.id = me.media_volume_id
                              WHERE mei.media_item_id = mf.media_item_id
                              ORDER BY mei.position) h) AS episodes
               FROM media_files mf
               JOIN nfo_files f ON f.id = " . NfoWinningRow::fileIdSubquery('mf') . "
              WHERE mf.id = :id AND f.role_kind = 'episode' AND f.state_kind <> 'not_nfo'",
            [':id' => [$mediaFileId, SQLITE3_INTEGER]],
            'nfoEpisodeFile',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The `artist.nfo` of an album's folder, else of the folder it lies in, with whom it joined.
     *
     * @return Result<array<string, mixed>|null>
     */
    public function artistFile(int $mediaTitleId): Result
    {
        return $this->runner->fetchOne(
            "SELECT n.*, f.file_path, f.file_name, f.status_json, f.state_kind, f.problem_kind, f.problem_line,
                    (SELECT w.musicbrainz_artist_id FROM nfo_people w WHERE w.person_id = n.person_id AND w.is_winner = 1) AS winner_artist_id
               FROM media_titles mt
               JOIN nfo_files f ON f.file_path IN (mt.title_path || '/artist.nfo', rtrim(mt.title_path, replace(mt.title_path, '/', '')) || 'artist.nfo')
               LEFT JOIN nfo_people n ON n.nfo_file_id = f.id
              WHERE mt.id = :id AND f.role_kind = 'artist' AND f.deleted_at IS NULL
                AND f.state_kind IS NOT NULL AND f.state_kind <> 'not_nfo'
              ORDER BY f.file_path = mt.title_path || '/artist.nfo' DESC",
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'nfoArtistFile',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * How many episodes of a series have a file, how many of them take values from an NFO file, and how
     * many of its NFO files give none, by reason.
     *
     * @return Result<array{episodes: int, speaking: int, written: int, differ: int, unreadable: int}>
     */
    public function episodeCounts(int $mediaTitleId): Result
    {
        /* sql-identifier: MediaItemKind::holdsItsEntriesSql() is literal SQL over a literal alias */
        $row = $this->runner->fetchOne(
            "SELECT (SELECT COUNT(*) FROM media_entries me WHERE me.media_title_id = :id AND EXISTS (
                        SELECT 1 FROM media_entry_items mei JOIN media_items hi ON hi.id = mei.media_item_id AND " . MediaItemKind::holdsItsEntriesSql('hi') . " JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
                         WHERE mei.media_entry_id = me.id)) AS episodes,
                    (SELECT COUNT(DISTINCT e.media_entry_id) FROM nfo_entries e WHERE e.media_title_id = :id AND e.is_winner = 1) AS speaking,
                    SUM(f.written_hash IS NOT NULL AND f.written_hash = f.content_hash) AS written,
                    SUM(f.state_kind = 'read' AND f.numbers_differ = 1) AS differ,
                    SUM(f.state_kind NOT IN ('read', 'not_nfo')) AS unreadable
               FROM nfo_files f
              WHERE f.media_title_id = :id AND f.role_kind IN ('episode', 'season') AND f.deleted_at IS NULL",
            [':id' => [$mediaTitleId, SQLITE3_INTEGER]],
            'nfoEpisodeCounts',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $counts = [];
        foreach (['episodes', 'speaking', 'written', 'differ', 'unreadable'] as $key) {
            $counts[$key] = RowCast::int($row->getValue()[$key] ?? null);
        }

        return Result::successWithArray($counts, 'NFO episode counts read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
