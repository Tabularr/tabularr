<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\Config;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Restore\TrashSourceResolver;
use App\Web\Services\Files\PlayableFileLocator;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\TrashLocationsFactory;

/**
 * A {@see PlayableFileLocator} for a test that locates files beside library files, such as
 * external subtitles, under the library roots it is given and through the guard it is given.
 */
final class SidecarLocatorFactory
{
    /** @param list<string> $roots */
    public static function forRoots(TestCase $test, array $roots, UnreachableRootGuard $guard): PlayableFileLocator
    {
        $logger = FileTransferFactory::silentLogger();
        $files = (fn(): MediaFileRepository => $this->createStub(MediaFileRepository::class))->call($test);
        $config = (fn(): Config => $this->createStub(Config::class))->call($test);
        $libraries = (fn(): LibraryRepository&Stub => $this->createStub(LibraryRepository::class))->call($test);
        $libraries->method('listPathStrings')->willReturn(Result::successWithArray($roots));

        return new PlayableFileLocator(
            $files,
            new \App\Library\Access\LinkedFileRule($libraries, new \App\Core\Utils\ResultHandler($logger)),
            new TrashSourceResolver($logger, TrashLocationsFactory::forConfig($config)),
            $logger,
            $guard,
            InMemoryMountPointRecord::noSharesAnywhere(),
            new \App\Core\Utils\ResultHandler($logger),
        );
    }
}
