<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Context;

use App\Tasks\Execution\Context\TaskExecutionContext;
use PHPUnit\Framework\TestCase;

final class TaskExecutionContextTest extends TestCase
{
    public function testTriggerSourceDefaultsToManualAndPreservesAnExplicitWatchSource(): void
    {
        self::assertSame('manual', new TaskExecutionContext(1, 't', [], [], null)->getTriggerSource());
        self::assertSame(
            'watch',
            new TaskExecutionContext(1, 't', [], [], null, triggerSource: 'watch')->getTriggerSource(),
        );
    }

    /** The origin decides who started the run, and the label only names it. A context given no origin takes its label. */
    public function testTheOriginDecidesWhoStartedTheRunAndTheLabelOnlyNamesIt(): void
    {
        $api = new TaskExecutionContext(1, 't', [], [], null, [], 'schedule', 'external');
        $person = new TaskExecutionContext(1, 't', [], [], null, [], 'sonarr', 'manual');
        $schedule = new TaskExecutionContext(1, 't', [], [], null, [], 'schedule');

        self::assertSame(['schedule', false, false], [$api->getTriggerSource(), $api->startedByPersonOrSchedule(), $api->belongsToASchedule()]);
        self::assertSame(['sonarr', true, false], [$person->getTriggerSource(), $person->startedByPersonOrSchedule(), $person->belongsToASchedule()]);
        self::assertSame([true, true], [$schedule->startedByPersonOrSchedule(), $schedule->belongsToASchedule()]);
    }

    public function testGettersReturnConstructorValues(): void
    {
        $ctx = new TaskExecutionContext(
            jobId      : 42,
            taskKey     : 'test-task',
            config     : ['key' => 'value'],
            targetPaths: ['/media/file.mkv'],
            mediaFileId: 7,
        );

        $this->assertSame(42, $ctx->getJobId());
        $this->assertSame('test-task', $ctx->getTaskKey());
        $this->assertSame(['key' => 'value'], $ctx->getConfig());
        $this->assertSame(['/media/file.mkv'], $ctx->getTargetPaths());
        $this->assertSame(7, $ctx->getMediaFileId());
    }

    public function testGetPrimaryPathReturnsFirstTargetPath(): void
    {
        $ctx = new TaskExecutionContext(
            jobId      : 1,
            taskKey     : 't',
            config     : [],
            targetPaths: ['/media/first.mkv', '/media/second.mkv'],
            mediaFileId: null,
        );

        $this->assertSame('/media/first.mkv', $ctx->getPrimaryPath());
    }

    public function testGetPrimaryPathReturnsNullWhenEmpty(): void
    {
        $ctx = new TaskExecutionContext(
            jobId      : 1,
            taskKey     : 't',
            config     : [],
            targetPaths: [],
            mediaFileId: null,
        );

        $this->assertNull($ctx->getPrimaryPath());
    }

    /**
     * A target loses the space before it and the line break after it, and a blank one is dropped,
     * but a file or folder name may end in a space, so a space at the end of the last name stays.
     */
    public function testTargetPathsKeepASpaceAtTheEndOfANameAndDropBlankOnes(): void
    {
        $ctx = new TaskExecutionContext(
            jobId      : 1,
            taskKey     : 't',
            config     : [],
            targetPaths: ["  /media/kept.mkv\r\n", '', '  ', "/media/Show \n", '/media/Film /film.mkv '],
            mediaFileId: null,
        );

        $this->assertSame(['/media/kept.mkv', '/media/Show ', '/media/Film /film.mkv '], $ctx->getTargetPaths());
    }

    public function testSparsePathsBecomeAListAndKeepTheirPlan(): void
    {
        $context = new TaskExecutionContext(7, 'task', [], [2 => ' ', 9 => " /a.mkv\n", 15 => '/b.mkv'], null, ['mode' => 'inspect']);

        self::assertSame(['/a.mkv', '/b.mkv'], $context->getTargetPaths());
        self::assertSame('/a.mkv', $context->getPrimaryPath());
        self::assertSame(['mode' => 'inspect'], $context->getPlan());
    }

    public function testTriggerSourceTrimsWhitespaceAndDefaultsWhenBlank(): void
    {
        self::assertSame('manual', new TaskExecutionContext(1, 'task', [], [], null, triggerSource: " \t ")->getTriggerSource());
        self::assertSame('watch', new TaskExecutionContext(1, 'task', [], [], null, triggerSource: ' watch ')->getTriggerSource());
    }

    /** A schedule's own run, its catch-up and its Run now all leave a schedule that runs again. */
    public function testOnlyAScheduleTriggerBelongsToASchedule(): void
    {
        foreach (['schedule' => true, 'schedule-catchup' => true, 'schedule-manual' => true, 'manual' => false, 'sonarr' => false, 'watch' => false, 'cli' => false] as $trigger => $expected) {
            self::assertSame($expected, new TaskExecutionContext(1, 'task', [], [], null, triggerSource: $trigger)->belongsToASchedule(), $trigger);
        }
    }

    /** A person, a schedule or the CLI started the run. A trigger, an API call or the app did not. */
    public function testOnlyAPersonAScheduleOrTheCliStartsARunByHand(): void
    {
        $sources = [
            'manual' => true, 'search-bar' => true, 'cli' => true, 'schedule' => true, 'schedule-catchup' => true, 'schedule-manual' => true,
            'sonarr' => false, 'radarr' => false, 'lidarr' => false, 'bazarr' => false, 'script' => false, 'external' => false, 'auto' => false, 'watch' => false,
        ];
        foreach ($sources as $trigger => $expected) {
            self::assertSame($expected, new TaskExecutionContext(1, 'task', [], [], null, triggerSource: $trigger)->startedByPersonOrSchedule(), $trigger);
        }
    }

    /** A schedule, a trigger, an API call, and the app run again over the same files. A person and the CLI start each run on their own. */
    public function testEveryRunButAPersonsRunsAgainOverTheSameFiles(): void
    {
        $sources = [
            'schedule' => true, 'schedule-catchup' => true, 'schedule-manual' => true, 'sonarr' => true, 'radarr' => true, 'lidarr' => true, 'bazarr' => true, 'script' => true, 'external' => true, 'auto' => true, 'watch' => true,
            'manual' => false, 'search-bar' => false, 'cli' => false, 'scan-all' => false,
        ];
        foreach ($sources as $origin => $expected) {
            self::assertSame($expected, TaskExecutionContext::runsAgainOverTheSameFiles($origin), $origin);
        }
    }

}
