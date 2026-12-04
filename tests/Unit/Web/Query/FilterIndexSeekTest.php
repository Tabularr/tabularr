<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\SettingsRegistry;
use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableIndexHints;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\MediaTableWhereBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A flat page of the whole library walks the sort's index and tests the filter on each file it
 * passes, which is quick while matches are common and reads the whole library when they are
 * rare. On a library of about 138,000 files, a page of its few MP4 files sorted by size read
 * every file and took about 120 ms. When the page's count says the filter matches few files, and the
 * filter is one an index of `media_files` seeks, the page reads that index and sorts what it
 * found instead.
 *
 * Each test runs the statements on the real schema with random files, compares the page with
 * the one the walking statement gives, and reads the plan, so a change in how a rule is
 * compiled that leaves the index unable to seek is seen.
 */
final class FilterIndexSeekTest extends TestCase
{
    private const int FILES = 600;

    /** A day inside the files' modified and added times, which a rule compares them with. */
    private const string DAY = '2026-06-15';

    private SqliteConnection $db;
    private SqliteStatementRunner $runner;
    private MediaTableQueryBuilder $builder;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        $this->runner = new SqliteStatementRunner($this->db, $logger);
        $this->builder = new MediaTableQueryBuilder();

        mt_srand(20261201);
        $now = '2026-08-01 00:00:00';
        $this->db->exec("INSERT INTO libraries (id, name, created_at, updated_at) VALUES (1, 'Movies', '{$now}', '{$now}')");
        $extensions = ['mkv', 'mkv', 'mkv', 'MKV', 'mp3', 'mp3', 'jpg', 'srt', 'mp4', 'flac'];
        $this->db->exec('BEGIN');
        for ($id = 1; $id <= self::FILES; $id++) {
            $extension = $extensions[mt_rand(0, count($extensions) - 1)];
            $name = 'file ' . chr(mt_rand(97, 122)) . mt_rand(1, 40) . '.' . $extension;
            $size = mt_rand(1, 5) * 1000;
            $mtime = strtotime('2026-06-01 00:00:00 UTC') + mt_rand(0, 30 * 86400);
            $added = gmdate('Y-m-d H:i:s', strtotime('2026-06-01 00:00:00 UTC') + mt_rand(0, 30 * 86400));
            $deleted = mt_rand(1, 20) === 1 ? "'{$now}'" : 'NULL';
            $this->db->exec(
                "INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at)
                 VALUES ({$id}, 1, '/Movies/{$id}/{$name}', '{$name}', '{$extension}', {$size}, {$mtime}, '{$added}', {$deleted})",
            );
        }
        $this->db->exec('COMMIT');
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string}> */
    public static function seekingFiltersProvider(): iterable
    {
        yield 'File Type is one type' => [[self::rule('file_type', 'eq', ['MP4 Video'])], 'idx_media_files_sort_file_extension'];
        yield 'File Type is two types' => [[self::rule('file_type', 'eq', ['SRT Subtitle', 'FLAC Audio'])], 'idx_media_files_sort_file_extension'];
        yield 'Modified after a day' => [[self::rule('file_mtime', 'gt', [self::DAY])], 'idx_media_files_sort_file_mtime'];
        yield 'Modified on or before a day' => [[self::rule('file_mtime', 'lte', [self::DAY])], 'idx_media_files_sort_file_mtime'];
        yield 'Modified on a day' => [[self::rule('file_mtime', 'eq', [self::DAY])], 'idx_media_files_sort_file_mtime'];
        yield 'Date Added before a day' => [[self::rule('created_at', 'lt', [self::DAY])], 'idx_media_files_sort_created_at'];
        yield 'Date Added on or after a day' => [[self::rule('created_at', 'gte', [self::DAY])], 'idx_media_files_sort_created_at'];
        yield 'File Type and a rule no index seeks' => [
            [self::rule('file_type', 'eq', ['SRT Subtitle']), self::rule('file_size', 'gt', ['2000'])],
            'idx_media_files_sort_file_extension',
        ];
    }

    /** @return iterable<string, array{string, string}> */
    public static function sortProvider(): iterable
    {
        yield 'filename ascending' => ['filename', 'asc'];
        yield 'size descending' => ['size', 'desc'];
        yield 'path ascending' => ['file.file_path', 'asc'];
        yield 'File Type descending' => ['file.file_type', 'desc'];
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string, string, string}> */
    public static function seekingFiltersBySortProvider(): iterable
    {
        foreach (self::seekingFiltersProvider() as $filter => [$rules, $index]) {
            foreach (self::sortProvider() as $sort => [$key, $dir]) {
                yield $filter . ', ' . $sort => [$rules, $index, $key, $dir];
            }
        }
    }

    /**
     * A filter that matches few files reads its own index, and its page holds the files the
     * walking statement's page holds, in the same order.
     *
     * @param list<array<string, mixed>> $rules
     */
    #[DataProvider('seekingFiltersBySortProvider')]
    public function testAFilterThatMatchesFewFilesReadsItsOwnIndex(array $rules, string $index, string $sort, string $dir): void
    {
        $walking = $this->state($rules, $sort, $dir, null);
        $seeking = $this->state($rules, $sort, $dir, $this->matchedFiles($walking));
        $query = $this->builder->buildDataQuery($seeking, ['file.filename']);

        // A sort by File Type walks the extension's index, which seeks a File Type filter as it walks.
        self::assertStringContainsString('INDEXED BY ' . $index, $query->sql);
        self::assertMatchesRegularExpression('/SEARCH mf USING INDEX ' . $index . ' \(/', $this->plan($query));
        self::assertSame($this->ids($this->builder->buildDataQuery($walking, ['file.filename'])), $this->ids($query));
    }

    /**
     * A filter of several rules reads the index of the rule that matches the fewest files, not
     * of the first rule an index seeks. The count of the whole filter does not bound what one
     * of its rules matches, so the first rule can match most of the library, and a seek of it
     * reads all of those files to keep a few.
     */
    #[DataProvider('sortProvider')]
    public function testAFilterOfSeveralRulesReadsTheIndexOfItsNarrowestRule(string $sort, string $dir): void
    {
        // Every file was modified before August, and one file in ten is an MP4 Video.
        $rules = [self::rule('file_mtime', 'lt', ['2026-08-01']), self::rule('file_type', 'eq', ['MP4 Video'])];
        $walking = $this->state($rules, $sort, $dir, null);
        $seeking = $this->state($rules, $sort, $dir, $this->matchedFiles($walking));
        $query = $this->builder->buildDataQuery($seeking, ['file.filename']);

        self::assertStringContainsString('INDEXED BY idx_media_files_sort_file_extension', $query->sql);
        self::assertSame($this->ids($this->builder->buildDataQuery($walking, ['file.filename'])), $this->ids($query));

        // The rules in the other order read the same index.
        $turned = $this->state(array_reverse($rules), $sort, $dir, $seeking->countedRows);
        self::assertStringContainsString('INDEXED BY idx_media_files_sort_file_extension', $this->builder->buildDataQuery($turned, ['file.filename'])->sql);
    }

    /** Two rules on one column are counted as the one range they seek together. */
    public function testTwoRulesOnOneColumnAreCountedTogether(): void
    {
        $rules = [
            self::rule('file_mtime', 'gte', ['2026-06-10']),
            self::rule('file_mtime', 'lt', ['2026-06-12']),
            self::rule('file_type', 'eq', ['MKV Video']),
        ];
        $state = $this->state($rules, 'filename', 'asc', 1);
        $counts = $this->builder->buildRuleSeekCounts($state);

        self::assertSame(['idx_media_files_sort_file_mtime', 'idx_media_files_sort_file_extension'], array_keys($counts));
        $inTheRange = (int) $this->db->querySingle(
            'SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND file_mtime >= ' . strtotime('2026-06-10 00:00:00 UTC')
            . ' AND file_mtime < ' . strtotime('2026-06-12 00:00:00 UTC'),
        );
        $counted = $this->runner->fetchScalarInt($counts['idx_media_files_sort_file_mtime']->sql, $counts['idx_media_files_sort_file_mtime']->bindings, 'range', 'Test');
        self::assertGreaterThan(10, $inTheRange);
        self::assertTrue($counted->isSuccess(), $counted->getMessage());
        self::assertSame($inTheRange, $counted->getValue());
        self::assertSame('idx_media_files_sort_file_mtime', $state->narrowestRuleIndex);
    }

    /**
     * A filter of several rules walks the sort's index when every rule an index seeks matches
     * more files than a seek may read, however few files the whole filter matches, and a
     * filter of one rule asks for no count, because the page's count is its rule's.
     */
    public function testAFilterWhoseRulesAllMatchManyFilesWalksTheSortIndex(): void
    {
        self::assertNull(self::narrowestOf(['idx_media_files_sort_file_mtime' => SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS + 1]));
        self::assertSame('b', self::narrowestOf(['a' => SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS, 'b' => 3, 'c' => 4]));
        self::assertSame('a', self::narrowestOf(['a' => SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS]));
        self::assertSame('b', self::narrowestOf(['a' => 5, 'b' => 4, 'c' => 4]), 'The first of two that match as few is read.');
        self::assertSame('a', self::narrowestOf(['a' => 50_000, 'b' => 60_000]));

        $rules = [self::rule('file_mtime', 'lt', ['2026-08-01']), self::rule('file_type', 'eq', ['MP4 Video'])];
        $state = $this->state($rules, 'filename', 'asc', 5);
        $state->narrowestRuleIndex = null;
        $query = $this->builder->buildDataQuery($state, ['file.filename']);
        self::assertStringContainsString('INDEXED BY idx_media_files_sort_filename', $query->sql);

        self::assertSame([], $this->builder->buildRuleSeekCounts($this->state([self::rule('file_type', 'eq', ['MP4 Video'])], 'filename', 'asc', 5)));
        self::assertSame([], $this->builder->buildRuleSeekCounts($this->state($rules, 'filename', 'asc', null)));
    }

    /** Every page of a filter that matches few files is the walking statement's page. */
    public function testEveryPageOfAFilterThatMatchesFewFilesIsTheWalkingPage(): void
    {
        $rules = [self::rule('file_type', 'eq', ['MKV Video', 'MP3 Audio'])];
        $total = $this->matchedFiles($this->state($rules, 'filename', 'asc', null));
        self::assertGreaterThan(40, $total);

        for ($page = 1; ($page - 1) * 20 < $total; $page++) {
            $walking = $this->state($rules, 'filename', 'asc', null, $page, 20);
            $seeking = $this->state($rules, 'filename', 'asc', $total, $page, 20);

            self::assertStringContainsString('INDEXED BY idx_media_files_sort_file_extension', $this->builder->buildDataQuery($seeking, ['file.filename'])->sql);
            self::assertSame(
                $this->ids($this->builder->buildDataQuery($walking, ['file.filename'])),
                $this->ids($this->builder->buildDataQuery($seeking, ['file.filename'])),
                'page ' . $page,
            );
        }
    }

    /**
     * A filter that matches many files keeps walking the sort's index, because a page of it
     * lies near the front of any order, and a page whose count is not known keeps it too.
     */
    public function testAFilterThatMatchesManyFilesOrAnUncountedOneWalksTheSortIndex(): void
    {
        $rules = [self::rule('file_type', 'eq', ['MKV Video'])];
        foreach ([SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS + 1, null] as $counted) {
            $query = $this->builder->buildDataQuery($this->state($rules, 'filename', 'asc', $counted), ['file.filename']);

            self::assertStringContainsString('INDEXED BY idx_media_files_sort_filename', $query->sql, (string) $counted);
            self::assertStringNotContainsString('idx_media_files_sort_file_extension', $query->sql, (string) $counted);
        }
        $atTheLimit = $this->builder->buildDataQuery($this->state($rules, 'filename', 'asc', SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS), ['file.filename']);
        self::assertStringContainsString('INDEXED BY idx_media_files_sort_file_extension', $atTheLimit->sql);
    }

    /** @return iterable<string, array{list<array<string, mixed>>}> */
    public static function walkingFiltersProvider(): iterable
    {
        yield 'a size, which no index seeks' => [[self::rule('file_size', 'gt', ['4000'])]];
        yield 'File Type is not a type' => [[self::rule('file_type', 'neq', ['MKV Video'])]];
        yield 'Modified is not a day' => [[self::rule('file_mtime', 'neq', [self::DAY])]];
        yield 'Modified compared with Date Added, not with a value' => [[self::rule('file_mtime', 'gt', []) + ['compare_to' => ['source' => 'file', 'field' => 'created_at']]]];
        yield 'either a File Type or a size' => [[self::rule('file_type', 'eq', ['MP4 Video'], 'or'), self::rule('file_size', 'gt', ['4000'])]];
        yield 'either a size or a File Type' => [[self::rule('file_size', 'gt', ['4000'], 'or'), self::rule('file_type', 'eq', ['MP4 Video'])]];
        yield 'two File Types joined by "and", or a Modified day' => [[
            self::rule('file_type', 'eq', ['MP4 Video']),
            self::rule('file_type', 'eq', ['SRT Subtitle'], 'or'),
            self::rule('file_mtime', 'gt', [self::DAY]),
        ]];
    }

    /** @return iterable<string, array{list<array<string, mixed>>, list<string>}> */
    public static function orFiltersProvider(): iterable
    {
        yield 'either of two File Types' => [
            [self::rule('file_type', 'eq', ['MP4 Video'], 'or'), self::rule('file_type', 'eq', ['SRT Subtitle'])],
            ['idx_media_files_sort_file_extension', 'idx_media_files_sort_file_extension'],
        ];
        yield 'either a File Type or a Modified day' => [
            [self::rule('file_type', 'eq', ['MP4 Video'], 'or'), self::rule('file_mtime', 'gt', [self::DAY])],
            ['idx_media_files_sort_file_extension', 'idx_media_files_sort_file_mtime'],
        ];
        yield 'a File Type, a Modified day, or a Date Added day' => [
            [self::rule('file_type', 'eq', ['FLAC Audio'], 'or'), self::rule('file_mtime', 'lt', ['2026-06-03'], 'or'), self::rule('created_at', 'gte', ['2026-06-29'])],
            ['idx_media_files_sort_file_extension', 'idx_media_files_sort_file_mtime', 'idx_media_files_sort_created_at'],
        ];
        yield 'two File Types each of two types' => [
            [self::rule('file_type', 'eq', ['MP4 Video', 'FLAC Audio'], 'or'), self::rule('file_type', 'eq', ['SRT Subtitle', 'JPG Image'])],
            ['idx_media_files_sort_file_extension', 'idx_media_files_sort_file_extension'],
        ];
    }

    /** @return iterable<string, array{list<array<string, mixed>>, list<string>, string, string}> */
    public static function orFiltersBySortProvider(): iterable
    {
        foreach (self::orFiltersProvider() as $filter => [$rules, $indexes]) {
            foreach (self::sortProvider() as $sort => [$key, $dir]) {
                yield $filter . ', ' . $sort => [$rules, $indexes, $key, $dir];
            }
        }
    }

    /**
     * A filter whose rules are all joined by "or" and that matches few files reads one seek per
     * rule, forces no sort index, and its page holds the files the walking statement's page
     * holds, in the same order.
     *
     * @param list<array<string, mixed>> $rules
     * @param list<string> $indexes
     */
    #[DataProvider('orFiltersBySortProvider')]
    public function testAnOrFilterThatMatchesFewFilesReadsOneSeekPerRule(array $rules, array $indexes, string $sort, string $dir): void
    {
        $walking = $this->state($rules, $sort, $dir, null);
        $seeking = $this->state($rules, $sort, $dir, $this->matchedFiles($walking));
        $query = $this->builder->buildDataQuery($seeking, ['file.filename']);

        self::assertStringContainsString(MediaTableIndexHints::RULE_SEEKS_MARKER, $query->sql);
        self::assertStringNotContainsString('FROM media_files mf INDEXED BY idx_media_files_sort_filename', $query->sql);
        $plan = $this->plan($query);
        foreach (array_count_values($indexes) as $index => $seeks) {
            self::assertSame($seeks, preg_match_all('/SEARCH mf USING (?:COVERING )?INDEX ' . $index . ' \(/', $plan), $plan);
        }
        // The statement that finds the page reads the files the seeks found by their ids, and no sort index.
        self::assertStringContainsString('FROM media_files mf NOT INDEXED', $query->sql);
        self::assertStringContainsString('SEARCH mf USING INTEGER PRIMARY KEY (rowid=?)', $plan);
        self::assertSame($this->ids($this->builder->buildDataQuery($walking, ['file.filename'])), $this->ids($query));
    }

    /** Every page of an "or" filter that matches few files is the walking statement's page. */
    public function testEveryPageOfAnOrFilterIsTheWalkingPage(): void
    {
        $rules = [self::rule('file_type', 'eq', ['MP3 Audio'], 'or'), self::rule('file_mtime', 'gte', [self::DAY])];
        $total = $this->matchedFiles($this->state($rules, 'size', 'desc', null));
        self::assertGreaterThan(40, $total);

        for ($page = 1; ($page - 1) * 20 < $total; $page++) {
            $walking = $this->state($rules, 'size', 'desc', null, $page, 20);
            $seeking = $this->state($rules, 'size', 'desc', $total, $page, 20);

            self::assertStringContainsString(MediaTableIndexHints::RULE_SEEKS_MARKER, $this->builder->buildDataQuery($seeking, ['file.filename'])->sql);
            self::assertSame(
                $this->ids($this->builder->buildDataQuery($walking, ['file.filename'])),
                $this->ids($this->builder->buildDataQuery($seeking, ['file.filename'])),
                'page ' . $page,
            );
        }
    }

    /**
     * An "or" filter that matches many files, or whose count is not known, walks the sort's
     * index as before, and so does its count, which never seeks.
     */
    public function testAnOrFilterThatMatchesManyFilesOrAnUncountedOneWalksTheSortIndex(): void
    {
        $rules = [self::rule('file_type', 'eq', ['MKV Video'], 'or'), self::rule('file_type', 'eq', ['SRT Subtitle'])];
        foreach ([SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS + 1, null] as $counted) {
            $query = $this->builder->buildDataQuery($this->state($rules, 'filename', 'asc', $counted), ['file.filename']);

            self::assertStringContainsString('INDEXED BY idx_media_files_sort_filename', $query->sql, (string) $counted);
            self::assertStringNotContainsString(MediaTableIndexHints::RULE_SEEKS_MARKER, $query->sql, (string) $counted);
        }
        $atTheLimit = $this->state($rules, 'filename', 'asc', SettingsRegistry::FILTER_INDEX_SEEK_MAX_ROWS);
        self::assertStringContainsString(MediaTableIndexHints::RULE_SEEKS_MARKER, $this->builder->buildDataQuery($atTheLimit, ['file.filename'])->sql);
        self::assertStringNotContainsString(MediaTableIndexHints::RULE_SEEKS_MARKER, $this->builder->buildCountQuery($atTheLimit)->sql);
    }

    /**
     * A filter that no index seeks keeps walking the sort's index however few files it
     * matches, because the walk reads no more than a seek of the whole library would, and
     * stops at the end of the page.
     *
     * @param list<array<string, mixed>> $rules
     */
    #[DataProvider('walkingFiltersProvider')]
    public function testAFilterNoIndexSeeksWalksTheSortIndex(array $rules): void
    {
        $walking = $this->state($rules, 'filename', 'asc', null);
        $query = $this->builder->buildDataQuery($this->state($rules, 'filename', 'asc', 1), ['file.filename']);

        self::assertStringContainsString('INDEXED BY idx_media_files_sort_filename', $query->sql);
        self::assertSame($this->ids($this->builder->buildDataQuery($walking, ['file.filename'])), $this->ids($query));
    }

    /**
     * File Type "is" a name that is no type's name, as a filter typed by hand or imported can
     * hold, matches no file, so its page is empty on every sort, counted or not. SQLite refuses
     * a statement that forces an index beside a bare `0`, with "no query solution", so the
     * condition that matches nothing must be one the planner still reads an index for.
     */
    #[DataProvider('sortProvider')]
    public function testAFileTypeThatIsNoTypesNameGivesAnEmptyPage(string $sort, string $dir): void
    {
        foreach ([[self::rule('file_type', 'eq', ['no such type'])], [self::rule('file_type', 'eq', ['no such type']), self::rule('file_size', 'gt', ['2000'])]] as $rules) {
            self::assertSame(0, $this->matchedFiles($this->state($rules, $sort, $dir, null)));
            foreach ([null, 0] as $counted) {
                self::assertSame([], $this->ids($this->builder->buildDataQuery($this->state($rules, $sort, $dir, $counted), ['file.filename'])));
            }
        }
        // Joined to a type some files have by "or", it adds nothing to that type's page.
        $either = [self::rule('file_type', 'eq', ['no such type'], 'or'), self::rule('file_type', 'eq', ['SRT Subtitle'])];
        $alone = [self::rule('file_type', 'eq', ['SRT Subtitle'])];
        foreach ([null, $this->matchedFiles($this->state($either, $sort, $dir, null))] as $counted) {
            self::assertSame(
                $this->ids($this->builder->buildDataQuery($this->state($alone, $sort, $dir, null), ['file.filename'])),
                $this->ids($this->builder->buildDataQuery($this->state($either, $sort, $dir, $counted), ['file.filename'])),
            );
        }
    }

    /**
     * A page scoped to a library or a folder, a search, and the folder view keep the index they
     * read now, because each already seeks no more than its scope.
     */
    public function testAScopedPageASearchAndTheFolderViewKeepTheirIndex(): void
    {
        $rules = [self::rule('file_type', 'eq', ['MP4 Video'])];

        $library = $this->state($rules, 'filename', 'asc', 1);
        $library->activeLibraryIds = [1];
        $folder = $this->state($rules, 'filename', 'asc', 1);
        $folder->path = '/Movies/1';
        $search = $this->state($rules, 'filename', 'asc', 1);
        $search->q = 'file';
        $folderView = $this->state($rules, 'filename', 'asc', 1);
        $folderView->view = 'folder';
        $either = [self::rule('file_type', 'eq', ['MP4 Video'], 'or'), self::rule('file_type', 'eq', ['SRT Subtitle'])];
        $orLibrary = $this->state($either, 'filename', 'asc', 1);
        $orLibrary->activeLibraryIds = [1];
        $orSearch = $this->state($either, 'filename', 'asc', 1);
        $orSearch->q = 'file';
        $orFolderView = $this->state($either, 'filename', 'asc', 1);
        $orFolderView->view = 'folder';
        foreach (['library' => $orLibrary, 'search' => $orSearch, 'folder view' => $orFolderView] as $label => $state) {
            self::assertStringNotContainsString(MediaTableIndexHints::RULE_SEEKS_MARKER, $this->builder->buildDataQuery($state, ['file.filename'])->sql, 'or, ' . $label);
        }

        foreach (['library' => $library, 'folder' => $folder, 'search' => $search, 'folder view' => $folderView] as $label => $state) {
            self::assertStringNotContainsString('idx_media_files_sort_file_extension', $this->builder->buildDataQuery($state, ['file.filename'])->sql, $label);
        }
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function rule(string $field, string $operator, array $values, string $connector = 'and'): array
    {
        return ['source' => 'file', 'field' => $field, 'operator' => $operator, 'values' => $values, 'connector' => $connector];
    }

    /** @param list<array<string, mixed>> $rules */
    private function state(array $rules, string $sort, string $dir, ?int $counted, int $page = 1, int $perPage = 25): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = $sort;
        $state->dir = $dir;
        $state->page = $page;
        $state->perPage = $perPage;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = $rules;
        $state->directChildrenOnly = false;
        $state->countedRows = $counted;
        $state->narrowestRuleIndex = $this->narrowestRuleIndex($state);

        return $state;
    }

    /**
     * A count of a rule that matches most of the library stops one file past the fewest found so
     * far, in rounds whose ceilings rise, so a filter with one narrow rule reads no more than
     * 1,001 entries of each index, where every count used to read up to 100,001.
     */
    public function testTheCountsStopOneFilePastTheFewestFoundInRoundsThatRise(): void
    {
        $read = 0;
        $limits = [];
        $files = ['wide' => 600_000, 'narrow' => 618];
        $chosen = MediaTableIndexHints::narrowestIndexByCounting(['wide', 'narrow'], static function (string $index, int $limit) use ($files, &$read, &$limits): int {
            $limits[] = $index . ' ' . $limit;
            $read += min($files[$index], $limit);

            return min($files[$index], $limit);
        });

        self::assertSame('narrow', $chosen);
        self::assertSame(['wide 1001', 'narrow 1001'], $limits);
        self::assertLessThanOrEqual(2_000, $read);

        $limits = [];
        $files = ['narrow' => 618, 'wide' => 600_000];
        MediaTableIndexHints::narrowestIndexByCounting(['narrow', 'wide'], static function (string $index, int $limit) use ($files, &$limits): int {
            $limits[] = $index . ' ' . $limit;

            return min($files[$index], $limit);
        });
        self::assertSame(['narrow 1001', 'wide 618'], $limits, 'A count stops one file past the fewest found so far.');

        self::assertNull(MediaTableIndexHints::narrowestIndexByCounting(['a', 'b'], static fn(string $index, int $limit): ?int => $index === 'b' ? null : 3), 'A count that failed decides nothing.');
    }

    /** The index a filter of several rules reads, decided from the counts as the repository decides it. */
    private function narrowestRuleIndex(MediaQueryState $state): ?string
    {
        $counts = $this->builder->buildRuleSeekCounts($state);

        return MediaTableIndexHints::narrowestIndexByCounting(array_keys($counts), function (string $index, int $limit) use ($counts): int {
            $files = $this->runner->fetchScalarInt($counts[$index]->sql, [MediaTableWhereBuilder::SEEK_COUNT_LIMIT => [$limit, SQLITE3_INTEGER]] + $counts[$index]->bindings, 'filter seek rule count', 'Test');
            self::assertTrue($files->isSuccess(), $files->getMessage());

            return $files->getValue();
        });
    }

    /**
     * The index the counts choose from exact counts, as a count with no limit would give them.
     *
     * @param array<string, int> $filesByIndex
     */
    private static function narrowestOf(array $filesByIndex): ?string
    {
        return MediaTableIndexHints::narrowestIndexByCounting(array_keys($filesByIndex), static fn(string $index, int $limit): int => min($filesByIndex[$index], $limit));
    }

    private function matchedFiles(MediaQueryState $state): int
    {
        $query = $this->builder->buildCountQuery($state);
        $result = $this->runner->fetchScalarInt($query->sql, $query->bindings, 'filter seek count', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @return list<int> */
    private function ids(BuiltQuery $query): array
    {
        $result = $this->runner->fetchAll($query->sql, $query->bindings, 'filter seek', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $query->sql);

        return array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $result->getValue());
    }

    private function plan(BuiltQuery $query): string
    {
        $result = $this->runner->fetchAll('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings, 'filter seek plan', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return implode("\n", array_map(static fn(array $row): string => RowCast::string($row['detail'] ?? null), $result->getValue()));
    }
}
