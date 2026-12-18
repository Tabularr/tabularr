<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Extensions\ExtensionGroupService;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\Support\WebhookUpgradeCleanup;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\System\CleanUpAfterUpgradesSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\SystemTaskLines;

/** The queued worker consumes the recorded upgrade facts and propagates cleanup failures. */
final class CleanUpAfterUpgradesSystemTaskTest extends TestCase
{
    use AssertsResults;

    public function testTheWorkerExecutesTheSavedFacts(): void
    {
        $cleanup = $this->createMock(WebhookUpgradeCleanup::class);
        $facts = [['type' => 'radarr', 'file' => '/film/old.mkv', 'title' => '/film', 'upgrade' => '/film/new.mkv']];
        // Every replaced file goes to this task's folder of the trash.
        $cleanup->expects(self::once())->method('clean')->with($facts, 42, 'task', self::callback(static fn(TrashFolder $folder): bool => $folder->name === 'CleanUpAfterUpgradesSystemTask'))->willReturn(Result::successWithInt(1));
        $json = Json::encodeValue($facts);
        self::assertNotNull($json);
        $context = new TaskExecutionContext(42, 'task', ['upgrades_json' => $json], ['/film/new.mkv'], null);
        $task = $this->task($cleanup);
        $this->assertSucceeded($task->validate($context));
        $result = $task->execute($context, self::createStub(TaskProgressReporter::class));
        SystemTaskLines::assertLeavesTheCountToTheBar($result);
        $this->assertSucceeded($result);
        self::assertNotNull($result->getValue());
        self::assertTrue($result->getValue()->notable());
        self::assertSame('1 replaced file moved to the trash.', $result->getValue()->terminalMessage());
    }

    public function testAReadFailureFailsTheWorker(): void
    {
        $cleanup = $this->createMock(WebhookUpgradeCleanup::class);
        $cleanup->expects(self::once())->method('clean')->willReturn(Result::databaseFailure('Read failed'));
        $context = new TaskExecutionContext(42, 'task', ['upgrades_json' => '[{}]'], ['/film/new.mkv'], null);
        $result = $this->task($cleanup)->execute($context, self::createStub(TaskProgressReporter::class));
        self::assertTrue($result->isDatabaseFailure());
        $result->log(self::createStub(ResultHandler::class), __METHOD__);
    }

    public function testMalformedFactsAreRefusedBeforeTheCleanup(): void
    {
        $cleanup = $this->createMock(WebhookUpgradeCleanup::class);
        $cleanup->expects(self::never())->method('clean');
        $context = new TaskExecutionContext(42, 'task', ['upgrades_json' => '{'], ['/film/new.mkv'], null);
        $result = $this->task($cleanup)->validate($context);
        self::assertTrue($result->isInvalidArgumentFailure());
        $result->log(self::createStub(ResultHandler::class), __METHOD__);
    }

    private function task(WebhookUpgradeCleanup $cleanup): CleanUpAfterUpgradesSystemTask
    {
        return new CleanUpAfterUpgradesSystemTask(
            $cleanup,
            new TaskOptionApplier(new RunOptions([]), new TaskRunOptions(), self::createStub(ExtensionGroupService::class)),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }
}
