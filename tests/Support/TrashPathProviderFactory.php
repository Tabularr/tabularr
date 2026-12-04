<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandRunner;
use App\Core\Process\RuntimeProcessContext;
use App\Core\Utils\DirectoryMaker;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\UniquePathBuilder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;

/**
 * Builds a trash destination provider for tests of its callers. Without `$types` no path is
 * a Music path, which keeps the title-folder layout of Movie and Series files. Without
 * `$libraries` the default trash is the file's own folder's `.trash`.
 */
final class TrashPathProviderFactory extends TestCase
{
    public static function create(
        Config $config,
        RuntimeProcessContext $context,
        TitlePathResolver $titles,
        UniquePathBuilder $unique,
        DirectoryMaker $maker,
        DirectoryWriteAccess $access,
        ?MediaTypeClassifier $types = null,
        ?LibraryRegistry $libraries = null,
        ?RecordedTrashMoves $moves = null,
    ): TrashPathProvider {
        $logger = self::createStub(LoggerInterface::class);
        return new TrashPathProvider(
            TrashLocationsFactory::forConfig($config, $libraries, $access),
            $context,
            $titles,
            $types ?? new MediaTypeClassifier(FixedLibraryRegistry::of([])),
            $unique,
            FileTransferFactory::sameDeviceMakingFoldersWith($maker),
            self::createStub(CommandRunner::class),
            new ResultHandler($logger),
            $moves ?? new RecordedTrashMoves(),
            HostPlatform::Linux,
        );
    }
}
