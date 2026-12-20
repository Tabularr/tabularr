<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * `calc_entry.media_file_count` against a real schema, through the real query builder.
 *
 * Files on This Episode / Track counts every file on an episode, so an episode with one video and its
 * subtitle has two. Media Files on This Episode / Track counts only the files that carry media, so it
 * finds the episode that has two copies or versions and passes the one with a subtitle by.
 * A track counts the same way, so an album cover left on track 1 adds nothing.
 */
final class EntryMediaFileCountExecutionTest extends TestCase
{
    private function createDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE media_files (
            id INTEGER PRIMARY KEY, media_item_id INTEGER, library_id INTEGER,
            file_path TEXT, filename TEXT, file_extension TEXT, file_size INTEGER,
            edge_hash BLOB, file_mtime INTEGER, deleted_at TEXT, created_at TEXT,
            directory TEXT
        )');
        $db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER, part_number INTEGER, kind TEXT, extra_key TEXT, media_title_extra_id INTEGER, video_item_id INTEGER)');
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT, title_path TEXT, kind TEXT, genres TEXT)');
        $db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER, number INTEGER)');
        $db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_volume_id INTEGER, media_title_id INTEGER, number INTEGER)');
        $db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER, media_title_id INTEGER, position INTEGER)');
        $db->exec('CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER)');

        $db->exec('CREATE INDEX idx_media_files_sort_created_at ON media_files(created_at, id DESC) WHERE deleted_at IS NULL');
        $db->exec('CREATE INDEX idx_media_files_sort_file_path ON media_files(file_path, id ASC) WHERE deleted_at IS NULL');
        $db->exec('CREATE INDEX idx_media_files_media_item_id ON media_files(media_item_id)');

        return $db;
    }

    /**
     * Episode 1 has two versions on one item, episode 2 has a video and its subtitle, and
     * episode 3 has a video and a deleted second copy. Track 1 has its audio and a cover.
     */
    private function seed(SqliteConnection $db): void
    {
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind) VALUES
            (1, 'Show', '/m/Show', 'series'),
            (2, 'Album', '/m/Album', 'album')");
        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind) VALUES
            (1, 1, 1, 'media'), (2, 1, 1, 'media'), (3, 1, 1, 'media'), (4, 2, 1, 'media')");
        $db->exec('INSERT INTO media_volumes (id, media_title_id, number) VALUES (1, 1, 1), (2, 2, 1)');
        $db->exec('INSERT INTO media_entries (id, media_volume_id, media_title_id, number) VALUES
            (1, 1, 1, 1), (2, 1, 1, 2), (3, 1, 1, 3), (4, 2, 2, 1)');
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES
            (1, 1, 1, 1), (2, 2, 1, 1), (3, 3, 1, 1), (4, 4, 2, 1)');

        $rows = [
            // id, item, path, extension, deleted
            [1, 1, '/m/Show/S01E01 - 1080p.mkv', 'mkv', false],
            [2, 1, '/m/Show/S01E01 - 2160p.mp4', 'mp4', false],
            [3, 2, '/m/Show/S01E02.mkv', 'mkv', false],
            [4, 2, '/m/Show/S01E02.en.srt', 'srt', false],
            [5, 3, '/m/Show/S01E03.mkv', 'mkv', false],
            [6, 3, '/m/Show/S01E03 - old.mkv', 'mkv', true],
            [7, 4, '/m/Album/01 - Track.flac', 'flac', false],
            [8, 4, '/m/Album/cover.jpg', 'jpg', false],
        ];
        foreach ($rows as [$id, $item, $path, $extension, $deleted]) {
            $db->exec(sprintf(
                "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, deleted_at, created_at, directory)
                 VALUES (%d, %d, '%s', '%s', '%s', 1000, %s, '2026-01-%02d 00:00:00', '%s')",
                $id,
                $item,
                $path,
                basename($path),
                $extension,
                $deleted ? "'2026-02-01 00:00:00'" : 'NULL',
                $id,
                dirname($path),
            ));
        }
    }

    public function testOnlyTheEpisodeWithTwoMediaFilesMatches(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        self::assertSame([1, 2], $this->runFilter($db, 'media_file_count', 'gt', ['1']));
    }

    /** Files on This Episode / Track still counts the subtitle and the cover, which is what it is for. */
    public function testFilesOnThisEntryStillCountsEveryFile(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        self::assertSame([1, 2, 3, 4, 7, 8], $this->runFilter($db, 'file_count', 'gt', ['1']));
    }

    public function testTheColumnProjectsEachEntrysMediaFileCount(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));
        $state = $this->queryState('media_file_count', 'gte', ['0']);
        $state->filterRules = [];
        $dataQuery = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename', 'calc_entry.media_file_count']);
        $rowsResult = $runner->fetchAll($dataQuery->sql, $dataQuery->bindings, 'media file count column', 'Test');
        self::assertTrue($rowsResult->isSuccess(), 'Data query failed: ' . $dataQuery->sql);

        $rowKey = Cast::toString(MediaColumnReferenceCatalog::columns()['calc_entry.media_file_count']['row_key'] ?? '');
        self::assertNotSame('', $rowKey);

        $counts = [];
        foreach ($rowsResult->getValue() as $row) {
            $counts[Cast::toInt($row['id'] ?? 0)] = Cast::toInt($row[$rowKey] ?? -1);
        }
        ksort($counts);

        self::assertSame([1 => 2, 2 => 2, 3 => 1, 4 => 1, 5 => 1, 7 => 1, 8 => 1], $counts);
    }

    /**
     * The media_file ids a real filter on the field returns, through both the count query and
     * the data query, which resolve their joins separately.
     *
     * @param list<string> $values
     * @return list<int>
     */
    private function runFilter(SqliteConnection $db, string $field, string $operator, array $values): array
    {
        $state = $this->queryState($field, $operator, $values);
        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));

        $countQuery = (new MediaTableQueryBuilder())->buildCountQuery($state);
        $countResult = $runner->fetchScalarInt($countQuery->sql, $countQuery->bindings, 'entry count', 'Test');
        self::assertTrue($countResult->isSuccess(), 'Count query failed: ' . $countQuery->sql);

        $dataQuery = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename']);
        $rowsResult = $runner->fetchAll($dataQuery->sql, $dataQuery->bindings, 'entry data', 'Test');
        self::assertTrue($rowsResult->isSuccess(), 'Data query failed: ' . $dataQuery->sql);

        $ids = [];
        foreach ($rowsResult->getValue() as $row) {
            $ids[] = Cast::toInt($row['id'] ?? 0);
        }
        sort($ids);

        self::assertSame(count($ids), $countResult->getValue(), 'Count and data queries disagree.');

        return $ids;
    }

    /** @param list<string> $values */
    private function queryState(string $field, string $operator, array $values): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'desc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = [[
            'source' => 'calc_entry', 'field' => $field, 'operator' => $operator, 'values' => $values,
        ]];

        return $state;
    }
}
