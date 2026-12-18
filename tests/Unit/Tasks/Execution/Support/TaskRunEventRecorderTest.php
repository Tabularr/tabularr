<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Support;

use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Models\LogLevel;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Models\TaskRunSummary;
use App\Tasks\Execution\Support\TaskEndNotifier;
use App\Tasks\Execution\Support\TaskRunEventRecorder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Task events retain user actions and suppress idle background runs. */
final class TaskRunEventRecorderTest extends TestCase
{
    #[DataProvider('starts')]
    public function testStartEvents(string $trigger, int $count, bool $systemTask, ?string $expected): void
    {
        $events = $this->createMock(EventRecorder::class);
        if ($expected === null) {
            $events->expects($this->never())->method('record');
        } else {
            $events->expects($this->once())->method('record')->with(EventType::TaskStarted, $expected, 7);
        }
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getLabel')->willReturn('Inspect files');
        $definition->method('isSystemTask')->willReturn($systemTask);

        new TaskRunEventRecorder($events, self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class))->started(7, $trigger, $definition, $count);
    }

    /** @return iterable<string, array{string, int, bool, ?string}> */
    public static function starts(): iterable
    {
        yield 'no targets' => ['manual', 0, false, "Started 'Inspect files'."];
        yield 'one target' => ['cli', 1, false, "Started 'Inspect files' on 1 file."];
        yield 'two targets' => ['search-bar', 2, false, "Started 'Inspect files' on 2 files."];
        yield 'many targets' => ['schedule-manual', 1234, false, "Started 'Inspect files' on 1,234 files."];
        yield 'one folder of a system task' => ['manual', 1, true, "Started 'Inspect files' on 1 folder."];
        yield 'folders of a system task' => ['manual', 3, true, "Started 'Inspect files' on 3 folders."];
        yield 'scan libraries button' => ['scan-all', 5, true, "Started 'Inspect files' on 5 folders."];
        yield 'background' => ['watch', 1, true, null];
        yield 'API call' => ['external', 1, false, null];
        yield 'script trigger' => ['script', 1, false, null];
        yield 'schedule' => ['schedule', 1, false, null];
        yield 'media manager' => ['sonarr', 1, false, null];
    }

    #[DataProvider('finishes')]
    public function testFinishEvents(string $trigger, string $status, string $message, ?TaskOutcome $outcome, LogLevel $level, ?EventType $type, ?string $sentence): void
    {
        $events = $this->createMock(EventRecorder::class);
        if ($type === null) {
            $events->expects($this->never())->method('record');
        } else {
            $events->expects($this->once())->method('record')->with($type, $sentence, 7);
        }
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getLabel')->willReturn('Inspect files');

        new TaskRunEventRecorder($events, self::createStub(\App\Tasks\Execution\Support\TaskEndNotifier::class))->finished(7, $trigger, $definition, $status, $message, $outcome, $level);
    }

    /** @return iterable<string, array{string, string, string, ?TaskOutcome, LogLevel, ?EventType, ?string}> */
    public static function finishes(): iterable
    {
        yield 'manual blank' => ['manual', 'completed', ' ', null, LogLevel::Error, EventType::TaskFinished, "'Inspect files' finished."];
        yield 'cli trim' => ['cli', 'completed', ' Done. ', null, LogLevel::Error, EventType::TaskFinished, 'Done.'];
        yield 'search canceled' => ['search-bar', 'canceled', 'Canceled.', null, LogLevel::Error, EventType::TaskCanceled, 'Canceled.'];
        yield 'schedule manual' => ['schedule-manual', 'completed', 'Done.', null, LogLevel::Error, EventType::TaskFinished, 'Done.'];
        yield 'background canceled' => ['watch', 'canceled', 'Canceled.', null, LogLevel::Error, null, null];
        yield 'background empty' => ['watch', 'completed', 'Done.', null, LogLevel::Error, null, null];
        yield 'background idle' => ['schedule', 'completed', 'Done.', new SystemTaskOutcome('Done.', notable: false), LogLevel::Error, null, null];
        yield 'manual idle' => ['manual', 'completed', 'Done.', new SystemTaskOutcome('Done.', notable: false), LogLevel::Error, EventType::TaskFinished, 'Done.'];
        yield 'failed' => ['watch', 'failed', 'Technical detail.', null, LogLevel::Error, EventType::TaskFailed, "'Inspect files' failed."];
        // A run that finished with errors says so rather than that it failed, for every task.
        yield 'finished with errors' => ['watch', 'completed_with_errors', 'Technical detail.', null, LogLevel::Warning, EventType::TaskFailed, "'Inspect files' finished with errors."];
        yield 'finished with errors and a closing sentence' => [
            'schedule',
            'completed_with_errors',
            'No change on 2 connections. The request for the recent changes of Jellyfin failed, so the next run asks again from the same place.',
            new SystemTaskOutcome('No change on 2 connections. The request for the recent changes of Jellyfin failed, so the next run asks again from the same place.', withErrors: true),
            LogLevel::Error,
            EventType::TaskFailed,
            "'Inspect files' finished with errors. No change on 2 connections. The request for the recent changes of Jellyfin failed, so the next run asks again from the same place.",
        ];
        yield 'finished with errors and no closing sentence' => ['manual', 'completed_with_errors', ' ', new SystemTaskOutcome('', withErrors: true), LogLevel::Error, EventType::TaskFailed, "'Inspect files' finished with errors."];
        yield 'info failure' => ['watch', 'failed', ' Refused. ', null, LogLevel::Info, EventType::TaskFailed, 'Refused.'];
        yield 'summary' => ['manual', 'completed', 'Ignored.', new TaskRunSummary(1, 1, 0, 0, 1, closingSentence: 'Converted one file.'), LogLevel::Error, EventType::TaskFinished, 'Converted one file.'];
        yield 'failed summary' => ['watch', 'failed', 'Ignored.', new TaskRunSummary(1, 0, 1, 0, 0, closingSentence: 'One file failed.'), LogLevel::Error, EventType::TaskFailed, 'One file failed.'];
        $who = [
            'sonarr' => 'Sonarr started this run after importing new files.',
            'radarr' => 'Radarr started this run after importing new files.',
            'lidarr' => 'Lidarr started this run after importing new music.',
            'bazarr' => 'Bazarr started this run after downloading subtitles.',
            'watch' => 'The file watcher started this run after files changed.',
            'schedule' => 'A schedule started this run.',
            'schedule-catchup' => 'A schedule started this run to catch up a missed time.',
            'auto' => 'Tabularr started this run on its own.',
            'auto-missing' => 'Tabularr started this run to fill in missing details.',
            'recent-changes' => 'Get Recent Changes from Managers and Servers started this run after a connection reported a change.',
            'external' => 'An API call started this run.',
            'script' => 'A script trigger started this run.',
        ];
        foreach ($who as $trigger => $sentence) {
            yield $trigger => [$trigger, 'completed', ' Done.  ', new SystemTaskOutcome('Done.'), LogLevel::Error, EventType::TaskFinished, 'Done. ' . $sentence];
        }
        yield 'closing line keeps its own last sentence' => [
            'watch',
            'completed',
            'Completed, but 1 path was skipped. See the scan log for the paths.',
            new SystemTaskOutcome('Completed, but 1 path was skipped. See the scan log for the paths.'),
            LogLevel::Error,
            EventType::TaskFinished,
            'Completed, but 1 path was skipped. See the scan log for the paths. The file watcher started this run after files changed.',
        ];
        yield 'closing line with no period' => ['schedule', 'completed', 'Scanned 3 files', new SystemTaskOutcome('Scanned 3 files'), LogLevel::Error, EventType::TaskFinished, 'Scanned 3 files. A schedule started this run.'];
        yield 'scan libraries button names no trigger' => ['scan-all', 'completed', 'Done.', new SystemTaskOutcome('Done.', notable: false), LogLevel::Error, EventType::TaskFinished, 'Done.'];
        // A system run whose line is empty names its task before its count, as a library scan's
        // event does, so the Events page and a notification say which task the count is about.
        $measured = SystemTaskCount::all(7, 'data folder', 'data folders', 'measured');
        yield 'count alone' => ['manual', 'completed', '7 data folders measured.', new SystemTaskOutcome('', count: $measured), LogLevel::Error, EventType::TaskFinished, "'Inspect files' finished: 7 data folders measured."];
        yield 'no changes needed alone' => ['manual', 'completed', 'No changes needed.', new SystemTaskOutcome('', count: new SystemTaskCount(0, 0, 'title', 'titles', 'changed')), LogLevel::Error, EventType::TaskFinished, "'Inspect files' finished: no changes needed."];
        yield 'count alone from a schedule' => ['schedule', 'completed', '7 data folders measured.', new SystemTaskOutcome('', count: $measured), LogLevel::Error, EventType::TaskFinished, "'Inspect files' finished: 7 data folders measured. A schedule started this run."];
        yield 'count after a line' => ['manual', 'completed', 'Plex did not answer. 7 data folders measured.', new SystemTaskOutcome('Plex did not answer.', count: $measured), LogLevel::Error, EventType::TaskFinished, 'Plex did not answer. 7 data folders measured.'];
        yield 'count alone with errors' => ['manual', 'completed_with_errors', '8 posters failed.', new SystemTaskOutcome('', withErrors: true, count: SystemTaskCount::all(0, 'poster', 'posters', 'saved', 8)), LogLevel::Error, EventType::TaskFailed, "'Inspect files' finished with errors. 8 posters failed."];
        yield 'unknown trigger' => ['other', 'completed', 'Done.', new SystemTaskOutcome('Done.'), LogLevel::Error, EventType::TaskFinished, 'Done.'];
    }

    public function testANotificationOfACountAloneNamesTheTask(): void
    {
        $notifier = $this->createMock(TaskEndNotifier::class);
        $notifier->expects($this->once())->method('describe')->with(7, "'Inspect files' finished: 7 data folders measured. A schedule started this run.", true);
        $definition = self::createStub(TaskDefinition::class);
        $definition->method('getLabel')->willReturn('Inspect files');
        $definition->method('isSystemTask')->willReturn(true);
        $outcome = new SystemTaskOutcome('', count: SystemTaskCount::all(7, 'data folder', 'data folders', 'measured'));

        new TaskRunEventRecorder(self::createStub(EventRecorder::class), $notifier)->finished(7, 'schedule', $definition, 'completed', $outcome->terminalMessage(), $outcome);
    }
}
