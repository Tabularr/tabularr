<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskEffect;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Skip Files in Use and Skip Processed Files take their value in each task from what the task
 * does to files, so a task added later takes a side or this test fails.
 *
 * A task that writes, moves, or deletes a file runs with Skip Files in Use on: it follows the
 * switch on Settings → Tasks, which is On on a new install, or declares On itself. A file
 * another program is still writing or playing is the case that corrupts it. A task that writes
 * no file, one that only reports or one that changes only a connected app, declares Off,
 * because reading a file in use harms nothing and a file a trigger names at its import is
 * still inside the check's two minutes then. Each task that departs from its side is named
 * below with the reason.
 *
 * Skip Processed Files holds a rule only for a task that only reports: it declares Off, so each
 * run lists every file that matches, not only the new ones. A task that changes files takes
 * its own value or the switch by what a second pass over a file would do, and holds no rule.
 *
 * docs/TASK_ENGINE.md "Task options" states both rules.
 */
final class RunOptionValuesFollowWhatATaskChangesTest extends TestCase
{
    /**
     * Tasks that write a file and still declare Skip Files in Use Off, with the reason.
     *
     * @var array<class-string, string>
     */
    private const array WRITERS_WITH_FILE_USE_OFF = [
        \App\Tasks\User\Metadata\WriteNfoFiles::class => 'It writes only NFO files beside the media, never a media file or a subtitle, so a media file that another program is writing or playing does not stop it.',
        \App\Tasks\User\Metadata\WritePlexmatchFiles::class => 'It writes only a .plexmatch file in a title folder, never a media file or a subtitle.',
        \App\Tasks\User\Metadata\RemovePlexmatchFiles::class => 'It deletes only .plexmatch files, never a media file or a subtitle.',
    ];

    /**
     * Tasks that write no file and still follow Skip Files in Use, with the reason.
     *
     * @var array<class-string, string>
     */
    private const array READERS_WITH_FILE_USE_ON = [
        \App\Tasks\User\Check\CheckVideoIntegrity::class => 'It decodes the whole file, and a file still being written fails that decode, so it would report a file that is still arriving as damaged.',
    ];

    /**
     * Tasks that only report and still skip the files they processed, with the reason.
     *
     * @var array<class-string, string>
     */
    private const array REPORTS_THAT_SKIP_PROCESSED = [
        \App\Tasks\User\Check\CheckVideoIntegrity::class => 'Decoding a whole file takes about as long as playing it, so a run decodes only the files it has not checked yet unless the person starting it turns Skip Processed Files off.',
    ];

    public function testATaskThatWritesAFileSkipsFilesInUseUnlessItSaysWhyNot(): void
    {
        $offenders = [];
        foreach ($this->offering('check_file_use') as $task) {
            if (!$this->writesAFile($task) || isset(self::WRITERS_WITH_FILE_USE_OFF[$task->getClassName()])) {
                continue;
            }
            $declared = $task->getDefaultOptions()['check_file_use'] ?? null;
            if ($declared !== null && $declared !== true) {
                $offenders[] = $task->getLabel() . ' declares Skip Files in Use Off';
            }
        }

        self::assertSame([], $offenders, 'A task that writes, moves, or deletes a file runs with Skip Files in Use on, or WRITERS_WITH_FILE_USE_OFF says why not.');
    }

    public function testATaskThatWritesNoFileDeclaresSkipFilesInUseOff(): void
    {
        $offenders = [];
        foreach ($this->offering('check_file_use') as $task) {
            if ($this->writesAFile($task) || isset(self::READERS_WITH_FILE_USE_ON[$task->getClassName()])) {
                continue;
            }
            if (($task->getDefaultOptions()['check_file_use'] ?? null) !== false) {
                $offenders[] = $task->getLabel() . ' writes no file and does not declare Skip Files in Use Off';
            }
        }

        self::assertSame([], $offenders, 'A task that writes no file declares Skip Files in Use Off, or READERS_WITH_FILE_USE_ON says why not.');
    }

    public function testATaskThatOnlyReportsDeclaresSkipProcessedFilesOff(): void
    {
        $offenders = [];
        foreach ($this->offering('skip_processed') as $task) {
            if ($task->effect() !== TaskEffect::ReportOnly || isset(self::REPORTS_THAT_SKIP_PROCESSED[$task->getClassName()])) {
                continue;
            }
            if (($task->getDefaultOptions()['skip_processed'] ?? null) !== false) {
                $offenders[] = $task->getLabel() . ' only reports and does not declare Skip Processed Files Off';
            }
        }

        self::assertSame([], $offenders, 'A task that only reports declares Skip Processed Files Off, or REPORTS_THAT_SKIP_PROCESSED says why not.');
    }

    /**
     * Each named exception is still a task, still on the side it departs from, still departs,
     * and gives a reason, so a list that outlives its task or its reason fails here.
     */
    public function testEveryExceptionIsStillNeededAndSaysWhy(): void
    {
        $byClass = [];
        foreach ((new TaskRegistry())->all() as $task) {
            $byClass[$task->getClassName()] = $task;
        }
        $lists = [
            'WRITERS_WITH_FILE_USE_OFF' => [self::WRITERS_WITH_FILE_USE_OFF, 'check_file_use', fn(TaskDefinition $t): bool => $this->writesAFile($t), false],
            'READERS_WITH_FILE_USE_ON' => [self::READERS_WITH_FILE_USE_ON, 'check_file_use', fn(TaskDefinition $t): bool => !$this->writesAFile($t), null],
            'REPORTS_THAT_SKIP_PROCESSED' => [self::REPORTS_THAT_SKIP_PROCESSED, 'skip_processed', static fn(TaskDefinition $t): bool => $t->effect() === TaskEffect::ReportOnly, true],
        ];
        foreach ($lists as $name => [$exceptions, $key, $onItsSide, $declared]) {
            foreach ($exceptions as $class => $reason) {
                self::assertArrayHasKey($class, $byClass, $name . ' names a task that is gone.');
                $task = $byClass[$class];
                self::assertTrue($onItsSide($task), $name . ': ' . $task->getLabel() . ' is no longer on the side it departs from.');
                self::assertSame($declared, $task->getDefaultOptions()[$key] ?? null, $name . ': ' . $task->getLabel() . ' no longer departs as listed.');
                self::assertGreaterThan(40, strlen($reason), $name . ': ' . $task->getLabel() . ' gives no reason.');
            }
        }
    }

    /** The guard sees tasks on both sides, so an empty registry cannot pass it. */
    public function testTheRulesReachTasksOnBothSides(): void
    {
        $writers = array_filter($this->offering('check_file_use'), fn(TaskDefinition $t): bool => $this->writesAFile($t));
        $readers = array_filter($this->offering('check_file_use'), fn(TaskDefinition $t): bool => !$this->writesAFile($t));
        $reports = array_filter($this->offering('skip_processed'), static fn(TaskDefinition $t): bool => $t->effect() === TaskEffect::ReportOnly);

        self::assertGreaterThan(30, count($writers));
        self::assertGreaterThan(15, count($readers));
        self::assertGreaterThan(15, count($reports));
    }

    /** Whether the task writes, moves, or deletes a file, as its declared effect says. */
    private function writesAFile(TaskDefinition $task): bool
    {
        return !in_array($task->effect(), [TaskEffect::ReportOnly, TaskEffect::ConnectedApps], true);
    }

    /**
     * The tasks whose Run Options panel offers the option, which are the tasks the switch on
     * Settings → Tasks reaches.
     *
     * @return list<TaskDefinition>
     */
    private function offering(string $key): array
    {
        $tasks = [];
        foreach ((new TaskRegistry())->all() as $task) {
            if ($task->isSystemTask()) {
                continue;
            }
            foreach ($task->getMasterOptionsSchema() as $field) {
                if (($field['key'] ?? null) === $key) {
                    $tasks[] = $task;
                    break;
                }
            }
        }

        return $tasks;
    }
}
