<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Facts;

use App\Core\Database\PathScopeCondition;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\MediaProcessing\Pipeline\Utils\QueryPathFilter;
use App\Tasks\Facts\LiveFileQuery;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

final class LiveFileQueryTest extends TestCase
{
    private \SQLite3 $db;

    protected function setUp(): void
    {
        $this->db = new \SQLite3(':memory:');
        $this->db->exec(<<<SQL
            CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT, file_extension TEXT, deleted_at TEXT);
            CREATE INDEX idx_media_files_path_range ON media_files(file_path) WHERE deleted_at IS NULL;
            CREATE TABLE mediainfo_video_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER, format TEXT);
            INSERT INTO media_files VALUES
              (1, '/tv/Show/a.mkv', 'mkv', NULL), (2, '/tv/Show/b.MP4', 'MP4', NULL),
              (3, '/tv/Show/c.mp3', 'mp3', NULL), (4, '/tv/Show/d.mkv', 'mkv', 'deleted'),
              (5, '/movies/e.mkv', 'mkv', NULL), (6, '/tv/Show/f', NULL, NULL);
            INSERT INTO mediainfo_video_tracks VALUES
              (10, 1, 'AVC'), (11, 1, 'HEVC'), (12, 2, 'HEVC'), (13, 2, 'AVC'), (14, 5, ' AVC	');
            SQL);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testEveryLiveFileMeetingTheConditionIsSelectedInPathOrder(): void
    {
        self::assertSame(['/movies/e.mkv', '/tv/Show/a.mkv', '/tv/Show/b.MP4', '/tv/Show/c.mp3', '/tv/Show/f'], $this->paths([], SqlFragment::raw('1 = 1')));
    }

    public function testTheRunsExtensionsScopeTheFilesAsTheFileFilterReadsThem(): void
    {
        $condition = SqlFragment::raw('1 = 1');

        self::assertSame(['/tv/Show/b.MP4', '/tv/Show/c.mp3'], $this->paths(['include_extensions' => ['mp4', 'mp3']], $condition));
        self::assertSame(['/movies/e.mkv', '/tv/Show/a.mkv', '/tv/Show/f'], $this->paths(['exclude_extensions' => ['mp4', 'mp3']], $condition));
        self::assertCount(5, $this->paths(['include_extensions' => ['@video']], $condition), 'An unexpanded group scopes nothing, so the per-path filter decides.');
    }

    public function testTheRunsFoldersScopeTheFilesThroughTheSeekableRange(): void
    {
        $allocator = new SqlPlaceholderAllocator();
        $query = (new LiveFileQuery(RunOptionsFactory::with(['directories' => ['/tv/Show']]), new QueryPathFilter()))->select(SqlFragment::raw('1 = 1'), $allocator);

        self::assertStringContainsString(PathScopeCondition::LIVE_SCOPE_INDEX_HINT, $query->sql);
        self::assertSame(['/tv/Show/a.mkv', '/tv/Show/b.MP4', '/tv/Show/c.mp3', '/tv/Show/f'], $this->rows($query));
    }

    public function testTheFirstVideoTrackIsTheOneWithTheLowestRowIdAndIsTrimmed(): void
    {
        $avc = SqlFragment::raw(LiveFileQuery::trimmed('mv.format') . " = 'AVC'");

        self::assertSame(['/movies/e.mkv', '/tv/Show/a.mkv'], $this->paths([], LiveFileQuery::firstVideoTrack($avc)));
    }

    /**
     * A folder run asks the track table about each of its files, and any other run lists the
     * matching tracks once. Both forms select the same files.
     */
    public function testAFolderRunAsksEachFileAboutItsTracksAndEveryOtherRunListsThemOnce(): void
    {
        $hevc = SqlFragment::raw("mv.format = 'HEVC'");
        $runs = [
            'folder' => [['directories' => ['/tv/Show']], 'EXISTS (SELECT 1 FROM mediainfo_video_tracks mv WHERE mv.media_file_id = mf.id', ['/tv/Show/a.mkv', '/tv/Show/b.MP4']],
            'whole library' => [[], 'mf.id IN (SELECT mv.media_file_id FROM mediainfo_video_tracks mv WHERE', ['/tv/Show/a.mkv', '/tv/Show/b.MP4']],
            'an excluded path alone, which FileFilter decides' => [['exclude_paths' => ['/tv']], 'mf.id IN (SELECT mv.media_file_id', ['/tv/Show/a.mkv', '/tv/Show/b.MP4']],
        ];

        foreach ($runs as $label => [$run, $form, $expected]) {
            $liveFileQuery = new LiveFileQuery(RunOptionsFactory::with($run), new QueryPathFilter());
            $query = $liveFileQuery->select($liveFileQuery->hasTrack('mediainfo_video_tracks', 'mv', $hevc), new SqlPlaceholderAllocator());

            self::assertStringContainsString($form, $query->sql, $label);
            self::assertSame($expected, $this->rows($query), $label);
        }
    }

    /**
     * @param array<string, mixed> $run
     * @return list<string>
     */
    private function paths(array $run, SqlFragment $condition): array
    {
        $query = (new LiveFileQuery(RunOptionsFactory::with($run), new QueryPathFilter()))->select($condition, new SqlPlaceholderAllocator());

        return $this->rows($query);
    }

    /** @return list<string> */
    private function rows(\App\Core\Database\BuiltQuery $query): array
    {
        $statement = $this->db->prepare($query->sql);
        self::assertNotFalse($statement, $this->db->lastErrorMsg());
        foreach ($query->bindings as $name => [$value, $type]) {
            $statement->bindValue($name, $value, $type);
        }
        $rows = $statement->execute();
        self::assertNotFalse($rows);
        $paths = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            self::assertIsString($row['file_path']);
            $paths[] = $row['file_path'];
        }

        return $paths;
    }
}
