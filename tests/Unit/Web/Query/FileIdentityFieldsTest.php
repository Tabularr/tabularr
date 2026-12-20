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
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\SameIdentitySql;
use App\Library\Restore\TrashSourceResolver;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\TrackEdit\TrackRevertCheck;
use App\Web\Models\MediaQueryState;
use App\Web\Presenters\MediaHistoryPresenter;
use App\Web\Query\FolderColumnValues;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TitleColumnValues;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FileHistoryRepository;
use App\Web\Repositories\TitleDetailsRepository;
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

    /** A file of several episodes of one season adds its size once, and a file of two seasons adds it to both. */
    public function testASeasonAddsEachOfItsFilesOnce(): void
    {
        $sizes = [];
        foreach ($this->rows(new BuiltQuery('SELECT filename, file_size FROM media_files WHERE deleted_at IS NULL', [])) as $row) {
            $sizes[RowCast::string($row['filename'])] = RowCast::int($row['file_size']);
        }
        $videos = [
            'Show - S01E01 - 1080p.mkv', 'Show - S01E01 - 720p.mkv', 'Show - S01E02-E03 - 1080p.mkv', 'Show - S01E02-E03 - 720p.mkv', 'Show - S01E03-E02.mkv',
            'Show - S01E02.mkv', 'Show - S01E04E06.mkv', 'Show - S01E24-S02E01.mkv', 'Show - S01E07 - part1.mkv', 'Show - S01E07 - part2.mkv', 'Show - S01E07 - 1080p.mkv',
        ];
        $side = [
            'Show - S01E01 - 1080p.en.srt', 'Show - S01E01 - 1080p.nfo', 'Show - S01E01.de.srt', 'Show - S01E02-E03 - 1080p.en.srt',
            'Show - S01E07 - part1.en.srt', 'Show - S01E07 - part2.en.srt', 'Show - S01E08.en.srt',
        ];
        $videoSize = $this->sizeOf($sizes, $videos);

        $this->assertValues('calc_volume.file_count', ['Show - S01E01 - 1080p.mkv' => 18, 'Show - S01E02-E03 - 1080p.mkv' => 18, 'Album.flac' => 4]);
        $this->assertValues('calc_volume.total_file_size', ['Show - S01E01 - 1080p.mkv' => $videoSize + $this->sizeOf($sizes, $side), 'Album.flac' => $this->sizeOf($sizes, ['1-01.flac', '1-01.mp3', '1-02.flac', 'Album.flac'])]);
        $this->assertValues('calc_volume.avg_file_size', ['Show - S01E01 - 1080p.mkv' => $videoSize / count($videos)]);
        $size = $sizes['Show - S01E04E06.mkv'];
        $this->assertValues('calc_volume.file_size_deviation_pct', ['Show - S01E04E06.mkv' => ($size - $videoSize / 11) * 100.0 / ($videoSize / 11)]);

        $this->readTracks(['Show - S01E01 - 1080p.mkv' => [10.0, 1000], 'Show - S01E02-E03 - 1080p.mkv' => [40.0, 4000]]);
        $this->assertValues('calc_volume.avg_duration', ['Show - S01E01 - 1080p.mkv' => 25.0]);
        $this->assertValues('calc_volume.avg_bit_rate', ['Show - S01E01 - 1080p.mkv' => 2500.0]);
    }

    /**
     * Each episode's time counts once, by its longest copy, and a file of several episodes gives each of
     * them an equal share of its time, so a double beside the files of its episodes is not added again.
     */
    public function testATitlesTimeAddsEachEpisodeOnce(): void
    {
        $this->readTracks([
            // Two copies of one episode, of which the longer counts.
            'Show - S01E01 - 1080p.mkv' => [100.0, 1], 'Show - S01E01 - 720p.mkv' => [90.0, 1],
            // Doubles of 2 and 3 beside a file of 2, where 2 is longest alone and 3 in the longer double.
            'Show - S01E02-E03 - 1080p.mkv' => [60.0, 1], 'Show - S01E02-E03 - 720p.mkv' => [50.0, 1], 'Show - S01E02.mkv' => [35.0, 1],
            'Show - S01E04E06.mkv' => [80.0, 1],
            // Two parts, which add up, and a file no episode was found for.
            'Show - S01E07 - part1.mkv' => [20.0, 1], 'Show - S01E07 - part2.mkv' => [25.0, 1],
            'unknown one.mkv' => [7.0, 1],
            // A trailer is no time of the film, and its parts add up.
            'Film cd1.mkv' => [40.0, 1], 'Film cd2.mkv' => [41.0, 1], 'Film-trailer.mkv' => [3.0, 1],
            // An album in one file beside two of its songs.
            'Album.flac' => [600.0, 1], '1-01.flac' => [101.5, 1], '1-01.mp3' => [99.0, 1], '1-02.flac' => [98.0, 1],
        ]);
        $expected = [
            'Show - S01E01 - 1080p.mkv' => 100.0 + 35.0 + 30.0 + 80.0 + 45.0 + 7.0,
            'Film cd1.mkv'              => 81.0,
            'Album.flac'                => 601.5,
        ];

        $this->assertValues('calc_title.total_duration', $expected);
        // The Posters view reads the same number for each title at once.
        $titles = array_column($this->rows(new BuiltQuery((string) TitleColumnValues::sql('calc_title.total_duration', '(' . TitleColumnValues::countedFilesSql() . ')'), [])), 'v', 'id');
        foreach ($expected as $name => $seconds) {
            $title = Cast::toInt($this->library->db->querySingle('SELECT i.media_title_id FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.id = ' . $this->library->files[$name]));
            self::assertSame($seconds, $titles[$title] ?? null, $name);
            // A folder of Folder view that holds the whole title gives the same number, without the video
            // no name identified, which a folder counts as an extra, and lists each file once.
            $listed = 'SELECT f.id, f.media_item_id AS item, 1 AS d, f.file_size AS size, f.file_extension FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL AND i.media_title_id = ' . $title;
            self::assertSame(
                [['d' => 1, 'cnt' => $this->library->db->querySingle("SELECT COUNT(*) FROM ($listed)"), 'v' => $seconds - ($name === 'Show - S01E01 - 1080p.mkv' ? 7.0 : 0.0)]],
                $this->rows(new BuiltQuery(FolderColumnValues::sql('general.duration', $listed, true), [])),
                $name,
            );
            // And so does the page of the title.
            self::assertSame($seconds, $this->titleRuntime($title), $name);
        }
    }

    /** What a title has a file of now: not an episode whose file is gone, nor a picture or a subtitle. */
    public function testATitlesItemsAreTheOnesWithAFile(): void
    {
        $this->assertValues('calc_title.item_count', [
            // Episodes 1, 2, 3, 4, 6, and 24, season 2's first, the two parts of 7, and two videos no name identified.
            'Show - S01E01 - 1080p.mkv' => 11,
            // Two parts and a trailer, a part alone, and a part whose other part is gone.
            'Film cd1.mkv'              => 3,
            'Alone cd2.mkv'             => 1,
            'Left cd1.mkv'              => 1,
            'never replaced.mkv'        => 1,
            // Six songs, whichever files hold them, and no cover.
            'Album.flac'                => 6,
        ]);
    }

    /** A file of several episodes counts the files of all of them, each once. */
    public function testAFileOfSeveralEpisodesCountsTheFilesOfAllOfThem(): void
    {
        $files = [
            'Show - S01E01 - 1080p.mkv'        => [5, 2, 1],
            'Show - S01E02.mkv'                => [5, 4, 3],
            'Show - S01E02-E03 - 1080p.mkv'    => [5, 4, 3],
            'Show - S01E02-E03 - 1080p.en.srt' => [5, 4, 3],
            // Its first episode is the third, which the file of the second alone does not hold.
            'Show - S01E03-E02.mkv'            => [5, 4, 3],
            'Show - S01E04E06.mkv'             => [1, 1, 1],
            'Show - S01E24-S02E01.mkv'         => [1, 1, 1],
            '1-02.flac'                        => [2, 2, 2],
            'Album.flac'                       => [4, 4, 3],
            'Film cd1.mkv'                     => [0, 0, 0],
        ];
        foreach (['calc_entry.file_count', 'calc_entry.media_file_count', 'calc_entry.item_count'] as $column => $key) {
            $this->assertValues($key, array_map(static fn(array $counts): int => $counts[$column], $files));
        }
        self::assertContains('Album.flac', $this->found('calc_entry', 'file_count', 'eq', '4'));
        self::assertNotContains('Album.flac', $this->found('calc_entry', 'file_count', 'eq', '3'));
        self::assertSame(5, $this->values('calc_entry.file_count')[$this->library->files[$this->sorted('calc_entry.file_count', 'desc')[0]]]);
    }

    /**
     * @param array<string, int> $sizes
     * @param list<string> $names
     */
    private function sizeOf(array $sizes, array $names): int
    {
        return array_sum(array_map(static fn(string $name): int => $sizes[$name], $names));
    }

    private function titleRuntime(int $titleId): float
    {
        $summary = new TitleDetailsRepository($this->library->database, self::createStub(LoggerInterface::class), new SqliteRunnerFactory())->fetchSummary($titleId);
        self::assertTrue($summary->isSuccess(), $summary->getMessage());

        return $summary->getValue()->totalDuration;
    }

    /** @param array<string, array{float, int}> $read The seconds and the bit rate MediaInfo read of each file. */
    private function readTracks(array $read): void
    {
        foreach ($read as $name => [$seconds, $bitRate]) {
            self::assertTrue($this->library->db->exec('INSERT INTO mediainfo_general_tracks (media_file_id, duration, overall_bit_rate, source_mtime, source_size) VALUES (' . $this->library->files[$name] . ", $seconds, $bitRate, 1, 1)"), $this->library->db->lastErrorMsg());
        }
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

    /** @param array<string, int|float|string|null> $expected The value of each file, by its name. */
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

    /** What {@see \App\Library\Files\MediaFileRepository::findLiveFilesOfIdentity()} gives for a file: every file that holds one of its episodes. */
    public function testTheOtherFilesOfAFileHoldAnyOfItsEpisodes(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $repository = new MediaFileRepository($this->library->database, $logger, new SqliteRunnerFactory());
        foreach ([
            'Show - S01E02.mkv' => ['Show - S01E02-E03 - 1080p.en.srt' => 1, 'Show - S01E02-E03 - 1080p.mkv' => 1, 'Show - S01E02-E03 - 720p.mkv' => 1, 'Show - S01E02.mkv' => 1, 'Show - S01E03-E02.mkv' => 1],
            'Show - S01E03-E02.mkv' => ['Show - S01E02-E03 - 1080p.en.srt' => 2, 'Show - S01E02-E03 - 1080p.mkv' => 2, 'Show - S01E02-E03 - 720p.mkv' => 2, 'Show - S01E02.mkv' => 1, 'Show - S01E03-E02.mkv' => 2],
            'Show - S01E07 - part2.mkv' => ['Show - S01E07 - part2.en.srt' => 1, 'Show - S01E07 - part2.mkv' => 1],
            'Film cd2.mkv' => ['Film cd2.mkv' => 0],
            '1-02.flac' => ['1-02.flac' => 1, 'Album.flac' => 1],
        ] as $name => $expected) {
            $item = $this->library->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $this->library->files[$name]);
            self::assertIsInt($item);
            $read = $repository->findLiveFilesOfIdentity($item);
            self::assertTrue($read->isSuccess(), $read->getMessage());
            $found = [];
            foreach ($read->getValue() as $file) {
                $found[basename($file['file_path'])] = count($file['entry_ids']);
            }
            ksort($found);
            self::assertSame($expected, $found, $name);
        }
    }
}
