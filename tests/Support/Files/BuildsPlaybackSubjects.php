<?php

declare(strict_types=1);

namespace Tests\Support\Files;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Restore\TrashSourceResolver;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\Parsing\MediaInfoJsonParser;
use App\Tasks\Execution\History\TrashCompanionLocator;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputLocator;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Services\Files\MediaInfoVersionReader;
use App\Web\Services\Files\PlayableFileLocator;
use App\Web\Services\Files\PlaybackSubjects;
use Tests\Support\ToolPaths;
use Tests\Support\TrashLocationsFactory;

/**
 * Builds a {@see PlaybackSubjects} for a test: the library side through the test's own
 * {@see PlayableFileLocator} and MediaInfo repository, and a staged output or trash copy through
 * stand-ins that answer a fixed path, so a controller test reaches each kind of file without a
 * database.
 */
trait BuildsPlaybackSubjects
{
    /**
     * @param string|false|null $stagedPath What the staged output locator answers for every output.
     * @param Result<string>|null $trashCopyPath What the trash copy locator answers, or no copy.
     */
    private function playbackSubjects(
        PlayableFileLocator $locator,
        MediaInfoRepository $mediainfo,
        string|false|null $stagedPath = null,
        ?StagedOutput $stagedRow = null,
        ?Result $trashCopyPath = null,
        ?CommandRunner $commands = null,
        ?MediaInfoJsonParser $parser = null,
    ): PlaybackSubjects {
        $logger = self::createStub(LoggerInterface::class);
        $stagedLocator = self::createStub(StagedOutputLocator::class);
        $stagedLocator->method('playablePath')->willReturn($stagedPath);
        $stagedRepository = self::createStub(StagedOutputRepository::class);
        $stagedRepository->method('find')->willReturn(Result::successWithNullableObject($stagedRow, StagedOutput::class));
        $trashCopies = self::createStub(TrashCompanionLocator::class);
        $trashCopies->method('path')->willReturn($trashCopyPath ?? Result::successWithString('', '', LogLevel::Debug));
        $resultHandler = new ResultHandler($logger);

        return new PlaybackSubjects(
            $locator,
            $mediainfo,
            $stagedLocator,
            $stagedRepository,
            $trashCopies,
            new MediaInfoVersionReader(
                self::createStub(MediaFileRepository::class),
                $mediainfo,
                self::createStub(MediaInfoHistory::class),
                new TrashSourceResolver($logger, TrashLocationsFactory::forConfig(self::createStub(Config::class))),
                $parser ?? self::createStub(MediaInfoJsonParser::class),
                $commands ?? self::createStub(CommandRunner::class),
                ToolPaths::offPath(),
                $resultHandler,
                ProbeGuardFactory::probesEverything(),
            ),
            $resultHandler,
            $logger,
        );
    }
}
