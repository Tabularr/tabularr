<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\MediaTable\Fields\MediaTableMetadata;
use App\MediaTable\Fields\NumberColumns;
use App\Web\Models\MediaQueryState;
use App\Web\Query\StyleRangeQueryBuilder;
use PHPUnit\Framework\TestCase;

/** The range Suggest reads, on the real schema. Library 1 holds sizes 1 to 100, library 2 a 5000. */
final class StyleRangeQueryBuilderTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        (new CurrentSchema($main, new SchemaDdlOperations($main, self::createStub(LoggerInterface::class))))->create();
        self::assertTrue($this->db->exec('PRAGMA foreign_keys = OFF'));
        $rows = [];
        for ($id = 1; $id <= 100; $id++) {
            $rows[] = "({$id}, 1, '/a{$id}.mkv', 'a{$id}.mkv', 'mkv', {$id}, 0, '2026-01-01', NULL)";
        }
        $rows[] = "(101, 2, '/b.mkv', 'b.mkv', 'mkv', 5000, 0, '2026-01-01', NULL)";
        $rows[] = "(102, 1, '/gone.mkv', 'gone.mkv', 'mkv', 9000, 0, '2026-01-01', '2026-01-02')";
        self::assertTrue($this->db->exec('INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES ' . implode(',', $rows)));
        self::assertTrue($this->db->exec('INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, bit_rate) VALUES (1, 1, 0, 128000), (1, 2, 1, 640000), (2, 1, 0, NULL)'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** Five files of a hundred fall outside at each end. */
    public function testItLeavesFivePercentOutAtEachEnd(): void
    {
        self::assertSame([6.0, 95.0, 100], $this->range(['file.file_size'], [1]));
    }

    /** A file that left the library is not read, and every library is read when none is chosen. */
    public function testItReadsTheLiveFilesOfTheScope(): void
    {
        self::assertSame([5000.0, 5000.0, 1], $this->range(['file.file_size'], [2]));
        self::assertSame([6.0, 96.0, 101], $this->range(['file.file_size']));
    }

    public function testAHiddenLibraryIsLeftOut(): void
    {
        self::assertSame([6.0, 95.0, 100], $this->range(['file.file_size'], [], [2]));
    }

    public function testATrackColumnCountsEachTrackThatHasAValue(): void
    {
        self::assertSame([128000.0, 640000.0, 2], $this->range(['audio.bit_rate']));
    }

    public function testColumnsOfOneUnitAreReadTogether(): void
    {
        self::assertSame([6.0, 95.0, 200], $this->range(['file.file_size', 'file.file_size'], [1]));
    }

    public function testAColumnNoFileHasAnswersNoRange(): void
    {
        self::assertSame([null, null, 0], $this->range(['title.rating_imdb']));
    }

    /** Every number column of the catalog compiles and runs, calculated ones included. */
    public function testEveryNumberColumnRuns(): void
    {
        $read = 0;
        foreach (MediaTableMetadata::filterFields() as $key => $meta) {
            [$source, $field] = explode('.', (string) $key, 2);
            if (NumberColumns::unit($source, $field) === null) {
                continue;
            }
            $this->range([(string) $key]);
            $read++;
        }
        self::assertGreaterThan(150, $read);
    }

    /**
     * @param non-empty-list<string> $keys
     * @param list<int> $libraries
     * @param list<int> $hidden
     * @return array{0: float|null, 1: float|null, 2: int}
     */
    private function range(array $keys, array $libraries = [], array $hidden = []): array
    {
        $state = new MediaQueryState();
        $state->activeLibraryIds = $libraries;
        $state->hiddenLibraryIds = $hidden;
        $columns = array_map(static function (string $key): array {
            [$source, $field] = explode('.', $key, 2);

            return ['source' => $source, 'field' => $field];
        }, $keys);
        $query = (new StyleRangeQueryBuilder())->build($state, $columns);
        self::assertSame([], $query->bindings);
        $result = $this->db->query($query->sql);
        self::assertNotFalse($result, implode(', ', $keys) . ': ' . $this->db->lastErrorMsg());
        /** @var array{low: float|null, high: float|null, total: int}|false $row */
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertNotFalse($row);
        $result->finalize();

        return [$row['low'], $row['high'], $row['total']];
    }
}
