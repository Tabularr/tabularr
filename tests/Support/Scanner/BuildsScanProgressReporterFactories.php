<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Scanner\ScanProgressReporterFactory;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\Scanner\ScanWorkloadCounter;
use App\MediaServer\Sync\MediaServerFillEstimate;

/**
 * The scan progress reporter factory for tests that only need the phase plan. Its workload
 * counter resolves every file to one title and no library, and its media info worker count
 * is the configuration stub's.
 */
trait BuildsScanProgressReporterFactories
{
    /** A title store that holds no title, which a forced pass asks for its count. */
    private static function titleCounts(): \App\Library\Identity\MediaIdentityRepository
    {
        $titles = self::createStub(\App\Library\Identity\MediaIdentityRepository::class);
        $titles->method('countTitlesByKindUnder')->willReturn(\App\Core\Models\Result::successWithArray([]));

        return $titles;
    }

    private static function buildScanProgressReporterFactory(
        ProviderAvailability $providers,
        ?LoggerInterface     $logger = null,
        MonotonicClock       $clock = new SystemMonotonicClock(),
        ?LibraryRegistry     $libraries = null,
        ?Config              $config = null,
    ): ScanProgressReporterFactory {
        return new ScanProgressReporterFactory(
            $clock,
            $logger ?? self::createStub(LoggerInterface::class),
            $providers,
            $config ?? self::createStub(Config::class),
            new ScanWorkloadCounter(
                self::createStub(ScanTitlePathCache::class),
                self::createStub(LibraryRegistry::class),
                self::createStub(MediaServerFillEstimate::class),
                new \App\MediaManager\MediaManagerScanSyncs([]),
                self::createStub(\App\Library\Libraries\LibraryFirstScans::class),
                self::createStub(\App\Library\Libraries\UnscannedFileCounter::class),
                self::createStub(\App\Library\Files\LiveFileSnapshotRepository::class),
                new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)),
                self::titleCounts(),
                self::createConfiguredStub(\App\MediaInfo\Database\MediaInfoRepository::class, ['countFilesWithoutMediaInfoUnder' => \App\Core\Models\Result::successWithArray(['files' => 0, 'audio' => 0])]),
            ),
            $libraries,
        );
    }
}
