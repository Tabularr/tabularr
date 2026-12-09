<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionReach;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\System\FileCleanupSystemTask;
use App\Tasks\System\PruneHistoryAndLogsSystemTask;
use App\Tasks\System\SyncTitleTagsSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Connections\ConnectionReaches;

/** Expired system runs stop before another unit of work starts. */
final class SystemTaskTimeLimitsTest extends TestCase
{
    /** @return iterable<string, array{class-string, string, string, string, string}> */
    public static function steps(): iterable
    {
        yield 'maintenance' => [PruneHistoryAndLogsSystemTask::class, 'taskHistoryPruner', 'run', 'eventsPruner', 'run'];
        yield 'file cleanup' => [FileCleanupSystemTask::class, 'runtimeLogCapper', 'run', 'retiredArtifactRemover', 'run'];
    }

    /**
     * @param class-string<\App\Tasks\Execution\Contracts\ExecutableTask> $class
     * @param non-empty-string $method
     * @param non-empty-string $nextMethod
     */
    #[DataProvider('steps')]
    public function testStopsBetweenSteps(string $class, string $first, string $method, string $next, string $nextMethod): void
    {
        self::assertNotSame('', $method);
        self::assertNotSame('', $nextMethod);
        $clock = new SettableMonotonicClock();
        $deadline = new TaskDeadline($clock);
        $deadline->beginSystemRun(5);
        $reflection = new \ReflectionClass($class);
        $arguments = [];
        $constructor = $reflection->getConstructor();
        self::assertNotNull($constructor);
        foreach ($constructor->getParameters() as $parameter) {
            $namedType = $parameter->getType();
            self::assertInstanceOf(\ReflectionNamedType::class, $namedType);
            $type = $namedType->getName();
            self::assertTrue(class_exists($type) || interface_exists($type));
            if ($type === TaskDeadline::class) {
                $arguments[] = $deadline;
                continue;
            }
            // A real reach over a monitor that holds nothing unavailable, because the run asks it
            // for the collector its message names unread connections with, which is final.
            if ($type === ConnectionReach::class) {
                $arguments[] = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class));
                continue;
            }
            $dependency = new \ReflectionClass($type);
            if ($dependency->isFinal()) {
                $arguments[] = $dependency->newInstanceWithoutConstructor();
                continue;
            }
            $mock = in_array($parameter->getName(), [$first, $next], true) ? $this->createMock($type) : self::createStub($type);
            if ($parameter->getName() === $first) {
                self::assertInstanceOf(\PHPUnit\Framework\MockObject\MockObject::class, $mock);
                $mock->expects(self::once())->method($method)->willReturnCallback(static function () use ($clock, $class): \App\Core\Models\Result {
                    $clock->advance(6);
                    return $class === SyncTitleTagsSystemTask::class
                        ? \App\Core\Models\Result::successWithArray(['rules' => 0, 'titles' => 0])
                        : \App\Core\Models\Result::successWithInt(0);
                });
            } elseif ($parameter->getName() === $next) {
                self::assertInstanceOf(\PHPUnit\Framework\MockObject\MockObject::class, $mock);
                $mock->expects(self::never())->method($nextMethod);
            }
            $arguments[] = $mock;
        }
        $task = $reflection->newInstanceArgs($arguments);
        $result = $task->execute(new TaskExecutionContext(1, 'test', [], [], null), self::createStub(TaskProgressReporter::class));
        self::assertTrue($result->isFailure());
        self::assertSame('Stopped after 5 seconds, the time limit per run.', $result->getMessage());
    }
}
