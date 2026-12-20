<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Config\Config;
use App\Core\Database\BuiltQuery;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Identity\SameIdentitySql;
use App\Library\Restore\TrashSourceResolver;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use App\Web\Models\MediaQueryState;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FileHistoryRepository;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\IdentityLibrary;
use Tests\Support\Files\FixedWritePolicy;

/**
 * The calculated fields that tell what one file is, over a library with a file of every kind, and
 * that the two ways a rollup is read, for the library and for a page, agree on each of its files.
 */
final class FileIdentityFieldsTest extends TestCase
{
    private IdentityLibrary $library;

    protected function setUp(): void
    {
        $this->library = IdentityLibrary::build(self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->library->db->close();
    }

    public function testEpisodesInFileCountsTheEpisodesAndTracksOfTheFilesOwnLine(): void
    {
        $this->assertValues('calc_file.entry_count', [
            'Show - S01E01 - 1080p.mkv'            => 1,
            'Show - S01E01 - 1080p.en.srt'         => 1,
            'Show - S01E01.de.srt'                 => 1,
            'Show - S01E02-E03 - 1080p.mkv'        => 2,
            'Show - S01E02-E03 - 720p.mkv'         => 2,
            'Show - S01E02-E03 - 1080p.en.srt'     => 2,
            'Show - S01E04E06.mkv'                 => 2,
            'Show - S01E24-S02E01.mkv'             => 2,
            'Show - S01E07 - part1.mkv'            => 1,
            '1-01.flac'                            => 1,
            'Album.flac'                           => 6,
            // A film, an extra, a picture, and a video no name identified hold none to count.
            'Film all.mkv'                         => null,
            'Film-trailer.mkv'                     => null,
            'poster.jpg'                           => null,
            'cover.jpg'                            => null,
            'unknown one.mkv'                      => null,
            'new.mkv'                              => null,
        ]);
        self::assertSame(
            ['Album.flac', 'Show - S01E02-E03 - 1080p.en.srt', 'Show - S01E02-E03 - 1080p.mkv', 'Show - S01E02-E03 - 720p.mkv', 'Show - S01E03-E02.mkv', 'Show - S01E04E06.mkv', 'Show - S01E24-S02E01.mkv'],
            $this->found('calc_file', 'entry_count', 'gt', '1'),
        );
        self::assertContains('Film all.mkv', $this->found('calc_file', 'entry_count', 'is_null', ''));
        self::assertSame('Album.flac', $this->sorted('calc_file.entry_count', 'desc')[0]);
    }

    public function testFileVersionsCountsTheContentsOfEachPast(): void
    {
        foreach (IdentityLibrary::pasts() as $name => [, $versions]) {
            self::assertSame($versions, $this->values('calc_file.version_count')[$this->library->files[$name]], $name);
        }
        $this->assertValues('calc_file.version_count', [
            'followed.mkv'            => 2,
            'followed.sdh.en.srt'     => 3,
            'Show - S01E01 - 720p.mkv' => 1,
            'new.mkv'                 => 1,
        ]);
        self::assertSame(['converted and upgraded.mkv'], $this->found('calc_file', 'version_count', 'gt', '2', ['release B.mkv' => 'converted and upgraded.mkv', 'followed.sdh.en.srt' => null]));
        self::assertSame([], $this->found('calc_file', 'version_count', 'is_null', ''));
        self::assertContains($this->sorted('calc_file.version_count', 'desc')[0], ['release B.mkv', 'followed.sdh.en.srt']);
    }

    /** The History dialog of every file on the disk numbers as many versions as the field counts. */
    public function testTheHistoryDialogCountsTheSameVersions(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $runners = new SqliteRunnerFactory();
        $history = new FileHistoryRepository(new SystemMonotonicClock(), $this->library->database, $logger, $runners, new FileHistoryIdentities($this->library->database, $logger, $runners));
        $presenter = $this->presenter();
        $values = $this->values('calc_file.version_count');
        self::assertGreaterThan(40, count($values));
        foreach ($values as $id => $versions) {
            $read = $history->fetchFileHistoryByMediaFileId($id);
            self::assertTrue($read->isSuccess(), $read->getMessage());
            /** @var array{files: list<array{id: int, deleted_at: string|null, filename: string, file_extension: string, file_size: int, file_mtime: string, created_at: string, deleted_reason: string|null}>, task_rows: array{}, selected_media_file_id: int, scope_path: string, media_item_id: int} $payload */
            $payload = $read->getValue();
            $view = $presenter->buildFileHistoryViewModel($payload);
            self::assertSame($versions, $view['file_count'], $this->nameOf($id));
        }
    }

    public function testPartNumberTellsAPartFromAWholeFile(): void
    {
        $this->assertValues('calc_file.part_number', [
            'Show - S01E07 - part1.mkv'    => 1,
            'Show - S01E07 - part1.en.srt' => 1,
            'Show - S01E07 - part2.mkv'    => 2,
            'Show - S01E07 - part2.en.srt' => 2,
            // A whole copy beside the parts, whose name is as long as theirs.
            'Show - S01E07 - 1080p.mkv'    => null,
            'Film cd1.mkv'                 => 1,
            'Film cd1.en.srt'              => 1,
            'Film cd2.mkv'                 => 2,
            'Film all.mkv'                 => null,
            'Film-trailer.mkv'             => null,
            'poster.jpg'                   => null,
            // Nothing tells a first part whose other parts are gone from a whole file.
            'Left cd1.mkv'                 => null,
            'Alone cd2.mkv'                => 2,
            'Show - S01E01 - 1080p.mkv'    => null,
            'new.mkv'                      => null,
        ]);
        self::assertSame(['Film cd1.en.srt', 'Film cd1.mkv', 'Show - S01E07 - part1.en.srt', 'Show - S01E07 - part1.mkv'], $this->found('calc_file', 'part_number', 'eq', '1'));
        self::assertCount(8, $this->found('calc_file', 'part_number', 'is_not_null', ''));
    }

    public function testBelongsToVideoNamesTheVideoASideFileFollows(): void
    {
        $this->assertValues('calc_file.video_filename', [
            'Show - S01E01 - 1080p.en.srt'     => 'Show - S01E01 - 1080p.mkv',
            'Show - S01E01 - 1080p.nfo'        => 'Show - S01E01 - 1080p.mkv',
            'Show - S01E02-E03 - 1080p.en.srt' => 'Show - S01E02-E03 - 1080p.mkv',
            'Film cd1.en.srt'                  => 'Film cd1.mkv',
            'unknown one.en.srt'               => 'unknown one.mkv',
            // The video's name now, whatever it was when the side file came.
            'followed.sdh.en.srt'              => 'followed.mkv',
            // A subtitle no video is named in, one whose video is gone, a picture, and a video.
            'Show - S01E01.de.srt'             => null,
            'Show - S01E08.en.srt'             => null,
            'poster.jpg'                       => null,
            'Show - S01E01 - 1080p.mkv'        => null,
        ]);
        self::assertSame(['Show - S01E01 - 1080p.en.srt', 'Show - S01E01 - 1080p.nfo'], $this->found('calc_file', 'video_filename', 'contains', 's01e01'));
        self::assertSame(['Film cd1.en.srt'], $this->found('calc_file', 'video_filename', 'starts_with', 'Film'));
        self::assertSame(['Film cd1.en.srt'], $this->found('calc_file', 'video_filename', 'eq', 'Film cd1.mkv'));
        $stray = [
            ['source' => 'calc_file', 'field' => 'video_filename', 'operator' => 'is_null', 'values' => [], 'connector' => 'and'],
            ['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['srt'], 'connector' => 'and'],
        ];
        self::assertSame(['Show - S01E01.de.srt', 'Show - S01E08.en.srt'], $this->names($this->rows((new MediaTableQueryBuilder())->buildDataQuery(MediaQueryState::forFilterRules($stray), ['file.filename']))));
    }

    /** A page's rollup, which reads a few files another way, gives each file the library's value. */
    public function testAPageGivesTheLibrarysValues(): void
    {
        $builder = new MediaTableQueryBuilder();
        $read = 0;
        foreach (array_keys(CalculatedFieldCatalog::subgroups()) as $source) {
            foreach (array_keys(CalculatedFieldCatalog::fieldsForSource($source)) as $field) {
                if (CalculatedFieldCatalog::derivedTablesFor($source, $field) === []) {
                    continue;
                }
                $key = $source . '.' . $field;
                $library = $this->values($key);
                $page = $this->rows($builder->buildTemplateFieldValuesQuery(array_keys($library), [$key]));
                $values = [];
                foreach ($page as $row) {
                    $values[RowCast::int($row['id'] ?? $row['media_file_id'] ?? null)] = $row[self::rowKey($key)] ?? null;
                }
                ksort($library);
                ksort($values);
                self::assertSame($library, $values, $key);
                $read++;
            }
        }
        self::assertGreaterThan(25, $read);
    }

    /** The key a whole library is grouped by joins the lines {@see SameIdentitySql::itemIds()} finds for one line. */
    public function testTheKeyOfALineJoinsTheLinesOfItsIdentity(): void
    {
        $searched = $this->rows(new BuiltQuery('SELECT i.id AS id, (SELECT group_concat(id) FROM (SELECT o.id AS id FROM media_items o WHERE o.id IN (' . SameIdentitySql::itemIds('i')->sql . ') ORDER BY o.id)) AS lines FROM media_items i', []));
        $keyed = $this->rows(new BuiltQuery('SELECT k.id AS id, (SELECT group_concat(id) FROM (SELECT o.id AS id FROM (' . SameIdentitySql::keyedItems()->sql . ') o WHERE o.title_id = k.title_id AND o.identity_key IS k.identity_key ORDER BY o.id)) AS lines FROM (' . SameIdentitySql::keyedItems()->sql . ') k', []));

        self::assertGreaterThan(50, count($searched));
        self::assertSame(array_column($searched, 'lines', 'id'), array_column($keyed, 'lines', 'id'));
    }

    /** @param array<string, int|string|null> $expected The value of each file, by its name. */
    private function assertValues(string $key, array $expected): void
    {
        $values = $this->values($key);
        $read = [];
        foreach (array_keys($expected) as $name) {
            $read[$name] = $values[$this->library->files[$name]];
        }
        self::assertSame($expected, $read);
    }

    /** @return array<int, mixed> The value of every file on the disk, by its id, as a column reads it. */
    private function values(string $key): array
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->perPage = null;

        $values = [];
        foreach ($this->rows((new MediaTableQueryBuilder())->buildDataQuery($state, [$key])) as $row) {
            $values[RowCast::int($row['id'] ?? null)] = $row[self::rowKey($key)] ?? null;
        }

        return $values;
    }

    /**
     * @param array<string, string|null> $renamed Names to give another way, or to leave out.
     * @return list<string> The names of the files a rule finds.
     */
    private function found(string $source, string $field, string $operator, string $value, array $renamed = []): array
    {
        $rule = ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $value === '' ? [] : [$value], 'connector' => 'and'];
        $names = $this->names($this->rows((new MediaTableQueryBuilder())->buildDataQuery(MediaQueryState::forFilterRules([$rule]), ['file.filename'])));

        return array_values(array_filter(array_map(static fn(string $name): ?string => array_key_exists($name, $renamed) ? $renamed[$name] : $name, $names), is_string(...)));
    }

    /** @return list<string> The names of the files in the order of a column. */
    private function sorted(string $key, string $direction): array
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->sort = $key;
        $state->dir = $direction;

        return array_map(static fn(array $row): string => RowCast::string($row['filename'] ?? null), $this->rows((new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename'])));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function names(array $rows): array
    {
        $names = array_map(static fn(array $row): string => RowCast::string($row['filename'] ?? null), $rows);
        sort($names);

        return $names;
    }

    private function nameOf(int $id): string
    {
        return (string) array_search($id, $this->library->files, true);
    }

    private static function rowKey(string $key): string
    {
        return 'col_' . str_replace('.', '_', $key);
    }

    /** @return list<array<string, mixed>> */
    private function rows(BuiltQuery $query): array
    {
        $result = (new SqliteStatementRunner($this->library->db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'file identity', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $query->sql);

        return array_map(Cast::toStringKeyedArray(...), $result->getValue());
    }

    private function presenter(): MediaHistoryPresenter
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(
            static fn(string $key): string => $key === 'general.timezone' ? 'UTC' : \App\Config\SettingsRegistry::defaultFor($key),
        );
        $reverter = self::createStub(TrackPropertyReverter::class);
        $reverter->method('check')->willReturn(TrackRevertCheck::none());

        return new MediaHistoryPresenter(
            self::createStub(ViewRenderer::class),
            new ByteFormatter(),
            new TaskRegistry(),
            new DateFormatterFactory($config, new \App\Config\Automatic\AutomaticSettings()),
            new TrashSourceResolver(self::createStub(LoggerInterface::class), \Tests\Support\TrashLocationsFactory::forConfig($config)),
            FixedWritePolicy::readAndWrite(),
            $reverter,
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }
}
