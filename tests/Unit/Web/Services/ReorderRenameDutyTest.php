<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeRename\OwedReorder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Services\ReorderRename;
use App\Web\Services\ReorderRenameDuty;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Library\OwedRenameRunsFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;

/**
 * A process killed after Reorder Files kept the choices and before it queued the rename leaves what it
 * wrote down, and the background runner keeps the choices and queues the rename, once.
 */
final class ReorderRenameDutyTest extends TestCase
{
    private const int GONE = 7;

    private OwedRenameRunsFactory $ledger;

    private SettableMonotonicClock $clock;

    private SpyLogger $logger;

    /** @var list<OwedReorder> */
    private array $carriedOut = [];

    /** @var list<Result<mixed>> What each attempt answers, the last one for good. */
    private array $answers = [];

    /** @var list<TaskJob> The runs of the rename since the choices were made. */
    private array $runs = [];

    /** The folder the library has the series in now, null when it no longer has it. */
    private ?string $folderNow = '/tv/Show';

    protected function setUp(): void
    {
        $this->ledger = new OwedRenameRunsFactory();
        $this->clock = new SettableMonotonicClock();
        $this->logger = new SpyLogger();
        $this->answers = [Result::successWithArray(['job_id' => 5])];
    }

    public function testTheRenameOfAKilledRequestIsQueuedOnce(): void
    {
        $this->owes(self::GONE);
        $duty = $this->duty();

        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(30, $duty->secondsUntilNextTick(), 'the next look comes later');
        $this->clock->advance(30);
        self::assertSame(ResultStatus::NoOp, $duty->tick()->getStatus());

        self::assertCount(1, $this->carriedOut);
        self::assertSame([30, '/tv/Show', 'themoviedb', [51 => ['e3'], 52 => ['e5']], '{"parts":[[1,2]]}'], [$this->carriedOut[0]->titleId, $this->carriedOut[0]->titlePath, $this->carriedOut[0]->service, $this->carriedOut[0]->answers, $this->carriedOut[0]->chosenParts]);
        self::assertSame([], $this->ledger->reorders->all()->getValue());
    }

    /** The process was killed after it queued the rename and before it deleted the row. */
    public function testARenameThatIsQueuedAlreadyIsNotQueuedAgain(): void
    {
        $this->owes(self::GONE);
        $this->runs = [$this->renameOn('/tv/Show')];

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([], $this->carriedOut);
        self::assertSame([], $this->ledger->reorders->all()->getValue());
    }

    /** A rename the person started from the card meanwhile names no parts, so it is not the one Reorder Files asked for. */
    public function testARenameWithoutThePartsIsAnotherOne(): void
    {
        $this->owes(self::GONE);
        $this->runs = [$this->renameOn('/tv/Show', '')];

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertCount(1, $this->carriedOut);
    }

    /** The folder was renamed or moved to another library before the runner looked, so the rename works on the folder the series is in now. */
    public function testTheRenameWorksOnTheFolderTheSeriesIsInNow(): void
    {
        $this->owes(self::GONE);
        $this->folderNow = '/anime/Show (2020)';
        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertSame(['/anime/Show (2020)'], array_map(static fn(OwedReorder $reorder): string => $reorder->titlePath, $this->carriedOut));

        $this->owes(self::GONE);
        $this->runs = [$this->renameOn('/anime/Show (2020)')];
        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertCount(1, $this->carriedOut, 'It is queued already.');
    }

    public function testASeriesTheLibraryNoLongerHasIsRenamedByNothing(): void
    {
        $this->owes(self::GONE);
        $this->folderNow = null;

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertSame([], $this->carriedOut);
        self::assertSame([], $this->ledger->reorders->all()->getValue());
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    public function testARunOnAnotherSeriesDoesNotCount(): void
    {
        $this->owes(self::GONE);
        $this->runs = [$this->renameOn('/tv/Other')];

        self::assertTrue($this->duty()->tick()->isSuccess());

        self::assertCount(1, $this->carriedOut);
    }

    /** A request at work is left to itself, and one that failed inside a server that goes on is taken up after ten minutes. */
    public function testARequestThatStillWorksIsLeftToItself(): void
    {
        $this->owes(1);
        self::assertTrue($this->duty()->tick()->isNoOp());
        self::assertSame([], $this->carriedOut);

        self::assertTrue($this->ledger->db->exec('DELETE FROM scan_owed_work_items'));
        $this->owes(1, time() - 601);
        self::assertTrue($this->duty()->tick()->isSuccess());
        self::assertCount(1, $this->carriedOut);
    }

    /** A database that is busy is asked again, and a rename that is refused is tried once and said. */
    public function testARefusedRenameIsSaidAndABusyDatabaseIsAskedAgain(): void
    {
        $this->owes(self::GONE);
        $this->answers = [Result::databaseFailure('database is locked'), Result::invalidArgumentFailure('The library is read only.')];
        $duty = $this->duty();

        $duty->tick()->log(new ResultHandler($this->logger), __METHOD__);
        self::assertCount(1, $this->ledger->reorders->all()->getValue());
        $this->clock->advance(30);
        $duty->tick()->log(new ResultHandler($this->logger), __METHOD__);

        self::assertCount(2, $this->carriedOut);
        self::assertSame([], $this->ledger->reorders->all()->getValue());
        self::assertStringContainsString('could not be queued now: The library is read only. Open Reorder Files again on the series.', \App\Core\Utils\NameMark::plain(implode("\n", $this->logger->messagesAt(LogLevel::Warning))));
    }

    private function owes(int $pid, ?int $at = null): void
    {
        self::assertTrue($this->ledger->reorders->write(new OwedReorder(0, 30, '/tv/Show', 'themoviedb', [51 => ['e3'], 52 => ['e5']], '{"parts":[[1,2]]}', new ProcessIdentity($pid, 'mark'), $at ?? time()))->isSuccess());
    }

    private function renameOn(string $path, string $parts = '{"parts":[[1,2]]}'): TaskJob
    {
        return TaskJob::fromRow(['id' => 9, 'task_key' => TaskKeys::of(RenameToEpisodeOrder::class), 'status' => 'queued', 'target_paths_json' => json_encode([$path], JSON_THROW_ON_ERROR), 'options_json' => json_encode(['chosen_parts' => $parts], JSON_THROW_ON_ERROR), 'created_at' => DbClock::now()])->getValue();
    }

    private function duty(): ReorderRenameDuty
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('createdSince')->willReturnCallback(fn(): Result => Result::successWithArray($this->runs));
        $rename = self::createStub(ReorderRename::class);
        $rename->method('inItsFolderNow')->willReturnCallback(fn(OwedReorder $reorder): Result => $this->folderNow === null ? Result::success() : Result::successWithObject($reorder->inFolder($this->folderNow)));
        $rename->method('carryOut')->willReturnCallback(function (OwedReorder $reorder): Result {
            $this->carriedOut[] = $reorder;

            return count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
        });

        return new ReorderRenameDuty($this->ledger->reorders, static fn(): ReorderRename => $rename, $jobs, new TaskRegistry(), $this->clock, new ResultHandler($this->logger), $this->logger, static fn(ProcessIdentity $writer): ProcessPresence => $writer->pid === self::GONE ? ProcessPresence::Gone : ProcessPresence::Running);
    }
}
