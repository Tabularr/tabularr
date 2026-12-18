<?php

declare(strict_types=1);

namespace Tests\Integration\MediaInfo\Filter;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Filter\FilterCondition;
use App\MediaInfo\Filter\FilterSqlCompiler;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaInfo\Parsing\MediaInfoFieldNames;
use App\MediaInfo\Services\FilterEvaluator;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The compiled filter keeps every file the per-file evaluator passes, for every stored field
 * of every track type, every operator and values of each kind, on the migrated schema.
 *
 * Both sides read the same seeded rows: the SQL directly and the evaluator through the
 * repository, so trimming, casts and language normalization are the app's own.
 */
final class FilterSqlCompilerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var array<string, class-string> */
    private const array MODELS = [
        'General' => MediaInfoGeneral::class,
        'Video'   => MediaInfoVideo::class,
        'Audio'   => MediaInfoAudio::class,
        'Text'    => MediaInfoText::class,
    ];

    /**
     * Stored values per kind. Every column holds every value of its kind on a first track,
     * so a test of any column meets each value, the one behind `shared_strings` included.
     *
     * @var array<string, list<int|float|string|null>>
     */
    private const array STORED = [
        'string' => ['HEVC', " hevc\t", 'und', 'UND ', 'en', 'eng', 'Yes (Implicit)', '4.1', '4', '5.', '-2', '1e3', '12abc', '0x1A', '', null, 'BT.2020', 'Dolby Vision, Version 1.0', '1000', '1.2.3'],
        'int'    => [0, 1, 2, 48, 48000, -1, null, 1000],
        'float'  => [23.976, 24.0, 0.5, 60.0, null, 1.0E+25, 23.0, 0.1],
        'bool'   => [1, 0, null],
    ];

    /**
     * Expected values per kind. `HEVC` meets a stored value in its own case, which `==`
     * tells apart, and `1.2` meets `1.2.3`, which SQL reads as the number 1.2 and PHP does not.
     *
     * @var array<string, list<string>>
     */
    private const array EXPECTED = [
        'string' => ['hevc', 'HEVC', 'EVC', 'und', '4.1', '1.2', '1000', '12', ''],
        'int'    => ['2', '1.5', '48', '', 'abc'],
        'float'  => ['24', '23.976', '0.5', '', 'abc', '2'],
        'bool'   => ['Yes', 'no', '', '1', 'Y'],
    ];

    /**
     * Stored languages, which the `language` column holds in place of the string pool. Its
     * `language_normalized` twin is filled as the parsers fill it. No longer than the string
     * pool, so the file count stays.
     *
     * @var list<string|null>
     */
    private const array LANGUAGES = ['en', 'eng', 'English', 'en-US', 'en-GB', 'Eng.', 'EN', " en\t", 'en_US', '', null, 'und', 'UND ', 'mul', 'pt-BR', 'fr', 'yue-HK', 'zxx', 'HEVC', '4.1'];

    /**
     * Expected languages: base codes in each spelling, regional codes, blank, `und`, `mul`
     * and a code no language has.
     *
     * @var list<string>
     */
    private const array LANGUAGE_EXPECTED = ['en', 'eng', 'English', 'EN', 'Eng.', 'en-US', 'en_us', 'pt-BR', 'pt', 'yue', '', 'und', 'UND', 'mul', 'zz', 'e', '-US'];

    private string $directory;
    private MainDatabase $mainDatabase;
    private SqliteConnection $db;
    private FilterEvaluator $evaluator;
    private FilterSqlCompiler $compiler;

    /** @var list<string> */
    private array $filters = [];

    /** @var array<string, MediaInfoRecord|null> Each live file's stored record, null when it has none. */
    private array $records = [];

    /** @var array<string, int> The tracks of each type seeded so far, per track position. */
    private array $seeded = [];

    protected function setUp(): void
    {
        $this->directory = $this->createTemporaryDirectory('filter-sql-compiler');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->directory);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        $this->db = $this->mainDatabase->getDb();
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success('attached', LogLevel::Debug));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success('ensured', LogLevel::Debug));
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $library, self::createStub(LoggerInterface::class), $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();

        $this->seedLibrary();

        $logger = self::createStub(LoggerInterface::class);
        $repository = new MediaInfoRepository($this->mainDatabase, $logger, new ResultHandler($logger), new SqliteRunnerFactory(), self::createStub(ScanExclusionPolicyFactory::class));
        foreach ($this->liveFiles() as $path => $id) {
            $record = $repository->findRecordByMediaFileId($id)->getValue();
            $this->records[$path] = $record instanceof MediaInfoRecord ? $record : null;
        }

        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getFilters')->willReturnCallback(fn(): array => $this->filters);
        $service = self::createStub(MediaInfoService::class);
        $service->method('getMediaInfoWithInMemoryFallback')->willReturnCallback(
            fn(TaskRunFile $file): Result => ($this->records[$file->getRealPath()] ?? null) instanceof MediaInfoRecord
                ? Result::successWithObject($this->records[$file->getRealPath()])
                : Result::invalidMetadataFailure('No record'),
        );
        $matcher = new LanguageMatcher(new LanguageUtils());
        $this->evaluator = new FilterEvaluator($runOptions, $service, $logger, new ResultHandler($logger), $matcher);
        $this->compiler = new FilterSqlCompiler($matcher);
    }

    protected function tearDown(): void
    {
        $this->mainDatabase->close();
    }

    /** @return iterable<string, array{string}> */
    public static function trackTypes(): iterable
    {
        foreach (array_keys(self::MODELS) as $type) {
            yield $type => [$type];
        }
    }

    /**
     * Every field of the track type with every operator and value, on the first track and,
     * for one field of each kind, on the second and on any track. A text column compared as
     * a number may keep a file whose value is not a number, and every other test is exact.
     */
    #[DataProvider('trackTypes')]
    public function testEveryFieldAndOperatorKeepsEveryFileTheEvaluatorPasses(string $type): void
    {
        $selectors = $type === 'General' ? ['General.', 'general[*].'] : [$type . '.', $type . '[2].', $type . '[*].'];
        $indexedKinds = [];
        $compiled = 0;
        foreach (MediaInfoFieldNames::forGroup(strtolower($type)) as $field => $column) {
            $kind = self::kindOf($type, $column);
            $fieldSelectors = isset($indexedKinds[$kind]) ? [$selectors[0]] : $selectors;
            $indexedKinds[$kind] = true;
            foreach ($fieldSelectors as $selector) {
                foreach (FilterCondition::OPERATORS as $operator) {
                    foreach (self::EXPECTED[$kind] as $expected) {
                        $filter = 'mediainfo:' . $selector . $field . $operator . $expected;
                        $loose = $kind === 'string' && is_numeric($expected) && !in_array($operator, ['~', '!~'], true);
                        $compiled += $this->assertKeepsEveryPass([$filter], exact: !$loose) ? 1 : 0;
                    }
                }
            }
        }

        // Only a decimal column's text tests are left to the evaluator.
        self::assertGreaterThan(0, $compiled);
    }

    /** @return iterable<string, array{string}> */
    public static function languageTrackTypes(): iterable
    {
        foreach (['Video', 'Audio', 'Text'] as $type) {
            yield $type => [$type];
        }
    }

    /**
     * A Language key with every operator and language value, on the first, the second and
     * any track. The equality and inequality tests match by language on both sides, and
     * every test is exact.
     */
    #[DataProvider('languageTrackTypes')]
    public function testEveryLanguageTestKeepsExactlyTheFilesTheEvaluatorPasses(string $type): void
    {
        foreach ([$type . '.', $type . '[2].', $type . '[*].'] as $selector) {
            foreach (FilterCondition::OPERATORS as $operator) {
                foreach (self::LANGUAGE_EXPECTED as $expected) {
                    self::assertTrue($this->assertKeepsEveryPass(['mediainfo:' . $selector . 'Language' . $operator . $expected], exact: true));
                }
            }
        }
    }

    /**
     * Every spelling of English selects the same English tracks, its regional tags and
     * `Eng.` among them, on both sides, and a regional code selects only its region.
     */
    public function testEverySpellingOfALanguageSelectsTheSameFiles(): void
    {
        $english = $this->kept(['mediainfo:Audio[*].Language=en']);
        self::assertSame($english, $this->kept(['mediainfo:Audio[*].Language=eng']));
        self::assertSame($english, $this->kept(['mediainfo:Audio[*].Language=English']));
        $this->filters = ['mediainfo:Audio[*].Language=en'];
        $tags = [];
        foreach ($this->records as $path => $record) {
            if ($record !== null && $this->evaluator->passesFilters(new TaskRunFile($path))) {
                foreach ($record->audioTracks as $track) {
                    $tags[] = (string) $track->language;
                }
            }
        }
        foreach (['en', 'eng', 'English', 'en-US', 'en-GB', 'Eng.', 'EN', 'en', 'en_US'] as $tag) {
            self::assertContains($tag, $tags, $tag . ' reads as English.');
        }

        $regional = $this->kept(['mediainfo:Audio[*].Language=en-US']);
        self::assertNotSame([], $regional);
        self::assertSame([], array_values(array_diff($regional, $english)), 'A regional code selects only English files.');
        self::assertNotSame($english, $regional, 'A regional code selects fewer files than its language.');
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function shapes(): iterable
    {
        yield 'a key in another case' => [['mediainfo:video.FORMAT=hevc'], true];
        yield 'a bare General key' => [['mediainfo:FrameRate>30'], true];
        yield 'a bare key the grammar cannot split' => [['mediainfo:Frame_Rate>30'], true];
        yield 'a track index of zero' => [['mediainfo:Video[0].Format=HEVC'], true];
        yield 'the second General track' => [['mediainfo:General[2].Format='], true];
        yield 'a track type with no stored rows, blank passes' => [['mediainfo:Menu.Format='], true];
        yield 'a track type with no stored rows, blank fails' => [['mediainfo:Image.Format=JPEG'], true];
        yield 'no operator' => [['mediainfo:Video.Format'], true];
        yield 'nothing left of the operator' => [['mediainfo:=HEVC'], true];
        yield 'not a MediaInfo condition' => [['size:>100'], true];
        yield 'a key no column holds' => [['mediainfo:Video.Custom=value'], false];
        yield 'the type marker' => [['mediainfo:Video.@type=Video'], false];
        yield 'a decimal compared as text' => [['mediainfo:General.Duration~23'], false];
        yield 'an operator inside the value' => [['mediainfo:Audio.Title~a=b'], true];
        yield 'a printed condition' => [['mediainfo:Audio[*].Language=en:print'], true];
        yield 'the encoder settings of a video track' => [['mediainfo:Video.Encoded_Library_Settings~crf=18'], true];
        yield 'two conditions, one compiled' => [['mediainfo:Video.Format=HEVC', 'mediainfo:Video.Custom=value'], true];
        yield 'two compiled conditions' => [['mediainfo:Audio[*].Language!=en', 'mediainfo:General.AudioCount>=2'], true];
        yield 'an unknown preset' => [['preset:nothing'], false];
        foreach (['hevc', 'av1', 'highfps', 'hdr', 'multi_audio', 'english_audio', 'no_subs'] as $preset) {
            yield 'preset ' . $preset => [['preset:' . $preset], true];
        }
    }

    /** @param list<string> $filters */
    #[DataProvider('shapes')]
    public function testEveryConditionShapeKeepsEveryFileTheEvaluatorPasses(array $filters, bool $compiles): void
    {
        self::assertSame($compiles, $this->assertKeepsEveryPass($filters, exact: true));
    }

    /** A live file no scan has read is kept, because the evaluator reads it from disk. */
    public function testAFileWithNoStoredMediaInfoIsKept(): void
    {
        self::assertContains($this->path('unread.mkv'), $this->kept(['mediainfo:Video.Format=HEVC']));
        self::assertNotContains($this->path('deleted.mkv'), $this->kept(['mediainfo:Video.Format=HEVC']));
    }

    /**
     * A file whose stored MediaInfo is a fast read is kept by a condition on a field a fast read can
     * get wrong, such as a DTS track a fast read did not open, which may be DTS-HD Master Audio,
     * because the run decides it by its Detailed MediaInfo and the SQL cannot. A file read in detail
     * with the same tracks is left out, and so is a fast read under a condition on a field a fast
     * read stores as the detailed read does.
     */
    public function testAFastReadFileIsKeptByAConditionOnAFieldAFastReadCanGetWrong(): void
    {
        $fast = $this->seedFile('fast-dts.mkv');
        $this->insert('mediainfo_general_tracks', ['media_file_id' => $fast, 'source_mtime' => 1, 'source_size' => 1000, 'parse_speed' => '0', 'derivation_version' => MediaInfoDerivation::VERSION]);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => $fast, 'format' => 'DTS', 'format_commercial_if_any' => '']);
        $detailed = $this->seedFile('detailed-dts.mkv');
        $this->insert('mediainfo_general_tracks', ['media_file_id' => $detailed, 'source_mtime' => 1, 'source_size' => 1000, 'parse_speed' => '1', 'derivation_version' => MediaInfoDerivation::VERSION]);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => $detailed, 'format' => 'DTS', 'format_commercial_if_any' => '']);

        $kept = $this->kept(['mediainfo:Audio[*].Format_Commercial_IfAny=DTS-HD Master Audio']);

        self::assertContains($this->path('fast-dts.mkv'), $kept, 'Only a fast read says the track is not DTS-HD Master Audio.');
        self::assertNotContains($this->path('detailed-dts.mkv'), $kept, 'The control: a detailed read says so for sure.');
        self::assertNotContains($this->path('fast-dts.mkv'), $this->kept(['mediainfo:Audio[*].Language=fr']), 'A fast read stores the language as the detailed read does.');
    }

    /**
     * A file whose stored lengths an older version of the rules worked out is kept by a condition on
     * its length, because the run works the length out again before it judges the file, and is left
     * out by a condition on a value no rule works out. A file stamped with the present version is
     * judged by what it stores.
     */
    public function testAFileWhoseValueWaitsIsKeptByAConditionOnThatValue(): void
    {
        $waiting = $this->seedFile('waiting.mkv');
        $this->insert('mediainfo_general_tracks', ['media_file_id' => $waiting, 'source_mtime' => 1, 'source_size' => 1000, 'duration' => 720.0, 'format' => 'Matroska', 'derivation_version' => 0]);
        $current = $this->seedFile('current.mkv');
        $this->insert('mediainfo_general_tracks', ['media_file_id' => $current, 'source_mtime' => 1, 'source_size' => 1000, 'duration' => 720.0, 'format' => 'Matroska', 'derivation_version' => MediaInfoDerivation::VERSION]);

        $kept = $this->kept(['mediainfo:General.Duration<200']);

        self::assertContains($this->path('waiting.mkv'), $kept, 'Its length may be 120 seconds once it is worked out again.');
        self::assertNotContains($this->path('current.mkv'), $kept, 'The control: its stored length is current.');
        self::assertNotContains($this->path('waiting.mkv'), $this->kept(['mediainfo:General.Format=MPEG-4']), 'No rule works out the format.');
    }

    /** A task's own query narrowed by the filter keeps the rows both select. */
    public function testATaskQueryNarrowedByTheFilterKeepsTheRowsBothSelect(): void
    {
        $allocator = new SqlPlaceholderAllocator('mif');
        $prefilter = $this->compiler->compile(['mediainfo:Audio[*].Language=en'], $allocator);
        self::assertNotNull($prefilter);
        $task = new BuiltQuery("SELECT mf.file_path FROM media_files mf WHERE mf.deleted_at IS NULL AND mf.filename LIKE :v1\nORDER BY mf.file_path;", [':v1' => ['file-%', SQLITE3_TEXT]]);
        $narrowed = $prefilter->narrow($task);
        self::assertNotNull($narrowed);

        $expected = array_values(array_intersect($this->rows($task), $this->kept(['mediainfo:Audio[*].Language=en'])));
        self::assertNotSame([], $expected);
        self::assertSame($expected, $this->rows($narrowed));

        $colliding = new BuiltQuery('SELECT file_path FROM media_files WHERE deleted_at IS NULL AND id > :mif1', [':mif1' => [0, SQLITE3_INTEGER]]);
        self::assertNull($prefilter->narrow($colliding), 'A placeholder of one name in both leaves the query alone.');
    }

    /**
     * Runs `$filters` through the compiler and the evaluator. Every file the evaluator passes
     * is kept, and with `$exact` no other file is, beyond the file no scan has read.
     *
     * @param list<string> $filters
     * @return bool Whether any condition compiled.
     */
    private function assertKeepsEveryPass(array $filters, bool $exact): bool
    {
        $prefilter = $this->compiler->compile($filters, new SqlPlaceholderAllocator('mif'));
        $kept = $prefilter === null ? array_keys($this->records) : $this->kept($filters);
        $this->filters = $filters;
        $passed = [];
        foreach (array_keys($this->records) as $path) {
            if ($this->evaluator->passesFilters(new TaskRunFile($path))) {
                $passed[] = $path;
            }
        }

        $label = implode(' and ', $filters);
        self::assertSame([], array_values(array_diff($passed, $kept)), $label . ' keeps every file the evaluator passes.');
        if ($exact && $prefilter !== null && $prefilter->perFile === []) {
            self::assertSame([], array_values(array_diff($kept, $passed, [$this->path('unread.mkv')])), $label . ' keeps no other file.');
        }

        return $prefilter !== null;
    }

    /**
     * @param list<string> $filters
     * @return list<string>
     */
    private function kept(array $filters): array
    {
        $prefilter = $this->compiler->compile($filters, new SqlPlaceholderAllocator('mif'));
        self::assertNotNull($prefilter);

        return $this->rows(new BuiltQuery(
            'SELECT mf.file_path FROM media_files mf WHERE mf.deleted_at IS NULL AND ' . $prefilter->condition->sql . ' ORDER BY mf.file_path',
            $prefilter->condition->bindings,
        ));
    }

    /** @return list<string> */
    private function rows(BuiltQuery $query): array
    {
        $statement = $this->db->prepare($query->sql);
        self::assertNotFalse($statement, $this->db->lastErrorMsg() . "\n" . $query->sql);
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $paths = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['file_path']);
            $paths[] = $row['file_path'];
        }
        sort($paths);

        return $paths;
    }

    /**
     * One file more than the largest pool holds values. Each file has one track of each type,
     * one file has none of a type and every fourth has two. Columns rotate through their
     * kind's pool, so each column holds each value on a first track. Then a file no scan has
     * read and a deleted file.
     */
    private function seedLibrary(): void
    {
        foreach (self::STORED['string'] as $index => $value) {
            if ($value !== null) {
                $this->insert('shared_strings', ['id' => $index + 1, 'kind' => 1, 'hash' => $index + 1, 'value' => $value]);
            }
        }
        $files = max(array_map(count(...), self::STORED)) + 1;
        for ($file = 0; $file < $files; $file++) {
            $id = $this->seedFile('file-' . $file . '.mkv');
            $this->insertTrack('General', $id, 0);
            foreach (['Video' => 0, 'Audio' => 1, 'Text' => 2] as $type => $offset) {
                $count = $file === $offset ? 0 : ($file % 4 === $offset + 1 ? 2 : 1);
                for ($track = 0; $track < $count; $track++) {
                    $this->insertTrack($type, $id, $track);
                }
            }
        }
        $this->seedFile('unread.mkv');
        $deleted = $this->seedFile('deleted.mkv', deleted: true);
        $this->insertTrack('General', $deleted, 0);
        $this->insertTrack('Video', $deleted, 0);
    }

    private function seedFile(string $name, bool $deleted = false): int
    {
        return $this->insert('media_files', [
            'file_path' => $this->path($name),
            'filename' => $name,
            'file_extension' => 'mkv',
            'file_size' => 1000,
            'file_mtime' => 1,
            'created_at' => '2026-11-01 00:00:00',
            ...($deleted ? ['deleted_at' => '2026-11-01 00:00:00'] : []),
        ]);
    }

    private function insertTrack(string $type, int $mediaFileId, int $track): void
    {
        $key = $type . $track;
        $sequence = $this->seeded[$key] = ($this->seeded[$key] ?? -1) + 1;
        $columns = ['media_file_id' => $mediaFileId];
        if ($type === 'General') {
            // A read stamps the version of the rules that worked out its values, so no value waits.
            $columns += ['source_mtime' => 1, 'source_size' => 1000, 'derivation_version' => MediaInfoDerivation::VERSION];
        }
        $position = 0;
        foreach (MediaInfoFieldNames::forGroup(strtolower($type)) as $column) {
            $position++;
            $pool = $column === 'language' ? self::LANGUAGES : self::STORED[self::kindOf($type, $column)];
            $index = ($sequence + $position + $track * 3) % count($pool);
            $value = $pool[$index];
            if ($column === 'language') {
                $columns['language_normalized'] = (new LanguageUtils())->normalizeToIso2(is_string($value) ? $value : null);
            }
            if ($column === 'encoded_library_settings') {
                $columns['encoded_library_settings_id'] = $value === null ? null : $index + 1;
                continue;
            }
            $columns[$column] = $value;
        }
        $this->insert('mediainfo_' . strtolower($type) . '_tracks', $columns);
    }

    /** @param array<string, int|float|string|null> $columns */
    private function insert(string $table, array $columns): int
    {
        $names = array_keys($columns);
        $statement = $this->db->prepare(sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $table,
            implode(', ', array_map(static fn(string $column): string => '"' . $column . '"', $names)),
            implode(', ', array_map(static fn(int $index): string => ':c' . $index, array_keys($names))),
        ));
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach (array_values($columns) as $index => $value) {
            $statement->bindValue(':c' . $index, $value, match (true) {
                $value === null => SQLITE3_NULL,
                is_int($value) => SQLITE3_INTEGER,
                is_float($value) => SQLITE3_FLOAT,
                default => SQLITE3_TEXT,
            });
        }
        self::assertNotFalse($statement->execute(), $this->db->lastErrorMsg());

        return $this->db->lastInsertRowID();
    }

    /** @return array<string, int> */
    private function liveFiles(): array
    {
        $result = $this->db->query('SELECT id, file_path FROM media_files WHERE deleted_at IS NULL ORDER BY file_path');
        self::assertNotFalse($result);
        $files = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['file_path']);
            self::assertIsInt($row['id']);
            $files[$row['file_path']] = $row['id'];
        }

        return $files;
    }

    /** The kind of value the model property behind `$column` holds: string, int, float or bool. */
    private static function kindOf(string $type, string $column): string
    {
        $property = new \ReflectionProperty(self::MODELS[$type], MediaInfoFieldNames::property($column));
        $propertyType = $property->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $propertyType);

        return $propertyType->getName();
    }

    private function path(string $name): string
    {
        return $this->directory . '/library/' . $name;
    }
}
