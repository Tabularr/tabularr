<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\StillWrittenScanLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Mirrors: src/Tasks/System/StillWrittenScanLauncher.php
 *
 * 699 2: a scan that leaves a file still being written queues one plain scan of its folder for
 * when the file stops changing, so the file is read once its copy ends whether or not the folder
 * watcher or a page would start a scan. A repeat of the same launch moves that scan's start later.
 *
 * 701: a file in a library's own folder is scanned alone, because a scan of its folder walks the
 * whole library, and a scan this launcher queued that finds the same files still being written
 * queues the next one twice as far ahead, up to {@see StillWrittenScanLauncher::LONGEST_WAIT_SECONDS},
 * so a file written for hours, as a recorder writes one, or one that never stops changing, is no
 * longer scanned, and announced as a finished scan, every two minutes for as long as it changes.
 */
final class StillWrittenScanLauncherTest extends TestCase
{
    public function testTheFoldersOfTheFilesLeftAreScannedOnceTheyStopChanging(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchDelayed')
            ->with(self::launch(['/media/Movies/Heat (1995)', '/media/Movies/Ran (1985)']), SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS)
            ->willReturn(Result::successWithArray(['job_id' => 9]));

        self::launcher($handler)->queue([
            '/media/Movies/Heat (1995)/Heat (1995).ts',
            '/media/Movies/Heat (1995)/Heat (1995).en.srt',
            '/media/Movies/Ran (1985)/Ran (1985).mkv',
        ]);
    }

    public function testAFileInALibrarysOwnFolderIsScannedAloneRatherThanItsWholeLibrary(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchDelayed')
            ->with(self::launch(['/media/Movies/Heat (1995).ts', '/media/Movies/Ran (1985)', '/media/Recordings.ts']), SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS)
            ->willReturn(Result::successWithArray(['job_id' => 9]));

        self::launcher($handler, ['/media/Movies/', '/media/Recordings/News'])->queue([
            '/media/Movies/Heat (1995).ts',
            '/media/Movies/Ran (1985)/Ran (1985).mkv',
            // A file in a folder that holds a library is no file of that library, and is scanned alone too.
            '/media/Recordings.ts',
        ]);
    }

    public function testAScanItQueuedThatLeavesTheSameFilesAgainWaitsTwiceAsLongUpToTheLongestWait(): void
    {
        $folders = ['/media/Movies/Heat (1995)'];
        foreach ([120 => 240, 240 => 480, 480 => 960, 960 => StillWrittenScanLauncher::LONGEST_WAIT_SECONDS] as $before => $after) {
            $handler = $this->createMock(TaskHandler::class);
            $handler->expects(self::once())->method('launchDelayed')->with(self::launch($folders), $after)->willReturn(Result::successWithArray(['job_id' => 10]));

            self::launcher($handler, [], self::job(7, $folders, StillWrittenScanLauncher::TRIGGER_SOURCE, $before))
                ->queue(['/media/Movies/Heat (1995)/Heat (1995).ts'], 7);
        }
        self::assertSame(960, StillWrittenScanLauncher::LONGEST_WAIT_SECONDS);
    }

    public function testAScanSomethingElseStartedQueuesTheFirstWait(): void
    {
        $folders = ['/media/Movies/Heat (1995)'];
        $cases = [
            'a person\'s scan' => self::job(7, $folders, 'web', 480),
            'a scan that started at once' => self::job(7, $folders, StillWrittenScanLauncher::TRIGGER_SOURCE, null),
            'a scan of other folders' => self::job(7, ['/media/Movies'], StillWrittenScanLauncher::TRIGGER_SOURCE, 480),
        ];
        foreach ($cases as $job) {
            $handler = $this->createMock(TaskHandler::class);
            $handler->expects(self::once())->method('launchDelayed')->with(self::launch($folders), SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS)->willReturn(Result::successWithArray(['job_id' => 10]));

            self::launcher($handler, [], $job)->queue(['/media/Movies/Heat (1995)/Heat (1995).ts'], 7);
        }
    }

    public function testNothingLeftQueuesNothing(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launchDelayed');

        self::launcher($handler)->queue([]);
    }

    /**
     * @param list<string> $libraryFolders
     */
    private static function launcher(TaskHandler $handler, array $libraryFolders = [], ?TaskJob $job = null): StillWrittenScanLauncher
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listActivePaths')->willReturn(Result::successWithArray($libraryFolders));
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn($job === null ? Result::fileNotFoundFailure('Task run not found') : Result::successWithObject($job));
        $logger = self::createStub(LoggerInterface::class);

        return new StillWrittenScanLauncher($handler, new TaskRegistry(), new ResultHandler($logger), $logger, $libraries, $jobs);
    }

    /**
     * @param list<string> $targets
     * @return array<string, mixed>
     */
    private static function launch(array $targets): array
    {
        return [
            'task_key'       => TaskKeys::scan('scan'),
            'target_paths'   => $targets,
            'trigger_source' => 'auto',
            'scan_gates'     => 'scan',
        ];
    }

    /** @param list<string> $targets */
    private static function job(int $id, array $targets, string $trigger, ?int $waited): TaskJob
    {
        return new TaskJob(
            id               : $id,
            taskKey          : TaskKeys::scan('scan'),
            status           : 'running',
            percent          : 0,
            targetPaths      : $targets,
            triggerSource    : $trigger,
            latestLogLine    : null,
            errorMessage     : null,
            resultTotal      : 0,
            resultEvaluated  : 0,
            resultFailed     : 0,
            resultSkipped    : 0,
            resultChanged    : 0,
            options          : [],
            plan             : [],
            workerPid        : null,
            cancelRequestedAt: null,
            canceledAt       : null,
            queuedAt         : '2026-12-16 10:00:00',
            startedAt        : null,
            finishedAt       : null,
            createdAt        : '2026-12-16 10:00:00',
            updatedAt        : '2026-12-16 10:00:00',
            notBefore        : $waited === null ? null : gmdate('Y-m-d H:i:s', (int) strtotime('2026-12-16 10:00:00 UTC') + $waited),
        );
    }
}
