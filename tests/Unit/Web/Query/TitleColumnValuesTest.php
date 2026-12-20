<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FolderColumnValues;
use App\Web\Query\MediaTableJoins;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TitleColumnValues;
use App\Web\Repositories\FolderValueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Web\SeedsMediaTableRows;

/**
 * Pins the one value a column gives a title against a slow, simple answer: the cell of each counted
 * file, read as the table reads it, and compared in PHP.
 */
final class TitleColumnValuesTest extends LibraryMutationDatabaseTest
{
    use SeedsMediaTableRows;

    /** The titles, each a list of files: the value variant, and whether the file counts. */
    private const array TITLES = [
        'one file'         => [[1, true]],
        'all the same'     => [[2, true], [2, true], [2, true]],
        'one different'    => [[2, true], [2, true], [3, true]],
        'some without'     => [[2, true], [0, true]],
        'none with'        => [[0, true], [0, true]],
        'an extra'         => [[4, true], [5, false]],
        'a subtitle'       => [[4, true], [6, false]],
        'parts'            => [[7, true], [7, true]],
        'two in one file'  => [[8, true]],
        'a version'        => [[7, true], [9, true]],
        'a copy'           => [[7, true], [9, true]],
        'removed'          => [[2, true]],
    ];

    /** @var array<int, list<int>> The counted files of each title. */
    private array $counted = [];

    private int $file = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $title = 0;
        foreach (self::TITLES as $name => $files) {
            $title++;
            $movie = in_array($name, ['one file', 'an extra', 'parts', 'a version', 'a copy', 'a subtitle'], true);
            $this->insert('media_titles', ['id' => $title, 'title' => ucfirst($name), 'title_path' => '/m/' . $name, 'kind' => $movie ? 'movie' : 'series', 'release_year' => 2000 + $title,
                'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
            $this->counted[$title] = [];
            foreach ($files as $index => [$variant, $counts]) {
                // A version shares its line, and a subtitle has a line of its own that names its video's.
                $item = $title * 100 + ($name === 'a version' ? 0 : $index);
                $kind = match (true) {
                    $name === 'an extra' && $index === 1 => 'extra',
                    $name === 'a subtitle' && $index === 1 => 'companion',
                    default => 'media',
                };
                if ($kind === 'extra') {
                    $this->exec("INSERT INTO media_title_extras (id, media_title_id, extra_key, created_at, updated_at) VALUES ({$title}, {$title}, 'x', '2026-01-01', '2026-01-01')");
                }
                $this->exec("INSERT OR IGNORE INTO media_items (id, media_title_id, kind, part_number, extra_key, media_title_extra_id, video_item_id, created_at, updated_at) VALUES ({$item}, {$title}, '{$kind}', "
                    . ($name === 'a copy' || $kind === 'companion' ? 1 : $index + 1) . ', ' . ($kind === 'extra' ? "'x', {$title}" : 'NULL, NULL') . ', ' . ($kind === 'companion' ? $title * 100 : 'NULL') . ", '2026-01-01', '2026-01-01')");
                if (!$movie) {
                    // A series' line holds its episode, which is what makes it the title's own.
                    $this->exec("INSERT OR IGNORE INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$title}, {$title}, 1, '2026-01-01', '2026-01-01')");
                    $this->exec("INSERT OR IGNORE INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$item}, {$title}, {$title}, " . ($index + 1) . ", '2026-01-01', '2026-01-01')");
                    $this->exec("INSERT OR IGNORE INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$item}, {$item}, {$title}, 1, '2026-01-01')");
                }
                $id = $this->file($item, $name, $variant, $name === 'a subtitle' && $index === 1 ? 'srt' : 'mkv');
                if ($counts) {
                    $this->counted[$title][] = $id;
                }
            }
            if ($name === 'removed') {
                $this->exec("UPDATE media_files SET deleted_at = '2026-02-01' WHERE id = " . $this->counted[$title][0]);
                $this->counted[$title] = [];
            }
        }
        // A second track of audio in each file of two titles, in the other order in one file.
        $this->title('tracks in one order', [['a', 'b'], ['a', 'b']]);
        $this->title('tracks in another order', [['a', 'b'], ['b', 'a']]);
        $this->title('a track with no value', [['a', null], ['a']]);
        // An extra of a series has an item of its own, and the title has episodes.
        $id = $this->file(9000, 'all the same', 9, 'mkv');
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (9000, 2, 'media', '2026-01-01', '2026-01-01')");
        self::assertGreaterThan(0, $id);
        // A list that holds nothing is none.
        $this->insert('media_title_details', ['media_title_id' => 1, 'genres_json' => '[]']);
        $this->connections();
    }

    /**
     * What media managers and media servers say of titles: the files of one connection and of two,
     * alike and not, one file none holds, and a title two connections hold.
     */
    private function connections(): void
    {
        foreach ([1 => 'sonarr', 2 => 'sonarr', 3 => 'plex', 4 => 'plex', 5 => 'jellyfin', 6 => 'emby', 7 => 'radarr'] as $connection => $type) {
            $this->insert('connections', ['id' => $connection, 'config_key' => $type . $connection, 'name' => ucfirst($type) . ' ' . $connection, 'type' => $type]);
            if (in_array($type, ['plex', 'jellyfin', 'emby'], true)) {
                foreach ([1, 2] as $library) {
                    $this->insert('mediaserver_libraries', ['connection_id' => $connection, 'service' => $type, 'remote_library_id' => (string) $library, 'title' => "{$type} {$connection} library {$library}",
                        'library_type' => 'show', 'last_walked_at' => '2026-01-01', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
                }
            }
        }
        $titles = [
            'one connection holds' => [[[1, 2], [3, 2], [5, 2], [6, 2]], [[1, 2], [3, 2], [5, 2], [6, 2]]],
            'one connection holds and differs' => [[[1, 2], [3, 2], [5, 2], [6, 2]], [[1, 3], [3, 3], [5, 3], [6, 3]]],
            'one file no connection holds' => [[[1, 2], [3, 2], [5, 2], [6, 2]], []],
            'two connections hold alike' => [[[1, 2], [2, 2], [3, 2], [4, 2]], [[1, 2], [2, 2], [3, 2], [4, 2]]],
            'two connections hold and differ' => [[[1, 2], [2, 3], [3, 2], [4, 3]], [[1, 2], [2, 3], [3, 2], [4, 3]]],
            'each file of another connection' => [[[1, 2], [3, 2], [5, 2]], [[2, 2], [4, 2], [6, 2]]],
            'the second file of one connection' => [[[1, 2], [2, 2], [3, 2], [4, 2]], [[2, 2], [4, 2]]],
        ];
        $remote = 0;
        foreach ($titles as $name => $files) {
            $title = count($this->counted) + 1;
            $this->title($name, array_map(static fn(array $held): array => ['a'], $files));
            $this->insert('media_volumes', ['id' => $title, 'media_title_id' => $title, 'number' => 1, 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
            foreach ($files as $index => $held) {
                $entry = $title * 100 + $index;
                $this->insert('media_entries', ['id' => $entry, 'media_volume_id' => $title, 'media_title_id' => $title, 'number' => $index + 1, 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
                $this->insert('media_entry_items', ['media_entry_id' => $entry, 'media_item_id' => $entry, 'media_title_id' => $title, 'position' => 1, 'created_at' => '2026-01-01']);
                foreach ($held as [$connection, $variant]) {
                    $type = Cast::toString($this->db->querySingle('SELECT type FROM connections WHERE id = ' . $connection));
                    $kind = in_array($type, ['sonarr', 'radarr'], true) ? 'mediamanager' : 'mediaserver';
                    $ids = ['connection_id' => $connection, 'service' => $type, 'remote_library_id' => (string) ($variant - 1), 'remote_id' => (string) ++$remote, 'remote_file_id' => (string) $remote];
                    $this->connectionRow($kind . '_files', ['media_file_id' => $this->counted[$title][$index]] + $ids, $variant);
                    $this->connectionRow($kind . '_entries', ['media_entry_id' => $entry] + $ids, $variant);
                    $this->connectionRow($kind . '_titles', ['media_title_id' => $title, 'library_type' => 'show'] + $ids, $variant);
                    if ($kind === 'mediamanager') {
                        $this->insert('mediamanager_custom_formats', ['id' => $remote, 'connection_id' => $connection, 'remote_id' => $remote, 'name' => 'x' . $variant]);
                        $this->exec("INSERT INTO mediamanager_file_custom_formats (mediamanager_file_id, mediamanager_custom_format_id, position) SELECT id, {$remote}, 1 FROM mediamanager_files WHERE media_file_id = {$this->counted[$title][$index]} AND connection_id = {$connection}");
                    }
                }
            }
        }
    }

    /**
     * A row of a connection's table, every other column of it holding the variant's value.
     *
     * @param array<string, int|string> $ids
     */
    private function connectionRow(string $table, array $ids, int $variant): void
    {
        $row = [];
        foreach ($this->rows("PRAGMA table_info({$table})") as $column) {
            $field = Cast::toString($column['name']);
            $type = strtoupper(Cast::toString($column['type']));
            if ($field === 'id' || ($field !== 'remote_added_at' && !isset($ids[$field]) && (str_ends_with($field, '_json') || str_ends_with($field, 'summary_id')))) {
                continue;
            }
            $row[$field] = match (true) {
                isset($ids[$field]) => $ids[$field],
                in_array($field, ['created_at', 'updated_at'], true) => '2026-01-01 00:00:00',
                str_ends_with($field, '_at') => "2026-02-0{$variant} 00:00:00",
                $field === 'matched_another_work' || $field === 'echoes_nfo' => 0,
                preg_match('/^(has_|file_exists|file_accessible|monitored|explicit|quality_cutoff_not_met)/', $field) === 1 => $variant % 2,
                $type === 'INTEGER' => $variant + 1,
                $type === 'REAL' => $variant + 1.5,
                default => 'x' . $variant,
            };
        }
        $names = array_keys($row);
        $this->exec("INSERT OR IGNORE INTO {$table} (" . implode(', ', array_map(static fn(string $name): string => '"' . $name . '"', $names)) . ') VALUES (' . implode(', ', array_map(static fn(int|float|string $value): string => is_string($value) ? "'" . $value . "'" : (string) $value, $row)) . ')');
    }

    /** The connections' file columns give some title a value and some title none, so the comparison has rows to compare. */
    public function testTheConnectionsFileColumnsHaveValues(): void
    {
        $keys = ['mediamanager_file.quality_name', 'mediamanager_file.custom_formats', 'mediamanager_entry.monitored', 'plex_file.library_title', 'plex_file.edition_title', 'plex_entry.has_intro_marker',
            'jellyfin_file.library_title', 'emby_file.file_exists', 'plex_title.rating_imdb'];
        foreach ($keys as $key) {
            $rows = $this->rows('SELECT v FROM (' . TitleColumnValues::sql($key, '(' . TitleColumnValues::countedFilesSql() . ')') . ') WHERE id >= ' . ($this->firstConnectionTitle()));
            $values = array_column($rows, 'v');
            self::assertNotSame([], array_filter($values, static fn(mixed $value): bool => $value !== null), $key);
            if (!str_contains($key, '_title.')) {
                self::assertContains(null, $values, $key);
            }
        }
    }

    private function firstConnectionTitle(): int
    {
        return (int) $this->db->querySingle("SELECT id FROM media_titles WHERE title = 'One connection holds'");
    }

    /** A slow column's values read some titles at a time are those read at once. */
    public function testStepsReadWhatOneStatementReads(): void
    {
        $slow = 0;
        foreach (array_keys(MediaColumnReferenceCatalog::columns()) as $key) {
            if (!TitleColumnValues::canSort($key) || !TitleColumnValues::isSlow($key)) {
                continue;
            }
            $slow++;
            $whole = TitleColumnValues::sql($key, '(' . TitleColumnValues::countedFilesSql() . ')');
            $steps = [];
            foreach ([[0, 3], [3, 9], [9, 1000]] as $titles) {
                $steps = [...$steps, ...$this->rows('SELECT id, v FROM (' . TitleColumnValues::sql($key, '(' . TitleColumnValues::countedFilesSql($titles) . ')', $titles) . ')')];
            }
            self::assertSame($this->rows('SELECT id, v FROM (' . $whole . ') ORDER BY id'), $steps, $key);
        }
        self::assertGreaterThan(70, $slow);
    }

    /** The columns that take long are prepared, and no other. */
    public function testASlowColumnIsOneOfFilesWithJoins(): void
    {
        foreach (['plex_file.library_title', 'jellyfin_entry.has_intro_marker', 'calc_audio.language_count', 'mediamanager_file.custom_formats', 'general.format', 'video.encoded_library_settings'] as $key) {
            self::assertTrue(TitleColumnValues::isSlow($key), $key);
        }
        foreach (['file.filename', 'title.release_year', 'calc_title.avg_bit_rate', 'plex_title.rating_imdb', 'audio.format', 'file.file_size', 'general.duration', 'release.source'] as $key) {
            self::assertFalse(TitleColumnValues::isSlow($key), $key);
        }
    }

    /** Every column gives each title what its counted files' cells say, or nothing. */
    public function testEveryColumnGivesEachTitleOneValue(): void
    {
        $this->exec('CREATE TEMP TABLE counted (t INTEGER PRIMARY KEY, n INTEGER NOT NULL)');
        $this->exec('INSERT INTO counted ' . TitleColumnValues::countedFilesSql());
        $columns = array_filter(array_keys(MediaColumnReferenceCatalog::columns()), static fn(string $key): bool => TitleColumnValues::canSort($key) && $key !== TitleColumnValues::TITLE_COLUMN);
        self::assertGreaterThan(400, count($columns));
        foreach ($columns as $key) {
            $this->assertOneValue($key);
        }
    }

    private function assertOneValue(string $key): void
    {
        $sql = TitleColumnValues::sql($key, 'counted');
        self::assertNotNull($sql, $key);
        $values = [];
        foreach ($this->rows($sql) as $row) {
            $values[Cast::toInt($row['id'])] = $row['v'];
        }
        $cells = $this->cells($key);
        foreach ($this->counted as $title => $files) {
            // A title with no live file is in no view.
            if ($files === []) {
                continue;
            }
            $expected = $this->expected($key, $title, $files, $cells);
            $this->assertValue($key, $expected, $values[$title] ?? null, $key . ' of title ' . $title);
        }
    }

    /**
     * Every column gives each folder what its counted files' cells say, or nothing, over the files a
     * filter leaves it.
     *
     * @param list<array<string, mixed>> $rules
     */
    #[DataProvider('filters')]
    public function testEveryColumnGivesEachFolderOneValue(array $rules, int $listedFiles): void
    {
        $this->looseFiles();
        $state = MediaQueryState::forFilterRules($rules);
        $state->view = 'folder';
        $builder = new MediaTableQueryBuilder();
        $repository = new FolderValueRepository($this->main, $this->factory, $this->logger, $builder);
        $listed = $this->boundRows($builder->buildFolderFilesQuery($state, [])->sql, $builder->buildFolderFilesQuery($state, [])->bindings);
        self::assertCount($listedFiles, $listed);
        $folders = array_values(array_unique(array_map(static fn(array $row): string => Cast::toString($row['d']), $listed)));
        if ($folders === []) {
            self::fail('The filter lists no folder.');
        }
        $counted = $this->countedFiles();
        $columns = array_values(array_filter(array_keys(MediaColumnReferenceCatalog::columns()), FolderColumnValues::canSort(...)));
        self::assertGreaterThan(450, count($columns));
        $shown = [];
        foreach (array_chunk($columns, 60) as $chunk) {
            foreach ($this->successValue($repository->read($state, $folders, $chunk)) as $folder => $of) {
                $shown[$folder]['columns'] = [...$shown[$folder]['columns'] ?? [], ...$of['columns']];
                $shown[$folder]['values'] = [...$shown[$folder]['values'] ?? [], ...$of['values']];
            }
        }
        foreach ($columns as $key) {
            $files = $builder->buildFolderFilesQuery($state, [$key]);
            $values = $this->byFolder($this->boundRows(FolderColumnValues::sql($key, $files->sql, $rules !== []), $files->bindings));
            $steps = $this->foldersInSteps($key, $state);
            $cells = $this->cells($key);
            foreach ($folders as $folder) {
                $ids = array_map(static fn(array $row): int => Cast::toInt($row['id']), array_filter($listed, static fn(array $row): bool => $row['d'] === $folder));
                $what = $key . ' of ' . $folder;
                $expected = $this->expectedOfFolder($key, array_values($ids), array_values(array_intersect($ids, $counted)), $cells);
                $this->assertValue($key, $expected, $values[$folder] ?? null, $what);
                $this->assertValue($key, $expected, $steps[$folder] ?? null, $what . ' in steps');
                self::assertSame(($values[$folder] ?? null) !== null, in_array($key, $shown[$folder]['columns'] ?? [], true), $what . ' on the row');
                $rowKey = Cast::toString(MediaColumnReferenceCatalog::columns()[$key]['row_key'] ?? '');
                if ((TitleColumnValues::totalOf($key) !== null || TitleColumnValues::isNewest($key)) && ($values[$folder] ?? null) !== null) {
                    self::assertEquals($values[$folder], $shown[$folder]['values'][$rowKey] ?? null, $what . ' on the row');
                }
            }
        }
    }

    /** @return iterable<string, array{list<array<string, mixed>>, int}> */
    public static function filters(): iterable
    {
        yield 'every file' => [[], 47];
        // A folder of three files shows two, whose values agree.
        yield 'a filter that hides a part of a folder' => [[['source' => 'file', 'field' => 'file_size', 'operator' => 'gte', 'values' => ['700']]], 41];
    }

    /** Files of no title, and a subtitle and a picture in a folder of one film. */
    private function looseFiles(): void
    {
        foreach ([['/m/loose/a.mkv', 'mkv'], ['/m/loose/b.mkv', 'mkv'], ['/m/one file/cover.jpg', 'jpg'], ['/m/one file/film.srt', 'srt']] as $index => [$path, $extension]) {
            $this->insert('media_files', ['id' => 900 + $index, 'file_path' => $path, 'filename' => basename($path), 'file_extension' => $extension, 'file_size' => 5000 + $index, 'file_mtime' => 9000 + $index, 'created_at' => '2026-03-01 00:00:00']);
        }
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format) VALUES (900, 1, 0, 'AAC'), (901, 1, 0, 'AAC')");
    }

    /** @return list<int> the live files that carry media and are no extra */
    private function countedFiles(): array
    {
        $counted = [];
        // A line that holds no episode in a title whose other lines do is an extra of a series.
        foreach ($this->rows('SELECT f.id, f.file_extension AS e, i.kind, EXISTS (SELECT 1 FROM media_entry_items l WHERE l.media_item_id = i.id) AS linked,
                                     EXISTS (SELECT 1 FROM media_entry_items t WHERE t.media_title_id = i.media_title_id) AS series
                                FROM media_files f LEFT JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL') as $row) {
            $kind = Cast::toString($row['kind']);
            if ($row['e'] === 'mkv' && ($kind === '' || ($kind === 'media' && (Cast::toInt($row['linked']) === 1 || Cast::toInt($row['series']) === 0)))) {
                $counted[] = Cast::toInt($row['id']);
            }
        }

        return $counted;
    }

    /**
     * The values read some files at a time, as a slow sort reads them.
     *
     * @return array<string, mixed>
     */
    private function foldersInSteps(string $key, MediaQueryState $state): array
    {
        if (TitleColumnValues::totalOf($key) !== null) {
            $files = (new MediaTableQueryBuilder())->buildFolderFilesQuery($state, [$key]);

            return $this->byFolder($this->boundRows(FolderColumnValues::sql($key, $files->sql, false), $files->bindings));
        }
        $this->exec('DROP TABLE IF EXISTS temp.parts');
        $this->exec('CREATE TEMP TABLE parts (d TEXT, cnt INTEGER, n INTEGER, c INTEGER, a, b, o)');
        foreach ([[0, 7], [7, 19], [19, 5000]] as $range) {
            $files = (new MediaTableQueryBuilder())->buildFolderFilesQuery($state, [$key], $range);
            $this->boundRows('INSERT INTO parts SELECT d, cnt, n, c, a, b, o FROM (' . FolderColumnValues::partialSql($key, $files->sql, true) . ')', $files->bindings);
        }

        return $this->byFolder($this->rows(FolderColumnValues::ofPartialSql($key, FolderColumnValues::mergedPartialsSql('parts'))));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    private function byFolder(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            $values[Cast::toString($row['d'])] = $row['v'];
        }

        return $values;
    }

    /**
     * The slow, simple answer.
     *
     * @param list<int> $listed
     * @param list<int> $counted
     * @param array<int, mixed> $cells
     */
    private function expectedOfFolder(string $key, array $listed, array $counted, array $cells): mixed
    {
        if (in_array($key, ['file.file_size', 'general.file_size'], true)) {
            return array_sum(array_map(static fn(int $id): int => $id >= 900 ? 4100 + $id : 100 * $id, $listed));
        }
        if (in_array($key, ['general.duration', 'video.duration', 'audio.duration'], true)) {
            // The longest copy of each part of a film or an episode, where a file of several episodes gives each an equal share.
            $longest = [];
            foreach ($this->rows('SELECT f.id, g.duration / MAX(1, (SELECT COUNT(*) FROM media_entry_items n WHERE n.media_item_id = i.id)) AS d,
                                         CASE WHEN i.id IS NULL THEN \'file \' || f.id ELSE i.media_title_id || \' \' || i.part_number || \' \' || IFNULL(l.media_entry_id, \'\') END AS held
                                    FROM media_files f JOIN mediainfo_general_tracks g ON g.media_file_id = f.id
                                    LEFT JOIN media_items i ON i.id = f.media_item_id LEFT JOIN media_entry_items l ON l.media_item_id = i.id WHERE g.duration IS NOT NULL') as $row) {
                if (in_array(Cast::toInt($row['id']), $counted, true)) {
                    $held = Cast::toString($row['held']);
                    $longest[$held] = max($longest[$held] ?? 0.0, Cast::toFloat($row['d']));
                }
            }

            return $longest === [] ? null : array_sum($longest);
        }

        return $this->sharedOfFiles($key, $counted, $cells);
    }

    /**
     * @param array<string, array{0: mixed, 1: int}> $bindings
     * @return list<array<string, mixed>>
     */
    private function boundRows(string $sql, array $bindings): array
    {
        $statement = $this->db->prepare($sql);
        self::assertNotFalse($statement, $sql);
        foreach ($bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result, $sql);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    private function assertValue(string $key, mixed $expected, mixed $actual, string $what): void
    {
        if ($expected === null) {
            self::assertNull($actual, $what);
        } elseif ($key === 'video.resolution') {
            self::assertNotNull($actual, $what);
        } elseif (TitleColumnValues::isNumber($key)) {
            self::assertNotNull($actual, $what);
            self::assertEqualsWithDelta((float) Cast::toString($expected), Cast::toFloat($actual), 0.0006, $what);
        } else {
            self::assertSame(Cast::toString($expected), $actual === null ? null : Cast::toString($actual), $what);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function folderColumns(): iterable
    {
        foreach (['file.filename', 'file.file_path', 'entry.name', 'plex_entry.title', 'audio.title', 'general.misc', 'task_result.value', 'no.column'] as $key) {
            yield $key => [$key, false];
        }
        foreach (['file.file_size', 'audio.format', 'title.release_year', 'calc_title.file_count', 'volume.number', 'plex_volume.title', 'calc_volume.file_count'] as $key) {
            yield $key => [$key, true];
        }
    }

    /** A folder has a value of what a title has one of, and of its season. */
    #[DataProvider('folderColumns')]
    public function testOnlyAColumnAFolderCanHaveOneValueOfSortsFolders(string $key, bool $sorts): void
    {
        self::assertSame($sorts, FolderColumnValues::canSort($key));
    }

    /** The columns that are read file by file are prepared, and no other. */
    public function testASlowFolderSortReadsItsFiles(): void
    {
        foreach (['plex_file.library_title', 'plex_title.rating_imdb', 'plex_volume.title', 'calc_audio.language_count', 'general.format', 'title.release_year', 'audio.format', 'file.file_mtime'] as $key) {
            self::assertTrue(FolderColumnValues::isSlow($key), $key);
        }
        foreach (['calc_title.avg_bit_rate', 'calc_volume.file_count', 'file.file_size', 'general.duration', 'volume.number'] as $key) {
            self::assertFalse(FolderColumnValues::isSlow($key), $key);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function natures(): iterable
    {
        foreach (['file.file_path', 'entry.name', 'entry.number', 'volume.number', 'plex_entry.title', 'audio.title', 'music.track_title', 'general.misc', 'task_result.value', 'themoviedb_entry.name', 'mediamanager_file.remote_file_id', 'no.column'] as $key) {
            yield $key => [$key, false];
        }
        foreach (['file.filename', 'file.library_id', 'file.file_size', 'video.format', 'audio.language', 'title.release_year', 'calc_title.file_count', 'mediamanager_entry.monitored', 'release.source', 'music.album'] as $key) {
            yield $key => [$key, true];
        }
    }

    /** A column that differs from file to file by nature sorts no title. */
    #[DataProvider('natures')]
    public function testOnlyAColumnATitleCanHaveOneValueOfSorts(string $key, bool $sorts): void
    {
        self::assertSame($sorts, TitleColumnValues::canSort($key));
        self::assertSame($sorts && $key !== 'file.filename', $key !== 'file.filename' && TitleColumnValues::sql($key, 'counted') !== null);
    }

    /**
     * File Type says Folder on every folder row, as Windows Explorer does, so folders read no value
     * of it from their files and sort by their names. A title still shows the type its files share.
     */
    public function testFileTypeIsOneWordOnEveryFolderAndATitlesSharedType(): void
    {
        self::assertSame('Folder', FolderColumnValues::folderWord('file.file_type'));
        self::assertFalse(FolderColumnValues::canSort('file.file_type'));
        self::assertNull(FolderColumnValues::folderWord('file.file_extension'));
        self::assertTrue(FolderColumnValues::canSort('file.file_extension'));
        self::assertTrue(TitleColumnValues::canSort('file.file_type'));
    }

    /** A title of 5,000 files has one value where they agree, and none once one differs. */
    public function testATitleOfManyFilesHasOneValue(): void
    {
        $this->insert('media_titles', ['id' => 500, 'title' => 'Many', 'title_path' => '/m/many', 'kind' => 'series', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
        $this->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 5000) INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) SELECT 100000 + i, 500, 'media', '2026-01-01', '2026-01-01' FROM n");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) SELECT id, id, '/m/many/' || id || '.mkv', id || '.mkv', 'mkv', 1, 1, '2026-01-01' FROM media_items WHERE media_title_id = 500");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format) SELECT id, 1, 0, 'AAC' FROM media_files WHERE id > 100000");
        self::assertSame(['AAC', 5000], $this->formatOf(500));

        $this->exec("UPDATE mediainfo_audio_tracks SET format = 'AC-3' WHERE media_file_id = 104000");
        self::assertSame([null, 5000], $this->formatOf(500));

        $this->exec('DELETE FROM mediainfo_audio_tracks WHERE media_file_id = 104000');
        self::assertSame([null, 5000], $this->formatOf(500), 'One with no track counts as none.');
    }

    /**
     * Each copy of a film has a line of versions, an item, of its own, and two copies of one part
     * count once in the title's running time, as two versions of it do.
     */
    public function testTwoCopiesOfAFilmCountOnceInItsRunningTime(): void
    {
        $copy = array_search('a copy', array_keys(self::TITLES), true) + 1;
        $version = array_search('a version', array_keys(self::TITLES), true) + 1;
        $this->exec('CREATE TEMP TABLE counted (t INTEGER PRIMARY KEY, n INTEGER NOT NULL)');
        $this->exec('INSERT INTO counted ' . TitleColumnValues::countedFilesSql());
        $values = array_column($this->rows('SELECT * FROM (' . TitleColumnValues::sql('general.duration', 'counted') . ") WHERE id IN ({$copy}, {$version})"), 'v', 'id');

        self::assertEquals(10.5, $values[$copy]);
        self::assertEquals($values[$version], $values[$copy]);
    }

    /** @return array{mixed, int} the title's audio format, and how many of its files count */
    private function formatOf(int $title): array
    {
        $this->exec('DROP TABLE IF EXISTS temp.counted');
        $this->exec('CREATE TEMP TABLE counted (t INTEGER PRIMARY KEY, n INTEGER NOT NULL)');
        $this->exec('INSERT INTO counted ' . TitleColumnValues::countedFilesSql());
        $rows = $this->rows('SELECT * FROM (' . TitleColumnValues::sql('audio.format', 'counted') . ') WHERE id = ' . $title);

        return [$rows[0]['v'] ?? null, (int) $this->db->querySingle('SELECT n FROM counted WHERE t = ' . $title)];
    }

    /** @param list<list<string|null>> $files the audio formats of each file's tracks */
    private function title(string $name, array $files): void
    {
        $title = count($this->counted) + 1;
        $this->insert('media_titles', ['id' => $title, 'title' => ucfirst($name), 'title_path' => '/m/' . $name, 'kind' => 'series', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
        foreach ($files as $index => $tracks) {
            $item = $title * 100 + $index;
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$item}, {$title}, 'media', '2026-01-01', '2026-01-01')");
            $id = $this->file($item, $name, 0, 'mkv');
            foreach ($tracks as $order => $format) {
                $this->insert('mediainfo_audio_tracks', ['media_file_id' => $id, 'stream_order' => count($tracks) - $order, 'stream_kind_order' => $order, 'format' => $format]);
            }
            $this->counted[$title][] = $id;
        }
    }

    /** A file whose every column of every table it has holds the variant's value, or none for variant 0. */
    private function file(int $item, string $name, int $variant, string $extension): int
    {
        $id = ++$this->file;
        $this->insert('media_files', ['id' => $id, 'media_item_id' => $item, 'file_path' => "/m/{$name}/{$id}.{$extension}", 'filename' => "{$id}.{$extension}", 'file_extension' => $extension,
            'file_size' => 100 * $id, 'file_mtime' => 1000 + $id, 'created_at' => sprintf('2026-01-%02d 00:00:00', $id % 27 + 1)]);
        if ($variant === 0) {
            return $id;
        }
        foreach (['mediainfo_general_tracks', 'mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks', 'mediainfo_music_tags', 'media_file_releases'] as $table) {
            $row = ['media_file_id' => $id];
            foreach ($this->rows("PRAGMA table_info({$table})") as $column) {
                $field = Cast::toString($column['name']);
                $type = strtoupper(Cast::toString($column['type']));
                if (in_array($field, ['id', 'media_file_id'], true) || str_ends_with($field, '_id') || str_ends_with($field, '_json')) {
                    continue;
                }
                $row[$field] = match (true) {
                    in_array($field, ['stream_order', 'stream_kind_order', 'source_mtime', 'source_size'], true) => 0,
                    in_array($field, ['created_at', 'updated_at'], true) => '2026-01-01 00:00:00',
                    in_array($field, ['language', 'language_normalized'], true) => substr('--enfrdeesitnlsvdafi', 2 * $variant, 2),
                    $field === 'width' => 100 + 400 * $variant,
                    $field === 'height' => 50 + 220 * $variant,
                    $type === 'INTEGER' => in_array($field, ['default', 'forced', 'proper', 'repack', 'has_replay_gain', 'is_streamable'], true) ? $variant % 2 : $variant + 1,
                    $type === 'REAL' => $variant + 1.5,
                    default => 'x' . $variant,
                };
            }
            $this->insert($table, $row);
        }

        return $id;
    }

    /** @return array<int, mixed> each file's cell of a column, as the table's own statement reads it */
    private function cells(string $key): array
    {
        $rows = $this->rows('SELECT mf.id AS file_id, ' . implode(', ', MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys([$key]))
            . ' FROM media_files mf ' . MediaTableJoins::buildJoinSql(MediaTableJoins::resolveTreeDependencies([$key])));
        $name = Cast::toString(MediaColumnReferenceCatalog::columns()[$key]['row_key'] ?? '');
        $cells = [];
        foreach ($rows as $row) {
            $cells[Cast::toInt($row['file_id'])] = $row[$name] ?? null;
        }

        return $cells;
    }

    /**
     * The slow, simple answer.
     *
     * @param list<int> $files
     * @param array<int, mixed> $cells
     */
    private function expected(string $key, int $title, array $files, array $cells): mixed
    {
        $live = array_map(static fn(array $row): int => Cast::toInt($row['id']), $this->rows('SELECT f.id FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL AND i.media_title_id = ' . $title));
        if ($live === []) {
            return null;
        }
        [$group] = explode('.', $key);
        if (in_array($key, ['file.file_size', 'general.file_size', 'calc_title.total_file_size'], true)) {
            return array_sum(array_map(static fn(int $id): int => 100 * $id, $live));
        }
        if (in_array($key, ['general.duration', 'video.duration', 'audio.duration'], true)) {
            $cells = $this->cells('calc_title.total_duration');
        }
        if ($group === 'title' || str_ends_with($group, '_title') || in_array($key, ['general.duration', 'video.duration', 'audio.duration'], true)) {
            $own = $cells[min($live)] ?? null;

            return $own === null || in_array(trim(Cast::toString($own)), ['', '[]'], true) ? null : $own;
        }

        return $this->sharedOfFiles($key, $files, $cells);
    }

    /**
     * The value all the files' cells show, or the newest of a date.
     *
     * @param list<int> $files
     * @param array<int, mixed> $cells
     */
    private function sharedOfFiles(string $key, array $files, array $cells): mixed
    {
        $values = array_map(static function (int $id) use ($cells): ?string {
            $text = trim(Cast::toString($cells[$id] ?? ''));

            return $text === '' || $text === '[]' ? null : $text;
        }, $files);
        if (in_array($key, ['file.file_mtime', 'file.created_at', 'calc_file.added_at', 'mediamanager_file.remote_added_at'], true)) {
            $set = array_filter($values, static fn(?string $value): bool => $value !== null);

            return $set === [] ? null : max(array_all($set, static fn(string $value): bool => is_numeric($value)) ? array_map(floatval(...), $set) : $set);
        }
        if ($key === 'mediamanager_file.custom_formats') {
            $names = array_column($this->rows('SELECT remote_id, name FROM mediamanager_custom_formats'), 'name', 'remote_id');
            $values = array_map(static fn(?string $value): ?string => $value === null ? null : strtr(trim($value, '[]'), $names), $values);
        }
        if ($key === 'video.resolution') {
            $values = array_map(static fn(?string $value): ?string => $value === null ? null : implode(' | ', array_map(static fn(string $track): string => explode(':', $track)[0], explode(' | ', $value))), $values);
        }

        return $values === [] || in_array(null, $values, true) || count(array_unique($values)) > 1 ? null : $values[0];
    }
}
