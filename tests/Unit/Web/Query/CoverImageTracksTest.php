<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Video section's filters and cells read the main video stream and never a cover image stored
 * as a video track, so 4K Highlight and Height Colors, which style the Width and Height cells, and
 * every filter on the video agree with the Resolution column, on the real schema.
 *
 * | file | video tracks, in stream order |
 * |------|-------------------------------|
 * | 1 | 1920x1080 HEVC, then a 3840x2160 PNG cover |
 * | 2 | 1920x1080 HEVC, then a 3840x2160 cover MediaInfo reports as HEVC, whose MIME type is an image's |
 * | 3 | 3840x2160 HEVC |
 */
final class CoverImageTracksTest extends TestCase
{
    private SqliteConnection $db;
    private MainDatabase $main;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $db = $this->db;
        $this->main = new class ($db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, self::createStub(LoggerInterface::class))))->create();
        $now = '2026-12-08 00:00:00';
        $this->exec("INSERT INTO libraries (id, name, created_at, updated_at) VALUES (1, 'Series', '{$now}', '{$now}')");
        foreach ([1, 2, 3] as $id) {
            $this->exec("INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, 1, '/Series/{$id}.mkv', '{$id}.mkv', 'mkv', 100, 1700000000, '{$now}')");
        }
        $this->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) SELECT id, 1, 1 FROM media_files');
        $this->exec(
            "INSERT INTO mediainfo_video_tracks (media_file_id, stream_order, stream_kind_order, width, height, frame_rate, frame_count, format, extra_json) VALUES
                (1, 0, 0, 1920, 1080, 23.976, 34000, 'HEVC', NULL), (1, 3, 1, 3840, 2160, NULL, NULL, 'PNG', NULL),
                (2, 0, 0, 1920, 1080, 23.976, 34000, 'HEVC', NULL), (2, 3, 1, 3840, 2160, NULL, NULL, 'HEVC', '{\"MIMETYPE\":\"image/png\"}'),
                (3, 0, 0, 3840, 2160, 23.976, 34000, 'HEVC', NULL)",
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Each filter finds only the file whose video is 4K, so a cover image of 4K size marks nothing.
     *
     * @param list<string> $values
     * @param list<int> $expected
     */
    #[DataProvider('filtersOnTheVideo')]
    public function testAFilterOnTheVideoNeverReadsACoverImage(string $field, string $operator, array $values, int|string|null $track, array $expected): void
    {
        self::assertSame($expected, $this->idsFor($field, $operator, $values, $track));
    }

    /** @return iterable<string, array{string, string, list<string>, int|string|null, list<int>}> */
    public static function filtersOnTheVideo(): iterable
    {
        yield '4K Highlight, a width of at least 3840' => ['width', 'gte', ['3840'], null, [3]];
        yield 'Height Colors, a height of at least 2160' => ['height', 'gte', ['2160'], null, [3]];
        yield 'a resolution of 4K' => ['resolution', 'eq', ['4K'], null, [3]];
        yield 'a resolution of 1080p' => ['resolution', 'eq', ['1080p'], null, [1, 2]];
        yield 'a PNG video track' => ['format', 'eq', ['PNG'], null, []];
        yield 'the last video track is 4K wide' => ['width', 'gte', ['3840'], 'last', [3]];
        yield 'a second video track' => ['width', 'gte', ['1'], 2, []];
    }

    /** Max Video Height, a calculated column of the Video group, reads the video and no cover image. */
    public function testMaxVideoHeightReadsTheVideo(): void
    {
        $sql = 'SELECT mf.id, ' . CalculatedFieldCatalog::expression('calc_video', 'max_height') . ' AS h FROM media_files mf WHERE mf.id IN (1, 2, 3) ORDER BY mf.id';
        $result = (new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class)))->fetchAll($sql, [], 'max video height', 'Test');

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([1080, 1080, 2160], array_map(static fn(array $row): int => RowCast::int($row['h'] ?? null), $result->getValue()));
    }

    /** The Width and Height cells a style reads hold the video's size alone. */
    public function testTheCellsAStyleReadsHoldTheVideoAlone(): void
    {
        $repository = new MediaRowEnrichmentRepository($this->main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());

        $result = $repository->fetchMultiTrackColumns('video', 'mediainfo_video_tracks', ['width', 'height'], [1, 2, 3]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $cells = [];
        foreach ($result->getValue() as $fileId => $tracks) {
            foreach ($tracks as $track) {
                $cells[$fileId][] = RowCast::int($track['width'] ?? null) . 'x' . RowCast::int($track['height'] ?? null);
            }
        }
        self::assertSame([1 => ['1920x1080'], 2 => ['1920x1080'], 3 => ['3840x2160']], $cells);
    }

    /**
     * @param list<string> $values
     * @return list<int>
     */
    private function idsFor(string $field, string $operator, array $values, int|string|null $track): array
    {
        $rule = ['source' => 'video', 'field' => $field, 'operator' => $operator, 'values' => $values, 'connector' => 'and', 'enabled' => true];
        if ($track !== null) {
            $rule['track'] = $track;
        }
        $state = new MediaQueryState();
        $state->q = '';
        $state->type = 'all';
        $state->sort = 'created_at';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 1000;
        $state->view = 'flat';
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->filterPresetId = null;
        $state->columnPresetId = null;
        $state->mode = 'paged';
        $state->filterRules = [$rule];
        $query = (new MediaTableQueryBuilder())->buildAllIdsQuery($state);
        $result = (new SqliteStatementRunner($this->db, self::createStub(LoggerInterface::class)))->fetchAll($query->sql, $query->bindings, 'cover image filter', 'Test');
        self::assertTrue($result->isSuccess(), $result->getMessage() . "\n" . $query->sql);
        $ids = array_map(static fn(array $row): int => RowCast::int($row['id'] ?? null), $result->getValue());
        sort($ids);

        return $ids;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), 'Fixture statement failed: ' . $this->db->lastErrorMsg());
    }
}
