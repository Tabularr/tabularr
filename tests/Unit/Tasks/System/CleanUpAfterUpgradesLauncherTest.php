<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\CleanUpAfterUpgradesLauncher;
use App\Tasks\System\CleanUpAfterUpgradesSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/** Replacement cleanup reaches the queue without a synchronous worker drain. */
final class CleanUpAfterUpgradesLauncherTest extends TestCase
{
    use AssertsResults;

    public function testTheReplacementFactsAreSavedInADeferredSystemJob(): void
    {
        $facts = [['type' => 'sonarr', 'file' => '/show/old.mkv', 'title' => '/show', 'upgrade' => '/show/new.mkv', 'id' => '10']];
        $handler = $this->createMock(TaskHandler::class);
        $registry = new TaskRegistry();
        $handler->expects(self::never())->method('launch');
        $handler->expects(self::once())->method('launchDeferred')->willReturnCallback(static function (array $input) use ($registry, $facts): Result {
            self::assertSame($registry->keyFor(CleanUpAfterUpgradesSystemTask::class), $input['task_key']);
            self::assertSame(['/show/new.mkv'], $input['target_paths']);
            self::assertIsArray($input['options']);
            self::assertIsString($input['options']['upgrades_json']);
            self::assertSame($facts, Json::decodeArrayOrEmpty($input['options']['upgrades_json']));
            self::assertSame('auto', $input['trigger_source']);
            return Result::successWithArray(['job_id' => 42]);
        });
        $this->assertSucceeded((new CleanUpAfterUpgradesLauncher($handler, $registry))->queue($facts));
    }

    public function testAPathThatIsNotUtf8IsQueuedByteForByte(): void
    {
        $facts = [['type' => 'sonarr', 'file' => "/show/\xFF.mkv", 'title' => '/show', 'upgrade' => '/show/new.mkv', 'id' => '10']];
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchDeferred')->willReturnCallback(static function (array $input) use ($facts): Result {
            self::assertIsArray($input['options']);
            self::assertIsString($input['options']['upgrades_json']);
            self::assertSame($facts, Json::decodeStored($input['options']['upgrades_json'], $error));

            return Result::successWithArray(['job_id' => 42]);
        });

        $this->assertSucceeded((new CleanUpAfterUpgradesLauncher($handler, new TaskRegistry()))->queue($facts));
    }
}
