<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\ReturnedTitle;
use App\Library\Paths\TitlePathResolver;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\Library\Services\ReturningFiles;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\Tasks\Batch\Processors\RenumberedFilesFollowUp;
use App\Tasks\Batch\Processors\StoppedMoveLibraryRows;

/**
 * Builds what has the library row of a file a stopped run moved follow it, over a test's main database,
 * with stubs of what renumbers episodes and of the release facts.
 */
trait BuildsStoppedMoveLibraryRows
{
    /** The follower of library rows over `$main`, for files in the title folder `$titleFolder`. */
    private function stoppedMoveLibraryRows(MainDatabase $main, LoggerInterface $logger, string $titleFolder): StoppedMoveLibraryRows
    {
        $factory = new SqliteRunnerFactory();
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $results = new ResultHandler($logger);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $mediaInfo = new MediaInfoRepository($main, $logger, $results, $factory, self::createStub(ScanExclusionPolicyFactory::class));
        $satellites = new MediaManagerSatelliteRepository($main, $logger, $factory, $cache, new MediaIdentityRepository($main, $logger, $factory), $results);
        $cleaner = new RegenerableFileDataCleaner($mediaInfo, $satellites, new MediaServerFileRepository($main, $factory, $logger), $results, $logger);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnMap([['history.mediainfo_retention_days', 0]]);
        $files = new MediaFileRepository($main, $logger, $factory);
        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('lineOfMovedFile')->willReturnCallback(static fn(\App\Library\Models\MediaFile $file): array => [$file->mediaItemId, null]);
        $lineage = new ProcessedFileLineageService(
            new MediaFileLifecycleRepository($main, $logger, $factory, $transaction, $files),
            $logger,
            $cleaner,
            $results,
            self::createStub(EdgeHashReader::class),
            $registrar,
            self::createStub(TitlePathResolver::class),
            new MediaInfoHistory(new MediaInfoSnapshotRepository($main, $factory, $logger), $config),
            self::createStub(\App\Library\Identity\MediaIdentityRepository::class),
        );
        $releases = self::createStub(MediaFileReleaseRepository::class);
        $releases->method('carryOverAndMerge')->willReturn(Result::successWithInt(0, '', LogLevel::Debug));

        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturn($titleFolder);
        $returning = new ReturningFiles(
            $files,
            new MediaFileLifecycleRepository($main, $logger, $factory, $transaction, $files),
            self::createStub(LiveFileRegistrar::class),
            (new \ReflectionClass(ReturnedTitle::class))->newInstanceWithoutConstructor(),
            $titlePaths,
            self::createStub(EdgeHashReader::class),
            \Tests\Support\FileTransferFactory::sameDevice(),
            $results,
            $logger,
            $transaction,
        );

        return new StoppedMoveLibraryRows($files, $lineage, $mediaInfo, $satellites, $releases, $cleaner, new LiveFileSnapshotRepository($main, $logger, $factory), $results, $logger, self::createStub(RenumberedFilesFollowUp::class), $returning);
    }
}
