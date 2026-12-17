<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\StillWrittenScanLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * 699 2: a scan that leaves a file still being written queues one plain scan of its folder for
 * when the file stops changing, so the file is read once its copy ends whether or not the folder
 * watcher or a page would start a scan. A repeat of the same launch moves that scan's start later.
 */
final class StillWrittenScanLauncherTest extends TestCase
{
    public function testTheFoldersOfTheFilesLeftAreScannedOnceTheyStopChanging(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchDelayed')
            ->with([
                'task_key'       => TaskKeys::scan('scan'),
                'target_paths'   => ['/media/Movies/Heat (1995)', '/media/Movies/Ran (1985)'],
                'trigger_source' => 'auto',
                'scan_gates'     => 'scan',
            ], SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS)
            ->willReturn(Result::successWithArray(['job_id' => 9]));

        (new StillWrittenScanLauncher($handler, new TaskRegistry(), new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class)))
            ->queue([
                '/media/Movies/Heat (1995)/Heat (1995).ts',
                '/media/Movies/Heat (1995)/Heat (1995).en.srt',
                '/media/Movies/Ran (1985)/Ran (1985).mkv',
            ]);
    }

    public function testNothingLeftQueuesNothing(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launchDelayed');

        (new StillWrittenScanLauncher($handler, new TaskRegistry(), new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class)))->queue([]);
    }
}
