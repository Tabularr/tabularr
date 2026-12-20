<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Downloads;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionReach;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\WritePolicy;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Scanner\EdgeHashReader;
use App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use App\MediaProcessing\Subtitles\Checks\SubtitleRewrite;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadLookup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadReader;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRefusal;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequest;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestAction;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestRepository;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestRunner;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerRequestState;
use App\MediaProcessing\Subtitles\Downloads\SubtitleRejection;
use App\MediaProcessing\Subtitles\Downloads\SubtitleRejections;
use App\MediaProcessing\Subtitles\Downloads\SubtitleRequestNames;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResync;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResyncProgress;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResyncs;
use App\MediaProcessing\Subtitles\Downloads\SubtitleResyncTicket;
use App\MediaProcessing\Subtitles\Downloads\SubtitleSyncShift;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\Files\AttributeCachingMount;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\Subtitles\CueListLoaderFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The runner sends each waiting request to the subtitle manager and records how it ended.
 *
 * Delete and Blacklist is done when the subtitle manager deleted the file, and the file's row is
 * then marked gone from disk, so the row leaves New Subtitles. Ask Bazarr to Sync keeps the
 * subtitle as it was, waits for the sync's end, and says what the sync moved by comparing the
 * file before and after, and the new version is recorded as a rewrite of its timing.
 */
final class SubtitleManagerRequestRunnerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnection $db;
    private SubtitleManagerRequestRepository $requests;
    private string $folder;
    private string $path;

    /** @var list<string> what the fake subtitle manager was asked */
    private array $asked = [];

    /** @var list<Result<SubtitleDownloadOutcome>> */
    private array $rejectAnswers = [];

    /** @var list<Result<SubtitleResyncProgress>> */
    private array $progressAnswers = [];

    /** The text the fake subtitle manager writes when its sync ends, or null to leave the file. */
    private ?string $syncWrites = null;

    /** Whether the fake subtitle manager deletes the file when it blacklists it. */
    private bool $deletes = true;

    /**
     * The text of the subtitle the fake subtitle manager saves at the same name inside its first
     * blacklist request, as Bazarr 1.5 does when its search finds another subtitle of the same
     * language, whether or not its answer comes back in time, or null for none.
     */
    private ?string $savesInItsPlace = null;

    /** @var list<array{int, string}> the files marked gone, with the reason */
    private array $gone = [];

    /** @var list<string> the sentence of each toast a failed request raised */
    private array $toasts = [];

    /** @var list<array{array<mixed>, string, bool}> what each run told the pages: the requests, the sentence, and whether all did what was asked */
    private array $ended = [];

    /** @var list<array{int, int, SubtitleRewrite}> the rewrites recorded */
    private array $rewrites = [];

    /** Whether Library Access lets the subtitle file change, which both requests do. */
    private ?WritePolicy $writePolicy = null;

    /** The name the toasts give the subtitle, or '' when Tabularr cannot read it. */
    private string $name = 'the English subtitle file ending in .en.srt of Show, Season 1, Episode 2';

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        (new RuntimeSchema())->ensure($this->db);
        $main = new class ($this->db) extends MainDatabase {
            public function __construct(private SqliteConnection $handle) {}

            public function getDb(): SqliteConnection
            {
                return $this->handle;
            }
        };
        $this->requests = new SubtitleManagerRequestRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
        $this->folder = $this->createTemporaryDirectory('subtitle-manager-requests');
        $this->path = $this->folder . '/Show - S01E02.en.srt';
        file_put_contents($this->path, self::srt(0));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testDeleteAndBlacklistIsDoneWhenTheManagerDeletedTheFileAndTheRowLeavesThePage(): void
    {
        $this->rejectAnswers = [Result::successWithObject(SubtitleDownloadOutcome::Found)];

        $ran = $this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['done' => 1, 'failed' => 0, 'declined' => 0, 'stopped' => false], self::counts($ran));
        self::assertSame(['reject'], $this->asked);
        self::assertSame([[40, DeleteReason::MISSING]], $this->gone);
        $request = $this->request();
        self::assertSame(SubtitleManagerRequestState::Done, $request->state);
        self::assertSame(NameMark::fromStars('Bazarr deleted the subtitle, keeps it from being downloaded again, and searches for another one, which *New Subtitles* lists when Bazarr downloads it.'), $request->message);
    }

    /**
     * On a network mount that answers `stat()` from its attribute cache, a file Bazarr deleted
     * still reads as there for up to a minute, so whether it is still there is asked by opening
     * it, which the mount answers from the server.
     */
    public function testAFileTheManagerDeletedOnAMountThatCachesItsAttributesIsGone(): void
    {
        AttributeCachingMount::register();
        try {
            $this->path = AttributeCachingMount::path($this->path);
            $this->rejectAnswers = [Result::successWithObject(SubtitleDownloadOutcome::Found)];

            $ran = $this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...));

            self::assertSame(['done' => 1, 'failed' => 0, 'declined' => 0, 'stopped' => false], self::counts($ran));
            self::assertSame([[40, DeleteReason::MISSING]], $this->gone);
            self::assertSame(NameMark::fromStars('Bazarr deleted the subtitle, keeps it from being downloaded again, and searches for another one, which *New Subtitles* lists when Bazarr downloads it.'), $this->request()->message);
        } finally {
            AttributeCachingMount::unregister();
        }
    }

    /**
     * Bazarr refuses a subtitle it has not indexed yet, which it does in the seconds after a
     * download, so it is asked once more, and a second refusal in Bazarr's own words is Bazarr
     * declining, which the run counts apart from a failure.
     */
    public function testARefusedBlacklistIsAskedOnceMoreAndEndsWithTheManagersWords(): void
    {
        $this->deletes = false;
        $declined = static fn(): Result => Result::dependencyFailure('Bazarr refused the request: Subtitles file not found or permission issue.')->withFailureReason(SubtitleManagerRefusal::Declined);
        $this->rejectAnswers = [$declined(), $declined()];

        $ran = $this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['done' => 0, 'failed' => 0, 'declined' => 1, 'stopped' => false], self::counts($ran));
        self::assertSame(SubtitleManagerRequestState::Failed, $this->request()->state, 'The row still says the request did not end as asked.');
        self::assertSame(['reject', 'reject'], $this->asked);
        self::assertSame([], $this->gone);
        self::assertSame('Bazarr did not delete and blacklist the subtitle. Bazarr refused the request: Subtitles file not found or permission issue.', $this->request()->message);
    }

    /**
     * Bazarr 1.5 searches for the next subtitle inside the blacklist request and saves it at the
     * name the blacklisted one had, and a sync after the download can keep the answer from
     * coming back in time. The request is not sent again, because the newest download at that
     * name is now the other subtitle, which a second request would delete and blacklist, and the
     * file's row is left to follow the new subtitle rather than marked gone.
     */
    public function testABlacklistThatTimedOutAfterAnotherSubtitleTookTheNameIsNotSentAgain(): void
    {
        $this->savesInItsPlace = self::srt(3);
        $this->rejectAnswers = [Result::dependencyFailure('Bazarr did not answer: Operation timed out after 180001 milliseconds')];

        $ran = $this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['reject'], $this->asked, 'The other subtitle at the name was not blacklisted.');
        self::assertSame(self::srt(3), file_get_contents($this->path), 'The other subtitle is still beside the video.');
        self::assertSame([], $this->gone, 'The row follows the subtitle now at its path.');
        self::assertSame(['done' => 1, 'failed' => 0, 'declined' => 0, 'stopped' => false], self::counts($ran));
        self::assertSame(SubtitleManagerRequestState::Done, $this->request()->state);
        self::assertSame(NameMark::fromStars('Bazarr deleted the subtitle, keeps it from being downloaded again, and saved another one at its name, which *New Subtitles* lists in its place.'), $this->request()->message);
    }

    /** The same answer that comes back in time says what Bazarr did, and not that the file is still there. */
    public function testABlacklistAnsweredAfterAnotherSubtitleTookTheNameIsDone(): void
    {
        $this->savesInItsPlace = self::srt(3);

        $ran = $this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['done' => 1, 'failed' => 0, 'declined' => 0, 'stopped' => false], self::counts($ran));
        self::assertSame(['reject'], $this->asked);
        self::assertSame([], $this->gone);
        self::assertSame([], $this->toasts);
        self::assertSame(NameMark::fromStars('Bazarr deleted the subtitle, keeps it from being downloaded again, and saved another one at its name, which *New Subtitles* lists in its place.'), $this->request()->message);
    }

    /** A subtitle manager that does not answer is a failure of the run, not a decline. */
    public function testABlacklistTheManagerDidNotAnswerIsAFailure(): void
    {
        $this->deletes = false;
        $this->rejectAnswers = [Result::dependencyFailure('Bazarr did not answer: Connection refused'), Result::dependencyFailure('Bazarr did not answer: Connection refused')];

        $ran = $this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['done' => 0, 'failed' => 1, 'declined' => 0, 'stopped' => false], self::counts($ran));
    }

    /**
     * A request that did not end as asked raises one toast with why on every open page, because
     * the person who pressed the button may have left the row, and a request that ended as asked
     * raises none.
     */
    /**
     * A subtitle manager that did not answer is asked once, not once more after the retry wait, and
     * not again for the next request of the run, and the run names it for the task's message.
     */
    public function testASubtitleManagerThatDidNotAnswerIsNotAskedAgainInTheRun(): void
    {
        $this->deletes = false;
        $this->rejectAnswers = [Result::dependencyFailure('Bazarr did not answer at localhost:6767; nothing is accepting connections there.')->withFailureReason(ConnectionFailure::Refused)];
        $ids = [...$this->ask(SubtitleManagerRequestAction::Reject, 1), ...$this->ask(SubtitleManagerRequestAction::Reject, 2)];

        $ran = $this->runner()->run($ids, self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['reject'], $this->asked);
        self::assertSame(['Bazarr'], $ran->getValue()['notRead']->names());
        self::assertSame(2, $ran->getValue()['failed']);
        self::assertNotNull($ran->getValue()['onlyOutages']);
        self::assertSame(['bazarr'], array_column($ran->getValue()['onlyOutages']->waiting, 'id'), 'The monitor holds Bazarr available, so the run waits for what it finds.');
    }

    /**
     * A subtitle manager the connection monitor holds unavailable is not asked, and the row and
     * the toast say that the request was not sent, since when the subtitle manager has been
     * unavailable, and what the person can do, in words that name no part of Tabularr's inside.
     */
    public function testASubtitleManagerTheMonitorHoldsUnavailableIsNotAsked(): void
    {
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), [
            'bazarr' => new ConnectionOutage('2026-12-09 15:14:00', 'Bazarr did not answer at localhost:6767; nothing is accepting connections there.'),
        ]);

        $ran = $this->runner($reach)->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([], $this->asked);
        self::assertSame(['Bazarr'], $ran->getValue()['notRead']->names());
        self::assertSame([], $ran->getValue()['onlyOutages']?->waiting);
        self::assertSame(UnbrokenTimes::in(NameMark::fromStars('The request was not sent, because Bazarr has been unavailable since 2026-12-09 15:14:00. Check Bazarr on the *Connections* page of *Settings*, and try again once it is available.')), $this->request()->message);
        self::assertSame([UnbrokenTimes::in(NameMark::fromStars('The request about the English subtitle file ending in .en.srt of Show, Season 1, Episode 2 was not sent, because Bazarr has been unavailable since 2026-12-09 15:14:00. Check Bazarr on the *Connections* page of *Settings*, and try again once it is available.'))], $this->toasts);
    }

    /**
     * The second request of a run to a held subtitle manager says it was not sent, as the first
     * does, and never that the subtitle manager did not answer an earlier request, because it was
     * never asked.
     */
    public function testEveryRequestToAHeldSubtitleManagerSaysItWasNotSent(): void
    {
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), [
            'bazarr' => new ConnectionOutage('2026-12-09 15:14:00', 'Bazarr did not answer at localhost:6767; nothing is accepting connections there.'),
        ]);
        $ids = [...$this->ask(SubtitleManagerRequestAction::Reject, 1), ...$this->ask(SubtitleManagerRequestAction::Reject, 2)];

        $ran = $this->runner($reach)->run($ids, self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame([], $this->asked);
        $left = UnbrokenTimes::in(NameMark::fromStars('The request was not sent, because Bazarr has been unavailable since 2026-12-09 15:14:00. Check Bazarr on the *Connections* page of *Settings*, and try again once it is available.'));
        self::assertSame([$left, $left], array_map(static fn(SubtitleManagerRequest $request): string => $request->message, $this->requests->byIds($ids)->getValue()));
    }

    public function testARequestThatDidNotEndAsAskedRaisesAToastWithWhy(): void
    {
        $this->deletes = false;
        $this->rejectAnswers = [Result::dependencyFailure('Bazarr did not answer: Connection refused'), Result::dependencyFailure('Bazarr did not answer: Connection refused')];

        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...))->isSuccess());

        self::assertStringStartsWith('Bazarr did not delete and blacklist the subtitle.', $this->request()->message);
        self::assertCount(1, $this->toasts);
        self::assertStringStartsWith('Bazarr did not delete and blacklist the English subtitle file ending in .en.srt of Show, Season 1, Episode 2.', $this->toasts[0]);
    }

    /**
     * The toast names the subtitle, so two failures at once are told apart, while the row's alert
     * keeps its short sentence, because the row already shows which subtitle it is.
     */
    public function testTheToastOfAFileNoLongerAtItsPathNamesTheSubtitle(): void
    {
        unlink($this->path);

        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...))->isSuccess());

        self::assertSame('The subtitle file is no longer at its path, so the request was not sent.', $this->request()->message);
        self::assertSame(['The English subtitle file ending in .en.srt of Show, Season 1, Episode 2 is no longer at its path, so the request was not sent.'], $this->toasts);
    }

    /** The Read Only sentence follows the name unchanged, so the toast keeps its button to the switch. */
    public function testTheToastOfARequestReadOnlyKeptNamesTheSubtitleBeforeTheRefusal(): void
    {
        $this->writePolicy = FixedWritePolicy::globallyReadOnly();

        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...))->isSuccess());

        self::assertSame(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, $this->request()->message);
        self::assertSame(['Tabularr did not send the request about the English subtitle file ending in .en.srt of Show, Season 1, Episode 2. ' . WritePolicy::GLOBAL_READ_ONLY_MESSAGE], $this->toasts);
    }

    public function testTheToastOfARequestNotSentAfterAnUnansweredOneNamesItsSubtitle(): void
    {
        $this->deletes = false;
        $this->rejectAnswers = [Result::dependencyFailure('Bazarr did not answer at localhost:6767; nothing is accepting connections there.')->withFailureReason(ConnectionFailure::Refused)];
        $ids = [...$this->ask(SubtitleManagerRequestAction::Reject, 1), ...$this->ask(SubtitleManagerRequestAction::Reject, 2)];

        self::assertTrue($this->runner()->run($ids, self::noWait(...))->isSuccess());

        self::assertSame([
            'Bazarr did not delete and blacklist the English subtitle file ending in .en.srt of Show, Season 1, Episode 2. Bazarr did not answer at localhost:6767; nothing is accepting connections there.',
            'Bazarr did not answer an earlier request of this run, so Tabularr did not send the request about the English subtitle file ending in .en.srt of Show, Season 1, Episode 2.',
        ], $this->toasts);
        self::assertSame('Bazarr did not answer an earlier request of this run, so Tabularr did not send this one.', $this->requests->byIds($ids)->getValue()[1]->message);
    }

    public function testTheToastsOfTheManagersOwnAnswersNameTheSubtitle(): void
    {
        $this->deletes = false;
        $this->rejectAnswers = [Result::successWithObject(SubtitleDownloadOutcome::NotListed)];
        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject, 1), self::noWait(...))->isSuccess());
        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject, 2), self::noWait(...))->isSuccess());

        self::assertSame([
            "Bazarr's history lists no download of the English subtitle file ending in .en.srt of Show, Season 1, Episode 2, so Bazarr has nothing to blacklist.",
            'Bazarr blacklisted the English subtitle file ending in .en.srt of Show, Season 1, Episode 2 but did not delete it, so the file is still beside the video.',
        ], $this->toasts);
    }

    public function testTheToastsOfASyncThatChangedNothingNameTheSubtitle(): void
    {
        $this->progressAnswers = [Result::successWithObject(SubtitleResyncProgress::endedWithoutSync())];
        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Resync, 1), self::noWait(...))->isSuccess());
        $this->progressAnswers = [Result::successWithObject(SubtitleResyncProgress::synced(new SubtitleSyncShift(0, 1.0)))];
        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Resync, 2), self::noWait(...))->isSuccess());
        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Resync, 3), self::noWait(...))->isSuccess());

        self::assertSame([
            "Bazarr's sync ended without changing the English subtitle file ending in .en.srt of Show, Season 1, Episode 2. Bazarr's own log says why, which is often that ffsubsync could not read the video's sound.",
            "Bazarr's sync found that the English subtitle file ending in .en.srt of Show, Season 1, Episode 2 already lines up with the video's sound, and left it as it was.",
            'Bazarr did not finish the sync of the English subtitle file ending in .en.srt of Show, Season 1, Episode 2 within 15 minutes. Its sync may still end later, and the next scan reads the subtitle then.',
        ], $this->toasts);
    }

    public function testTheToastsOfACancelNameEachSubtitle(): void
    {
        $ids = [...$this->ask(SubtitleManagerRequestAction::Resync), ...$this->ask(SubtitleManagerRequestAction::Reject, 2)];

        self::assertTrue($this->runner()->run($ids, static fn(int $seconds): bool => false)->isSuccess());

        self::assertSame([
            'The task stopped while Bazarr synced the English subtitle file ending in .en.srt of Show, Season 1, Episode 2, so Tabularr does not know what the sync changed.',
            'The task stopped before it sent the request about the English subtitle file ending in .en.srt of Show, Season 1, Episode 2.',
        ], $this->toasts);
    }

    /** A subtitle whose row Tabularr cannot read has no name, so its toast says what the row says. */
    public function testTheToastOfASubtitleWithNoNameIsTheRowsSentence(): void
    {
        $this->name = '';
        unlink($this->path);

        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...))->isSuccess());

        self::assertSame(['The subtitle file is no longer at its path, so the request was not sent.'], $this->toasts);
    }

    /**
     * The sentence of a subtitle manager that did not answer is the one a person reads, as the
     * Test button words it, and the request the client sent stays in the line the Events page
     * shows, which the client logged.
     */
    public function testATimeTheManagerDidNotAnswerLeavesTheRequestLineToTheEventsPage(): void
    {
        $this->deletes = false;
        $this->rejectAnswers = [Result::dependencyFailure('Bazarr did not answer at localhost:6767; nothing is accepting connections there. GET http://localhost:6767/api/episodes/history?length=200: Failed to connect to localhost port 6767 after 0 ms: Could not connect to server')->withFailureReason(ConnectionFailure::Refused)];

        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...))->isSuccess());

        self::assertSame('Bazarr did not delete and blacklist the subtitle. Bazarr did not answer at localhost:6767; nothing is accepting connections there.', $this->request()->message);
        self::assertSame(['Bazarr did not delete and blacklist the English subtitle file ending in .en.srt of Show, Season 1, Episode 2. Bazarr did not answer at localhost:6767; nothing is accepting connections there.'], $this->toasts);
    }

    /**
     * When the run ends, every open page hears how the requests it sent ended, with their ids, so
     * the line New Subtitles showed when they were asked says what happened: the request's own
     * sentence for one request that did what it asked, nothing for one that did not, whose toast
     * says why, and how many of several did what was asked, by the connection's name, otherwise.
     */
    public function testTheRunTellsThePagesHowItsRequestsEnded(): void
    {
        $one = $this->ask(SubtitleManagerRequestAction::Reject);
        self::assertTrue($this->runner()->run($one, self::noWait(...))->isSuccess());
        file_put_contents($this->path, self::srt(0));
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), [
            'bazarr' => new ConnectionOutage('2026-12-09 15:14:00', 'Bazarr did not answer at localhost:6767; nothing is accepting connections there.'),
        ]);
        $held = $this->ask(SubtitleManagerRequestAction::Reject, 2);
        self::assertTrue($this->runner($reach)->run($held, self::noWait(...))->isSuccess());
        $two = [...$this->ask(SubtitleManagerRequestAction::Resync, 3), ...$this->ask(SubtitleManagerRequestAction::Resync, 4)];
        self::assertTrue($this->runner($reach)->run($two, self::noWait(...))->isSuccess());

        self::assertSame([
            [$one, NameMark::fromStars('Bazarr deleted the subtitle, keeps it from being downloaded again, and searches for another one, which *New Subtitles* lists when Bazarr downloads it.'), true],
            [$held, '', false],
            [$two, 'Bazarr did not sync 2 subtitles. The row of each subtitle says why.', false],
        ], $this->ended);
    }

    /**
     * A Delete and Blacklist the subtitle manager did not answer says why once, in its toast, so
     * the line above the list says nothing when the run ends rather than the toast's sentence again.
     */
    public function testTheLineAboveTheListLeavesTheFailureOfOneRequestToItsToast(): void
    {
        $this->deletes = false;
        $this->rejectAnswers = [Result::dependencyFailure('Bazarr did not answer at localhost:6767; nothing is accepting connections there.')->withFailureReason(ConnectionFailure::Refused)];
        $one = $this->ask(SubtitleManagerRequestAction::Reject);

        self::assertTrue($this->runner()->run($one, self::noWait(...))->isSuccess());

        self::assertSame(['Bazarr did not delete and blacklist the English subtitle file ending in .en.srt of Show, Season 1, Episode 2. Bazarr did not answer at localhost:6767; nothing is accepting connections there.'], $this->toasts);
        self::assertSame([[$one, '', false]], $this->ended);
    }

    public function testARequestThatEndedAsAskedRaisesNoToast(): void
    {
        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...))->isSuccess());

        self::assertSame(SubtitleManagerRequestState::Done, $this->request()->state);
        self::assertSame([], $this->toasts);
    }

    /** A subtitle the manager's history no longer lists is the manager's answer, so it is declined. */
    public function testABlacklistOfASubtitleTheHistoryNoLongerListsIsDeclined(): void
    {
        $this->rejectAnswers = [Result::successWithObject(SubtitleDownloadOutcome::NotListed)];

        $ran = $this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['done' => 0, 'failed' => 0, 'declined' => 1, 'stopped' => false], self::counts($ran));
    }

    public function testASyncThatMovedTheSubtitleSaysHowFarAndRecordsTheRewrite(): void
    {
        $this->syncWrites = self::srt(1_300);
        $this->progressAnswers = [Result::successWithObject(SubtitleResyncProgress::running()), Result::successWithObject(SubtitleResyncProgress::synced(new SubtitleSyncShift(1_300, 1.0)))];

        $ran = $this->runner()->run($this->ask(SubtitleManagerRequestAction::Resync), self::noWait(...));

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['done' => 1, 'failed' => 0, 'declined' => 0, 'stopped' => false], self::counts($ran));
        $request = $this->request(41);
        self::assertSame(SubtitleManagerRequestState::Done, $request->state);
        self::assertSame("Bazarr's sync moved it 1.3 seconds later.", $request->message);
        self::assertSame([], $this->requests->latestOf([1 => 40])->getValue(), 'The request follows the file the sync wrote, which the row now lists.');
        self::assertSame([1_300, SubtitleSpeed::None], [$request->offsetMs, $request->speed]);
        self::assertTrue($request->keptBefore);
        self::assertSame(self::srt(0), $this->requests->before($request->id)->getValue()['text'] ?? null);
        self::assertSame([[40, 41, SubtitleRewrite::TimingChanged]], $this->rewrites);
    }

    public function testASyncThatEndedWithoutChangingTheSubtitleFailsWithWhy(): void
    {
        $this->progressAnswers = [Result::successWithObject(SubtitleResyncProgress::endedWithoutSync())];

        $ran = $this->runner()->run($this->ask(SubtitleManagerRequestAction::Resync), self::noWait(...));
        self::assertTrue($ran->isSuccess());
        self::assertSame(['done' => 0, 'failed' => 0, 'declined' => 1, 'stopped' => false], self::counts($ran), 'Bazarr ran its sync and said it changed nothing, which is its answer.');

        self::assertSame(SubtitleManagerRequestState::Failed, $this->request()->state);
        self::assertStringStartsWith("Bazarr's sync ended without changing the subtitle.", $this->request()->message);
        self::assertSame([], $this->rewrites);
    }

    /** A cancel stops the wait for a sync, and a request not sent yet ends as failed too, so no row waits. */
    public function testACancelEndsTheSyncAndEveryRequestNotSentYet(): void
    {
        $ids = [...$this->ask(SubtitleManagerRequestAction::Resync), ...$this->ask(SubtitleManagerRequestAction::Reject, 2)];

        $ran = $this->runner()->run($ids, static fn(int $seconds): bool => false);

        self::assertTrue($ran->isSuccess(), $ran->getMessage());
        self::assertSame(['done' => 0, 'failed' => 2, 'declined' => 0, 'stopped' => true], self::counts($ran));
        $ended = $this->requests->byIds($ids)->getValue();
        self::assertSame([SubtitleManagerRequestState::Failed, SubtitleManagerRequestState::Failed], array_map(static fn(SubtitleManagerRequest $request): SubtitleManagerRequestState => $request->state, $ended));
        self::assertSame('The task stopped before it sent this request.', $ended[1]->message);
        self::assertSame(['resync'], $this->asked);
    }

    public function testAFileNoLongerAtItsPathIsNotSent(): void
    {
        unlink($this->path);

        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Reject), self::noWait(...))->isSuccess());

        self::assertSame([], $this->asked);
        self::assertSame('The subtitle file is no longer at its path, so the request was not sent.', $this->request()->message);
    }

    /**
     * A request changes a file in the library, as Delete Title in Sonarr does, so Library Access
     * set to Read Only keeps it from being sent, even when it was asked before the change.
     */
    public function testARequestIsNotSentWhileLibraryAccessIsReadOnly(): void
    {
        $this->writePolicy = FixedWritePolicy::globallyReadOnly();

        self::assertTrue($this->runner()->run($this->ask(SubtitleManagerRequestAction::Resync), self::noWait(...))->isSuccess());

        self::assertSame([], $this->asked);
        self::assertSame(SubtitleManagerRequestState::Failed, $this->request()->state);
        self::assertSame(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, $this->request()->message);
    }

    /** @return list<int> */
    private function ask(SubtitleManagerRequestAction $action, int $row = 1): array
    {
        return $this->requests->add($action, [$row => 40], time())->getValue();
    }

    private function request(int $file = 40): SubtitleManagerRequest
    {
        $request = $this->requests->latestOf([1 => $file])->getValue()[1] ?? null;
        self::assertInstanceOf(SubtitleManagerRequest::class, $request);

        return $request;
    }

    /**
     * The counts a run answered, without the connections it could not read.
     *
     * @param Result<array{done: int, failed: int, declined: int, stopped: bool, notRead: mixed, onlyOutages: mixed}> $ran
     * @return array<string, mixed>
     */
    private static function counts(Result $ran): array
    {
        return $ran->isSuccess() ? array_diff_key($ran->getValue(), ['notRead' => true, 'onlyOutages' => true]) : [];
    }

    private static function noWait(int $seconds): bool
    {
        return true;
    }

    private function runner(?ConnectionReach $reach = null): SubtitleManagerRequestRunner
    {
        $connection = new Connection('bazarr', 'Bazarr', 'bazarr', true, 'localhost', 6767, false, '', 'key', '');
        $lookup = new SubtitleDownloadLookup($this->path, MediaKind::Series, ['101']);
        $reader = $this->createStub(SubtitleDownloadReader::class);
        $reader->method('targetOf')->willReturn(Result::successWithArray(['connection' => $connection, 'lookup' => $lookup, 'path' => $this->path]));

        $lifecycle = $this->createStub(MediaFileLifecycleRepository::class);
        $lifecycle->method('softDeleteFile')->willReturnCallback(function (int $id, string $at, string $reason): Result {
            $this->gone[] = [$id, $reason];

            return Result::success();
        });
        $lifecycle->method('registerProducedFile')->willReturn(Result::successWithArray(['new_media_file_id' => 41]));
        $checks = $this->createStub(SubtitleChecks::class);
        $checks->method('subtitleRewritten')->willReturnCallback(function (int $old, int $new, SubtitleRewrite $how): Result {
            $this->rewrites[] = [$old, $new, $how];

            return Result::success();
        });

        $names = $this->createStub(SubtitleRequestNames::class);
        $names->method('nameOf')->willReturnCallback(fn(int $newSubtitleId): string => $this->name);

        $notifier = $this->createStub(NewSubtitlesNotifier::class);
        $notifier->method('requestFailed')->willReturnCallback(function (string $sentence): void {
            $this->toasts[] = $sentence;
        });
        $notifier->method('requestsEnded')->willReturnCallback(function (array $requests, string $sentence, bool $done): void {
            $this->ended[] = [$requests, $sentence, $done];
        });

        return new SubtitleManagerRequestRunner(
            $this->requests,
            $reader,
            new SubtitleRejections(['bazarr' => $this->rejection()]),
            new SubtitleResyncs(['bazarr' => $this->resync()]),
            $lifecycle,
            $this->createStub(EdgeHashReader::class),
            $checks,
            $notifier,
            CueListLoaderFactory::real(),
            $this->writePolicy ?? FixedWritePolicy::readAndWrite(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            self::createStub(LoggerInterface::class),
            $reach ?? ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)),
            $names,
        );
    }

    private function rejection(): SubtitleRejection
    {
        return new class ($this) implements SubtitleRejection {
            public function __construct(private SubtitleManagerRequestRunnerTest $test) {}

            public function types(): array
            {
                return ['bazarr'];
            }

            public function reject(Connection $connection, SubtitleDownloadLookup $lookup): Result
            {
                return $this->test->answerReject($lookup);
            }
        };
    }

    private function resync(): SubtitleResync
    {
        return new class ($this) implements SubtitleResync {
            public function __construct(private SubtitleManagerRequestRunnerTest $test) {}

            public function types(): array
            {
                return ['bazarr'];
            }

            public function resync(Connection $connection, SubtitleDownloadLookup $lookup): Result
            {
                return $this->test->answerResync();
            }

            public function progress(Connection $connection, SubtitleDownloadLookup $lookup, SubtitleResyncTicket $ticket): Result
            {
                return $this->test->answerProgress();
            }
        };
    }

    /** @return Result<SubtitleDownloadOutcome> */
    public function answerReject(SubtitleDownloadLookup $lookup): Result
    {
        $this->asked[] = 'reject';
        $answer = array_shift($this->rejectAnswers) ?? Result::successWithObject(SubtitleDownloadOutcome::Found);
        if ($this->savesInItsPlace !== null) {
            unlink($lookup->subtitlePath);
            file_put_contents($lookup->subtitlePath, $this->savesInItsPlace);
            touch($lookup->subtitlePath, time() + 5);
            $this->savesInItsPlace = null;
        } elseif ($answer->isSuccess() && $this->deletes) {
            unlink($lookup->subtitlePath);
        }

        return $answer;
    }

    /** @return Result<SubtitleResyncTicket> */
    public function answerResync(): Result
    {
        $this->asked[] = 'resync';

        return Result::successWithObject(new SubtitleResyncTicket(SubtitleDownloadOutcome::Found, 'before'));
    }

    /** @return Result<SubtitleResyncProgress> */
    public function answerProgress(): Result
    {
        $answer = array_shift($this->progressAnswers) ?? Result::successWithObject(SubtitleResyncProgress::running());
        if ($answer->isSuccess() && $answer->getValue()->ended && $this->syncWrites !== null) {
            file_put_contents($this->path, $this->syncWrites);
        }

        return $answer;
    }

    /** Forty spoken lines a few seconds apart, each moved by `$shiftMs`. */
    private static function srt(int $shiftMs): string
    {
        $blocks = [];
        $start = 5_000;
        for ($i = 0; $i < 40; $i++) {
            $blocks[] = ($i + 1) . "\n" . self::time($start + $shiftMs) . ' --> ' . self::time($start + $shiftMs + 1_500) . "\nLine number " . $i . " of the episode.\n";
            $start += 3_000 + crc32('line:' . $i) % 6_000;
        }

        return implode("\n", $blocks);
    }

    private static function time(int $ms): string
    {
        return sprintf('%02d:%02d:%02d,%03d', intdiv($ms, 3_600_000), intdiv($ms, 60_000) % 60, intdiv($ms, 1_000) % 60, $ms % 1_000);
    }
}
