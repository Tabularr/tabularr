<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\BuiltQuery;
use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\MediaInfo\MediaInfoDerivation;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderGroupQueryBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The form a filter rule takes in the Folder view's slice, which reads the files of one folder.
 *
 * A page runs one slice for each folder it shows, so a rule that a slice compiles to a list of
 * every matching file builds that list again for each folder: about 125 ms a folder for a
 * title's kind on a large library, against 0.2 ms when each file of the folder is
 * tested on its own row. The slice therefore tests each file, while the count, which reads every
 * file the rule matches, keeps the list it reads once.
 */
final class FolderSliceRuleFormTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_files (
            id INTEGER PRIMARY KEY, media_item_id INTEGER, library_id INTEGER, file_path TEXT, filename TEXT,
            file_extension TEXT, file_size INTEGER, file_mtime INTEGER, deleted_at TEXT, created_at TEXT, directory TEXT
        )');
        // The folder count can name the grouping indexes with INDEXED BY, which fails without them.
        $this->db->exec("CREATE INDEX idx_media_files_group_dir_sorted ON media_files(COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL");
        $this->db->exec("CREATE INDEX idx_media_files_group_dir_by_library ON media_files(library_id, COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), '') COLLATE NOCASE) WHERE deleted_at IS NULL");
        $this->db->exec('CREATE INDEX idx_media_files_sort_group_filename ON media_files(directory, filename COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec("CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER, part_number INTEGER, kind TEXT NOT NULL DEFAULT 'title')");
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title TEXT, kind TEXT, release_year INTEGER)');
        $this->db->exec('CREATE TABLE media_entry_items (media_entry_id INTEGER, media_item_id INTEGER, media_title_id INTEGER, position INTEGER)');
        $this->db->exec('CREATE TABLE mediainfo_audio_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER, language_normalized TEXT)');
        $this->db->exec('CREATE TABLE mediainfo_general_tracks (media_file_id INTEGER, duration REAL, video_count INTEGER, audio_count INTEGER, text_count INTEGER, image_count INTEGER, menu_count INTEGER, other_count INTEGER, derivation_version INTEGER NOT NULL DEFAULT ' . MediaInfoDerivation::VERSION . ', waits_for_read INTEGER NOT NULL DEFAULT 0)');

        $this->db->exec(MediaInfoTrackFigures::DDL);
        // Files 1, 2, and 4 hold 20, 10, and 0 bytes beside their tracks, and no track of file 3 has a size.
        $this->db->exec('INSERT INTO mediainfo_track_figures (media_file_id, stream_size_total, language_count) VALUES (1, 80, 2), (2, 90, 1), (3, NULL, 2), (4, 100, 0)');

        $this->db->exec("INSERT INTO media_titles (id, title, kind) VALUES (1, 'Show', 'series'), (2, 'Film', 'movie')");
        $this->db->exec('INSERT INTO media_items (id, media_title_id, part_number) VALUES (1, 1, 1), (2, 1, 1), (3, 2, 1), (4, 2, 1)');
        // Folder /m/A holds two episodes of the show and a file of the film; /m/B holds the film's other file.
        foreach ([[1, 1, '/m/A', 'a1.mkv'], [2, 2, '/m/A', 'a2.mkv'], [3, 3, '/m/A', 'a3.mkv'], [4, 4, '/m/B', 'b1.mkv']] as [$id, $item, $dir, $name]) {
            $this->db->exec("INSERT INTO media_files (id, media_item_id, library_id, file_path, filename, file_extension, file_size, deleted_at, created_at, directory)
                VALUES ({$id}, {$item}, 1, '{$dir}/{$name}', '{$name}', 'mkv', 100, NULL, '2026-01-0{$id} 00:00:00', '{$dir}')");
        }
        // File 1 has two audio languages, file 3 has two, file 2 one, and file 4 none.
        $this->db->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, language_normalized) VALUES (1, 'en'), (1, 'ja'), (2, 'en'), (3, 'en'), (3, 'de')");
        $this->db->exec('INSERT INTO mediainfo_general_tracks (media_file_id, duration, video_count, audio_count) VALUES (1, 1.0, 1, 2), (2, 1.0, 1, 1), (3, 1.0, 1, 2), (4, 1.0, 1, 0)');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{array<string, mixed>, string, list<int>}> */
    public static function rules(): iterable
    {
        yield 'a title kind' => [
            ['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['series']],
            'media_items _smi',
            [1, 2],
        ];
        yield 'a count of audio languages' => [
            ['source' => 'calc_audio', 'field' => 'language_count', 'operator' => 'gt', 'values' => ['1']],
            'GROUP BY media_file_id',
            [1, 3],
        ];
        yield 'a stored figure of all of its tracks' => [
            ['source' => 'calc_general', 'field' => 'container_overhead_bytes', 'operator' => 'gt', 'values' => ['15']],
            'FROM mediainfo_track_figures t',
            [1],
        ];
    }

    /**
     * @param array<string, mixed> $rule
     * @param list<int> $expected
     */
    #[DataProvider('rules')]
    public function testASliceTestsEachFileOfItsFolderRatherThanListingEveryMatch(array $rule, string $listForm, array $expected): void
    {
        $state = $this->folderState($rule);
        $slice = (new MediaTableQueryBuilder())->buildFolderSliceQuery($state, ['file.filename'])->forDirectory('/m/A', 0, 50);

        self::assertStringNotContainsString($listForm, $slice->sql);
        self::assertSame($expected, $this->ids($slice));
    }

    /**
     * The values a folder row shows are read from the files of the page's folders, one statement
     * a column, so those statements test each file too. In the live log each took 107 to 227 ms.
     *
     * @param array<string, mixed> $rule
     * @param list<int> $expected
     */
    #[DataProvider('rules')]
    public function testTheFilesOfAPagesFoldersAreTestedEachRatherThanListingEveryMatch(array $rule, string $listForm, array $expected): void
    {
        $files = (new MediaTableQueryBuilder())->buildFolderFilesQuery($this->folderState($rule), [], null, ['/m/A']);

        self::assertStringNotContainsString($listForm, $files->sql);
        self::assertSame($expected, $this->ids($files));
    }

    /**
     * @param array<string, mixed> $rule
     * @param list<int> $expected
     */
    #[DataProvider('rules')]
    public function testTheCountKeepsTheListItReadsOnceAndCountsTheSameFiles(array $rule, string $listForm, array $expected): void
    {
        $count = (new FolderGroupQueryBuilder())->buildGroupCountQuery($this->folderState($rule), ['file.filename']);

        self::assertStringContainsString($listForm, $count->sql);
        $row = $this->db->querySingle($this->inline($count), true);
        self::assertIsArray($row, $this->db->lastErrorMsg());
        // The other folder holds no match of either rule, so the count is the slice's files.
        self::assertSame(count($expected), RowCast::int($row['total_files'] ?? null));
    }

    /** @param array<string, mixed> $rule */
    private function folderState(array $rule): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->view = 'folder';
        $state->mode = 'virtual';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 50;
        $state->filterRules = [$rule + ['enabled' => true, 'connector' => 'and']];

        return $state;
    }

    /** @return list<int> */
    private function ids(BuiltQuery $query): array
    {
        $stmt = $this->db->prepare($query->sql);
        self::assertNotFalse($stmt, $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $stmt->bindValue($name, $value, $type);
        }
        $result = $stmt->execute();
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[] = RowCast::int($row['id'] ?? null);
        }
        sort($ids);

        return $ids;
    }

    /** The statement with its values written in, which only this test's own constants reach. */
    private function inline(BuiltQuery $query): string
    {
        $sql = $query->sql;
        $names = array_keys($query->bindings);
        usort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($names as $name) {
            $value = $query->bindings[$name][0];
            $sql = str_replace($name, is_string($value) ? "'" . str_replace("'", "''", $value) . "'" : (string) $value, $sql);
        }

        return $sql;
    }
}
