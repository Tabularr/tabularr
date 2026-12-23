<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\SettingsRegistry;
use App\Core\Background\WorkPauseReason;
use App\Core\Utils\DbClock;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\WholeLibraryFolders;
use App\Tasks\System\RebuildFileAddedDatesSystemTask;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use App\Tasks\User\Convert\ConvertToMkv;
use App\Tasks\User\Convert\ConvertToMp4;
use App\Tasks\User\Rename\RenameFromMediaInfo;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Presenters\QueuedRunWaits;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * A queued run on the Tasks page names the run that holds it back while it waits, worked out from
 * the runs active when the page is drawn, so the line follows the queue rather than stay as it was
 * when the run was queued.
 */
final class QueuedRunWaitsTest extends TestCase
{
    private const string STORED = 'Waiting for a conflicting task to finish.';

    /**
     * A person's Rebuild Title Metadata queued while Rebuild File Added Dates runs names that run,
     * and once the dating ends it names the merge before it, which it still waits for.
     */
    public function testAPersonsMergeNamesTheRunItWaitsForAsTheQueueMoves(): void
    {
        $person = self::job(6002, self::merge(), 'queued');

        $whileDating = [self::job(6000, self::dating(), 'running'), self::job(6001, self::merge(), 'queued'), $person];
        self::assertSame('Waiting for Rebuild File Added Dates #6000 to finish.', self::lineFor($whileDating, $person));
        self::assertSame(
            'Waiting for Rebuild File Added Dates #6000 to finish.',
            self::lineFor($whileDating, $whileDating[1]),
            'The save\'s own merge waits for the dating too.',
        );

        $afterDating = [self::job(6001, self::merge(), 'running'), $person];
        self::assertSame('Waiting for Rebuild Title Metadata #6001 to finish.', self::lineFor($afterDating, $person));
    }

    /** A dating queued while a merge runs names the merge, because the two tasks conflict both ways. */
    public function testTheDatingNamesTheMergeItWaitsFor(): void
    {
        $dating = self::job(7, self::dating(), 'queued');

        self::assertSame('Waiting for Rebuild Title Metadata #5 to finish.', self::lineFor([self::job(5, self::merge(), 'cancel_requested'), $dating], $dating));
    }

    /** A run nothing holds back, a run that waits for a later start, and a run alone keep their line. */
    public function testARunNothingHoldsBackKeepsItsLine(): void
    {
        $alone = self::job(9, self::merge(), 'queued');
        self::assertSame(self::STORED, self::lineFor([$alone], $alone));

        $later = self::job(10, self::dating(), 'queued', DbClock::fromTimestamp(time() + SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS));
        self::assertSame(self::STORED, self::lineFor([self::job(8, self::merge(), 'running'), $later], $later));

        $behindWaiting = self::job(12, self::merge(), 'queued');
        self::assertSame(
            self::STORED,
            self::lineFor([self::job(11, self::merge(), 'queued', DbClock::fromTimestamp(time() + 300)), $behindWaiting], $behindWaiting),
            'A run that waits for a later start holds back no run queued after it.',
        );
    }

    /**
     * A run on a file waits for the run on its series' folder and names it, a later run on the
     * folder waits for the file's run, which is queued before it, and a dry run waits for neither.
     */
    public function testARunOnAFileNamesTheRunOnItsFolder(): void
    {
        $renames = self::job(20, TaskKeys::of(RenameFromMediaInfo::class), 'running', null, ['/tv/Show']);
        $file = self::job(21, TaskKeys::of(CleanSubtitleFiles::class), 'queued', null, ['/tv/Show/Season 1/a.mkv']);
        $other = self::job(22, TaskKeys::of(CleanSubtitleFiles::class), 'queued', null, ['/tv/Show 2/a.mkv']);
        $dry = self::job(23, TaskKeys::of(CleanSubtitleFiles::class), 'queued', null, ['/tv/Show/Season 1/b.mkv'], ['dry_run' => true]);
        $active = [$renames, $file, $other, $dry];

        self::assertSame('Waiting for Rename from MediaInfo #20 to finish.', self::lineFor($active, $file));
        self::assertSame(self::STORED, self::lineFor($active, $other), 'Another series whose name begins alike is another folder.');
        self::assertSame(self::STORED, self::lineFor($active, $dry), 'A dry run changes nothing.');

        $season = self::job(24, TaskKeys::of(ConvertToMkv::class), 'queued', null, ['/tv/Show/Season 1']);
        $blockedByWaiting = self::job(25, TaskKeys::of(CleanSubtitleFiles::class), 'queued', null, ['/tv/Show/Season 1/c.mkv']);
        $running = self::job(19, TaskKeys::of(CleanSubtitleFiles::class), 'running', null, ['/tv/Show/Season 1/a.mkv']);
        $active = [$running, $season, $blockedByWaiting];
        self::assertSame('Waiting for Clean Subtitle Files #19 to finish.', self::lineFor($active, $season));
        self::assertSame('Waiting for Convert to MKV #24 to finish.', self::lineFor($active, $blockedByWaiting), 'The season keeps its turn.');
    }

    /** A run in a library names the rename of the whole library it waits for, and waits for no conversion of it. */
    public function testARunInALibraryNamesOnlyARunThatMovesItsFiles(): void
    {
        $file = self::job(31, TaskKeys::of(CleanSubtitleFiles::class), 'queued', null, ['/tv/Show/a.mkv']);
        $converts = self::job(30, TaskKeys::of(ConvertToMkv::class), 'running', null, ['/tv']);
        $renames = self::job(30, TaskKeys::of(RenameFromMediaInfo::class), 'running', null, ['/tv']);

        self::assertSame(self::STORED, self::lineFor([$converts, $file], $file));
        self::assertSame('Waiting for Rename from MediaInfo #30 to finish.', self::lineFor([$renames, $file], $file));
    }

    /**
     * Once a conversion has run for ten minutes, the run that waits for it still names it, and a
     * later run that only waited its turn behind that one waits for nothing.
     */
    public function testALaterRunNamesNoWaitingRunThatGaveUpItsTurn(): void
    {
        $waits = self::job(41, TaskKeys::of(RenameFromMediaInfo::class), 'queued', null, ['/tv']);
        $later = self::job(42, TaskKeys::of(CleanSubtitleFiles::class), 'queued', null, ['/tv/Other/a.mkv']);
        $converting = static fn(int $for): TaskJob => self::job(40, TaskKeys::of(ConvertToMkv::class), 'running', null, ['/tv/Show'], [], DbClock::fromTimestamp(time() - $for));

        $young = [$converting(60), $waits, $later];
        self::assertSame('Waiting for Convert to MKV #40 to finish.', self::lineFor($young, $waits));
        self::assertSame('Waiting for Rename from MediaInfo #41 to finish.', self::lineFor($young, $later));

        $old = [$converting(SettingsRegistry::QUEUE_TURN_YIELD_SECONDS), $waits, $later];
        self::assertSame('Waiting for Convert to MKV #40 to finish.', self::lineFor($old, $waits));
        self::assertSame(self::STORED, self::lineFor($old, $later));
    }

    /** A conversion names the run it stays behind, also once that run gave up its turn, and a later run on its file names neither. */
    public function testAConversionNamesTheWaitingRunItStaysBehind(): void
    {
        $converting = self::job(50, TaskKeys::of(ConvertToMkv::class), 'running', null, ['/tv/Show/a.mp4'], [], DbClock::fromTimestamp(time() - SettingsRegistry::QUEUE_TURN_YIELD_SECONDS));
        $renames = self::job(51, TaskKeys::of(RenameFromMediaInfo::class), 'queued', null, ['/tv']);
        $conversion = self::job(52, TaskKeys::of(ConvertToMp4::class), 'queued', null, ['/tv/Other/b.mkv']);
        $repeat = self::job(53, TaskKeys::of(ConvertToMkv::class), 'queued', null, ['/tv/Other/b.mkv']);
        $elsewhere = self::job(54, TaskKeys::of(ConvertToMkv::class), 'queued', null, ['/movies/c.mp4']);
        $cleans = self::job(55, TaskKeys::of(CleanSubtitleFiles::class), 'queued', null, ['/tv/Other/b.mkv']);
        $active = [$converting, $renames, $conversion, $repeat, $elsewhere, $cleans];

        self::assertSame('Waiting for Convert to MKV #50 to finish.', self::lineFor($active, $renames));
        self::assertSame('Waiting for Rename from MediaInfo #51 to finish.', self::lineFor($active, $conversion));
        self::assertSame('Waiting for Convert to MP4 #52 to finish.', self::lineFor($active, $repeat));
        self::assertSame(self::STORED, self::lineFor($active, $elsewhere));
        self::assertSame(self::STORED, self::lineFor($active, $cleans));
    }

    /** While a package replaces the program every run in the queue waits for that, whatever else holds it, and a run with a later start keeps its line. */
    public function testEveryQueuedRunNamesTheUpdateWhileThePackageReplacesTheProgram(): void
    {
        $running = self::job(60, TaskKeys::of(ConvertToMkv::class), 'running', null, ['/tv/Show/a.mp4']);
        $behind = self::job(61, TaskKeys::of(ConvertToMkv::class), 'queued', null, ['/tv/Show/a.mp4']);
        $later = self::job(62, TaskKeys::of(ConvertToMkv::class), 'queued', DbClock::fromTimestamp(time() + 3600), ['/tv/b.mp4']);
        $waits = QueuedRunWaits::of([$running, $behind, $later], new TaskRegistry(), WholeLibraryFolders::of(['/tv']), WorkPauseReason::ProgramReplacement);

        self::assertSame('Waiting for the update of Tabularr to finish.', $waits->lineFor($behind, self::STORED));
        self::assertSame(self::STORED, $waits->lineFor($later, self::STORED));
        self::assertSame(self::STORED, $waits->lineFor($running, self::STORED));
    }

    /** @param list<TaskJob> $active */
    private static function lineFor(array $active, TaskJob $job): string
    {
        return QueuedRunWaits::of($active, new TaskRegistry(), WholeLibraryFolders::of(['/tv']))->lineFor($job, self::STORED);
    }

    private static function dating(): string
    {
        return TaskKeys::of(RebuildFileAddedDatesSystemTask::class);
    }

    private static function merge(): string
    {
        return TaskKeys::of(RebuildTitleMetadataSystemTask::class);
    }

    /**
     * @param list<string> $paths
     * @param array<string, mixed> $options
     */
    private static function job(int $id, string $taskKey, string $status, ?string $notBefore = null, array $paths = [], array $options = [], ?string $startedAt = null): TaskJob
    {
        return new TaskJob(
            id               : $id,
            taskKey          : $taskKey,
            status           : $status,
            percent          : 0,
            targetPaths      : $paths,
            triggerSource    : 'auto',
            latestLogLine    : self::STORED,
            errorMessage     : null,
            resultTotal      : 0,
            resultEvaluated  : 0,
            resultFailed     : 0,
            resultSkipped    : 0,
            resultChanged    : 0,
            options          : $options,
            plan             : [],
            workerPid        : null,
            cancelRequestedAt: null,
            canceledAt       : null,
            queuedAt         : '2026-12-14 22:26:53',
            startedAt        : $startedAt,
            finishedAt       : null,
            createdAt        : '2026-12-14 22:26:53',
            updatedAt        : '2026-12-14 22:26:53',
            notBefore        : $notBefore,
        );
    }
}
