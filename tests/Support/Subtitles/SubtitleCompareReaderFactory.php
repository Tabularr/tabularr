<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Config\Config;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\Restore\TrashSourceResolver;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\Files\SubtitleCompareReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\TrashLocationsFactory;

/**
 * A {@see SubtitleCompareReader} over the real cue parser, with the file and library
 * repositories a test hands it.
 */
final class SubtitleCompareReaderFactory
{
    public static function real(TestCase $test, ?MediaFileRepository $files = null, ?LibraryRepository $libraries = null, ?Config $config = null): SubtitleCompareReader
    {
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $files ??= (fn(): MediaFileRepository => $this->createStub(MediaFileRepository::class))->call($test);
        $libraries ??= (fn(): LibraryRepository => $this->createStub(LibraryRepository::class))->call($test);
        $config ??= (fn(): Config => $this->createStub(Config::class))->call($test);
        $trash = new TrashSourceResolver($logger, TrashLocationsFactory::forConfig($config));

        return new SubtitleCompareReader(
            $files,
            new PlayableFileLocator($files, new \App\Library\Access\LinkedFileRule($libraries, new \App\Core\Utils\ResultHandler($logger)), $trash, $logger, \Tests\Support\Files\ProbeGuardFactory::probesEverything(), \Tests\Support\Files\InMemoryMountPointRecord::noSharesAnywhere(), new \App\Core\Utils\ResultHandler($logger)),
            CueListLoaderFactory::real(),
            $resultHandler,
        );
    }
}
