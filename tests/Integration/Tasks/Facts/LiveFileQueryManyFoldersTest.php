<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Facts;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
use App\Tasks\Facts\LiveFileQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/**
 * A run on many folders that are not all the folders of one parent reads the library with every
 * folder in its scope. SQLite refuses a chain of about 330 folder conditions joined by OR as an
 * expression tree too large, so such a run found no files when it filtered by MediaInfo.
 */
final class LiveFileQueryManyFoldersTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $files = [
            10 => '/lib/Show A/Season 01/a.mkv',
            11 => '/lib/Show B/Season 02/b.mkv',
            12 => '/lib/Show C/c.mkv',
            13 => '/lib/Show D/d.mkv',
            14 => '/lib/Show A',
        ];
        foreach ($files as $id => $path) {
            $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$id}, '{$path}', '" . basename($path) . "', 'mkv', 5, 0, '2026-01-01 00:00:00')");
        }
        $this->db->exec('INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size) VALUES (10, 0, 5), (11, 0, 5), (12, 0, 5), (13, 0, 5)');
        $this->db->exec("INSERT INTO mediainfo_video_tracks (media_file_id, format) VALUES (10, 'HEVC'), (11, 'HEVC'), (12, 'AVC'), (13, 'HEVC')");
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** @return iterable<string, array{int}> */
    public static function folderCounts(): iterable
    {
        foreach ([1, 3, 64, 65, 330, 1000, 20000] as $count) {
            yield $count . ' folders' => [$count];
        }
    }

    /**
     * Every file in a named folder and no other is listed, from one folder to 20,000, so the
     * count crosses both SQLite's depth limit and its limit of bound values.
     */
    #[DataProvider('folderCounts')]
    public function testARunOnManyFoldersListsTheFilesOfEach(int $count): void
    {
        $folders = ['/lib/Show A', '/lib/Show B/Season 02', '/lib/Show D'];
        for ($index = count($folders); $index < $count; $index++) {
            $folders[] = sprintf('/lib/Missing %05d', $index);
        }
        $folders = array_slice($folders, 0, $count);
        $expected = array_slice(['/lib/Show A', '/lib/Show A/Season 01/a.mkv', '/lib/Show B/Season 02/b.mkv', '/lib/Show D/d.mkv'], 0, [1 => 2, 2 => 3][$count] ?? 4);

        self::assertSame($expected, $this->paths($folders, SqlFragment::raw('1 = 1')));
    }

    /** A MediaInfo filter narrows a run of 1,000 folders as it narrows one of three. */
    public function testAThousandFoldersFilteredByMediaInfoFindTheirFiles(): void
    {
        $folders = ['/lib/Show A', '/lib/Show B/Season 02', '/lib/Show C'];
        for ($index = 0; $index < 997; $index++) {
            $folders[] = sprintf('/lib/Missing %05d', $index);
        }
        $query = new LiveFileQuery(RunOptionsFactory::with(['directories' => $folders]), new QueryPathFilter());

        self::assertSame(
            ['/lib/Show A/Season 01/a.mkv', '/lib/Show B/Season 02/b.mkv'],
            $this->paths($folders, $query->hasTrack('mediainfo_video_tracks', 'mv', SqlFragment::raw("mv.format = 'HEVC'"))),
        );
    }

    /**
     * @param list<string> $folders
     * @return list<string>
     */
    private function paths(array $folders, SqlFragment $condition): array
    {
        $query = (new LiveFileQuery(RunOptionsFactory::with(['directories' => $folders]), new QueryPathFilter()))
            ->select($condition, new SqlPlaceholderAllocator());
        $statement = $this->db->prepare($query->sql);
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $result = $statement->execute();
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $paths = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $paths[] = Cast::toString($row['file_path']);
        }
        $result->finalize();
        $statement->close();

        return $paths;
    }
}
