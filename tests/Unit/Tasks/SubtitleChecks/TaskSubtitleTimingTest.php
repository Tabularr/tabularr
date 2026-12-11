<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\MediaProcessing\Subtitles\Checks\SubtitleRewrite;
use App\MediaProcessing\Subtitles\Checks\VideoRewrite;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleChecks\TaskSubtitleTiming;
use App\Tasks\User\Convert\Remux;
use App\Tasks\User\Manage\JoinVideoParts;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\TestCase;

/**
 * Every built-in task that writes files says what it does to the timing of what it rewrites,
 * so a new task cannot carry a subtitle check by default, and the lists answer as they say.
 */
final class TaskSubtitleTimingTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../../src/Tasks/User';

    public function testEveryTaskThatWritesFilesIsOnOneSide(): void
    {
        $writers = [];
        $scanner = new TaskClassScanner();
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute === null) {
                continue;
            }
            $effect = TaskRegistry::fromAttribute($class, $attribute)->effect()?->value;
            if ($effect !== null && $effect !== 'report-only' && $effect !== 'connected-apps') {
                $writers[] = TaskSubtitleTiming::shortName($class);
            }
        }
        self::assertNotSame([], $writers, 'The task scan must find the tasks that write files.');

        $sides = [...TaskSubtitleTiming::TIMING_KEPT, ...TaskSubtitleTiming::VIDEO_TIMING_CHANGED, ...TaskSubtitleTiming::SUBTITLE_TIMING_CHANGED];
        self::assertSame(array_values(array_unique($sides)), $sides, 'A task is on one side only.');
        sort($writers);
        sort($sides);
        self::assertSame($writers, $sides, 'Each task that writes files keeps the timing of what it rewrites or changes it. Put it on its side.');
    }

    public function testARemuxCarriesAndAJoinPutsBack(): void
    {
        self::assertSame(VideoRewrite::TimingKept, TaskSubtitleTiming::video(Remux::class));
        self::assertSame(VideoRewrite::Cut, TaskSubtitleTiming::video(JoinVideoParts::class));
        self::assertSame(VideoRewrite::Cut, TaskSubtitleTiming::video('App\\Tasks\\Script\\SomeoneElsesScript'), 'A task nobody listed changes the timing.');
    }

    /** A sync started from Edit Subtitles changes the timing as one from the Task Picker does, so only a person marks the subtitle as checked. */
    public function testASyncChangesTheTimingWhereverItWasStarted(): void
    {
        self::assertSame(SubtitleRewrite::TimingKept, TaskSubtitleTiming::subtitle(CleanSubtitleFiles::class));
        self::assertSame(SubtitleRewrite::TimingChanged, TaskSubtitleTiming::subtitle(SyncSubtitleFiles::class));
    }
}
