<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Config\Cli\RunOptions;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Support\RunLogFile;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Find\FindMixedResolution;
use App\Tasks\User\Manage\AddToMediaManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Mirrors: src/Tasks/Execution/Support/RunLogFile.php
 *
 * The run's own option decides whether it writes a log file, the command line's flag beats it for
 * the run it starts, and a task that does not offer the option always writes one.
 */
final class RunLogFileTest extends TestCase
{
    /** @return iterable<string, array{class-string, array<string, mixed>, array<string, mixed>, bool, bool}> */
    public static function choices(): iterable
    {
        yield 'the option left out takes the default' => [FindMixedResolution::class, [], [], false, true];
        yield 'the option off' => [FindMixedResolution::class, ['write_log_file' => false], [], false, false];
        yield 'the option off as a form sends it' => [FindMixedResolution::class, ['write_log_file' => '0'], [], false, false];
        yield 'the flag beats the option on' => [FindMixedResolution::class, ['write_log_file' => true], ['write-log-file' => false], true, false];
        yield 'the flag beats the option off' => [FindMixedResolution::class, ['write_log_file' => false], ['write-log-file' => true], true, true];
        yield 'the flag belongs to the run it started' => [FindMixedResolution::class, ['write_log_file' => true], ['write-log-file' => false], false, true];
        yield 'a task without the option' => [AddToMediaManager::class, ['write_log_file' => false], [], false, true];
    }

    /**
     * @param class-string $task
     * @param array<string, mixed> $options
     * @param array<string, mixed> $commandLine
     */
    #[DataProvider('choices')]
    public function testTheRunsOwnOptionDecides(string $task, array $options, array $commandLine, bool $ofCommandLine, bool $written): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of($task));
        self::assertInstanceOf(TaskDefinition::class, $definition);
        $runOptions = new RunOptions($commandLine, ['formatting' => false]);
        $runOptions->beginRun(ofCommandLine: $ofCommandLine);

        self::assertSame($written, RunLogFile::isWritten($definition, $options, $runOptions));
    }

    /** The task worker names no log choice of its own, because what a program names holds for every run it takes. */
    public function testTheTaskWorkerLeavesTheChoiceToItsRuns(): void
    {
        self::assertStringNotContainsString('write-log-file', (string) file_get_contents(dirname(__DIR__, 5) . '/bin/task-worker.php'));
    }
}
