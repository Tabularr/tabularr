<?php

declare(strict_types=1);

namespace Tests\Support\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Files\ConfiguredMounts;
use App\Core\Files\MountTable;
use App\Core\Files\PathAnswerWait;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Identity\EmptiedTitleHandover;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Scanner\CompanionItemReclaimer;
use App\Library\Scanner\LibraryRootWait;
use App\Library\Scanner\QueuedWatchScans;
use App\Library\Scanner\ScanChangeAbsorber;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ScanScopeResolver;
use App\Library\Scanner\ShareMountPoints;
use App\Nfo\Scan\NfoReadPass;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\HeldPathAnswerProbe;
use Tests\Support\Files\InMemoryMountPointRecord;
use Tests\Support\StubConnectionRegistry;

/**
 * Builds a real {@see ScanChangeAbsorber} over one library root, with the queue and the walk
 * the test hands in. Every folder below the root counts as holding live files, so a folder
 * removed meanwhile stays in the walk's scope. A probe holding a folder makes its share silent,
 * and a logger, an NFO read pass, and a hand-over the test hands in take the place of a stub and
 * of none.
 */
trait BuildsScanChangeAbsorbers
{
    use BuildsScanProgressReporterFactories;
    private function scanChangeAbsorber(
        QueuedWatchScans         $queued,
        ScannedFilePipeline      $pipeline,
        string                   $libraryRoot,
        ?MediaIdentityRepository $identities = null,
        ?HeldPathAnswerProbe     $probe = null,
        ?LoggerInterface         $logger = null,
        ?NfoReadPass             $nfoReadPass = null,
        ?EmptiedTitleHandover    $handover = null,
    ): ScanChangeAbsorber {
        $logger ??= self::createStub(LoggerInterface::class);
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn([]);
        $runOptions->method('getFiles')->willReturn([]);
        $scopeRepository = self::createStub(MediaFileScopeRepository::class);
        $scopeRepository->method('hasLiveFilesUnderPath')->willReturn(Result::successWithBool(true, 'stub'));
        $scopeRepository->method('isStoredFile')->willReturn(Result::successWithBool(false, 'stub'));
        $scopeRepository->method('spreadLiveFilePathsUnderPath')->willReturn(Result::successWithArray([], 'stub'));
        if ($identities === null) {
            $identities = self::createStub(MediaIdentityRepository::class);
            $identities->method('findTitleIdentitiesByPaths')->willReturn(Result::successWithArray([]));
        }

        return new ScanChangeAbsorber(
            $queued,
            new ScanScopeResolver(
                $runOptions,
                FixedLibraryRegistry::of([
                    new Library('lib', 'Lib', '', [new LibraryPath($libraryRoot, 'tv', 1, null, false)]),
                ]),
                $logger,
                $scopeRepository,
                new ShareMountPoints(
                    new InMemoryMountPointRecord(),
                    $scopeRepository,
                    $logger,
                    new ConfiguredMounts('/nonexistent/fstab', '/nonexistent/mounts'),
                    new MountTable('/nonexistent/mounts'),
                ),
            ),
            new LibraryRootWait(new PathAnswerWait($probe ?? new HeldPathAnswerProbe(), $logger)),
            $pipeline,
            new CompanionItemReclaimer(
                self::createStub(MediaFileRepository::class),
                self::createStub(MediaFileLifecycleRepository::class),
                $identities,
                self::createStub(MediaItemIdentityResolver::class),
                $logger,
                new \Tests\Support\Identity\CueSheetsReadNothing(),
            ),
            self::buildScanProgressReporterFactory(StubConnectionRegistry::allScanProviders()->providers(), $logger),
            $logger,
            self::createStub(ResultHandler::class),
            $nfoReadPass,
            $handover,
        );
    }
}
