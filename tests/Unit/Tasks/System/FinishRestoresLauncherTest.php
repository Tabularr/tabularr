<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Models\Result;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\FinishRestoresLauncher;
use App\Tasks\System\FinishRestoresSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** Finish Restores preserves file identity and propagates queue failures. */
final class FinishRestoresLauncherTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function outcomes(): iterable
    {
        yield 'queued' => [true];
        yield 'refused' => [false];
    }

    #[DataProvider('outcomes')]
    public function testQueuesTheRestoredFileAndReturnsTheLaunchResult(bool $success): void
    {
        $result = $success ? Result::successWithInt(42) : Result::databaseFailure('Queue unavailable.');
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::of(FinishRestoresSystemTask::class),
            'media_file_id' => 5,
            'options' => ['restored_media_file_id' => 5],
            'target_paths' => ['/tv/Show/S01E01.mkv'],
            'trigger_source' => 'auto',
        ])->willReturn($result);

        self::assertSame($result, (new FinishRestoresLauncher($handler, new TaskRegistry()))->queue(5, '/tv/Show/S01E01.mkv'));
    }
}
