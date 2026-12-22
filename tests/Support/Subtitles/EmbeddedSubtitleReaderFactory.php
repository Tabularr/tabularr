<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Core\Logging\LoggerInterface;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandRunner;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedSubtitleReader;
use App\MediaProcessing\Subtitles\Extraction\Matroska\MatroskaSubtitleIndex;
use Tests\Support\FileTransferFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ToolPaths;

/**
 * The real {@see EmbeddedSubtitleReader} over a runner a test controls, with the tools off the path,
 * so a test of a caller sees every command line the reader builds run through that runner.
 */
final class EmbeddedSubtitleReaderFactory
{
    public static function with(
        CommandRunner $runner,
        ?LoggerInterface $logger = null,
        ?HostPlatform $platform = null,
        ?MonotonicClock $clock = null,
        ?ToolPathResolver $toolPaths = null,
    ): EmbeddedSubtitleReader {
        $logger ??= new SpyLogger();

        return new EmbeddedSubtitleReader(
            new MatroskaSubtitleIndex($platform),
            $toolPaths ?? ToolPaths::offPath(),
            $runner,
            new ResultHandler($logger),
            $logger,
            $clock ?? new SystemMonotonicClock(),
            FileTransferFactory::sameDevice(),
        );
    }
}
