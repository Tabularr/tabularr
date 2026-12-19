<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * Splits one batch of {@see FileLineageSplit} while side files go apart, with the batch's rows and
 * the lines it works out kept in temporary tables, which SQLite keeps out of PHP's memory, and read
 * a row at a time, so the split holds the same few rows however many files one item or one title
 * holds. {@see FileLineageSplit} hands it a batch that holds more file rows than it reads into
 * memory at once, which only one item or the items of one title whose versions continue across its
 * items make, such as 30,000 subtitles the version before kept on a series' title item.
 *
 * It makes the same rows as the split in memory, row for row and in the same order, so a new item
 * gets the same ID: the rows join into physical files by the same three rules in the same order,
 * an event, the same path, and a successor written in the second the version was closed, and each
 * row has at most one earlier and one later version, so a physical file is a chain whose first row
 * has its lowest ID. The homes come in the order of their first file, the new lines of a home in
 * the order of their first row, the rows move in the order of the lines, and the link history, the
 * checks, and the new subtitles follow as the split in memory places them.
 */
final class FileLineageSplitPages
{
    /** The temporary tables of one batch. */
    private const array TABLES = ['lp_items', 'lp_rows', 'lp_next', 'lp_comp', 'lp_lines', 'lp_targets', 'lp_line_items', 'lp_video_names', 'lp_spans', 'lp_checks'];

    /** @var array<string, int> */
    private array $counts = [];

    /**
     * @param list<string> $mediaExtensions the extensions of a video or audio file, as {@see FileLineageSplit} names them
     */
    public function __construct(
        private readonly SqliteStatementRunner $runner,
        private readonly LineageStatements $statements,
        private readonly array $mediaExtensions,
        private readonly bool $firstFileKeepsItem,
    ) {}

    /**
     * Splits the items of one batch, inside the caller's transaction, while the caller's
     * `lineage_across` lists the versions continued on another item.
     *
     * @param list<int> $itemIds
     * @param list<string> $successorReasons
     * @return Result<array<string, int>> What was placed and moved, by kind, to add to the split's counts.
     */
    public function split(array $itemIds, array $successorReasons, string $now): Result
    {
        $this->counts = [];
        $steps = [
            fn(): Result => $this->listRows($itemIds),
            fn(): Result => $this->joinByEvents(),
            fn(): Result => $this->joinByPath(),
            fn(): Result => $this->joinByTime($successorReasons),
            fn(): Result => $this->listLines(),
            fn(): Result => $this->placeHomes($now),
            fn(): Result => $this->writeLinkHistory(),
            fn(): Result => $this->placeChecks(),
            fn(): Result => $this->followNewSubtitles(),
            fn(): Result => $this->drop(),
        ];
        foreach ($steps as $step) {
            $done = $step();
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::successWithArray($this->counts, 'The batch is split.', LogLevel::Debug);
    }

    /**
     * Lists the batch's items and every file row of them, with what the split reads of each: its
     * item and title, its path and name, whether it is a video or audio file, its extension, size,
     * and edge hash, and when it was written and closed with what reason.
     *
     * @param list<int> $itemIds
     * @return Result<null>
     */
    private function listRows(array $itemIds): Result
    {
        $dropped = $this->drop();
        if ($dropped->isFailure()) {
            return $dropped;
        }
        $statements = [
            'CREATE TEMP TABLE lp_items (item INTEGER PRIMARY KEY, chunk INTEGER NOT NULL)',
            'CREATE TEMP TABLE lp_rows (id INTEGER PRIMARY KEY, item INTEGER NOT NULL, title INTEGER NOT NULL, path TEXT NOT NULL, name TEXT NOT NULL,
                media INTEGER NOT NULL, ext TEXT NOT NULL, size INTEGER NOT NULL, hash TEXT, created TEXT NOT NULL, deleted TEXT, reason TEXT)',
            'CREATE TEMP TABLE lp_next (old INTEGER PRIMARY KEY, new INTEGER NOT NULL UNIQUE)',
            'CREATE TEMP TABLE lp_comp (id INTEGER PRIMARY KEY, root INTEGER NOT NULL)',
            'CREATE TEMP TABLE lp_lines (root INTEGER PRIMARY KEY, newest INTEGER NOT NULL, home INTEGER NOT NULL, media INTEGER NOT NULL, live INTEGER NOT NULL)',
            'CREATE TEMP TABLE lp_targets (root INTEGER PRIMARY KEY, ord INTEGER NOT NULL UNIQUE, media INTEGER NOT NULL, newest INTEGER NOT NULL)',
            'CREATE TEMP TABLE lp_line_items (root INTEGER PRIMARY KEY, item INTEGER NOT NULL)',
            'CREATE TEMP TABLE lp_video_names (stem TEXT NOT NULL, ord INTEGER NOT NULL)',
            'CREATE INDEX temp.idx_lp_video_names_stem ON lp_video_names (stem, ord)',
            'CREATE TEMP TABLE lp_spans (seq INTEGER PRIMARY KEY, from_item INTEGER NOT NULL, target INTEGER NOT NULL, started TEXT NOT NULL, ended TEXT NOT NULL, UNIQUE (from_item, target))',
            'CREATE TEMP TABLE lp_checks (id INTEGER PRIMARY KEY, chunk INTEGER NOT NULL, item INTEGER NOT NULL, hash TEXT NOT NULL, size INTEGER NOT NULL)',
        ];
        foreach ($statements as $sql) {
            $done = $this->execute(new SqlFragment($sql, []));
            if ($done->isFailure()) {
                return $done;
            }
        }
        // The split in memory reads the checks of a batch a chunk of items at a time, each chunk in
        // the order of the checks' IDs, and a copied check takes the next ID, so the chunks keep
        // their order here.
        foreach (array_chunk($itemIds, FileLineageSplit::IDS_PER_STATEMENT) as $number => $chunk) {
            $done = $this->execute(new SqlFragment('INSERT OR IGNORE INTO temp.lp_items (item, chunk) SELECT value, :chunk FROM json_each(:ids)', [
                ':ids' => [self::json($chunk), SQLITE3_TEXT], ':chunk' => [$number, SQLITE3_INTEGER],
            ]));
            if ($done->isFailure()) {
                return $done;
            }
        }
        $statements = [
            "INSERT INTO temp.lp_rows (id, item, title, path, name, media, ext, size, hash, created, deleted, reason)
             SELECT f.id, f.media_item_id, i.media_title_id, f.file_path, f.filename,
                    CASE WHEN lower(f.file_extension) = '' OR lower(f.file_extension) IN (SELECT value FROM json_each(:media)) THEN 1 ELSE 0 END,
                    lower(f.file_extension), IFNULL(f.file_size, 0), NULLIF(hex(f.edge_hash), ''), f.created_at, f.deleted_at, f.deleted_reason
               FROM temp.lp_items b
              CROSS JOIN media_files f ON f.media_item_id = b.item
               JOIN media_items i ON i.id = f.media_item_id",
            'CREATE INDEX temp.idx_lp_rows_path ON lp_rows (item, path, id)',
            'CREATE INDEX temp.idx_lp_rows_created ON lp_rows (item, created, id)',
            'CREATE INDEX temp.idx_lp_rows_hash ON lp_rows (item, hash, size)',
            'INSERT INTO temp.lp_checks (id, chunk, item, hash, size)
             SELECT c.id, b.chunk, c.media_item_id, hex(c.video_edge_hash), IFNULL(c.video_size, 0)
               FROM temp.lp_items b CROSS JOIN media_subtitle_checks c ON c.media_item_id = b.item',
        ];
        foreach ($statements as $sql) {
            $done = $this->execute(new SqlFragment($sql, [':media' => [self::json($this->mediaExtensions), SQLITE3_TEXT]]));
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('The rows of the batch are listed.', LogLevel::Debug);
    }

    /**
     * Joins each row to the later row of the same title an event names, the earlier version first
     * and its events in the order they were written, unless the earlier one has a later version or
     * the later one an earlier version already, which the keys of `lp_next` refuse.
     *
     * @return Result<null>
     */
    private function joinByEvents(): Result
    {
        $failed = null;
        $read = $this->stream(
            new SqlFragment(
                'SELECT o.id AS old_id, n.id AS new_id, o.item AS old_item, n.item AS new_item
               FROM temp.lp_rows o
              CROSS JOIN media_file_events e ON e.media_file_id = o.id
               JOIN temp.lp_rows n ON n.id = e.new_media_file_id AND n.id > o.id AND n.title = o.title
              ORDER BY o.id, e.id',
                [],
            ),
            function (array $row) use (&$failed): bool {
                $joined = $this->join(RowCast::int($row['old_id'] ?? null), RowCast::int($row['new_id'] ?? null));
                if ($joined->isFailure()) {
                    $failed = $joined;

                    return false;
                }
                if ($joined->getValue()) {
                    $this->count(RowCast::int($row['old_item'] ?? null) === RowCast::int($row['new_item'] ?? null) ? 'by_event' : 'across_items');
                }

                return true;
            },
        );

        if ($failed !== null) {
            return $failed;
        }
        if ($read->isFailure()) {
            return $read;
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Joins each closed row to the next row of the same item and path, as two versions of one file
     * at one place. A row is the earlier or the later one of a pair only once, so the pairs never
     * refuse each other, and only the joins of the events can.
     *
     * @return Result<null>
     */
    private function joinByPath(): Result
    {
        $joined = $this->execute(
            new SqlFragment(
                'INSERT OR IGNORE INTO temp.lp_next (old, new)
             SELECT prev, id FROM (SELECT id, LAG(id) OVER w AS prev, LAG(deleted) OVER w AS prev_deleted
                                     FROM temp.lp_rows WINDOW w AS (PARTITION BY item, path ORDER BY id))
              WHERE prev IS NOT NULL AND prev_deleted IS NOT NULL',
                [],
            ),
        );
        if ($joined->isFailure()) {
            return $joined;
        }
        $this->count('by_path', $joined->getValue());

        return Result::success('Rows joined by their path.', LogLevel::Debug);
    }

    /**
     * Joins each row closed with a reason that names a successor, in ID order, to the one row that
     * can be its successor: a row of the same item written in the second it was closed, after it, of
     * the same kind and, for a side file, the same extension, or the later version on another item
     * that `lineage_across` names, in either case one with no earlier version yet. A row with no such
     * row or more than one ends its line.
     *
     * @param list<string> $successorReasons
     * @return Result<null>
     */
    private function joinByTime(array $successorReasons): Result
    {
        $failed = null;
        $read = $this->stream(
            new SqlFragment(
                'SELECT r.id, r.item, r.title, r.deleted, r.media, r.ext FROM temp.lp_rows r
              WHERE r.deleted IS NOT NULL AND r.reason IN (SELECT value FROM json_each(:reasons))
                AND NOT EXISTS (SELECT 1 FROM temp.lp_next n WHERE n.old = r.id)
              ORDER BY r.id',
                [':reasons' => [self::json($successorReasons), SQLITE3_TEXT]],
            ),
            function (array $row) use (&$failed): bool {
                $id = RowCast::int($row['id'] ?? null);
                $item = RowCast::int($row['item'] ?? null);
                $candidates = $this->runner->fetchAll(
                    'SELECT id, item FROM (
                         SELECT c.id, c.item FROM temp.lp_rows c
                          WHERE c.item = :item AND c.created = :deleted AND c.id > :id AND c.media = :media AND (:media = 1 OR c.ext = :ext)
                            AND NOT EXISTS (SELECT 1 FROM temp.lp_next n WHERE n.new = c.id)
                         UNION
                         SELECT c.id, c.item FROM temp.lineage_across a JOIN temp.lp_rows c ON c.id = a.new_id
                          WHERE a.title = :title AND a.old_id = :id AND NOT EXISTS (SELECT 1 FROM temp.lp_next n WHERE n.new = c.id))
                      LIMIT 2',
                    [
                        ':item' => [$item, SQLITE3_INTEGER], ':deleted' => [RowCast::string($row['deleted'] ?? null), SQLITE3_TEXT],
                        ':id' => [$id, SQLITE3_INTEGER], ':media' => [RowCast::int($row['media'] ?? null), SQLITE3_INTEGER],
                        ':ext' => [RowCast::string($row['ext'] ?? null), SQLITE3_TEXT], ':title' => [RowCast::int($row['title'] ?? null), SQLITE3_INTEGER],
                    ],
                    'FileLineageSplitPages successor',
                    LogCategory::forClass(self::class),
                );
                if ($candidates->isFailure()) {
                    $failed = $candidates;

                    return false;
                }
                $found = $candidates->getValue();
                if (count($found) !== 1) {
                    $this->count('not_placed_for_certain');

                    return true;
                }
                $next = RowCast::int($found[0]['id'] ?? null);
                $joined = $this->join($id, $next);
                if ($joined->isFailure()) {
                    $failed = $joined;

                    return false;
                }
                if ($joined->getValue()) {
                    $this->count(RowCast::int($found[0]['item'] ?? null) === $item ? 'by_time' : 'across_items');
                }

                return true;
            },
        );

        if ($failed !== null) {
            return $failed;
        }
        if ($read->isFailure()) {
            return $read;
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Lists the physical file of each row by its first row, which has its lowest ID, because a row's
     * later version always has a higher ID, and each physical file's newest row, the item it is
     * homed on, whether it is a video or audio file, and whether it is live.
     *
     * @return Result<null>
     */
    private function listLines(): Result
    {
        $statements = [
            'WITH RECURSIVE chain(root, id) AS (
                 SELECT r.id, r.id FROM temp.lp_rows r WHERE NOT EXISTS (SELECT 1 FROM temp.lp_next n WHERE n.new = r.id)
                 UNION ALL
                 SELECT chain.root, n.new FROM chain JOIN temp.lp_next n ON n.old = chain.id
             )
             INSERT INTO temp.lp_comp (id, root) SELECT id, root FROM chain',
            'CREATE INDEX temp.idx_lp_comp_root ON lp_comp (root, id)',
            'INSERT INTO temp.lp_lines (root, newest, home, media, live)
             SELECT g.root, g.newest, r.item, r.media, CASE WHEN r.deleted IS NULL THEN 1 ELSE 0 END
               FROM (SELECT root, MAX(id) AS newest FROM temp.lp_comp GROUP BY root) g JOIN temp.lp_rows r ON r.id = g.newest',
            'CREATE INDEX temp.idx_lp_lines_home ON lp_lines (home, root)',
        ];
        foreach ($statements as $sql) {
            $done = $this->execute(new SqlFragment($sql, []));
            if ($done->isFailure()) {
                return $done;
            }
        }

        return Result::success('The physical files of the batch are listed.', LogLevel::Debug);
    }

    /**
     * Places the lines of each home in the order of the home's first physical file.
     *
     * @return Result<null>
     */
    private function placeHomes(string $now): Result
    {
        $homes = [];
        $read = $this->stream(new SqlFragment('SELECT home FROM temp.lp_lines GROUP BY home ORDER BY MIN(root)', []), static function (array $row) use (&$homes): bool {
            $homes[] = RowCast::int($row['home'] ?? null);

            return true;
        });
        if ($read->isFailure()) {
            return $read;
        }
        foreach ($homes as $home) {
            $placed = $this->placeHome($home, $now);
            if ($placed->isFailure()) {
                return $placed;
            }
        }

        return Result::success('The lines of the batch are placed.', LogLevel::Debug);
    }

    /**
     * Gives each physical file homed on one item its line. The video or audio file whose newest
     * version is live and newest keeps the item, or the live one that came first while the first
     * file keeps the item, and a side file when the item holds no video or audio file. Every other
     * physical file gets a new item, made in the order of its first row, its rows move in the order
     * of the lines, and each side file's line names the line of the video whose name starts its own.
     *
     * @return Result<null>
     */
    private function placeHome(int $home, string $now): Result
    {
        $mediaOrder = $this->firstFileKeepsItem ? 'CASE WHEN media = 1 THEN root END ASC' : 'CASE WHEN media = 1 THEN newest END DESC';
        foreach (['DELETE FROM temp.lp_targets', 'DELETE FROM temp.lp_line_items'] as $sql) {
            $done = $this->execute(new SqlFragment($sql, []));
            if ($done->isFailure()) {
                return $done;
            }
        }
        $listed = $this->execute(
            new SqlFragment(
                'INSERT INTO temp.lp_targets (root, ord, media, newest)
             SELECT root, ROW_NUMBER() OVER (ORDER BY media DESC, CASE WHEN media = 1 THEN live END DESC, ' . $mediaOrder . ', root ASC), media, newest
               FROM temp.lp_lines WHERE home = :home',
                [':home' => [$home, SQLITE3_INTEGER]],
            ),
        );
        if ($listed->isFailure()) {
            return $listed;
        }
        if ($listed->getValue() > 1) {
            $this->count('items_split');
        }

        $made = $this->makeLines($home, $now);
        if ($made->isFailure()) {
            return $made;
        }
        $moved = $this->moveRows($home);
        if ($moved->isFailure()) {
            return $moved;
        }

        return $this->pointSideFilesAtVideos($home);
    }

    /**
     * Makes a new item for each line of the home but the one that keeps it, in the order of the
     * line's first row, with the item's links.
     *
     * @return Result<null>
     */
    private function makeLines(int $home, string $now): Result
    {
        $failed = null;
        $read = $this->stream(
            new SqlFragment(
                'SELECT t.root, t.media, (SELECT MIN(r.created) FROM temp.lp_comp c JOIN temp.lp_rows r ON r.id = c.id WHERE c.root = t.root) AS created
               FROM temp.lp_targets t WHERE t.ord > 1 ORDER BY t.root',
                [],
            ),
            function (array $row) use ($home, $now, &$failed): bool {
                $created = RowCast::string($row['created'] ?? null);
                $newItem = RowCast::int($row['media'] ?? null) === 1
                    ? $this->statements->copyItem($home, $created, $now)
                    : $this->statements->copyItemForSideFile($home, $created, $now);
                if ($newItem->isFailure()) {
                    $failed = $newItem;

                    return false;
                }
                $this->count('lines_made');
                $kept = $this->execute(new SqlFragment('INSERT INTO temp.lp_line_items (root, item) VALUES (:root, :item)', [
                    ':root' => [RowCast::int($row['root'] ?? null), SQLITE3_INTEGER], ':item' => [$newItem->getValue(), SQLITE3_INTEGER],
                ]));
                if ($kept->isFailure()) {
                    $failed = $kept;

                    return false;
                }
                $copied = $this->statements->copyLinks($home, $newItem->getValue());
                if ($copied->isFailure()) {
                    $failed = $copied;

                    return false;
                }
                $this->count('links_copied', $copied->getValue());

                return true;
            },
        );

        if ($failed !== null) {
            return $failed;
        }
        if ($read->isFailure()) {
            return $read;
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Moves the rows of each physical file of the home onto its line's item, in the order of the
     * lines, and notes for the link history the episodes of each other item a row came from, with the
     * time the file was on them.
     *
     * @return Result<null>
     */
    private function moveRows(int $home): Result
    {
        $failed = null;
        /** @var array{root: int, target: int, from: array<int, array{0: string, 1: string}>} $line */
        $line = ['root' => 0, 'target' => 0, 'from' => []];
        $read = $this->stream(
            new SqlFragment(
                'SELECT t.root, COALESCE(li.item, :home) AS target, r.id, r.item, r.created, r.deleted
               FROM temp.lp_targets t
               LEFT JOIN temp.lp_line_items li ON li.root = t.root
               JOIN temp.lp_comp c ON c.root = t.root
               JOIN temp.lp_rows r ON r.id = c.id
              ORDER BY t.ord, r.id',
                [':home' => [$home, SQLITE3_INTEGER]],
            ),
            function (array $row) use ($home, &$line, &$failed): bool {
                $root = RowCast::int($row['root'] ?? null);
                if ($root !== $line['root']) {
                    $noted = $this->noteSpans($line['target'], $line['from']);
                    if ($noted->isFailure()) {
                        $failed = $noted;

                        return false;
                    }
                    $line = ['root' => $root, 'target' => RowCast::int($row['target'] ?? null), 'from' => []];
                }
                $from = RowCast::int($row['item'] ?? null);
                if ($from === $line['target']) {
                    return true;
                }
                $moved = $this->statements->moveRow(RowCast::int($row['id'] ?? null), $line['target']);
                if ($moved->isFailure()) {
                    $failed = $moved;

                    return false;
                }
                $this->count('rows_moved');
                if ($from !== $home) {
                    $created = RowCast::string($row['created'] ?? null);
                    $ended = RowCast::nullableString($row['deleted'] ?? null) ?? $created;
                    $span = $line['from'][$from] ?? [$created, $ended];
                    $line['from'][$from] = [min($span[0], $created), max($span[1], $ended)];
                }

                return true;
            },
        );
        if ($failed !== null) {
            return $failed;
        }
        if ($read->isFailure()) {
            return $read;
        }

        return $this->noteSpans($line['target'], $line['from']);
    }

    /**
     * Adds the spans of one line's rows to the link history to write, by the item they came from,
     * keeping the order each pair of items was first noted in.
     *
     * @param array<int, array{0: string, 1: string}> $spans
     * @return Result<null>
     */
    private function noteSpans(int $target, array $spans): Result
    {
        foreach ($spans as $from => [$started, $ended]) {
            $noted = $this->execute(
                new SqlFragment(
                    'INSERT INTO temp.lp_spans (from_item, target, started, ended) VALUES (:from, :target, :started, :ended)
                     ON CONFLICT (from_item, target) DO UPDATE SET started = MIN(started, excluded.started), ended = MAX(ended, excluded.ended)',
                    [':from' => [$from, SQLITE3_INTEGER], ':target' => [$target, SQLITE3_INTEGER], ':started' => [$started, SQLITE3_TEXT], ':ended' => [$ended, SQLITE3_TEXT]],
                ),
            );
            if ($noted->isFailure()) {
                return $noted;
            }
        }

        return Result::success('Spans noted.', LogLevel::Debug);
    }

    /**
     * Names in each side file's new line the line of the video of the home whose name, without its
     * extension and in any of its versions, starts the side file's name before a dot, the longest
     * such name, and of two as long the video first in the order of the lines.
     *
     * @return Result<null>
     */
    private function pointSideFilesAtVideos(int $home): Result
    {
        $listed = [
            $this->execute(new SqlFragment('DELETE FROM temp.lp_video_names', [])),
            $this->execute(
                new SqlFragment(
                    "INSERT INTO temp.lp_video_names (stem, ord)
                 SELECT stem, ord FROM (
                     SELECT t.ord, CASE WHEN instr(r.name, '.') = 0 THEN r.name
                                        ELSE substr(rtrim(r.name, replace(r.name, '.', '')), 1, length(rtrim(r.name, replace(r.name, '.', ''))) - 1) END AS stem
                       FROM temp.lp_targets t JOIN temp.lp_comp c ON c.root = t.root JOIN temp.lp_rows r ON r.id = c.id
                      WHERE t.media = 1)
                  WHERE stem <> ''",
                    [],
                ),
            ),
        ];
        foreach ($listed as $done) {
            if ($done->isFailure()) {
                return $done;
            }
        }
        $failed = null;
        $read = $this->stream(
            new SqlFragment(
                'SELECT li.item AS side_item, n.name FROM temp.lp_targets t
               JOIN temp.lp_line_items li ON li.root = t.root
               JOIN temp.lp_rows n ON n.id = t.newest
              WHERE t.media = 0 ORDER BY t.ord',
                [],
            ),
            function (array $row) use ($home, &$failed): bool {
                $stems = self::stemsStarting(RowCast::string($row['name'] ?? null));
                if ($stems === []) {
                    return true;
                }
                $video = $this->runner->fetchOne(
                    'SELECT COALESCE(li.item, :home) AS item FROM temp.lp_video_names v
                       JOIN temp.lp_targets t ON t.ord = v.ord LEFT JOIN temp.lp_line_items li ON li.root = t.root
                      WHERE v.stem IN (SELECT value FROM json_each(:stems))
                      ORDER BY length(v.stem) DESC, v.ord ASC',
                    [':home' => [$home, SQLITE3_INTEGER], ':stems' => [self::json($stems), SQLITE3_TEXT]],
                    'FileLineageSplitPages video',
                    LogCategory::forClass(self::class),
                );
                if ($video->isFailure()) {
                    $failed = $video;

                    return false;
                }
                $found = $video->getValue();
                if (!is_array($found)) {
                    return true;
                }
                $pointed = $this->statements->pointAtVideo(RowCast::int($row['side_item'] ?? null), RowCast::int($found['item'] ?? null));
                if ($pointed->isFailure()) {
                    $failed = $pointed;

                    return false;
                }
                $this->count('side_files_followed', $pointed->getValue());

                return true;
            },
        );

        if ($failed !== null) {
            return $failed;
        }
        if ($read->isFailure()) {
            return $read;
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Writes the link history the batch's moves noted, one row for each link of each item a line
     * took files from.
     *
     * @return Result<null>
     */
    private function writeLinkHistory(): Result
    {
        $failed = null;
        $read = $this->stream(new SqlFragment('SELECT from_item, target, started, ended FROM temp.lp_spans ORDER BY seq', []), function (array $row) use (&$failed): bool {
            $kept = $this->statements->keepLinksInHistory(
                RowCast::int($row['from_item'] ?? null),
                RowCast::int($row['target'] ?? null),
                RowCast::string($row['started'] ?? null),
                RowCast::string($row['ended'] ?? null),
            );
            if ($kept->isFailure()) {
                $failed = $kept;

                return false;
            }
            $this->count('link_history_rows', $kept->getValue());

            return true;
        });

        if ($failed !== null) {
            return $failed;
        }
        if ($read->isFailure()) {
            return $read;
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * Puts each check of the batch on every line whose video had the bytes it was made on, the lines
     * in the order of their first such row. A check stays where it is when its item still holds such a
     * video or when no line does.
     *
     * @return Result<null>
     */
    private function placeChecks(): Result
    {
        $failed = null;
        $read = $this->stream(new SqlFragment('SELECT id, item, hash, size FROM temp.lp_checks ORDER BY chunk, id', []), function (array $check) use (&$failed): bool {
            $id = RowCast::int($check['id'] ?? null);
            $item = RowCast::int($check['item'] ?? null);
            $lines = [];
            $read = $this->stream(
                new SqlFragment(
                    'SELECT f.media_item_id AS line FROM temp.lp_rows r JOIN media_files f ON f.id = r.id
                  WHERE r.item = :item AND r.hash = :hash AND r.size = :size
                  GROUP BY f.media_item_id ORDER BY MIN(r.id)',
                    [':item' => [$item, SQLITE3_INTEGER], ':hash' => [RowCast::string($check['hash'] ?? null), SQLITE3_TEXT], ':size' => [RowCast::int($check['size'] ?? null), SQLITE3_INTEGER]],
                ),
                static function (array $row) use (&$lines): bool {
                    $lines[] = RowCast::int($row['line'] ?? null);

                    return true;
                },
            );
            if ($read->isFailure()) {
                $failed = $read;

                return false;
            }
            $placed = $this->placeCheck($id, $item, $lines);
            if ($placed->isFailure()) {
                $failed = $placed;

                return false;
            }

            return true;
        });

        if ($failed !== null) {
            return $failed;
        }
        if ($read->isFailure()) {
            return $read;
        }

        return Result::success('', LogLevel::Debug);
    }

    /**
     * @param list<int> $lines the lines whose video had the check's bytes
     * @return Result<null>
     */
    private function placeCheck(int $id, int $item, array $lines): Result
    {
        if ($lines === []) {
            $this->count('checks_unmatched');

            return Result::success('The check matches no line.', LogLevel::Debug);
        }
        $keep = in_array($item, $lines, true) ? $item : $lines[0];
        if ($keep !== $item) {
            $moved = $this->statements->moveCheck($id, $keep);
            if ($moved->isFailure()) {
                return $moved;
            }
            $this->count('checks_moved', $moved->getValue());
        }
        foreach ($lines as $line) {
            if ($line === $keep) {
                continue;
            }
            $copied = $this->statements->copyCheck($id, $line);
            if ($copied->isFailure()) {
                return $copied;
            }
            $this->count('checks_copied', $copied->getValue());
        }

        return Result::success('The check is placed.', LogLevel::Debug);
    }

    /**
     * Puts each new subtitle of the batch's files on the line of the video its file goes with, naming
     * the check of the same subtitle and video there when that line holds one, as
     * {@see FileLineageSplit} does for a batch it holds.
     *
     * @return Result<null>
     */
    private function followNewSubtitles(): Result
    {
        $line = '(SELECT COALESCE(i.video_item_id, i.id) FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.id = media_new_subtitles.media_file_id)';
        $renamed = $this->execute(
            new SqlFragment(
                'UPDATE media_new_subtitles
                SET media_subtitle_check_id = (SELECT held.id FROM media_subtitle_checks own
                                                 JOIN media_subtitle_checks held
                                                   ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
                                                  AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
                                                  AND held.media_item_id = ' . $line . '
                                                WHERE own.id = media_new_subtitles.media_subtitle_check_id)
              WHERE media_file_id IN (SELECT id FROM temp.lp_rows)
                AND media_item_id <> ' . $line . '
                AND EXISTS (SELECT 1 FROM media_subtitle_checks own
                              JOIN media_subtitle_checks held
                                ON held.subtitle_hash = own.subtitle_hash AND held.video_edge_hash = own.video_edge_hash
                               AND held.video_size = own.video_size AND held.subtitle_kind = own.subtitle_kind
                               AND held.media_item_id = ' . $line . '
                             WHERE own.id = media_new_subtitles.media_subtitle_check_id)',
                [],
            ),
        );
        if ($renamed->isFailure()) {
            return $renamed;
        }
        $followed = $this->execute(
            new SqlFragment(
                'UPDATE media_new_subtitles SET media_item_id = ' . $line . '
              WHERE media_file_id IN (SELECT id FROM temp.lp_rows) AND media_item_id <> ' . $line,
                [],
            ),
        );
        if ($followed->isFailure()) {
            return $followed;
        }
        $this->count('new_subtitles_followed', $followed->getValue());

        return Result::success('New subtitles followed their files.', LogLevel::Debug);
    }

    /**
     * Joins `$new` to `$old` as its next version unless either has one already.
     *
     * @return Result<bool> Whether it did.
     */
    private function join(int $old, int $new): Result
    {
        $joined = $this->execute(new SqlFragment('INSERT OR IGNORE INTO temp.lp_next (old, new) VALUES (:old, :new)', [':old' => [$old, SQLITE3_INTEGER], ':new' => [$new, SQLITE3_INTEGER]]));
        if ($joined->isFailure()) {
            return $joined;
        }

        return Result::successWithBool($joined->getValue() === 1);
    }

    /**
     * The names without an extension a video's name can have that start `$sideName` before a dot,
     * each part of it that ends before one of its dots.
     *
     * @return list<string>
     */
    private static function stemsStarting(string $sideName): array
    {
        $stems = [];
        $at = strpos($sideName, '.');
        while ($at !== false) {
            if ($at > 0) {
                $stems[] = substr($sideName, 0, $at);
            }
            $at = strpos($sideName, '.', $at + 1);
        }

        return $stems;
    }

    /** @return Result<null> */
    private function drop(): Result
    {
        foreach (self::TABLES as $table) {
            /* sql-identifier: a name from TABLES */
            $dropped = $this->execute(new SqlFragment('DROP TABLE IF EXISTS temp.' . $table, []));
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }

        return Result::success('The tables of the batch are dropped.', LogLevel::Debug);
    }

    private function count(string $kind, int $by = 1): void
    {
        $this->counts[$kind] = ($this->counts[$kind] ?? 0) + $by;
    }

    /**
     * @param callable(array<string, mixed>): bool $onRow Returns false to stop.
     * @return Result<int>
     */
    private function stream(SqlFragment $query, callable $onRow): Result
    {
        return $this->runner->fetchUntil($query->sql, $query->bindings, 'FileLineageSplitPages read', $onRow, LogCategory::forClass(self::class));
    }

    /** @return Result<int> The rows changed. */
    private function execute(SqlFragment $query): Result
    {
        return $this->runner->execute($query->sql, $query->bindings, 'FileLineageSplitPages write', LogCategory::forClass(self::class));
    }

    /** @param list<int|string> $values */
    private static function json(array $values): string
    {
        return Json::encodeValue(array_values($values)) ?? '[]';
    }
}
