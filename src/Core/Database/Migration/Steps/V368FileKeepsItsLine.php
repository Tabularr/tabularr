<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;

/**
 * v367 to v368: puts the earlier versions of each file on the line the file is on now, because a line
 * of versions belongs to one physical file and follows it from here on.
 *
 * A file that was renamed or moved to another episode left its line and took, or continued, another.
 * The step joins its earlier rows to the line it is on now, where an event of a task names the two
 * rows, or where a library scan closed one and wrote the other in the same second with the same size
 * and checksum and no other file fits. The episodes the rows had are kept in `media_entry_item_spans`.
 * A gone file whose line the renamed file took gets a line of its own again, and so does each video
 * that shares its line with another live one, as after a restored file came back beside the newer one.
 * A title that is merged, or that others are merged into, is left as it is, because Split Apart takes
 * back the rows its merge names.
 *
 * The step also adds the index and the triggers of {@see CurrentSchema::movedLineStatements()}, and
 * names the title a relinked file left where the owed work ledger named its item.
 *
 * It is one transaction, so a step that is stopped partway changed nothing and runs again whole. The
 * work tables hold numbers alone, and only for the files that were renamed or moved, and a line two
 * videos share is read alone, so a library of more than 500,000 files needs little memory.
 */
final class V368FileKeepsItsLine implements MigrationStep
{
    /** A title no merge names. */
    private const string UNMERGED = 'NOT EXISTS (SELECT 1 FROM media_titles t WHERE t.id = %1$s AND t.merged_into_id IS NOT NULL)
               AND NOT EXISTS (SELECT 1 FROM media_titles t WHERE t.merged_into_id = %1$s)';

    /** The episodes a line holds, a side file's line counting its video's, in ID order. */
    private const string EPISODES = '(SELECT group_concat(e.media_entry_id) FROM (SELECT l.media_entry_id FROM media_entry_items l
                  WHERE l.media_item_id = (SELECT COALESCE(x.video_item_id, x.id) FROM media_items x WHERE x.id = %s) ORDER BY l.media_entry_id) e)';

    /** The rows a scan or a task closed as renamed or moved that no later row of their own line continues. */
    private const string ENDED = "CREATE TEMP TABLE ended_v368 AS
        SELECT o.id, o.media_item_id AS line, o.deleted_at AS at, o.edge_hash AS hash, o.file_size AS size FROM media_files o
         WHERE o.deleted_reason IN ('renamed', 'moved') AND o.media_item_id IS NOT NULL
           AND NOT EXISTS (SELECT 1 FROM media_files s WHERE s.media_item_id = o.media_item_id AND s.id > o.id AND s.created_at = o.deleted_at AND s.edge_hash IS o.edge_hash AND s.file_size = o.file_size)";

    /** Each such row with the row an event names as its next one. */
    private const string BY_EVENT = "CREATE TEMP TABLE found_v368 AS
        SELECT e.id AS old_id, e.line AS old_line, n.id AS new_id, n.media_item_id AS new_line, 2 AS weight
          FROM ended_v368 e
          JOIN media_file_events v ON v.media_file_id = e.id AND v.new_media_file_id > e.id AND v.kind NOT IN ('split', 'added', 'sidecar_written')
          JOIN media_files n ON n.id = v.new_media_file_id AND n.media_item_id <> e.line
         GROUP BY e.id, n.id";

    /** Each other such row with every row that a scan wrote for another line of its title in the same second with the same bytes. */
    private const string BY_BYTES = 'INSERT INTO found_v368
        SELECT e.id, e.line, n.id, n.media_item_id, 0 FROM media_files n
          JOIN ended_v368 e ON e.at = n.created_at AND e.hash = n.edge_hash AND e.size = n.file_size AND e.id < n.id AND e.line <> n.media_item_id
          JOIN media_items o ON o.id = e.line JOIN media_items i ON i.id = n.media_item_id AND i.media_title_id = o.media_title_id
         WHERE e.size > 0 AND NOT EXISTS (SELECT 1 FROM found_v368 f WHERE f.old_id = e.id)';

    /** The pairs where each row has one next row and each next row one row before it, the same episodes deciding between several. */
    private const string PAIRS = "CREATE TEMP TABLE pairs_v368 AS
        SELECT f.* FROM found_v368 f JOIN media_items o ON o.id = f.old_line JOIN media_items i ON i.id = f.new_line
         WHERE (o.kind = 'companion') = (i.kind = 'companion')
           AND f.weight = (SELECT MAX(x.weight) FROM found_v368 x WHERE x.old_id = f.old_id)
           AND f.weight = (SELECT MAX(x.weight) FROM found_v368 x WHERE x.new_id = f.new_id)
           AND (SELECT COUNT(*) FROM found_v368 x WHERE x.old_id = f.old_id AND x.weight = f.weight) = 1
           AND (SELECT COUNT(*) FROM found_v368 x WHERE x.new_id = f.new_id AND x.weight = f.weight) = 1
           AND %s AND %s";

    /** The line each pair's file is on now, followed through every later rename of the same file. */
    private const string ENDS = 'CREATE TEMP TABLE ends_v368 AS
        WITH RECURSIVE walk(old_id, new_id, new_line) AS (
            SELECT old_id, new_id, new_line FROM pairs_v368
            UNION ALL
            SELECT w.old_id, q.new_id, q.new_line FROM walk w
              JOIN pairs_v368 q ON q.old_id = (SELECT MIN(x.old_id) FROM pairs_v368 x WHERE x.old_line = w.new_line AND x.old_id >= w.new_id)
             WHERE NOT EXISTS (SELECT 1 FROM pairs_v368 e WHERE e.new_line = w.new_line AND e.new_id > w.new_id AND e.new_id <= q.old_id)
        )
        SELECT old_id, MAX(new_id) AS new_id, new_line AS line FROM walk GROUP BY old_id';

    /** The rows that go along with each pair: the row and the earlier ones of its line, back to where another file began there. */
    private const string CHAINS = 'CREATE TEMP TABLE chains_v368 AS
        SELECT id, line FROM (SELECT f.id, n.line, MIN(p.old_id) FROM pairs_v368 p JOIN ends_v368 n ON n.old_id = p.old_id
          JOIN media_files f ON f.media_item_id = p.old_line AND f.id <= p.old_id
           AND f.id >= COALESCE((SELECT MAX(q.new_id) FROM pairs_v368 q WHERE q.new_line = p.old_line AND q.new_id <= p.old_id), 0)
         GROUP BY f.id)';

    /** The rows of a file that was gone when the renamed file took its line, with the number of that file on the line. */
    private const string LEFT = 'CREATE TEMP TABLE left_v368 AS
        SELECT f.id, f.media_item_id AS line FROM media_files f
         WHERE f.media_item_id IN (SELECT new_line FROM pairs_v368) AND f.id NOT IN (SELECT id FROM chains_v368)
           AND f.id < (SELECT MIN(p.new_id) FROM pairs_v368 p WHERE p.new_line = f.media_item_id)';

    private const array WORK_TABLES = ['ended_v368', 'found_v368', 'pairs_v368', 'ends_v368', 'chains_v368', 'left_v368', 'own_v368', 'shared_v368'];

    public function targetVersion(): int
    {
        return 368;
    }

    public function describe(): string
    {
        return 'Keeping the versions of each file together';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin keeping the versions of each file together: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $parted = null;
        $done = $this->run($db, [...CurrentSchema::movedLineStatements(), ...$this->joinStatements()]);
        if ($done) {
            $counts = [(int) $db->querySingle('SELECT COUNT(*) FROM pairs_v368'), (int) $db->querySingle('SELECT COUNT(*) FROM chains_v368'), (int) $db->querySingle('SELECT COUNT(*) FROM own_v368')];
            $parted = $this->partSharedLines($db, new SqliteStatementRunner($db, $logger));
        }
        if ($parted === null || !$this->run($db, [...$this->handoverStatements(), ...self::dropped()]) || $db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not keep the versions of each file together: ' . $error)->withCategory($category);
        }
        $logger->info(sprintf('Joined the earlier versions of %d renamed or moved files, %d rows, and gave %d files a line of their own.', $counts[0], $counts[1], $counts[2] + $parted), $category);

        return Result::success('The versions of each file are together.', LogLevel::Debug)->withCategory($category);
    }

    /** @param list<string> $statements */
    private function run(SqliteConnection $db, array $statements): bool
    {
        foreach ($statements as $sql) {
            /* sql-identifier: every statement is built from constants of this class and of CurrentSchema */
            if ($db->exec($sql) === false) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function dropped(): array
    {
        return array_map(static fn(string $table): string => 'DROP TABLE IF EXISTS temp.' . $table, self::WORK_TABLES);
    }

    /** @return list<string> */
    private function joinStatements(): array
    {
        return [
            ...self::dropped(),
            self::ENDED,
            'CREATE INDEX temp.idx_ended_v368 ON ended_v368(at, size, hash)',
            self::BY_EVENT,
            self::BY_BYTES,
            'CREATE INDEX temp.idx_found_v368_old ON found_v368(old_id, weight)',
            'CREATE INDEX temp.idx_found_v368_new ON found_v368(new_id, weight)',
            // Two files of the same bytes renamed in one second give each row two candidates, and the one on the same episodes is its own.
            'UPDATE found_v368 SET weight = 1 WHERE weight = 0 AND ' . sprintf(self::EPISODES, 'found_v368.old_line') . ' IS ' . sprintf(self::EPISODES, 'found_v368.new_line'),
            sprintf(self::PAIRS, sprintf(self::UNMERGED, 'o.media_title_id'), sprintf(self::UNMERGED, 'i.media_title_id')),
            'CREATE INDEX temp.idx_pairs_v368_old ON pairs_v368(old_line, old_id)',
            'CREATE INDEX temp.idx_pairs_v368_new ON pairs_v368(new_line, new_id)',
            self::ENDS,
            'CREATE UNIQUE INDEX temp.idx_ends_v368 ON ends_v368(old_id)',
            self::CHAINS,
            'CREATE UNIQUE INDEX temp.idx_chains_v368 ON chains_v368(id)',
            self::LEFT,
            'CREATE UNIQUE INDEX temp.idx_left_v368 ON left_v368(id)',
            // The episodes the rows had, and the ones their line had before, stay known on the line they go to.
            'INSERT INTO media_entry_item_spans (media_entry_id, media_item_id, position, started_at, ended_at)
                SELECT l.media_entry_id, n.line, l.position, l.created_at, o.deleted_at
                  FROM pairs_v368 p JOIN ends_v368 n ON n.old_id = p.old_id JOIN media_files o ON o.id = p.old_id JOIN media_entry_items l ON l.media_item_id = p.old_line
                 WHERE n.line <> p.old_line
                   AND NOT EXISTS (SELECT 1 FROM media_entry_items k WHERE k.media_item_id = n.line AND k.media_entry_id = l.media_entry_id)
                 GROUP BY l.media_entry_id, n.line',
            // A title whose files left for another title is still found as one that moved, see LeftTitleRepository.
            "INSERT OR IGNORE INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
                SELECT 'title-left', '', i.media_title_id, CAST(n.line AS TEXT), CAST(MAX(o.id) AS TEXT), o.deleted_at, 0
                  FROM pairs_v368 p JOIN ends_v368 n ON n.old_id = p.old_id JOIN media_files o ON o.id = p.old_id
                  JOIN media_items i ON i.id = p.old_line JOIN media_items k ON k.id = n.line AND k.media_title_id <> i.media_title_id
                 GROUP BY i.media_title_id, n.line",
            'CREATE TEMP TABLE own_v368 AS SELECT line, (SELECT MAX(id) FROM media_items) + ROW_NUMBER() OVER (ORDER BY line) AS own FROM (SELECT DISTINCT line FROM left_v368)',
            'CREATE UNIQUE INDEX temp.idx_own_v368 ON own_v368(line)',
            'INSERT INTO media_items (id, media_title_id, part_number, kind, extra_key, media_title_extra_id, video_item_id, created_at, updated_at)
                SELECT o.own, i.media_title_id, i.part_number, i.kind, i.extra_key, i.media_title_extra_id, i.video_item_id, i.created_at, i.updated_at FROM own_v368 o JOIN media_items i ON i.id = o.line',
            // A side file's line takes its video's links by itself when the line is written.
            'INSERT OR IGNORE INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
                SELECT l.media_entry_id, o.own, l.media_title_id, l.position, l.created_at FROM own_v368 o JOIN media_entry_items l ON l.media_item_id = o.line',
            'INSERT OR IGNORE INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
                SELECT o.own, c.subtitle_kind, c.subtitle_hash, c.video_edge_hash, c.video_size, c.check_kind, c.checked_at
                  FROM left_v368 l JOIN own_v368 o ON o.line = l.line JOIN media_files f ON f.id = l.id
                  JOIN media_subtitle_checks c ON c.media_item_id = l.line AND c.video_edge_hash = f.edge_hash AND c.video_size = f.file_size',
            'INSERT OR IGNORE INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
                SELECT n.line, c.subtitle_kind, c.subtitle_hash, c.video_edge_hash, c.video_size, c.check_kind, c.checked_at
                  FROM chains_v368 n JOIN media_files f ON f.id = n.id AND f.media_item_id <> n.line
                  JOIN media_subtitle_checks c ON c.media_item_id = f.media_item_id AND c.video_edge_hash = f.edge_hash AND c.video_size = f.file_size',
            'UPDATE media_files SET media_item_id = (SELECT o.own FROM left_v368 l JOIN own_v368 o ON o.line = l.line WHERE l.id = media_files.id) WHERE id IN (SELECT id FROM left_v368)',
            'UPDATE media_files SET media_item_id = (SELECT c.line FROM chains_v368 c WHERE c.id = media_files.id)
              WHERE id IN (SELECT c.id FROM chains_v368 c JOIN media_files f ON f.id = c.id AND f.media_item_id <> c.line)',
        ];
    }

    /**
     * Gives each file that shares its line with another live file a line of its own, and returns how many
     * lines that made, or null where the database failed. The oldest live row keeps the line, as a
     * restored file does. A gone row goes with the live file at its path, then with one of the same
     * bytes, and then with the next file that came after it. A side file goes with the video whose name
     * its own begins with, and stays with the line where none is named.
     */
    private function partSharedLines(SqliteConnection $db, SqliteStatementRunner $runner): ?int
    {
        if (!$this->run($db, ['CREATE TEMP TABLE shared_v368 AS SELECT media_item_id AS line FROM media_files INDEXED BY idx_media_files_media_item_id WHERE deleted_at IS NULL AND media_item_id IS NOT NULL GROUP BY media_item_id HAVING COUNT(*) > 1'])) {
            return null;
        }
        $made = 0;
        $after = 0;
        while (($line = (int) $db->querySingle('SELECT MIN(line) FROM shared_v368 WHERE line > ' . $after)) > 0) {
            $after = $line;
            $rows = self::rows($runner, 'SELECT /* bulk-read-allow: the files of one line */ id, file_path, file_size, edge_hash, deleted_at IS NULL AS live FROM media_files WHERE media_item_id = ' . $line . ' ORDER BY id');
            $sides = self::rows($runner, 'SELECT c.id, (SELECT f.file_path FROM media_files f WHERE f.media_item_id = c.id ORDER BY f.deleted_at IS NULL DESC, f.id DESC LIMIT 1) AS file_path FROM media_items c WHERE c.video_item_id = ' . $line);
            if ($rows === null || $sides === null) {
                return null;
            }
            $files = self::filesOf($rows);
            $live = array_column($rows, null, 'id');
            $goes = self::sidesOf($sides, array_map(static fn(int $id): string => Cast::toString($live[$id]['file_path'] ?? null), array_keys($files)), array_keys($files));
            foreach (array_slice($files, 1, null, true) as $liveId => $ids) {
                if (!$this->moveToOwnLine($db, $line, $ids, $goes[$liveId] ?? [])) {
                    return null;
                }
                $made++;
            }
            // A trigger can have taken a side file along with a video its name is not of.
            $stay = $goes[array_key_first($files) ?? 0] ?? [];
            if ($stay !== [] && !$this->run($db, [sprintf('UPDATE media_items SET video_item_id = %d WHERE id IN (%s) AND video_item_id <> %1$d', $line, implode(',', $stay))])) {
                return null;
            }
        }

        return $made;
    }

    /**
     * The rows of each live file of a line, by its live row, the oldest first.
     *
     * @param list<array<string, mixed>> $rows By id.
     * @return array<int, non-empty-list<int>>
     */
    private static function filesOf(array $rows): array
    {
        $live = array_values(array_filter($rows, static fn(array $row): bool => Cast::toInt($row['live'] ?? null) === 1));
        $files = [];
        foreach ($live as $row) {
            $files[Cast::toInt($row['id'] ?? null)] = [Cast::toInt($row['id'] ?? null)];
        }
        foreach ($rows as $row) {
            if (Cast::toInt($row['live'] ?? null) === 1) {
                continue;
            }
            $of = array_find($live, static fn(array $one): bool => $one['file_path'] === $row['file_path'])
                ?? array_find($live, static fn(array $one): bool => $row['edge_hash'] !== null && $one['edge_hash'] === $row['edge_hash'] && $one['file_size'] === $row['file_size'])
                ?? array_find($live, static fn(array $one): bool => Cast::toInt($one['id'] ?? null) > Cast::toInt($row['id'] ?? null))
                ?? array_last($live);
            $files[Cast::toInt($of['id'] ?? null)][] = Cast::toInt($row['id'] ?? null);
        }

        return $files;
    }

    /**
     * The side files' lines of each live file, by its row, the longest name a side file's name begins with
     * deciding, and the oldest file where none is named.
     *
     * @param list<array<string, mixed>> $sides
     * @param list<string> $paths
     * @param list<int> $liveIds
     * @return array<int, non-empty-list<int>>
     */
    private static function sidesOf(array $sides, array $paths, array $liveIds): array
    {
        $goes = [];
        foreach ($sides as $side) {
            $best = 0;
            $length = 0;
            foreach ($paths as $index => $path) {
                $extension = pathinfo($path, PATHINFO_EXTENSION);
                $stem = ($extension === '' ? $path : substr($path, 0, -strlen($extension) - 1)) . '.';
                if (strlen($stem) > $length && str_starts_with(Cast::toString($side['file_path'] ?? null), $stem)) {
                    $best = $index;
                    $length = strlen($stem);
                }
            }
            $goes[$liveIds[$best]][] = Cast::toInt($side['id'] ?? null);
        }

        return $goes;
    }

    /**
     * @param non-empty-list<int> $ids
     * @param list<int> $sides
     */
    private function moveToOwnLine(SqliteConnection $db, int $line, array $ids, array $sides): bool
    {
        $in = implode(',', $ids);
        if (!$this->run($db, ['INSERT INTO media_items (media_title_id, part_number, kind, extra_key, media_title_extra_id, video_item_id, created_at, updated_at)
            SELECT media_title_id, part_number, kind, extra_key, media_title_extra_id, video_item_id, created_at, updated_at FROM media_items WHERE id = ' . $line])) {
            return false;
        }
        // The triggers of the insert write links, so the new line is read by its own key.
        $own = (int) $db->querySingle('SELECT MAX(id) FROM media_items');

        return $this->run($db, [
            "INSERT OR IGNORE INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at)
                SELECT media_entry_id, {$own}, media_title_id, position, created_at FROM media_entry_items WHERE media_item_id = {$line}",
            "INSERT OR IGNORE INTO media_subtitle_checks (media_item_id, subtitle_kind, subtitle_hash, video_edge_hash, video_size, check_kind, checked_at)
                SELECT {$own}, c.subtitle_kind, c.subtitle_hash, c.video_edge_hash, c.video_size, c.check_kind, c.checked_at
                  FROM media_files f JOIN media_subtitle_checks c ON c.media_item_id = {$line} AND c.video_edge_hash = f.edge_hash AND c.video_size = f.file_size WHERE f.id IN ({$in})",
            "UPDATE media_files SET media_item_id = {$own} WHERE id IN ({$in})",
            ...($sides === [] ? [] : ["UPDATE media_items SET video_item_id = {$own} WHERE id IN (" . implode(',', $sides) . ") AND video_item_id <> {$own}"]),
        ]);
    }

    /**
     * The owed hand-over of a relinked file names the title the file left, where it named the item, because
     * the file's line is in its new title now.
     *
     * @return list<string>
     */
    private function handoverStatements(): array
    {
        return [
            "INSERT OR IGNORE INTO scan_owed_work_items (reason, source, subject_id, subject_path, detail, written_at, written_seq)
                SELECT 'title-handover', o.source, i.media_title_id, o.subject_path, CAST(SUM(CAST(o.detail AS INTEGER)) AS TEXT), MIN(o.written_at), MAX(o.written_seq)
                  FROM scan_owed_work_items o JOIN media_items i ON i.id = o.subject_id WHERE o.reason = 'item-handover' GROUP BY o.source, i.media_title_id, o.subject_path",
            "DELETE FROM scan_owed_work_items WHERE reason = 'item-handover'",
        ];
    }

    /** @return list<array<string, mixed>>|null The rows of one line, which is all that is held at once. */
    private static function rows(SqliteStatementRunner $runner, string $sql): ?array
    {
        $rows = [];
        $read = $runner->fetchUntil($sql, [], 'V368 rows of a line', function (array $row) use (&$rows): bool {
            $rows[] = $row;

            return true;
        }, LogCategory::forClass(self::class));

        return $read->isFailure() ? null : $rows;
    }
}
