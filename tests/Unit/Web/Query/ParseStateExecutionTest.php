<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\TestCase;

/**
 * `calc_file.parse_state` against a real schema, through the real query builder.
 *
 * The field answers with a word rather than a number, which nothing in this catalog did
 * before it, so both halves need executing rather than inspecting: the expression has to run
 * against the aliases another part of the builder is responsible for joining, and the filter
 * has to compare a string to an expression that has no column affinity to coerce it.
 *
 * One row per state, plus the two rows the precedence is about: a subtitle that rides its
 * episode's item, which is Episode because it resolved to one, and a file no item owns yet,
 * which is no state at all.
 *
 * The case this is for: the app and Sonarr recognize disjoint halves of one folder, and until
 * now no column said which half happened to a given file.
 */
final class ParseStateExecutionTest extends TestCase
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
        $db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER, part_number INTEGER, kind TEXT)');
        $db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT, title_path TEXT, kind TEXT, genres TEXT)');
        $db->exec('CREATE TABLE media_volumes (id INTEGER PRIMARY KEY, media_title_id INTEGER, number INTEGER)');
        $db->exec('CREATE TABLE media_entries (id INTEGER PRIMARY KEY, media_volume_id INTEGER, media_title_id INTEGER, number INTEGER)');
        $db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER, media_title_id INTEGER, position INTEGER)');
        $db->exec('CREATE TABLE mediamanager_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER, connection_id INTEGER)');

        $db->exec('CREATE INDEX idx_media_files_sort_created_at ON media_files(created_at, id DESC) WHERE deleted_at IS NULL');
        $db->exec('CREATE INDEX idx_media_files_sort_file_path ON media_files(file_path, id ASC) WHERE deleted_at IS NULL');
        $db->exec('CREATE INDEX idx_media_files_sort_group_file_extension ON media_files(directory, file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');

        return $db;
    }

    /**
     * One file per state, in the order the expression tries its branches.
     *
     * Title kinds are what `MediaKind::titleKind()` writes, so `album` is a music
     * library, `movie` a movie library, and `series` everything a series library holds.
     */
    private function seed(SqliteConnection $db): void
    {
        $db->exec("INSERT INTO media_titles (id, title, title_path, kind) VALUES
            (1, 'Show',       '/m/Show',            'series'),
            (2, 'Album',      '/m/Album',           'album'),
            (3, 'Film',       '/m/Film (2020)',     'movie'),
            (4, 'ep',         '/m/Loose/ep.mkv',    'series'),
            (5, 'Companions', '/m/Companions',      'series'),
            (6, 'Unreadable', '/m/Unreadable',      'series'),
            (7, 'Loose film', '/m/loose.mkv',       'movie'),
            (8, 'Extras',     '/m/Extras (2021)',   'movie'),
            (9, 'Disc',       '/m/The Kid (1921)',  'movie'),
            (10, 'BDMV',      '/m/BDMV',            'movie')");

        $db->exec("INSERT INTO media_items (id, media_title_id, part_number, kind) VALUES
            (1, 1, 1, 'media'),
            (2, 2, 1, 'media'),
            (3, 3, 1, 'media'),
            (4, 4, 1, 'media'),
            (5, 5, 1, 'companion'),
            (6, 6, 1, 'media'),
            (7, 7, 1, 'media'),
            (8, 8, 1, 'extra'),
            (9, 9, 1, 'media'),
            (10, 10, 1, 'media'),
            (11, 1, 1, 'companion')");

        $db->exec('INSERT INTO media_volumes (id, media_title_id, number) VALUES (1, 1, 1), (2, 2, 1)');
        $db->exec('INSERT INTO media_entries (id, media_volume_id, media_title_id, number) VALUES (1, 1, 1, 1), (2, 2, 2, 1), (1, 11, 1, 1)');
        $db->exec('INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position) VALUES (1, 1, 1, 1), (2, 2, 2, 1), (1, 11, 1, 1)');

        $rows = [
            // id, item, path, extension
            [1, 1, '/m/Show/S01E01.mkv', 'mkv'],
            [2, 2, '/m/Album/01 - Track.flac', 'flac'],
            [3, 3, '/m/Film (2020)/Film.mkv', 'mkv'],
            [4, 4, '/m/Loose/ep.mkv', 'mkv'],
            [5, 5, '/m/Companions/poster.jpg', 'jpg'],
            [6, 6, '/m/Unreadable/56 Days 1x01.mkv', 'mkv'],
            [7, 7, '/m/loose.mkv', 'mkv'],
            // The subtitle of episode 1, whose own line holds the episode.
            [8, 11, '/m/Show/S01E01.en.srt', 'srt'],
            // A file no item owns yet, which is a row mid-scan rather than a state.
            [9, null, '/m/Show/S01E02.mkv', 'mkv'],
            // A film's trailer on its own item, and the subtitle that rides it.
            [10, 8, '/m/Extras (2021)/Trailers/Teaser.mkv', 'mkv'],
            [11, 8, '/m/Extras (2021)/Trailers/Teaser.en.srt', 'srt'],
            // A Blu-ray tree's clip and its navigation file, both on the film's title item.
            [12, 9, '/m/The Kid (1921)/BDMV/STREAM/00800.m2ts', 'm2ts'],
            [13, 9, '/m/The Kid (1921)/BDMV/CLIPINF/00800.clpi', 'clpi'],
            // A film whose own folder is named like a disc folder, which no folder below it is.
            [14, 10, '/m/BDMV/BDMV.mkv', 'mkv'],
            // A cover an earlier version put on track 1's item.
            [15, 2, '/m/Album/cover.jpg', 'jpg'],
        ];
        foreach ($rows as [$id, $item, $path, $extension]) {
            $db->exec(sprintf(
                "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, deleted_at, created_at, directory)
                 VALUES (%d, %s, '%s', '%s', '%s', 1000, NULL, '2026-01-%02d 00:00:00', '%s')",
                $id,
                $item === null ? 'NULL' : (string) $item,
                $path,
                basename($path),
                $extension,
                $id,
                dirname($path),
            ));
        }
    }

    /**
     * The column projects its value into the row the table renders, under the row key the
     * presenter reads. A filter that works and a column that renders empty is the shape this
     * catches, and it is the shape a person would actually meet first.
     */
    public function testTheColumnProjectsItsValueIntoTheRow(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        $rows = $this->rowsWithColumn($db);

        self::assertSame('Episode', $rows[1]);
        self::assertSame('Track', $rows[2]);
        self::assertSame('Disc', $rows[12]);
        self::assertSame('Film', $rows[3]);
        self::assertSame('Extra', $rows[10]);
        self::assertSame('Loose title', $rows[4]);
        self::assertSame('Companion', $rows[5]);
        self::assertSame('Unparsed', $rows[6]);
        self::assertArrayHasKey(9, $rows);
        self::assertNull($rows[9]);
    }

    public function testEveryStateIsProducedByTheFileItDescribes(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        self::assertSame([1, 8], $this->idsWithState($db, 'Episode'), 'the episode and the subtitle on its item');
        self::assertSame([2], $this->idsWithState($db, 'Track'));
        self::assertSame([12, 13], $this->idsWithState($db, 'Disc'), 'a clip and a navigation file of one Blu-ray tree');
        self::assertSame([3, 7, 14], $this->idsWithState($db, 'Film'), 'in a folder, loose in the library root, and in a folder named BDMV');
        self::assertSame([10], $this->idsWithState($db, 'Extra'));
        self::assertSame([4], $this->idsWithState($db, 'Loose title'));
        self::assertSame([5, 11, 15], $this->idsWithState($db, 'Companion'), 'a poster, the subtitle riding an extra, and a cover on a track');
        self::assertSame([6], $this->idsWithState($db, 'Unparsed'));
    }

    /**
     * The catalog's declared vocabulary is the set the expression can actually produce.
     *
     * Without this the filter could offer a value no row will ever carry, which reads as an
     * empty library rather than as a word nothing answers to.
     */
    public function testTheDeclaredValuesAreExactlyTheAnswersTheExpressionGives(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        $produced = [];
        foreach ($this->allStates($db) as $state) {
            if ($state !== null) {
                $produced[$state] = true;
            }
        }

        $declared = CalculatedFieldCatalog::PARSE_STATES;
        sort($declared);
        $actual = array_keys($produced);
        sort($actual);

        self::assertSame($declared, $actual);
    }

    /** A file no item owns is not a state, and the filter's `is_null` is how it is found. */
    public function testAFileNoItemOwnsHasNoState(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        self::assertSame([9], $this->runFilter($db, 'is_null', []));

        // `??` would read a null state as an absent row, which is the one thing this asserts.
        $states = $this->allStates($db);
        self::assertArrayHasKey(9, $states);
        self::assertNull($states[9]);
    }

    /**
     * The affinity trap a text expression walks into. An `eq` on a physical column takes the
     * IN-list route and leans on column affinity to coerce the bound TEXT. An expression has
     * no affinity, so the comparison has to already be text on both sides.
     */
    public function testNotEqualsExcludesOnlyTheNamedStateAndKeepsTheRest(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        // Every owned row except the two Episodes. A row with no state is not an Episode, and
        // `is_not_null` is what leaves it out.
        self::assertSame([2, 3, 4, 5, 6, 7, 9, 10, 11, 12, 13, 14, 15], $this->runFilter($db, 'neq', ['Episode']));
    }

    public function testSeveralValuesMatchTheUnionOfTheirStates(): void
    {
        $db = $this->createDb();
        $this->seed($db);

        self::assertSame([4, 6], $this->runFilter($db, 'eq', ['Loose title', 'Unparsed']));
    }

    /**
     * The projected parse state of every row, keyed by media_file id, read off the real data
     * query with the column selected.
     *
     * @return array<int, string|null>
     */
    private function rowsWithColumn(SqliteConnection $db): array
    {
        $state = $this->queryState('is_not_null', []);
        // Every row, so the unowned one is in the result too.
        $state->filterRules = [];

        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));
        $dataQuery = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename', 'calc_file.parse_state']);
        $rowsResult = $runner->fetchAll($dataQuery->sql, $dataQuery->bindings, 'parse state column', 'Test');
        self::assertTrue($rowsResult->isSuccess(), 'Data query failed: ' . $dataQuery->sql);

        // The catalog hands back `mixed` for any one entry, and this is the key an array is
        // then read by, so it is narrowed here rather than at the read.
        $rowKey = Cast::toString(MediaColumnReferenceCatalog::columns()['calc_file.parse_state']['row_key'] ?? '');
        self::assertNotSame('', $rowKey);

        $projected = [];
        foreach ($rowsResult->getValue() as $row) {
            self::assertArrayHasKey($rowKey, $row, 'the column is not in the projected row');
            $id = Cast::toInt($row['id'] ?? 0);
            $projected[$id] = $row[$rowKey] === null ? null : Cast::toString($row[$rowKey]);
        }

        return $projected;
    }

    /** @return list<int> */
    private function idsWithState(SqliteConnection $db, string $state): array
    {
        return $this->runFilter($db, 'eq', [$state]);
    }

    /**
     * The state of every seeded row, keyed by media_file id, read straight off the catalog's
     * expression so a branch that no filter test reaches is still visible.
     *
     * @return array<int, string|null>
     */
    private function allStates(SqliteConnection $db): array
    {
        $expression = CalculatedFieldCatalog::expression('calc_file', 'parse_state');
        self::assertNotNull($expression);

        $sql = 'SELECT mf.id AS id, ' . $expression . ' AS state
                FROM media_files mf
                LEFT JOIN media_items mi ON mi.id = mf.media_item_id
                LEFT JOIN media_entry_items mei_primary ON mei_primary.media_item_id = mi.id AND mei_primary.position = 1
                LEFT JOIN media_titles mt ON mt.id = mi.media_title_id
                WHERE mf.deleted_at IS NULL';

        $result = $db->query($sql);
        self::assertNotFalse($result, 'the expression did not run: ' . $db->lastErrorMsg());

        $states = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $id = Cast::toInt($row['id'] ?? 0);
            $states[$id] = $row['state'] === null ? null : Cast::toString($row['state']);
        }

        return $states;
    }

    /**
     * The media_file ids a real filter on the field returns, through both the count query and
     * the data query, which resolve their joins separately.
     *
     * @param list<string> $values
     * @return list<int>
     */
    private function runFilter(SqliteConnection $db, string $operator, array $values): array
    {
        $state = $this->queryState($operator, $values);

        $runner = new SqliteStatementRunner($db, self::createStub(LoggerInterface::class));

        $countQuery = (new MediaTableQueryBuilder())->buildCountQuery($state);
        $countResult = $runner->fetchScalarInt($countQuery->sql, $countQuery->bindings, 'parse state count', 'Test');
        self::assertTrue($countResult->isSuccess(), 'Count query failed: ' . $countQuery->sql);

        $dataQuery = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename', 'calc_file.parse_state']);
        $rowsResult = $runner->fetchAll($dataQuery->sql, $dataQuery->bindings, 'parse state data', 'Test');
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
    private function queryState(string $operator, array $values): MediaQueryState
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
            'source' => 'calc_file', 'field' => 'parse_state', 'operator' => $operator, 'values' => $values,
        ]];

        return $state;
    }
}
