<?php

declare(strict_types=1);

namespace App\Library\Identity;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Files\DeleteReason;

/**
 * Owns `media_title_move_pairs`, the pairs of titles a copy then a delete left, and the reads that
 * find and list them.
 *
 * A pair is open while nobody chose Keep Both, its kept title holds no live file and is gone,
 * and its new title holds a live file. A kept title that left with its library or its library
 * path pairs only with a title found at or after that removal, unless a scan matched every one
 * of its files to the new title while its storage listed nothing, which `matched_while_away`
 * records. A pair that stops being open is left in place and read
 * as closed, because a returning file can make it open again. See docs/MEDIA_IDENTITY.md
 * "A title copied then deleted is offered as a pair".
 */
class MediaTitleMovePairRepository
{
    /**
     * How the title `o` was last removed: the reason of its most recently removed file version,
     * leaving out renames, because a rename keeps a file on its title. `:renamed` binds it.
     */
    private const string GONE_REASON_OF_O = '(SELECT mf.deleted_reason FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
             WHERE mi.media_title_id = o.id AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IS NOT :renamed
             ORDER BY mf.deleted_at DESC, mf.id DESC LIMIT 1)';

    /** When the title `o` was last removed: the time of the file {@see self::GONE_REASON_OF_O} reads. */
    private const string GONE_TIME_OF_O = '(SELECT mf.deleted_at FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
             WHERE mi.media_title_id = o.id AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IS NOT :renamed
             ORDER BY mf.deleted_at DESC, mf.id DESC LIMIT 1)';

    /** The reasons of a file that left with its library or its library path. */
    private const array LEFT_WITH_LIBRARY = [DeleteReason::LIBRARY_PATH_DELETED, DeleteReason::LIBRARY_DELETED];

    /** Each pair `p` with its old title `o` and its new title `n`. */
    private const string PAIRS_SQL = 'FROM media_title_move_pairs p
          JOIN media_titles o ON o.id = p.media_title_id
          JOIN media_titles n ON n.id = p.new_media_title_id';

    /**
     * Whether the pair `p` is open, read from the files of its titles, which costs a few seeks for
     * each pair and so is read only to keep the stored `open` column current, see
     * {@see self::openPairIds()}. {@see self::goneBindings()} binds the reasons a title counts as gone by.
     */
    private const string OPEN_CONDITION = 'p.kept_apart_at IS NULL
           AND NOT EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                            WHERE mi.media_title_id = o.id AND mf.deleted_at IS NULL)
           AND (' . self::GONE_REASON_OF_O . ' IN (:missing, :moved)
                OR (' . self::GONE_REASON_OF_O . ' IN (:path_removed, :library_removed)
                    AND (p.matched_while_away = 1 OR n.created_at >= ' . self::GONE_TIME_OF_O . ')))
           AND EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                        WHERE mi.media_title_id = n.id AND mf.deleted_at IS NULL)';

    /**
     * The open pairs, for a count or a page, read from the stored `open` column through its
     * index, so the count the top bar shows costs one seek for each open pair. `:kinds` is a JSON
     * list of title kinds, or null for every kind.
     *
     * The index is named because a library with no pair has no planner statistics for the table,
     * and SQLite then reads every title and looks for its pairs: 5 to 106 ms on a large library,
     * where the index answers in under a millisecond.
     */
    private const string OPEN_SQL = 'FROM media_title_move_pairs p INDEXED BY idx_media_title_move_pairs_open
          JOIN media_titles o ON o.id = p.media_title_id
          JOIN media_titles n ON n.id = p.new_media_title_id
         WHERE p.open = 1
           AND (:kinds IS NULL OR o.kind IN (SELECT value FROM json_each(:kinds)))';

    /**
     * What a row of the page shows of both titles. The missing files are each item's last
     * versions, removed together when the title emptied, so an upgrade replaced long before
     * is not counted and both counts are files.
     */
    private const string PAIR_COLUMNS = 'p.id, p.media_title_id, p.new_media_title_id, p.found_at,
           o.kind, o.title, o.release_year, o.title_path, n.title_path AS new_title_path,
           (SELECT COUNT(*) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
             WHERE mi.media_title_id = o.id AND mf.deleted_reason IN (:missing, :moved, :path_removed, :library_removed)
               AND mf.deleted_at = (SELECT MAX(last.deleted_at) FROM media_files last WHERE last.media_item_id = mi.id)) AS missing_files,
           (SELECT COUNT(*) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
             WHERE mi.media_title_id = n.id AND mf.deleted_at IS NULL) AS new_files,
           (SELECT json_group_array(label) FROM (SELECT DISTINCT tg.label FROM media_title_tags mtt
              JOIN tags tg ON tg.id = mtt.tag_id WHERE mtt.media_title_id = o.id ORDER BY tg.label)) AS tags_json,
           (SELECT json_group_array(service) FROM (SELECT DISTINCT mmt.service FROM mediamanager_titles mmt
              WHERE mmt.media_title_id = o.id ORDER BY mmt.service)) AS managers_json';

    /** Whether the title `s` holds a live file. */
    private const string LIVE_FILE_OF_S = 'EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                 WHERE mi.media_title_id = s.id AND mf.deleted_at IS NULL)';

    /** Whether the title `p` holds a live file. */
    private const string LIVE_FILE_OF_P = 'EXISTS (SELECT 1 FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                 WHERE mi.media_title_id = p.id AND mf.deleted_at IS NULL)';

    /**
     * The seed and partner of each pair of titles of one kind that share an id, of which one
     * holds a live file and the other holds none, one indexed seek per id.
     *
     * Only such a pair can be offered, because a pair is a title with no live file and a title
     * that holds its files, so two titles that both hold live files are never read. That keeps
     * the read small when many titles share an id and all of them hold files, as on a first scan
     * of a library that holds several copies of each title: 625 copies of 30 series made 11.7
     * million pairs of two titles with live files, and reading them all ran a scan with 4 GB of
     * memory out of it. A seed with no live file is read with each title of its kind that shares
     * an id and holds one. A seed that holds one is read with the titles that hold none, which
     * are found once for each id the seeds hold, and not once for each seed, so a thousand seeds
     * that share one id look at the titles with that id once.
     *
     * Each `CROSS JOIN` keeps the tables in the order written and each `INDEXED BY` names the
     * id's own index, because the planner cannot be left to choose either. A library no source
     * has named holds no id, so true statistics record every title under one value of each id
     * index, and the planner then reads every title of a kind once per title, which took 6
     * minutes for 82,000 titles. A seed without the id seeks nothing, because NULL equals no
     * value.
     */
    private const string SHARING_AN_ID_SQL = 'WITH seed AS MATERIALIZED (
            SELECT s.id, s.kind, s.tvdb_id, s.tmdb_id, s.musicbrainz_release_group_id AS mb, ' . self::LIVE_FILE_OF_S . ' AS live
              FROM json_each(:ids) j CROSS JOIN media_titles s ON s.id = j.value
        ),
        held AS MATERIALIZED (SELECT id FROM seed WHERE live = 1),
        gone_tvdb AS MATERIALIZED (
            SELECT p.id, p.kind, p.tvdb_id FROM (SELECT DISTINCT kind, tvdb_id FROM seed WHERE live = 1 AND tvdb_id IS NOT NULL) v
              CROSS JOIN media_titles p INDEXED BY idx_media_titles_tvdb_id ON p.tvdb_id = v.tvdb_id AND p.kind = v.kind
             WHERE NOT ' . self::LIVE_FILE_OF_P . '
        ),
        gone_tmdb AS MATERIALIZED (
            SELECT p.id, p.kind, p.tmdb_id FROM (SELECT DISTINCT kind, tmdb_id FROM seed WHERE live = 1 AND tmdb_id IS NOT NULL) v
              CROSS JOIN media_titles p INDEXED BY idx_media_titles_tmdb_id ON p.tmdb_id = v.tmdb_id AND p.kind = v.kind
             WHERE NOT ' . self::LIVE_FILE_OF_P . '
        ),
        gone_mb AS MATERIALIZED (
            SELECT p.id, p.kind, p.musicbrainz_release_group_id AS mb FROM (SELECT DISTINCT kind, lower(mb) AS mb FROM seed WHERE live = 1 AND mb IS NOT NULL) v
              CROSS JOIN media_titles p INDEXED BY idx_media_titles_musicbrainz_release_group
                ON p.musicbrainz_release_group_id = v.mb COLLATE NOCASE AND p.kind = v.kind
             WHERE NOT ' . self::LIVE_FILE_OF_P . '
        )
        SELECT seed.id AS seed_id, p.id AS partner_id
          FROM seed CROSS JOIN media_titles p INDEXED BY idx_media_titles_tvdb_id
            ON p.tvdb_id = seed.tvdb_id AND p.kind = seed.kind AND p.id <> seed.id
         WHERE seed.live = 0 AND ' . self::LIVE_FILE_OF_P . '
        UNION
        SELECT seed.id, p.id
          FROM seed CROSS JOIN media_titles p INDEXED BY idx_media_titles_tmdb_id
            ON p.tmdb_id = seed.tmdb_id AND p.kind = seed.kind AND p.id <> seed.id
         WHERE seed.live = 0 AND ' . self::LIVE_FILE_OF_P . '
        UNION
        SELECT seed.id, p.id
          FROM seed CROSS JOIN media_titles p INDEXED BY idx_media_titles_musicbrainz_release_group
            ON p.musicbrainz_release_group_id = seed.mb COLLATE NOCASE AND p.kind = seed.kind AND p.id <> seed.id
         WHERE seed.live = 0 AND ' . self::LIVE_FILE_OF_P . '
        UNION
        SELECT p.id, g.id
          FROM gone_tvdb g CROSS JOIN media_titles p INDEXED BY idx_media_titles_tvdb_id
            ON p.tvdb_id = g.tvdb_id AND p.kind = g.kind AND p.id <> g.id
         WHERE p.id IN held
        UNION
        SELECT p.id, g.id
          FROM gone_tmdb g CROSS JOIN media_titles p INDEXED BY idx_media_titles_tmdb_id
            ON p.tmdb_id = g.tmdb_id AND p.kind = g.kind AND p.id <> g.id
         WHERE p.id IN held
        UNION
        SELECT p.id, g.id
          FROM gone_mb g CROSS JOIN media_titles p INDEXED BY idx_media_titles_musicbrainz_release_group
            ON p.musicbrainz_release_group_id = g.mb COLLATE NOCASE AND p.kind = g.kind AND p.id <> g.id
         WHERE p.id IN held';

    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * Each title another of these titles shares a TheTVDB, TMDB or MusicBrainz release group id
     * with, of the same kind, when one of the two holds a live file and the other holds none, as
     * pairs of a given title and its partner. Each indexed id is read on its own, so SQLite seeks
     * its index rather than reading every title, see {@see self::SHARING_AN_ID_SQL}.
     *
     * @param list<int> $titleIds
     * @return Result<list<array{0: int, 1: int}>>
     */
    public function findTitlesSharingAnId(array $titleIds): Result
    {
        $ids = Json::encodeValue(array_values(array_unique($titleIds)));
        if ($titleIds === [] || $ids === null) {
            return Result::successWithArray([]);
        }
        $read = $this->runner->fetchAll(
            '/* bulk-read-allow: the titles that share an id with the titles of :ids, which the caller bounds */ ' . self::SHARING_AN_ID_SQL,
            [':ids' => [$ids, SQLITE3_TEXT]],
            'findTitlesSharingAnId',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(
            static fn(array $row): array => [RowCast::int($row['seed_id'] ?? null), RowCast::int($row['partner_id'] ?? null)],
            $read->getValue(),
        ));
    }

    /**
     * What decides a pair, for each of these titles: its kind, folder and ids, whether it holds
     * a live file, and whether it is gone, which its most recently removed file decides: that
     * file went missing or moved, or left with its library or its library path. A rename is no
     * removal. A move between two filesystems copies and deletes file by file, so a scan during
     * it records the files already copied as moved.
     *
     * `left_with_library_at` is the time a title left with its library or its library path, and
     * null for every other title. Such a title pairs only with a title found at or after that
     * time, which `found_at` holds, because a title that was there before is a second copy the
     * person kept, and not the removed one at a new place.
     *
     * `live_files` counts the title's live files, which a pair found by a move compares with the
     * files the move took there.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{kind: string, path: string, ids: array<string, string>, live: bool, live_files: int, gone: bool, left_with_library_at: string|null, found_at: string}>>
     */
    public function findPairFacts(array $titleIds): Result
    {
        $ids = Json::encodeValue(array_values(array_unique($titleIds)));
        if ($titleIds === [] || $ids === null) {
            return Result::successWithArray([]);
        }
        $read = $this->runner->fetchAll(
            'SELECT t.id, t.kind, t.title_path, t.tvdb_id, t.tmdb_id, t.imdb_id, t.musicbrainz_release_group_id, t.created_at,
                    (SELECT COUNT(*) FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                      WHERE mi.media_title_id = t.id AND mf.deleted_at IS NULL) AS live_files,
                    (SELECT mf.deleted_reason FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                      WHERE mi.media_title_id = t.id AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IS NOT :renamed
                      ORDER BY mf.deleted_at DESC, mf.id DESC LIMIT 1) AS gone_reason,
                    (SELECT mf.deleted_at FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                      WHERE mi.media_title_id = t.id AND mf.deleted_at IS NOT NULL AND mf.deleted_reason IS NOT :renamed
                      ORDER BY mf.deleted_at DESC, mf.id DESC LIMIT 1) AS gone_at
               FROM media_titles t
              WHERE t.id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$ids, SQLITE3_TEXT], ':renamed' => [DeleteReason::RENAMED, SQLITE3_TEXT]],
            'findPairFacts',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        $facts = [];
        foreach ($read->getValue() as $row) {
            $held = [];
            foreach (['tvdb_id', 'tmdb_id', 'imdb_id', 'musicbrainz_release_group_id'] as $column) {
                $value = RowCast::nullableString($row[$column] ?? null);
                if ($value !== null && $value !== '' && $value !== '0') {
                    $held[$column] = strtolower($value);
                }
            }
            $reason = RowCast::nullableString($row['gone_reason'] ?? null);
            $facts[RowCast::int($row['id'] ?? null)] = [
                'kind'    => RowCast::string($row['kind'] ?? null),
                'path'    => RowCast::string($row['title_path'] ?? null),
                'ids'     => $held,
                'live'       => RowCast::int($row['live_files'] ?? null) > 0,
                'live_files' => RowCast::int($row['live_files'] ?? null),
                'gone'       => in_array($reason, [...self::LEFT_WITH_LIBRARY, DeleteReason::MISSING, DeleteReason::MOVED], true),
                'left_with_library_at' => in_array($reason, self::LEFT_WITH_LIBRARY, true) ? RowCast::nullableString($row['gone_at'] ?? null) : null,
                'found_at'   => RowCast::string($row['created_at'] ?? null),
            ];
        }

        return Result::successWithArray($facts);
    }

    /**
     * Records pairs, each a title whose files went missing and its title at the new folder. A
     * pair already recorded keeps its row, and with it a Keep Both made earlier. A pair whose
     * files a scan matched while the old title's storage listed nothing is marked so, also when
     * it was recorded before without the mark.
     *
     * @param list<array{0: int, 1: int}> $pairs
     * @return Result<int> The pairs recorded for the first time.
     */
    public function record(array $pairs, string $now, bool $matchedWhileAway = false): Result
    {
        $recorded = 0;
        foreach ($pairs as [$titleId, $newTitleId]) {
            $write = $this->runner->execute(
                'INSERT OR IGNORE INTO media_title_move_pairs (media_title_id, new_media_title_id, found_at, matched_while_away) VALUES (:title, :new_title, :now, :away)',
                [
                    ':title'     => [$titleId, SQLITE3_INTEGER],
                    ':new_title' => [$newTitleId, SQLITE3_INTEGER],
                    ':now'       => [$now, SQLITE3_TEXT],
                    ':away'      => [$matchedWhileAway ? 1 : 0, SQLITE3_INTEGER],
                ],
                'recordTitleMovePair',
                LogCategory::forClass(self::class),
            );
            if ($write->isFailure()) {
                return $write;
            }
            $recorded += $write->getValue();
            if ($matchedWhileAway && $write->getValue() === 0) {
                $marked = $this->runner->execute(
                    'UPDATE media_title_move_pairs SET matched_while_away = 1 WHERE media_title_id = :title AND new_media_title_id = :new_title AND matched_while_away = 0',
                    [':title' => [$titleId, SQLITE3_INTEGER], ':new_title' => [$newTitleId, SQLITE3_INTEGER]],
                    'markTitleMovePairMatchedWhileAway',
                    LogCategory::forClass(self::class),
                );
                if ($marked->isFailure()) {
                    return $marked;
                }
            }
        }

        if ($pairs !== []) {
            $marked = $this->markOpenOf(array_merge(array_column($pairs, 0), array_column($pairs, 1)));
            if ($marked->isFailure()) {
                return $marked;
            }
        }

        return Result::successWithInt($recorded);
    }

    /**
     * Sets the stored `open` state of every pair either of these titles is part of to what its
     * titles' files say now, for a scan, which knows the titles whose files it changed, so the
     * pairs it records or closes show at once. A pair whose state is right is not written.
     *
     * @param list<int> $titleIds
     * @return Result<int> The pairs whose state changed.
     */
    public function markOpenOf(array $titleIds): Result
    {
        $ids = Json::encodeValue(array_values(array_unique($titleIds)));
        if ($titleIds === [] || $ids === null) {
            return Result::successWithInt(0);
        }

        return $this->runner->execute(
            'UPDATE media_title_move_pairs SET open = 1 - open WHERE id IN (
                SELECT p.id ' . self::PAIRS_SQL . '
                 WHERE p.id IN (SELECT id FROM media_title_move_pairs WHERE media_title_id IN (SELECT value FROM json_each(:ids))
                                UNION SELECT id FROM media_title_move_pairs WHERE new_media_title_id IN (SELECT value FROM json_each(:ids)))
                   AND p.open IS NOT (CASE WHEN ' . self::OPEN_CONDITION . ' THEN 1 ELSE 0 END))',
            [':ids' => [$ids, SQLITE3_TEXT], ...self::goneBindings()],
            'markTitleMovePairsOpenOf',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The id of every open pair, read from its titles' files rather than from the stored state,
     * for {@see markOpen()}, which costs a few seeks for each pair ever recorded.
     *
     * @return Result<list<int>>
     */
    public function openPairIds(): Result
    {
        $read = $this->runner->fetchColumnList(
            'SELECT /* bulk-read-allow: one int per open pair of moved titles, a few hundred at most */ p.id ' . self::PAIRS_SQL . ' WHERE ' . self::OPEN_CONDITION . ' ORDER BY p.id',
            self::goneBindings(),
            'openTitleMovePairIds',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $read->getValue()));
    }

    /**
     * Sets the stored `open` state of every pair to whether its id is among `$openIds`, as
     * {@see openPairIds()} read them, which a write to the files of a pair's titles that did not
     * come from a scan may have left behind, such as a removed library path or a restored file.
     * A pair whose state is right is not written.
     *
     * @param list<int> $openIds
     * @return Result<int> The pairs whose state changed.
     */
    public function markOpen(array $openIds): Result
    {
        $ids = Json::encodeValue(array_values($openIds)) ?? '[]';

        return $this->runner->execute(
            'UPDATE media_title_move_pairs SET open = 1 - open
              WHERE open IS NOT (CASE WHEN id IN (SELECT value FROM json_each(:ids)) THEN 1 ELSE 0 END)',
            [':ids' => [$ids, SQLITE3_TEXT]],
            'markTitleMovePairsOpen',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The title of each of these files, by file id, removed files among them. A file without a
     * title is left out.
     *
     * @param list<int> $fileIds
     * @return Result<array<int, int>>
     */
    public function findTitlesOfFiles(array $fileIds): Result
    {
        $ids = Json::encodeValue(array_values(array_unique($fileIds)));
        if ($fileIds === [] || $ids === null) {
            return Result::successWithArray([]);
        }
        $read = $this->runner->fetchAll(
            'SELECT mf.id AS file_id, mi.media_title_id FROM media_files mf JOIN media_items mi ON mi.id = mf.media_item_id
              WHERE mf.id IN (SELECT value FROM json_each(:ids))',
            [':ids' => [$ids, SQLITE3_TEXT]],
            'findTitlesOfFiles',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $titles = [];
        foreach ($read->getValue() as $row) {
            $titles[RowCast::int($row['file_id'] ?? null)] = RowCast::int($row['media_title_id'] ?? null);
        }

        return Result::successWithArray($titles);
    }

    /**
     * How many pairs are open, among titles of these kinds or of every kind.
     *
     * @param list<string>|null $titleKinds `media_titles.kind` values, or null for every kind.
     * @param TitleSearch|null $search Counts only the pairs whose old or new title the search finds by name, year, folder, or ID.
     * @return Result<int>
     */
    public function countOpen(?array $titleKinds = null, ?TitleSearch $search = null): Result
    {
        $searched = self::searched($search);

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) ' . self::OPEN_SQL . $searched->sql,
            [':kinds' => self::kindsBinding($titleKinds), ...self::goneBindings(), ...$searched->bindings],
            'countOpenTitleMovePairs',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * One page of the open pairs, the earliest found first.
     *
     * @param list<string>|null $titleKinds `media_titles.kind` values, or null for every kind.
     * @param TitleSearch|null $search Keeps only the pairs whose old or new title the search finds by name, year, folder, or ID.
     * @return Result<list<MediaTitleMovePair>>
     */
    public function openPage(?array $titleKinds, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $searched = self::searched($search);
        $read = $this->runner->fetchAll(
            'SELECT ' . self::PAIR_COLUMNS . ' ' . self::OPEN_SQL . $searched->sql . ' ORDER BY p.found_at, p.id LIMIT :limit OFFSET :offset',
            [
                ':kinds'  => self::kindsBinding($titleKinds),
                ':limit'  => [$limit, SQLITE3_INTEGER],
                ':offset' => [$offset, SQLITE3_INTEGER],
                ...self::goneBindings(),
                ...$searched->bindings,
            ],
            'openTitleMovePairs',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray(array_map(MediaTitleMovePair::fromRow(...), $read->getValue()));
    }

    /**
     * The condition added after {@see self::OPEN_SQL} that the old or the new title holds the
     * search's text, which is empty without a search. Both are read, because the new title
     * carries the same name at another folder, and a person may type either folder's name.
     */
    private static function searched(?TitleSearch $search): SqlFragment
    {
        if ($search === null) {
            return SqlFragment::raw('');
        }
        $old = $search->condition('o', ':search');
        $new = $search->condition('n', ':search');

        return new SqlFragment(' AND (' . $old->sql . ' OR ' . $new->sql . ')', $old->bindings);
    }

    /**
     * The pair with this id while it is open, or null.
     *
     * @return Result<MediaTitleMovePair|null>
     */
    public function findOpen(int $pairId): Result
    {
        $read = $this->runner->fetchOne(
            'SELECT ' . self::PAIR_COLUMNS . ' ' . self::PAIRS_SQL . ' WHERE ' . self::OPEN_CONDITION . ' AND p.id = :id',
            [':id' => [$pairId, SQLITE3_INTEGER], ...self::goneBindings()],
            'findOpenTitleMovePair',
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }
        $row = $read->getValue();

        return Result::successWithNullableObject($row === null ? null : MediaTitleMovePair::fromRow($row), MediaTitleMovePair::class);
    }

    /**
     * Records Keep Both for a pair, so it is offered no more.
     *
     * @return Result<int> The rows changed, 0 for a pair that is gone or already kept apart.
     */
    public function keepApart(int $pairId, string $now): Result
    {
        return $this->runner->execute(
            'UPDATE media_title_move_pairs SET kept_apart_at = :now, open = 0 WHERE id = :id AND kept_apart_at IS NULL',
            [':id' => [$pairId, SQLITE3_INTEGER], ':now' => [$now, SQLITE3_TEXT]],
            'keepTitleMovePairApart',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Forgets every pair this title is part of, once it is one title again.
     *
     * @return Result<int>
     */
    public function forgetPairsOf(int $titleId): Result
    {
        return $this->runner->execute(
            'DELETE FROM media_title_move_pairs WHERE media_title_id = :id OR new_media_title_id = :id',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'forgetTitleMovePairs',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The reasons a title counts as gone by, its most recently removed file's, and the rename
     * that is no removal. A file that left with its library or its library path counts, because
     * a library removed and added again at another place leaves the old titles as a move does,
     * and it counts only toward a title found at or after that removal.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    private static function goneBindings(): array
    {
        return [
            ':missing' => [DeleteReason::MISSING, SQLITE3_TEXT],
            ':moved'   => [DeleteReason::MOVED, SQLITE3_TEXT],
            ':path_removed' => [DeleteReason::LIBRARY_PATH_DELETED, SQLITE3_TEXT],
            ':library_removed' => [DeleteReason::LIBRARY_DELETED, SQLITE3_TEXT],
            ':renamed' => [DeleteReason::RENAMED, SQLITE3_TEXT],
        ];
    }

    /**
     * @param list<string>|null $titleKinds
     * @return array{0: string|null, 1: int}
     */
    private static function kindsBinding(?array $titleKinds): array
    {
        $json = $titleKinds === null ? null : Json::encodeValue(array_values($titleKinds));

        return [$json, $json === null ? SQLITE3_NULL : SQLITE3_TEXT];
    }
}
