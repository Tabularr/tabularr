<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Query;

use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteStatement;
use App\Core\Utils\RowCast;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FlatSortPlanBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Orders real files by their video, audio and subtitle tracks in folder and flat views. */
final class MultiTrackSortOrderingTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private const string FOLDER = '/media/Series/Show/Season 01';

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->seedFolder();
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /**
     * Each case lists filenames in the order the sort returns them. Files with equal tracks
     * keep filename order in both directions, and a file with no tracks sorts as empty.
     *
     * @param list<string> $expected
     */
    #[DataProvider('folderOrderProvider')]
    public function testFolderSliceOrdersByTracks(string $sort, string $direction, array $expected): void
    {
        self::assertSame($expected, $this->folderFilenames($sort, $direction));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function folderOrderProvider(): iterable
    {
        yield 'language asc' => ['audio.language', 'asc', ['e.mkv', 'b.mkv', 'd.mkv', 'a.mkv', 'c.mkv']];
        yield 'language desc' => ['audio.language', 'desc', ['c.mkv', 'a.mkv', 'b.mkv', 'd.mkv', 'e.mkv']];
        // Joined text would put 10 before 2 and 6.
        yield 'channels asc' => ['audio.channels', 'asc', ['e.mkv', 'b.mkv', 'd.mkv', 'a.mkv', 'c.mkv']];
        yield 'channels desc' => ['audio.channels', 'desc', ['a.mkv', 'c.mkv', 'b.mkv', 'd.mkv', 'e.mkv']];
        yield 'subtitle title asc' => ['text.title', 'asc', ['e.mkv', 'b.mkv', 'd.mkv', 'c.mkv', 'a.mkv']];
        yield 'resolution asc' => ['video.resolution', 'asc', ['e.mkv', 'c.mkv', 'a.mkv', 'b.mkv', 'd.mkv']];
        yield 'resolution desc' => ['video.resolution', 'desc', ['b.mkv', 'd.mkv', 'a.mkv', 'c.mkv', 'e.mkv']];
    }

    /** The flat view orders by the same tracks, through the ORDER BY rather than a sort plan. */
    public function testFlatViewOrdersByTracks(): void
    {
        $state = $this->state('flat', 'audio.language', 'asc');
        self::assertNull(FlatSortPlanBuilder::buildFlatSortPlan($state));

        $query = (new MediaTableQueryBuilder())->buildDataQuery($state, ['file.filename', 'audio.language']);

        self::assertSame(['e.mkv', 'b.mkv', 'd.mkv', 'a.mkv', 'c.mkv'], $this->filenames($query->sql, $query->bindings));
    }

    /** @return list<string> */
    private function folderFilenames(string $sort, string $direction): array
    {
        $template = (new MediaTableQueryBuilder())->buildFolderSliceQuery(
            $this->state('folder', $sort, $direction),
            ['file.filename'],
        );
        $query = $template->forDirectory(self::FOLDER, 0, 10);

        return $this->filenames($query->sql, $query->bindings);
    }

    private function state(string $view, string $sort, string $direction): MediaQueryState
    {
        return MediaQueryState::fromRequest(new Request('GET', '/', [
            'sort' => $sort, 'dir' => $direction, 'view' => $view, 'per_page' => '50',
        ]));
    }

    /**
     * Five files in one folder. Files b and d share every track, so they tie on each sort.
     * File e has no tracks at all.
     */
    private function seedFolder(): void
    {
        $audio = [
            'a' => [['ja', 10]],
            'b' => [['en', 2], ['ja', 6]],
            'c' => [['ja', 10], ['en', 2]],
            'd' => [['en', 2], ['ja', 6]],
        ];
        $subtitles = ['a' => ['Signs'], 'b' => ['English'], 'c' => ['Full'], 'd' => ['English']];
        $video = ['a' => [1920, 1080], 'b' => [3840, 2160], 'c' => [1280, 720], 'd' => [3840, 2160]];

        foreach (['d', 'c', 'e', 'b', 'a'] as $index => $name) {
            $fileId = $index + 1;
            $this->insert('media_files', [
                'id' => $fileId,
                'file_path' => self::FOLDER . '/' . $name . '.mkv',
                'filename' => $name . '.mkv',
                'file_extension' => 'mkv',
                'file_size' => 100,
                'file_mtime' => 1,
                'created_at' => '2026-10-01 00:00:00',
            ]);
            foreach ($audio[$name] ?? [] as $order => [$language, $channels]) {
                $this->insert('mediainfo_audio_tracks', [
                    'media_file_id' => $fileId, 'stream_order' => $order + 1, 'language' => $language, 'channels' => $channels,
                ]);
            }
            foreach ($subtitles[$name] ?? [] as $order => $title) {
                $this->insert('mediainfo_text_tracks', ['media_file_id' => $fileId, 'stream_order' => $order + 5, 'title' => $title]);
            }
            if (isset($video[$name])) {
                $this->insert('mediainfo_video_tracks', [
                    'media_file_id' => $fileId, 'stream_order' => 0, 'width' => $video[$name][0], 'height' => $video[$name][1],
                ]);
            }
        }
    }

    /** @param array<string, scalar|null> $row */
    private function insert(string $table, array $row): void
    {
        $names = array_keys($row);
        $statement = $this->prepare('INSERT INTO "' . $table . '" ("' . implode('", "', $names) . '") VALUES ('
            . implode(', ', array_map(static fn(string $name): string => ':' . $name, $names)) . ')');
        foreach ($row as $name => $value) {
            $statement->bindValue(':' . $name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $this->execute($statement)->finalize();
        $statement->close();
    }

    /**
     * @param array<string, array{mixed, int}> $bindings
     * @return list<string>
     */
    private function filenames(string $sql, array $bindings): array
    {
        $statement = $this->prepare($sql);
        foreach ($bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $this->execute($statement);
        $filenames = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $filenames[] = RowCast::string($row['filename']);
        }
        $result->finalize();
        $statement->close();

        return $filenames;
    }

    private function prepare(string $sql): SqliteStatement
    {
        $statement = $this->db->prepare($sql);
        if ($statement === false) {
            $this->logger->error($this->db->lastErrorMsg());
            self::fail($this->db->lastErrorMsg());
        }

        return $statement;
    }

    private function execute(SqliteStatement $statement): SqliteResultSet
    {
        $result = $statement->execute();
        if ($result === false) {
            self::fail($this->db->lastErrorMsg());
        }

        return $result;
    }
}
