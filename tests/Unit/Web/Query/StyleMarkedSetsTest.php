<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\Model\LibraryKind;
use App\Core\Database\BuiltQuery;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Web\Models\MediaQueryState;
use App\Web\PresetBrowser\StyleMatchRules;
use App\Web\PresetPreview\PreviewLibrary;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaManagerGate;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\StyleMarkedSets;
use App\Web\Services\WorkFolderScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Preview\LibrarySeeder;
use Tests\Support\Logging\SpyLogger;

/**
 * Mirrors: src/Web/Query/StyleMarkedSets.php
 *
 * A style counted from one set for each source names the files the table's own statement names,
 * and reads each source from that source's own table and index. The library is the preset site's,
 * with rows added this week that a set could read wrong: a Plex title's second row, which does not
 * win, a Jellyfin connection that is off, a Servarr title's second app, a removed file, a work
 * folder's file, and a file whose media server date is old though its modified time is new.
 */
final class StyleMarkedSetsTest extends TestCase
{
    /** Far past any library here, so a check compares every file each side names. */
    private const int EVERY_FILE = 1_000_000;

    private const int WORK_FOLDER = 900;

    private PreviewLibrary $library;

    protected function setUp(): void
    {
        $logger = new SpyLogger();
        $this->library = new PreviewLibrary(new SqliteConnection(':memory:'));
        (new CurrentSchema($this->library, new SchemaDdlOperations($this->library, $logger)))->create();
        /** @var array{titles: array<string, array<string, mixed>>, files: list<array<string, mixed>>} $rows */
        $rows = require dirname(__DIR__, 4) . '/presets/library.php';
        (new LibrarySeeder($this->library->getDb(), 1_790_000_000))->seed($rows);
        $this->addThisWeek();
    }

    protected function tearDown(): void
    {
        $this->library->getDb()->close();
    }

    /**
     * Recently Added reads 15 sets, each from its own table, and each of a media server's or a
     * Servarr app's tables by the index on the date it added a row, never driving from every file.
     */
    public function testRecentlyAddedReadsASetFromEachSourcesOwnIndex(): void
    {
        // The planner weighs each table by its statistics, which here say a million rows each, so
        // it plans as for a large library rather than for the few rows this one holds.
        $this->exec('ANALYZE');
        $this->exec("UPDATE sqlite_stat1 SET stat = '1000000' || substr(stat, instr(stat || ' ', ' '))");
        $this->exec('ANALYZE sqlite_schema');
        $plan = StyleMarkedSets::plan($this->state(self::shipped('recently-added')), 1_000);

        self::assertNotNull($plan, 'Recently Added was left to the statement that reads every file.');
        $statements = $plan->statements();
        self::assertCount(15, $statements);
        $read = [];
        foreach ($statements as $statement) {
            $steps = $this->queryPlan($statement);
            self::assertStringNotContainsString('SCAN mf', $steps, 'A set drove from every file: ' . $steps);
            if (preg_match('/SEARCH _ss USING (?:COVERING )?INDEX (\w+)/', $steps, $index) === 1) {
                $read[] = $index[1];
            }
        }
        foreach (['idx_mediaserver_titles_added', 'idx_mediaserver_volumes_added', 'idx_mediaserver_entries_added', 'idx_mediamanager_titles_added', 'idx_mediamanager_files_added', 'idx_media_files_sort_created_at', 'idx_media_files_sort_file_mtime', 'idx_media_file_server_added_dates_added_at'] as $index) {
            self::assertContains($index, $read, 'No set read ' . $index . '.');
        }
    }

    /** Missing IDs reads the titles it names, once, because each of its rules reads the file's one title. */
    public function testMissingIdsReadsOneSetOfTitles(): void
    {
        $plan = StyleMarkedSets::plan($this->state(self::shipped('missing-ids')), 1_000);

        self::assertNotNull($plan);
        self::assertCount(1, $plan->statements());
        self::assertStringContainsString('FROM (SELECT DISTINCT id FROM (SELECT _f.id AS id FROM media_titles _ss', $plan->statements()[0]->sql);
    }

    /**
     * Each source of Recently Added, alone, names the files the table's statement names, and this
     * library has some for each source but Jellyfin's, whose connection is off.
     */
    #[DataProvider('recentlyAddedSources')]
    public function testEachSourceOfRecentlyAddedNamesTheFilesTheTableNames(string $column, bool $marks): void
    {
        $styles = array_values(array_filter(
            Cast::toList(self::shipped('recently-added')['styles'] ?? null),
            static fn(mixed $style): bool => self::columnOf($style) === $column,
        ));
        self::assertCount(2, $styles);

        [$sets, $table] = $this->both(['styles' => $styles]);

        self::assertSame($table, $sets, 'The sets of ' . $column . ' named other files than the table.');
        self::assertSame($marks, $table !== [], $column . ' marked ' . count($table) . ' files.');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function recentlyAddedSources(): iterable
    {
        foreach (['file.created_at', 'title.added_at', 'mediamanager_title.remote_added_at', 'mediamanager_file.remote_added_at', 'plex_title.remote_added_at', 'plex_volume.remote_added_at', 'plex_entry.remote_added_at', 'emby_entry.remote_added_at', 'calc_file.added_at'] as $column) {
            yield $column => [$column, true];
        }
        foreach (['jellyfin_title.remote_added_at', 'jellyfin_entry.remote_added_at', 'emby_title.remote_added_at', 'jellyfin_volume.remote_added_at', 'emby_volume.remote_added_at'] as $column) {
            yield $column => [$column, false];
        }
    }

    /** Every shipped style a set answers names the files the table's statement names. */
    public function testEveryShippedStyleTheSetsAnswerNamesTheFilesTheTableNames(): void
    {
        $answered = [];
        foreach (glob(dirname(__DIR__, 4) . '/web/assets/templates/style/*.json') ?: [] as $file) {
            $id = basename($file, '.json');
            if (StyleMarkedSets::plan($this->state(self::shipped($id)), self::EVERY_FILE) === null) {
                continue;
            }
            [$sets, $table] = $this->both(self::shipped($id));
            self::assertSame($table, $sets, $id . ' named other files from its sets than from the table.');
            $answered[] = $id;
        }

        self::assertContains('recently-added', $answered);
        self::assertContains('missing-ids', $answered);
        self::assertContains('genre-mood-dots', $answered, 'Genre Mood Dots was left to the statement that tests the genres of every file.');
    }

    /**
     * A group on the genres of a media manager's title, as the Preview resolves it while one media
     * manager cannot be used and the install has no Plex connection, reads the titles of those
     * genres from the media manager's table, the table's own condition tests the gate on their
     * files, and the group on Plex's genres marks nothing.
     */
    public function testAGenreGroupReadsItsTitlesAndTheTableTestsTheGateOnTheirFiles(): void
    {
        $managers = $this->texts('SELECT DISTINCT c.config_key FROM mediamanager_titles mmt JOIN connections c ON c.id = mmt.connection_id WHERE c.enabled = 1 ORDER BY c.id');
        self::assertGreaterThan(1, count($managers));
        $genres = $this->texts('SELECT DISTINCT _g.value FROM mediamanager_titles, json_each(genres_json) _g ORDER BY 1');
        self::assertNotSame([], $genres);
        $genre = ['source' => 'mediamanager_title', 'field' => 'genres', 'operator' => 'eq', 'values' => $genres, 'connector' => 'and', 'enabled' => true];
        $state = $this->stateOf([
            $genre,
            ['connector' => 'or'] + MediaManagerGate::rule([$managers[0]]),
            ['source' => 'plex_title', 'field' => 'genres', 'operator' => FilterConditionBuilder::MATCHES_NOTHING, 'values' => [], 'connector' => 'and', 'enabled' => true],
        ]);

        $plan = StyleMarkedSets::plan($state, self::EVERY_FILE);

        self::assertNotNull($plan, 'The genres were left to the statement that reads every file.');
        self::assertCount(1, $plan->statements());
        self::assertStringContainsString('FROM mediamanager_titles', $plan->statements()[0]->sql);
        [$sets, $table] = $this->bothOf($state);
        self::assertNotSame([], $table);
        self::assertSame($table, $sets, 'The titles of the genres named other files than the table.');
        $ungated = $this->read((new MediaTableQueryBuilder())->buildAllIdsQuery($this->stateOf([$genre])))->getValue();
        self::assertGreaterThan(count($table), count($ungated), 'The gate took no file away, so the test proves nothing about it.');
    }

    /**
     * Duplicate Marks, one rule on Duplicate Group Size, reads the groups of files that share their
     * content sample and size from their index rather than grouping every file of the library for
     * each one, and names the files the table names: not a removed copy, not a file alone in its
     * group, not a file of no sample, and the work folder's copy counted in its group but not shown.
     */
    public function testDuplicateMarksReadsTheGroupsOfCopiesFromTheirIndex(): void
    {
        $db = $this->library->getDb();
        $files = $this->ints('SELECT id FROM media_files WHERE deleted_at IS NULL AND library_id IS NOT ' . self::WORK_FOLDER . ' ORDER BY id');
        $this->exec('UPDATE media_files SET edge_hash = NULL');
        $this->exec("UPDATE media_files SET edge_hash = 'pair', file_size = 7 WHERE id IN ({$files[0]}, {$files[1]})");
        $this->exec("UPDATE media_files SET edge_hash = 'three', file_size = 9 WHERE id IN ({$files[2]}, {$files[3]}, {$files[4]})");
        $this->exec("UPDATE media_files SET edge_hash = 'removed', file_size = 5 WHERE id IN ({$files[5]}, {$files[6]})");
        $this->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00' WHERE id = {$files[6]}");
        $this->exec("UPDATE media_files SET edge_hash = 'alone', file_size = 3 WHERE id = {$files[7]}");
        $this->exec("UPDATE media_files SET edge_hash = 'sized', file_size = 1 WHERE id = {$files[8]}");
        $this->exec("UPDATE media_files SET edge_hash = 'sized', file_size = 2 WHERE id = {$files[9]}");
        $this->exec("UPDATE media_files SET edge_hash = 'worked', file_size = 4, library_id = " . self::WORK_FOLDER . " WHERE id = {$files[10]}");
        $this->exec("UPDATE media_files SET edge_hash = 'worked', file_size = 4 WHERE id = {$files[11]}");
        self::assertTrue($db->exec('ANALYZE'));

        $plan = StyleMarkedSets::plan($this->state(self::shipped('duplicate-marks')), self::EVERY_FILE);
        self::assertNotNull($plan, 'Duplicate Marks was left to the statement that groups every file.');
        self::assertCount(1, $plan->statements());
        self::assertStringContainsString('idx_media_files_edge_live', $this->queryPlan($plan->statements()[0]));
        [$sets, $table] = $this->both(self::shipped('duplicate-marks'));
        $expected = [$files[0], $files[1], $files[2], $files[3], $files[4], $files[11]];
        sort($expected);
        self::assertSame([$expected, $expected], [$table, $sets]);

        $rule = static fn(string $operator, string $value): array => ['styles' => [['id' => 'd', 'enabled' => true, 'columns' => [['source' => 'calc_file', 'field' => 'duplicate_group_size']], 'operator' => $operator, 'values' => [$value], 'decoration' => ['icon' => 'fa-clone'], 'when' => []]]];
        [$sets, $table] = $this->both($rule('gte', '3'));
        self::assertSame([[$files[2], $files[3], $files[4]], [$files[2], $files[3], $files[4]]], [$table, $sets]);
        foreach ([['gte', '1'], ['eq', '1'], ['gt', '0'], ['lt', '3']] as [$operator, $value]) {
            self::assertNull(StyleMarkedSets::plan($this->state($rule($operator, $value)), self::EVERY_FILE), "A file alone meets {$operator} {$value}, which no set of copies holds.");
        }
    }

    /** Past the cap the sets stop, and name one file more than the cap, as the table's statement does. */
    /**
     * A style with groups on a file's general track, its release, its video tracks, its media
     * manager's file, season, or episode, or a title's or a season's completion is read from a set
     * for each, so its Preview never falls back to the table's statement, which tests every file of
     * the library: 0.45 to 0.8 s for these three styles on a library of more than 500,000 files. Each group
     * here marks a live file, a removed one, and one in a work folder, and the sets name the files
     * the table names.
     */
    #[DataProvider('stylesOfFileRows')]
    public function testAStyleOfAFilesOwnRowsIsReadFromSets(string $id): void
    {
        $this->markEveryGroupOfTheFileRowStyles();

        self::assertNotNull(StyleMarkedSets::plan($this->state(self::shipped($id)), 1_000), $id . ' was left to the statement that reads every file.');
        [$sets, $table] = $this->both(self::shipped($id));
        self::assertSame($table, $sets, $id . ' named other files from its sets than from the table.');
        self::assertNotSame([], $table);
    }

    /** @return iterable<string, array{string}> */
    public static function stylesOfFileRows(): iterable
    {
        foreach (['problem-marks', 'release-flag-marks', 'collection-health'] as $id) {
            yield $id => [$id];
        }
    }

    /** Each group of a style a set reads by a file's own rows alone marks one file of each kind, and no group alone holds its style's files. */
    public function testEachGroupOfAFilesOwnRowsNamesTheFilesTheTableNames(): void
    {
        $this->markEveryGroupOfTheFileRowStyles();
        $rules = [
            ['source' => 'general', 'field' => 'extra', 'operator' => 'contains', 'values' => ['"IsTruncated"']],
            ['source' => 'general', 'field' => 'is_streamable', 'operator' => 'eq', 'values' => ['0']],
            ['source' => 'video', 'field' => 'scan_type', 'operator' => 'eq', 'values' => ['Interlaced']],
            ['source' => 'video', 'field' => 'frame_rate_mode', 'operator' => 'eq', 'values' => ['VFR']],
            ['source' => 'mediamanager_file', 'field' => 'quality_cutoff_not_met', 'operator' => 'eq', 'values' => ['1']],
            ['source' => 'release', 'field' => 'proper', 'operator' => 'eq', 'values' => ['1']],
            ['source' => 'release', 'field' => 'repack', 'operator' => 'eq', 'values' => ['1']],
            ['source' => 'calc_title', 'field' => 'completion_percent', 'operator' => 'is_not_null', 'values' => []],
            ['source' => 'calc_volume', 'field' => 'completion_percent', 'operator' => 'is_not_null', 'values' => []],
            ['source' => 'mediamanager_volume', 'field' => 'monitored', 'operator' => 'eq', 'values' => ['1']],
            ['source' => 'mediamanager_entry', 'field' => 'monitored', 'operator' => 'eq', 'values' => ['0']],
        ];
        $never = ['source' => 'file', 'field' => 'created_at', 'operator' => 'gt', 'values' => ['2999-01-01']];
        foreach ($rules as $rule) {
            // A second group that marks nothing, because a style of one group is left to the table's own indexes.
            $state = $this->stateOf([['connector' => 'or', 'enabled' => true] + $rule, ['connector' => 'and', 'enabled' => true] + $never]);
            [$sets, $table] = $this->bothOf($state);
            $name = $rule['source'] . '.' . $rule['field'];
            self::assertSame($table, $sets, $name . ' named other files from its set than from the table.');
            self::assertNotSame([], $table, $name . ' marks no file here, so the test proves nothing.');
        }
    }

    /**
     * The sets of a file's MediaInfo tracks are read after the others, and the sets of its general
     * track last, because a rule no index reads, such as Problem Marks' search of the general track's
     * extra fields, reads a row of every file, 260 ms on a library of more than 500,000 files when it finds
     * fewer files than the cap. Its media manager's set holds more files than the cap in 30 ms and
     * ends the read, and so does its video tracks' set where no media manager is connected.
     */
    public function testTheSetsOfAFilesTracksAreReadAfterTheOthersAndItsGeneralTrackLast(): void
    {
        $plan = StyleMarkedSets::plan($this->state(self::shipped('problem-marks')), 1_000);
        self::assertNotNull($plan);

        $ranks = array_map(static function (BuiltQuery $query): int {
            self::assertSame(1, preg_match('/FROM \(SELECT DISTINCT id FROM \((.*?)\)\) _candidate/s', $query->sql, $driver), 'A set had no driver.');

            return str_contains($driver[1] ?? '', 'mediainfo_general_tracks') ? 2 : (str_contains($driver[1] ?? '', 'mediainfo_') ? 1 : 0);
        }, $plan->statements());

        self::assertSame([0, 1, 2], array_values(array_unique($ranks)), 'Problem Marks has no set of each kind, so the test proves nothing, or reads them out of order.');
        $sorted = $ranks;
        sort($sorted);
        self::assertSame($sorted, $ranks, 'A set of the tracks is read before another set, or one of the general track before one of the others.');
    }

    public function testTheSetsStopOneFilePastTheCap(): void
    {
        [, $table] = $this->both(self::shipped('recently-added'));
        $cap = count($table) - 2;
        $plan = StyleMarkedSets::plan($this->state(self::shipped('recently-added')), $cap);
        self::assertNotNull($plan);

        $ids = $plan->idsUpTo($this->read(...))->getValue();

        self::assertCount($cap + 1, $ids);
        self::assertSame([], array_diff($ids, $table));
    }

    /**
     * What the sets and the table's statement name for a style's config, each sorted.
     *
     * @param array<string, mixed> $config
     * @return array{list<int>, list<int>}
     */
    private function both(array $config): array
    {
        return $this->bothOf($this->state($config));
    }

    /**
     * What the sets and the table's statement name for a request, each sorted.
     *
     * @return array{list<int>, list<int>}
     */
    private function bothOf(MediaQueryState $state): array
    {
        $plan = StyleMarkedSets::plan($state, self::EVERY_FILE);
        self::assertNotNull($plan);
        $sets = $plan->idsUpTo($this->read(...))->getValue();
        sort($sets);
        $table = array_map(static fn(array $row): int => Cast::toInt($row['id'] ?? null), $this->read((new MediaTableQueryBuilder())->buildAllIdsQuery($state))->getValue());
        sort($table);

        return [$sets, $table];
    }

    /**
     * The table's request for a style's rules, with the work folder hidden, as the Preview reads it.
     *
     * @param array<string, mixed> $config
     */
    private function state(array $config): MediaQueryState
    {
        return $this->stateOf(StyleMatchRules::of($config));
    }

    /**
     * The table's request for rules as the Preview resolves them, with the work folder hidden.
     *
     * @param list<array<string, mixed>> $rules
     */
    private function stateOf(array $rules): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules($rules);
        WorkFolderScope::apply($state, [self::WORK_FOLDER]);

        return $state;
    }

    /** @return Result<array<int, array<string, mixed>>> */
    private function read(BuiltQuery $query): Result
    {
        $statement = $this->library->getDb()->prepare($query->sql);
        self::assertNotFalse($statement, $this->library->getDb()->lastErrorMsg() . ': ' . $query->sql);
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result);
        $rows = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = $row;
        }

        return Result::successWithArray($rows);
    }

    /** The steps SQLite plans for a statement, one per line. */
    private function queryPlan(BuiltQuery $query): string
    {
        $rows = $this->read(new BuiltQuery('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings))->getValue();

        return implode("\n", array_map(static fn(array $row): string => Cast::toString($row['detail'] ?? ''), $rows));
    }

    /** @return array<string, mixed> A shipped style's config. */
    private static function shipped(string $id): array
    {
        $template = json_decode((string) file_get_contents(dirname(__DIR__, 4) . '/web/assets/templates/style/' . $id . '.json'), true);
        self::assertIsArray($template);

        return Cast::toStringKeyedArray($template['config'] ?? null);
    }

    private static function columnOf(mixed $style): string
    {
        $column = Cast::toStringKeyedArray(Cast::toList(Cast::toStringKeyedArray($style)['columns'] ?? null)[0] ?? null);

        return Cast::toString($column['source'] ?? '') . '.' . Cast::toString($column['field'] ?? '');
    }

    /** Rows added this week to each source, with the rows a set could read wrong. */
    private function addThisWeek(): void
    {
        $db = $this->library->getDb();
        $now = time();
        $recent = gmdate('Y-m-d H:i:s', $now - 2 * 86_400);
        $files = $this->ints('SELECT id FROM media_files WHERE deleted_at IS NULL ORDER BY id');
        self::assertGreaterThan(12, count($files));

        // A new file, a removed one, and one in a work folder, which the table does not show.
        $this->exec("UPDATE media_files SET created_at = '{$recent}' WHERE id IN ({$files[0]}, {$files[1]}, {$files[2]})");
        $this->exec("UPDATE media_files SET deleted_at = '{$recent}' WHERE id = {$files[1]}");
        $this->exec("INSERT INTO libraries (id, config_key, name, description, kind) VALUES (" . self::WORK_FOLDER . ", 'staging', 'Staging', '', '" . LibraryKind::WorkFolder->value . "')");
        $this->exec('UPDATE media_files SET library_id = ' . self::WORK_FOLDER . " WHERE id = {$files[2]}");

        // Plex: one title's winning row is new, and another's second row is new though its first wins.
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (9, 'plex-9', 'Plex Two', 'plex'), (10, 'sonarr-10', 'Sonarr Two', 'sonarr'), (11, 'radarr-11', 'Radarr Off', 'radarr')");
        $this->exec('UPDATE connections SET enabled = 0 WHERE id IN (5, 11)');
        $plex = $this->ints("SELECT id FROM mediaserver_titles WHERE service = 'plex' ORDER BY id");
        self::assertGreaterThan(1, count($plex));
        $this->exec("UPDATE mediaserver_titles SET remote_added_at = '{$recent}' WHERE id = {$plex[0]}");
        $this->copyRow('mediaserver_titles', $plex[1], ['connection_id' => 9, 'remote_id' => "'second'", 'remote_added_at' => "'{$recent}'"]);
        // Jellyfin's connection is off, so its new rows mark nothing.
        $this->exec("UPDATE mediaserver_titles SET remote_added_at = '{$recent}' WHERE service = 'jellyfin'");
        $this->exec("UPDATE mediaserver_entries SET remote_added_at = '{$recent}' WHERE service IN ('jellyfin', 'plex', 'emby')");

        // A Plex season added this week, of a title whose episodes have files.
        $volume = $this->ints('SELECT me.media_volume_id FROM media_entries me JOIN media_entry_items mei ON mei.media_entry_id = me.id ORDER BY me.id LIMIT 1');
        self::assertCount(1, $volume);
        $this->exec("INSERT INTO mediaserver_volumes (media_volume_id, connection_id, service, remote_id, remote_added_at, created_at, updated_at) VALUES ({$volume[0]}, 4, 'plex', 'season', '{$recent}', 'now', 'now')");

        // Servarr: a title's own app added it this week, and another title's second app did, which does not win.
        $servarr = $this->ints('SELECT id FROM mediamanager_titles WHERE connection_id = 2 ORDER BY id');
        self::assertGreaterThan(1, count($servarr));
        $this->exec("UPDATE mediamanager_titles SET remote_added_at = '{$recent}' WHERE id = {$servarr[0]}");
        $this->copyRow('mediamanager_titles', $servarr[1], ['connection_id' => 10, 'remote_id' => "'second'", 'remote_added_at' => "'{$recent}'"]);
        $servarrFiles = $this->ints('SELECT id FROM mediamanager_files ORDER BY id');
        $this->exec("UPDATE mediamanager_files SET remote_added_at = '{$recent}' WHERE id IN ({$servarrFiles[0]}, {$servarrFiles[1]})");
        $this->exec("UPDATE mediamanager_files SET connection_id = 11 WHERE id = {$servarrFiles[1]}");

        // Date Added: a server's date this week, an old server date over a new modified time, and a new modified time alone.
        $this->exec('UPDATE media_file_server_added_dates SET added_at = ' . ($now - 86_400) . " WHERE media_file_id = (SELECT MIN(media_file_id) FROM media_file_server_added_dates)");
        $dated = $this->ints('SELECT media_file_id FROM media_file_server_added_dates ORDER BY media_file_id DESC LIMIT 1');
        $this->exec('UPDATE media_files SET file_mtime = ' . ($now - 86_400) . " WHERE id = {$dated[0]}");
        $undated = $this->ints('SELECT id FROM media_files WHERE deleted_at IS NULL AND id NOT IN (SELECT media_file_id FROM media_file_server_added_dates) ORDER BY id DESC LIMIT 1');
        $this->exec('UPDATE media_files SET file_mtime = ' . ($now - 86_400) . " WHERE id = {$undated[0]}");

        // A title added this week, written last, because a server's or an app's new row writes its title's date again.
        $titles = $this->ints("SELECT DISTINCT mi.media_title_id FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id WHERE mf.deleted_at IS NULL AND mf.id > {$files[2]} ORDER BY 1");
        $this->exec('UPDATE media_titles SET added_at = ' . ($now - 3 * 86_400) . " WHERE id = {$titles[0]}");
    }

    /**
     * Gives each group of Problem Marks and Release Flag Marks a live file it marks, and the file
     * removed this week and the work folder's file the same rows, which the sets must leave out.
     */
    private function markEveryGroupOfTheFileRowStyles(): void
    {
        $removed = $this->ints('SELECT id FROM media_files WHERE deleted_at IS NOT NULL ORDER BY id LIMIT 1');
        $work = $this->ints('SELECT id FROM media_files WHERE library_id = ' . self::WORK_FOLDER . ' ORDER BY id LIMIT 1');
        $general = $this->ints('SELECT media_file_id FROM mediainfo_general_tracks g JOIN media_files f ON f.id = g.media_file_id WHERE f.deleted_at IS NULL AND f.library_id <> ' . self::WORK_FOLDER . ' ORDER BY 1 LIMIT 2');
        $video = $this->ints('SELECT DISTINCT media_file_id FROM mediainfo_video_tracks v JOIN media_files f ON f.id = v.media_file_id WHERE f.deleted_at IS NULL AND f.library_id <> ' . self::WORK_FOLDER . ' ORDER BY 1 LIMIT 2');
        $releases = $this->ints('SELECT media_file_id FROM media_file_releases r JOIN media_files f ON f.id = r.media_file_id WHERE f.deleted_at IS NULL AND f.library_id <> ' . self::WORK_FOLDER . ' ORDER BY 1 LIMIT 2');
        self::assertCount(1, $removed);
        self::assertCount(1, $work);
        self::assertCount(2, $general);
        self::assertCount(2, $video);
        self::assertCount(2, $releases);
        $hidden = $removed[0] . ', ' . $work[0];
        $this->exec("UPDATE mediainfo_general_tracks SET extra_json = '{\"IsTruncated\":\"Yes\"}' WHERE media_file_id IN ({$general[0]}, {$hidden})");
        $this->exec("UPDATE mediainfo_general_tracks SET is_streamable = 0 WHERE media_file_id IN ({$general[1]}, {$hidden})");
        $this->exec("UPDATE mediainfo_video_tracks SET scan_type = 'Interlaced' WHERE media_file_id IN ({$video[0]}, {$hidden})");
        $this->exec("UPDATE mediainfo_video_tracks SET frame_rate_mode = 'VFR' WHERE media_file_id IN ({$video[1]}, {$hidden})");
        $this->exec("UPDATE media_file_releases SET proper = 1 WHERE media_file_id IN ({$releases[0]}, {$hidden})");
        $this->exec("UPDATE media_file_releases SET repack = 1 WHERE media_file_id IN ({$releases[1]}, {$hidden})");
        // One file of an app that can be used, and one of the app that is off, which the table does not mark.
        $this->exec('UPDATE mediamanager_files SET quality_cutoff_not_met = 1 WHERE id IN (SELECT MIN(id) FROM mediamanager_files WHERE connection_id = 2 AND media_file_id IS NOT NULL) OR connection_id = 11');
    }

    /**
     * Copies a row of a table with some columns given new values, as SQL.
     *
     * @param array<string, int|string> $changes
     */
    private function copyRow(string $table, int $id, array $changes): void
    {
        $columns = array_values(array_diff($this->texts("SELECT name FROM pragma_table_info('{$table}')"), ['id']));
        $values = array_map(static fn(string $column): string => array_key_exists($column, $changes) ? (string) $changes[$column] : $column, $columns);
        $this->exec("INSERT INTO {$table} (" . implode(', ', $columns) . ') SELECT ' . implode(', ', $values) . " FROM {$table} WHERE id = {$id}");
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->library->getDb()->exec($sql), $this->library->getDb()->lastErrorMsg() . ': ' . $sql);
    }

    /** @return list<int> */
    private function ints(string $sql): array
    {
        return array_map(Cast::toInt(...), $this->texts($sql));
    }

    /** @return list<string> */
    private function texts(string $sql): array
    {
        $result = $this->library->getDb()->query($sql);
        self::assertNotFalse($result, $this->library->getDb()->lastErrorMsg());
        $values = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $values[] = Cast::toString($row[0] ?? null);
        }

        return $values;
    }
}
