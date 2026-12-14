<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\RebuildTitleMetadataSystemTask;
use App\Web\Services\RebuildTitleMetadataTaskLauncher;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The canonical re-merge must go through a task, never the request.
 *
 * Run inline it took ~37 seconds on the reference library even writing nothing, held the PHP
 * session lock for all of it, and so froze every other page in the browser. The reported
 * "switching preferred metadata hangs the whole app".
 */
final class RebuildTitleMetadataTaskLauncherTest extends TestCase
{
    /**
     * Every save asks for a run. A run already reading the old precedence never goes back to
     * the titles it has passed, so it cannot stand in for this one, and the queue folds a
     * repeat into a run still waiting in it.
     */
    public function testEverySaveAsksForAWholeLibraryMerge(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())
            ->method('launch')
            ->with([
                'task_key'       => TaskKeys::of(RebuildTitleMetadataSystemTask::class),
                'target_paths'   => [],
                'trigger_source' => 'auto',
            ])
            ->willReturn(Result::successWithArray(['job_id' => 7, 'status' => 'queued']));

        self::assertTrue((new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(false), self::createStub(ShownEpisodeRepository::class), self::fileDates(false)))->launch()->isSuccess());
    }

    /**
     * A connection turned on or off owes a merge of only the titles it holds, so the run it asks for
     * merges only the titles waiting, and a save that left none waiting asks for no run.
     */
    public function testTheTitlesWaitingAreMergedInARunOfTheirOwn(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())
            ->method('launchNow')
            ->with([
                'task_key'       => TaskKeys::of(RebuildTitleMetadataSystemTask::class),
                'target_paths'   => [],
                'trigger_source' => 'auto',
                'options'        => [RebuildTitleMetadataSystemTask::OWED_ONLY => true],
            ])
            ->willReturn(Result::successWithArray(['job_id' => 8, 'status' => 'queued']));

        self::assertTrue((new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(true), self::createStub(ShownEpisodeRepository::class), self::fileDates(false)))->launchForTitlesWaiting()->isSuccess());
        self::assertTrue((new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(false), self::createStub(ShownEpisodeRepository::class), self::fileDates(false)))->launchForTitlesWaiting()->isNoOp());
    }

    /**
     * A media server turned on or off owes its files their File Added date, which the run dates
     * again first, so a save that left only those waiting still asks for the run.
     */
    public function testFilesWaitingForTheirDateAskForTheRunToo(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchNow')
            ->with(self::callback(static fn(array $launch): bool => ($launch['options'] ?? null) === [RebuildTitleMetadataSystemTask::OWED_ONLY => true]))
            ->willReturn(Result::successWithArray(['job_id' => 10, 'status' => 'queued']));

        self::assertTrue((new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(false), self::createStub(ShownEpisodeRepository::class), self::fileDates(true)))->launchForTitlesWaiting()->isSuccess());
    }

    private static function fileDates(bool $any): FileAddedDatesOwed
    {
        return self::createConfiguredStub(FileAddedDatesOwed::class, ['anyOwed' => Result::successWithBool($any)]);
    }

    /**
     * A change of Specials Shown as Another Episode owes a merge of each series with a special a
     * media server shows, as titles that only gained values, so the guard judges their specials
     * again in a run of their own, and a library where no server shows a special asks for none.
     */
    public function testAChangeOfJudgingSpecialsMergesTheSeriesWithSpecialsOnAServer(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launchNow')
            ->with(self::callback(static fn(array $launch): bool => ($launch['options'] ?? null) === [RebuildTitleMetadataSystemTask::OWED_ONLY => true]))
            ->willReturn(Result::successWithArray(['job_id' => 9, 'status' => 'queued']));
        $owedTitles = [];
        $owed = self::createStub(MediaTitleOwedMergeRepository::class);
        $owed->method('owe')->willReturnCallback(static function (array $titleIds, bool $dataWent) use (&$owedTitles): Result {
            $owedTitles[] = [$titleIds, $dataWent];

            return Result::success('Owed.');
        });
        $owed->method('anyOwed')->willReturn(Result::successWithBool(true));

        self::assertTrue((new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), $owed, self::specials([4, 9]), self::fileDates(false)))->launchForSpecialsJudgedAgain()->isSuccess());
        self::assertSame([[[4, 9], false]], $owedTitles);
        self::assertTrue((new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(true), self::specials([]), self::fileDates(false)))->launchForSpecialsJudgedAgain()->isNoOp());
    }

    /** @param list<int> $series */
    private static function specials(array $series): ShownEpisodeRepository
    {
        $shown = self::createStub(ShownEpisodeRepository::class);
        $shown->method('seriesWithSpecialsShown')->willReturn(Result::successWithArray($series));

        return $shown;
    }

    private static function owed(bool $any): MediaTitleOwedMergeRepository
    {
        $owed = self::createStub(MediaTitleOwedMergeRepository::class);
        $owed->method('anyOwed')->willReturn(Result::successWithBool($any));

        return $owed;
    }

    /** The caller tells the user, so a refusal reaches it unchanged. */
    public function testARefusalReachesTheCaller(): void
    {
        $handler = self::createStub(TaskHandler::class);
        $refusal = Result::commandFailure('The queue is closed.');
        $handler->method('launch')->willReturn($refusal);

        self::assertSame($refusal, (new RebuildTitleMetadataTaskLauncher($handler, new TaskRegistry(), self::owed(false), self::createStub(ShownEpisodeRepository::class), self::fileDates(false)))->launch());
    }

    /** The fold is the queue's, and it applies only to a task that never runs twice at once. */
    public function testTheMergeNeverRunsTwiceAtOnce(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(RebuildTitleMetadataSystemTask::class));

        self::assertNotNull($definition);
        self::assertFalse($definition->allowDuplicateWhileRunning());
    }
}
