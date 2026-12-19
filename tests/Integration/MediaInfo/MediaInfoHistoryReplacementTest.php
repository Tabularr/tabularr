<?php

declare(strict_types=1);

namespace Tests\Integration\MediaInfo;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\FilmExtraKeyFollower;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshot;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A task's replacement through the real lineage service, Tier 1 cleaner and snapshot
 * repository: the old version's MediaInfo rows are gone afterwards, and its snapshot holds
 * what they said.
 */
final class MediaInfoHistoryReplacementTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;

    public function testAReplacedVersionKeepsItsMediaInfoAfterTier1DeletesIt(): void
    {
        $oldId = $this->seedReplaceableVersion();

        $result = $this->lineage(90)->recordProcessedReplacement('/tv/Show/Episode.mkv', $this->newFile(), 'processed', oldMediaFileId: $oldId);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->rows("SELECT id FROM mediainfo_general_tracks WHERE media_file_id = $oldId"));
        self::assertSame([], $this->rows("SELECT id FROM mediainfo_audio_tracks WHERE media_file_id = $oldId"));

        $snapshot = $this->snapshots()->find($oldId)->getValue();
        self::assertInstanceOf(MediaInfoSnapshot::class, $snapshot);
        self::assertSame('Matroska', $snapshot->record->general?->format);
        self::assertSame(['Japanese', 'Commentary'], array_map(static fn($track): ?string => $track->title, $snapshot->record->audioTracks));
    }

    public function testNothingIsKeptAtZeroDays(): void
    {
        $oldId = $this->seedReplaceableVersion();

        $result = $this->lineage(0)->recordProcessedReplacement('/tv/Show/Episode.mkv', $this->newFile(), 'processed', oldMediaFileId: $oldId);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($this->snapshots()->find($oldId)->getValue());
    }

    private function seedReplaceableVersion(): int
    {
        $this->exec("INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES ('Show', '/tv/Show', '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_items (media_title_id, created_at, updated_at) VALUES (last_insert_rowid(), '2026-01-01 00:00:00', '2026-01-01 00:00:00')");
        $this->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                     VALUES (last_insert_rowid(), '/tv/Show/Episode.mkv', 'Episode.mkv', 'mkv', 1000, 1700000000, '2026-01-01 00:00:00')");
        $id = (int) $this->db->querySingle('SELECT last_insert_rowid()');
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format, duration) VALUES ($id, 1700000000, 1000, 'Matroska', 1421.0)");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_kind_order, format, channels, title) VALUES ($id, 0, 'AAC', 2, 'Japanese')");
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_kind_order, format, channels, title) VALUES ($id, 1, 'AAC', 2, 'Commentary')");

        return $id;
    }

    private function newFile(): string
    {
        $path = $this->createTemporaryDirectory('history-replacement') . '/Episode [CMv1].mkv';
        file_put_contents($path, 'PROCESSED');

        return $path;
    }

    private function lineage(int $days): ProcessedFileLineageService
    {
        $results = new ResultHandler($this->logger);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $cleaner = new RegenerableFileDataCleaner(
            new MediaInfoRepository($this->main, $this->logger, $results, $this->factory, self::createStub(ScanExclusionPolicyFactory::class)),
            new MediaManagerSatelliteRepository($this->main, $this->logger, $this->factory, $cache, new MediaIdentityRepository($this->main, $this->logger, $this->factory), $results),
            new MediaServerFileRepository($this->main, $this->factory, $this->logger),
            $results,
            $this->logger,
        );
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnMap([['history.mediainfo_retention_days', $days]]);

        return new ProcessedFileLineageService(
            new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, new MediaFileRepository($this->main, $this->logger, $this->factory)),
            $this->logger,
            $cleaner,
            $results,
            self::createStub(EdgeHashReader::class),
            self::createStub(FilmExtraKeyFollower::class),
            self::createStub(LiveFileRegistrar::class),
            self::createStub(TitlePathResolver::class),
            new MediaInfoHistory($this->snapshots(), $config),
            self::createStub(\App\Library\Identity\MediaIdentityRepository::class),
        );
    }

    private function snapshots(): MediaInfoSnapshotRepository
    {
        return new MediaInfoSnapshotRepository($this->main, $this->factory, $this->logger);
    }
}
