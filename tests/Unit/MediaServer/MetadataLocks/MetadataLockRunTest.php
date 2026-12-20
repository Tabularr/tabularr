<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\MetadataLocks;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\MediaServer\MetadataLocks\FieldLock;
use App\MediaServer\MetadataLocks\FieldLockRepository;
use App\MediaServer\MetadataLocks\LockedCounts;
use App\MediaServer\MetadataLocks\LockField;
use App\MediaServer\MetadataLocks\LockItem;
use App\MediaServer\MetadataLocks\LockItemKind;
use App\MediaServer\MetadataLocks\LockOptions;
use App\MediaServer\MetadataLocks\LockPlanner;
use App\MediaServer\MetadataLocks\LockRefusal;
use App\MediaServer\MetadataLocks\LockResult;
use App\MediaServer\MetadataLocks\LockResultKind;
use App\MediaServer\MetadataLocks\LockServerFactory;
use App\MediaServer\MetadataLocks\LockTargetRepository;
use App\MediaServer\MetadataLocks\LockText;
use App\MediaServer\MetadataLocks\MediaServerMetadataLocksRegistry;
use App\MediaServer\MetadataLocks\MetadataLockRun;
use App\MediaServer\MetadataLocks\MetadataLockRunFactory;
use App\MediaServer\MetadataLocks\ServerRefusal;
use App\MediaServer\MetadataLocks\UnlockOptions;
use App\MediaServer\MetadataLocks\UnlockPlanner;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\FakeMetadataLocks;
use Tests\Support\SeriesWritersFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\WatchHistoryDatabaseTest;

/** What is locked, left, and unlocked of a series, and what the app keeps of it. */
final class MetadataLockRunTest extends WatchHistoryDatabaseTest
{
    use CreatesTemporaryDirectories;

    /** Why the connection is paused now, '' while it is not. */
    private string $paused = '';

    private const array BOTH = [LockField::Title, LockField::Summary];

    private FakeMetadataLocks $plex;

    /** Runs right before the app forgets a lock. */
    private ?\Closure $atForget = null;

    /** The second connection, where it differs from the first. */
    private ?Connection $second = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowed = [ConnectionChange::MetadataLocks];
        $this->plex = new FakeMetadataLocks();
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, guid, created_at, updated_at) VALUES (1, 2, 'plex', '7', '900', 'plex://show/a', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("UPDATE mediaserver_entries SET remote_library_id = '7', guid = 'plex://episode/' || remote_id, title = 'Title ' || remote_id, volume_number = CAST(substr(remote_id, 2, 1) AS INTEGER), entry_number = CAST(substr(remote_id, 4, 1) AS INTEGER)");
        $this->exec("INSERT INTO jobs (id, task_key, status, created_at, updated_at) VALUES (41, 'a1b2c3d4', 'completed', '" . self::NOW . "', '" . self::NOW . "'), (42, 'a1b2c3d4', 'completed', '" . self::NOW . "', '" . self::NOW . "')");
        foreach ([[5101, 1, 1, 'S01E01'], [5102, 1, 2, 'S01E02'], [5201, 2, 1, 'S02E01'], [5202, 2, 2, 'S02E02'], [5301, 3, 1, 'S03E01-E02'], [5302, 3, 2, 'S03E01-E02']] as [$id, $season, $number, $name]) {
            $this->plex->held[(string) $id] = new LockItem((string) $id, LockItemKind::Episode, '7', 'plex://episode/' . $id, 'Title ' . $id, 'Summary ' . $id, [], '9' . $season, '900', ['/data/Some Show/' . $name . '.mkv'], $season, $number);
        }
        foreach ([1 => 2, 2 => 2, 3 => 2] as $season => $episodes) {
            $this->plex->held['9' . $season] = new LockItem('9' . $season, LockItemKind::Season, '7', 'plex://season/' . $season, 'Season ' . $season, '', [], '', '900', [], 0, $season, $episodes);
        }
        $this->plex->held['900'] = new LockItem('900', LockItemKind::Show, '7', 'plex://show/a', 'Some Show', 'About it', [], '', '900', [], 0, 0, 6);
    }

    public function testOneRequestLocksTheFieldsOfEveryChosenEpisodeAndNothingElse(): void
    {
        $result = $this->lock(['S01E01', 'S02E01']);

        self::assertSame([LockResultKind::Done, 'The titles and summaries of 2 episodes are locked'], [$result->kind, $result->summary]);
        self::assertSame(['lock 7 episode 5101,5201 title,summary'], $this->plex->writes);
        self::assertSame(['5101 summary', '5101 title', '5201 summary', '5201 title'], $this->plex->locked());
        self::assertSame(['5101 episode title 41', '5101 episode summary 41', '5201 episode title 41', '5201 episode summary 41'], $this->kept());
        self::assertSame([['server_id' => 'server-a', 'show_remote_id' => '900']], $this->rows('SELECT DISTINCT server_id, show_remote_id FROM mediaserver_field_locks'));
    }

    /** One show of 13 episodes reads as one series and 13 episodes, not as 13 titles. */
    public function testTheResultCountsWhatWasLockedByKind(): void
    {
        $shown = $this->lock(['S01E01', 'S01E02'], parents: true, dryRun: true);
        self::assertSame('4 titles and 3 summaries of 1 series, 1 season, and 2 episodes would be locked', $shown->summary);
        self::assertNotContains('Of these, 2 titles and 1 summary belong to its seasons and the series.', $shown->details);

        $result = $this->lock(['S01E01', 'S01E02'], parents: true);
        self::assertSame('4 titles and 3 summaries of 1 series, 1 season, and 2 episodes are locked', $result->summary);
        self::assertSame('4 titles and 3 summaries of 1 series, 1 season, and 2 episodes', $result->fields);
        self::assertSame('The title of 1 episode is locked', $this->lock(['S02E01'], fields: [LockField::Title])->summary);

        $counts = $this->records()->countsOfRuns([41])->getValue()[41];
        self::assertSame([1, 0, ['show' => 1, 'season' => 1, 'episode' => 3]], [$counts->series, $counts->movies, $counts->items]);

        $unlocked = $this->unlock(['S01E01', 'S01E02', 'S02E01', 'S02E02', 'S03E01-E02']);
        self::assertSame('5 titles and 3 summaries of 1 series, 1 season, and 3 episodes are unlocked', $unlocked->summary);
    }

    public function testAMovieIsLockedAndUnlockedOnItsOwn(): void
    {
        $this->movie();

        $result = $this->newRun()->lock('/tv/A Film (2020)', [self::FILM], $this->options(parents: true), null);

        self::assertSame([LockResultKind::Done, 'The title and summary of 1 movie are locked'], [$result->kind, $result->summary], $result->failure?->getMessage() . " " . $result->failure?->getCause()?->getMessage());
        self::assertSame(['lock 8 movie 700 title,summary'], $this->plex->writes);
        self::assertSame(['700 movie title 41', '700 movie summary 41'], $this->kept());
        $counts = $this->records()->countsOfRuns([41])->getValue()[41];
        self::assertSame([0, 1, ['movie' => 1]], [$counts->series, $counts->movies, $counts->items]);
        $locks = $this->records()->ofTitle(2)->getValue();
        self::assertSame([1, 1, 0, true], [$locks[0]->titles, $locks[0]->summaries, $locks[0]->episodes, $locks[0]->movie]);

        $unlocked = $this->newRun()->unlock('/tv/A Film (2020)', [self::FILM], new UnlockOptions(self::BOTH, true, false));
        self::assertSame('The title and summary of 1 movie are unlocked', $unlocked->summary);
        self::assertSame([[], []], [$this->plex->locked(), $this->kept()]);

        $this->newRun()->lock('/tv/A Film (2020)', [self::FILM], $this->options(), null);
        self::assertSame(['/tv/A Film (2020)'], $this->records()->titlePathsOfRun(41)->getValue(), 'Undo finds the movie.');
        $undone = $this->newRun()->unlock('/tv/A Film (2020)', [], new UnlockOptions(self::BOTH, true, false, 41));
        self::assertSame('The title and summary of 1 movie are unlocked', $undone->summary, 'Undo reaches a movie.');
    }

    public function testAMovieWithNoMatchInPlexIsSkipped(): void
    {
        $this->movie(guid: 'local://700');

        $result = $this->newRun()->lock('/tv/A Film (2020)', [self::FILM], $this->options(), null);

        self::assertSame([LockRefusal::NothingToLock, ['Plex has no match for the movie, so it is skipped.'], []], [$result->refusal, $result->details, $this->plex->writes]);
        self::assertSame(LockResultKind::Done, $this->newRun()->lock('/tv/A Film (2020)', [self::FILM], $this->options(skipWrong: false), null)->kind);
    }

    public function testUnlockLeavesTheSeasonsAndTheSeriesWhenItsOptionIsOff(): void
    {
        $this->lock(['S01E01'], parents: true);

        self::assertSame('The title and summary of 1 episode are unlocked', $this->unlock(['S01E01'], parents: false)->summary);
        self::assertSame(['900 summary', '900 title', '91 title'], $this->plex->locked());

        foreach (['5101', '5102', '5201', '5202', '5301', '5302'] as $id) {
            $this->plex->change($id, locked: [LockField::Title]);
        }
        $this->unlock(['S01E01', 'S01E02', 'S02E01', 'S02E02', 'S03E01-E02'], keepOthers: false, parents: false);
        self::assertSame(['900 summary', '900 title', '91 title'], $this->plex->locked(), 'Every episode chosen leaves them too.');

        self::assertSame('2 titles and 1 summary of 1 series and 1 season are unlocked', $this->unlock(['S01E01'])->summary);
        self::assertSame([], $this->plex->locked());
    }

    public function testAFileOfTwoEpisodesLocksBoth(): void
    {
        self::assertSame('The titles and summaries of 2 episodes are locked', $this->lock(['S03E01-E02'])->summary);
        self::assertSame(['lock 7 episode 5301,5302 title,summary'], $this->plex->writes);
    }

    public function testEachFieldIsItsOwnChoice(): void
    {
        self::assertSame('The title of 1 episode is locked', $this->lock(['S01E01'], fields: [LockField::Title])->summary);
        self::assertSame('The summary of 1 episode is locked', $this->lock(['S01E01'], fields: [LockField::Summary])->summary);
        self::assertSame(['lock 7 episode 5101 title', 'lock 7 episode 5101 summary'], $this->plex->writes);
    }

    public function testSeasonsAndTheSeriesAreLockedOnlyWhenAskedAndOnlyThoseOfTheEpisodes(): void
    {
        $this->lock(['S01E01']);
        self::assertSame(['lock 7 episode 5101 title,summary'], $this->plex->writes);

        $result = $this->lock(['S01E02'], parents: true);

        self::assertSame('3 titles and 2 summaries of 1 series, 1 season, and 1 episode are locked', $result->summary);
        self::assertContains('1 summary is empty in Plex, or only a number that it makes up such as Episode 5, and stays open.', $result->details);
        self::assertSame(['lock 7 episode 5102 title,summary', 'lock 7 season 91 title', 'lock 7 show 900 title,summary'], array_slice($this->plex->writes, 1));
        self::assertContains('91 season title 41', $this->kept());
        self::assertContains('900 show summary 41', $this->kept());
        self::assertNotContains('92 title', $this->plex->locked());
    }

    public function testAWrongEpisodeIsSkippedCountedAndNotAskedAbout(): void
    {
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'another' WHERE remote_id IN ('5101', '5102')");
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'unmatched' WHERE remote_id = '5201'");
        $this->plex->change('5202', guid: 'local://5202');
        $this->exec("UPDATE mediaserver_entries SET guid = 'local://5202' WHERE remote_id = '5202'");

        $result = $this->lock(['S01E01', 'S01E02', 'S02E01', 'S02E02', 'S03E01-E02']);

        self::assertSame('The titles and summaries of 2 episodes are locked', $result->summary);
        self::assertContains('4 episodes are skipped. Plex shows 2 as another episode and 2 with no match.', $result->details);
        self::assertSame(['Shown as another episode' => ['S01E01', 'S01E02'], 'No match' => ['S02E01', 'S02E02']], array_map(static fn(array $of): array => array_column($of, 'text'), $result->episodes));
        self::assertSame(['5202', '5301', '5302'], $this->plex->reads[0]);

        self::assertSame('The titles and summaries of 4 episodes are locked', $this->lock(['S01E01', 'S01E02', 'S02E01', 'S02E02'], skipWrong: false)->summary, 'A person may lock them.');
    }

    public function testASeriesMatchedToAnotherWorkIsSkipped(): void
    {
        $this->exec('UPDATE mediaserver_titles SET matched_another_work = 1');

        $result = $this->lock(['S01E01']);

        self::assertSame([LockRefusal::AnotherWork, [], []], [$result->refusal, $this->plex->writes, $this->plex->reads]);
        self::assertSame(LockResultKind::Done, $this->lock(['S01E01'], skipWrong: false)->kind);
    }

    public function testWhatIsLockedAlreadyIsLeftCountedAndNeverTheApps(): void
    {
        $this->plex->change('5101', locked: [LockField::Title]);
        $this->plex->change('5102', locked: self::BOTH);

        $result = $this->lock(['S01E01', 'S01E02']);

        self::assertSame('The summary of 1 episode is locked', $result->summary);
        self::assertContains('2 titles are locked in Plex already and stay so.', $result->details);
        self::assertContains('1 summary is locked in Plex already and stays so.', $result->details);
        self::assertSame(['5101 episode summary 41'], $this->kept());

        $again = $this->lock(['S01E01', 'S01E02']);
        self::assertSame([LockRefusal::LockedAlready, 1], [$again->refusal, count($this->plex->writes)]);
        self::assertTrue(LockRefusal::LockedAlready->isDone());
        self::assertFalse(LockRefusal::NothingToLock->isDone());
    }

    public function testAnItemThatIsNotTheOneTheSyncReadIsLeft(): void
    {
        $this->plex->change('5101', guid: 'plex://episode/other');
        unset($this->plex->held['5102']);
        $moved = $this->plex->held['5201'];
        $this->plex->held['5201'] = new LockItem('5201', LockItemKind::Episode, '7', $moved->guid, $moved->title, $moved->summary, [], '92', '900', ['/data/Another Show/S02E01.mkv'], 2, 1);
        $this->plex->held['5202'] = new LockItem('5202', LockItemKind::Season, '7', $this->plex->held['5202']->guid, 'A season', '', [], '', '900', ['/data/Some Show/S02E02.mkv']);

        $result = $this->lock(['S01E01', 'S01E02', 'S02E01', 'S02E02']);

        self::assertSame([LockRefusal::NothingToLock, []], [$result->refusal, $this->plex->writes]);
        self::assertSame([NameMark::fromStars('4 files are skipped, because Plex shows other items for them than at the last sync. Run *Get Latest from All Plex Libraries*.')], $result->details);
    }

    public function testARunLocksOnlyWhatItsDryRunShowedAndStillIsSo(): void
    {
        $shown = $this->lock(['S01E01', 'S01E02', 'S02E01'], dryRun: true);
        self::assertSame([LockResultKind::Would, 'The titles and summaries of 3 episodes would be locked', []], [$shown->kind, $shown->summary, $this->plex->writes]);
        self::assertSame([], $this->kept());

        $this->plex->change('5102', title: 'Another title');
        $this->plex->change('5201', summary: 'Another summary');
        $result = $this->lock(['S01E01', 'S01E02', 'S02E01', 'S02E02'], preview: $shown->preview);

        self::assertSame('The title and summary of 1 episode are locked', $result->summary);
        self::assertSame(['lock 7 episode 5101 title,summary'], $this->plex->writes);
        self::assertContains('3 items are skipped, because the dry run did not show them as they are now.', $result->details);

        $this->plex->id = 'server-b';
        $this->plex->change('5101', locked: []);
        self::assertSame(LockRefusal::NothingToLock, $this->lock(['S01E01'], preview: $shown->preview)->refusal, 'An id means another item on another server.');
    }

    public function testADryRunNeedsNoPermissionAndSaysTheRunDoes(): void
    {
        $this->allowed = [ConnectionChange::EpisodeOrders];

        $shown = $this->lock(['S01E01'], dryRun: true);
        self::assertSame([LockResultKind::Would, [NameMark::fromStars('*Allow Locking Metadata* is off in Tabularr\'s Plex connection. Open Plex on the *Connections* page of *Settings*, and turn on *Allow Locking Metadata* under *Plex Permissions*.')]], [$shown->kind, $shown->details]);

        $run = $this->newRun();
        $result = $run->lock('/tv/Some Show', $this->paths(['S01E01']), $this->options(), null);
        self::assertSame([LockRefusal::NotAllowed, 'Plex', [], ''], [$result->refusal, $result->server, $this->plex->writes, $run->ended()]);
    }

    public function testAPermissionTakenAwayEndsTheRunBeforeItsNextRequest(): void
    {
        $run = $this->newRun();
        $this->plex->change('5201', locked: [LockField::Title]);
        $this->plex->beforeWrite = function (): void {
            $this->allowed = [];
        };

        $result = $run->lock('/tv/Some Show', $this->paths(['S01E01', 'S02E01']), $this->options(), null);

        self::assertSame(['lock 7 episode 5101 title,summary'], $this->plex->writes, 'The second request is not sent.');
        self::assertSame('The title and summary of 1 episode are locked', $result->summary);
        self::assertContains(NameMark::fromStars("The run ended early. *Allow Locking Metadata* is off in Tabularr's Plex connection. Open Plex on the *Connections* page of *Settings*, and turn on *Allow Locking Metadata* under *Plex Permissions*."), $result->details);
        self::assertNotSame('', $run->ended());
        self::assertSame(['5101 episode title 41', '5101 episode summary 41'], $this->kept());
    }

    /**
     * A connection that comes to answer as another server while the run goes on is written to no
     * more, because its stored ids name the earlier server's items, and the run says why.
     */
    public function testAPausedConnectionIsWrittenToNoMore(): void
    {
        $run = $this->newRun();
        $this->plex->change('5201', locked: [LockField::Title]);
        $this->plex->beforeWrite = function (): void {
            $this->paused = 'Plex answers as another server.';
        };

        $result = $run->lock('/tv/Some Show', $this->paths(['S01E01', 'S02E01']), $this->options(), null);

        self::assertSame(['lock 7 episode 5101 title,summary'], $this->plex->writes, 'The second request is not sent.');
        self::assertContains('The run ended early. Plex answers as another server.', $result->details);

        $this->plex->writes = [];
        $again = $this->newRun();
        $unlocked = $again->unlock('/tv/Some Show', $this->paths(['S01E01']), new UnlockOptions(self::BOTH, true, false, null));
        self::assertSame([LockResultKind::Failed, [], 'Plex answers as another server.'], [$unlocked->kind, $this->plex->writes, $again->ended()]);
    }

    /** @return array<string, array{string}> */
    public static function changes(): array
    {
        return ['off' => ['off'], 'moved' => ['moved'], 'permission' => ['permission']];
    }

    #[DataProvider('changes')]
    public function testAConnectionThatChangesWhileTheRunGoesOnIsWrittenToNoMore(string $change): void
    {
        $run = $this->newRun();
        $run->lock('/tv/Some Show', $this->paths(['S01E01']), $this->options(dryRun: true), null);
        match ($change) {
            'off'   => $this->enabled = false,
            'moved' => $this->address = '10.0.0.9',
            default => $this->allowed = [],
        };

        $result = $run->lock('/tv/Some Show', $this->paths(['S01E01']), $this->options(), null);

        self::assertSame([LockResultKind::Failed, []], [$result->kind, $this->plex->writes]);
        self::assertNotSame('', $run->ended());
        self::assertSame([], $this->kept());
    }

    public function testALockThatWasNotTakenIsNotKept(): void
    {
        $this->plex->stubborn = ['5102'];

        $result = $this->lock(['S01E01', 'S01E02']);

        self::assertSame('The title and summary of 1 episode are locked', $result->summary);
        self::assertContains('2 fields were not locked.', $result->details);
        self::assertSame(['5101 episode title 41', '5101 episode summary 41'], $this->kept());
    }

    public function testALockIsKeptBeforeItIsAskedForAndStaysWhenTheAnswerIsLost(): void
    {
        $atRequest = [];
        $this->plex->beforeWrite = function () use (&$atRequest): void {
            $atRequest = $this->kept();
        };
        $this->plex->lostAnswer = true;

        $result = $this->lock(['S01E01']);

        self::assertSame(LockResultKind::Failed, $result->kind);
        self::assertStringContainsString('Done before that: the title and summary of 1 episode.', $result->failure?->getMessage() ?? '');
        self::assertCount(2, $atRequest);
        self::assertCount(2, $this->kept(), 'Plex took it, so it is the app\'s.');
    }

    public function testEveryLockStaysKeptWhenPlexCannotBeAskedWhatItTook(): void
    {
        $this->plex->readsLeft = 2;

        self::assertSame(LockResultKind::Failed, $this->lock(['S01E01'])->kind);
        self::assertCount(2, $this->kept());
    }

    public function testNothingIsLockedOrKeptWhenPlexCannotBeAskedRightBefore(): void
    {
        $this->plex->readsLeft = 1;

        self::assertSame(LockResultKind::Failed, $this->lock(['S01E01'])->kind);
        self::assertSame([[], []], [$this->plex->writes, $this->kept()]);
    }

    public function testALockWhoseRequestWasNotAnsweredStaysKeptBecausePlexMayTakeItLater(): void
    {
        $this->plex->late = true;

        $result = $this->lock(['S01E01']);

        self::assertSame(LockResultKind::Failed, $result->kind);
        self::assertSame([], $this->plex->locked());
        self::assertCount(2, $this->kept(), 'A busy Plex 1.43.3 took such a request after it was free again.');
    }

    public function testATextThatChangesAsItIsLockedIsKeptAsItIsNowAndSaid(): void
    {
        $this->plex->beforeWrite = fn() => $this->plex->change('5101', title: 'Refreshed');

        $result = $this->lock(['S01E01']);

        self::assertSame('The title and summary of 1 episode are locked', $result->summary);
        self::assertContains('1 text changed in Plex as it was locked, and is locked as it shows now.', $result->details);
        self::assertSame(['5101 episode title 41', '5101 episode summary 41'], $this->kept());
        $this->plex->beforeWrite = null;
        self::assertSame('The title and summary of 1 episode are unlocked', $this->unlock([], undoOf: 41)->summary, 'Undo reaches it.');
        self::assertSame([], $this->plex->locked());
    }

    public function testATextThatEmptiesAsItIsLockedIsUnlockedAgain(): void
    {
        $this->plex->beforeWrite = function (): void {
            $this->plex->beforeWrite = null;
            $this->plex->change('5101', title: '');
        };

        self::assertSame('The summary of 1 episode is locked', $this->lock(['S01E01'])->summary);
        self::assertSame(['5101 summary'], $this->plex->locked());
        self::assertSame(['5101 episode summary 41'], $this->kept());
    }

    public function testAFieldThatChangedOrWasLockedSinceItWasReadIsLeft(): void
    {
        // The plan is read 1, and the look right before the request read 2.
        $this->plex->beforeRead = function (int $read): void {
            if ($read === 2) {
                $this->plex->change('5101', title: 'By hand', locked: [LockField::Title]);
                $this->plex->change('5102', summary: 'Refreshed');
            }
        };

        $result = $this->lock(['S01E01', 'S01E02']);

        self::assertSame('1 title and 1 summary of 2 episodes are locked', $result->summary);
        self::assertContains('2 fields were not locked.', $result->details);
        self::assertSame(['5101 summary', '5101 title', '5102 title'], $this->plex->locked());
        self::assertSame(['5101 episode summary 41', '5102 episode title 41'], $this->kept());
        $this->unlock([], undoOf: 41);
        self::assertSame(['5101 title'], $this->plex->locked(), 'The lock a person made stays.');
    }

    public function testAnItemThatWasLockedOrMatchedToAnotherSinceItWasReadIsLeft(): void
    {
        $this->plex->beforeRead = function (int $read): void {
            if ($read === 2) {
                $this->plex->change('5101', locked: self::BOTH);
                $this->plex->change('5102', guid: 'plex://episode/another');
            }
        };

        self::assertSame(LockResultKind::Refused, $this->lock(['S01E01', 'S01E02'])->kind);
        self::assertSame([[], []], [$this->plex->writes, $this->kept()], 'A person locked the first one.');
    }

    /** The first run read that its lock was not taken, and has not forgotten it yet. */
    public function testALockAnotherRunSetMeanwhileIsNotForgotten(): void
    {
        $this->plex->stubborn = ['5101'];
        $this->atForget = function (): void {
            $this->atForget = null;
            $this->plex->stubborn = [];
            // Another install of the app, which shares no claims with this one.
            $this->writersFolder = null;
            $this->lock(['S01E01'], jobId: 42);
        };

        $this->lock(['S01E01']);

        self::assertSame(['5101 episode title 42', '5101 episode summary 42'], $this->kept());
    }

    /** Runs of the command line have no number to tell them apart. */
    public function testALockOfTheCommandLineAtTheSameTimeAsAnUnlockIsKept(): void
    {
        $this->lock(['S01E01'], jobId: null);
        $this->plex->afterWrite = function (): void {
            $this->plex->afterWrite = null;
            $this->atForget = function (): void {
                $this->atForget = null;
                $this->lock(['S01E01'], jobId: null);
            };
        };

        $this->unlock(['S01E01']);

        self::assertCount(2, $this->kept());
    }

    public function testATextAPersonChangedSinceItWasReadIsNotUnlocked(): void
    {
        $this->lock(['S01E01']);
        $reads = count($this->plex->reads);
        $this->plex->beforeRead = function (int $read) use ($reads): void {
            // The chosen items, the kept ones, and the look right before the request.
            if ($read === $reads + 3) {
                $this->plex->change('5101', title: 'By hand');
            }
        };

        self::assertSame('The summary of 1 episode is unlocked', $this->unlock(['S01E01'])->summary);
        self::assertSame(['5101 title'], $this->plex->locked());
    }

    /** An Unlock that looks between the keeping and the locking sees a kept lock that Plex does not have. */
    public function testAnUnlockAtTheSameTimeLeavesNoLockTheAppDoesNotKnow(): void
    {
        $this->plex->beforeWrite = function (): void {
            $this->plex->beforeWrite = null;
            $this->unlock(['S01E01']);
        };

        $this->lock(['S01E01']);

        self::assertSame(['5101 summary', '5101 title'], $this->plex->locked());
        self::assertSame(['5101 episode title 41', '5101 episode summary 41'], $this->kept());
    }

    /** The Lock run starts after the Unlock run read that the lock is gone, and before that run forgets it. */
    public function testALockAtTheSameTimeAsAnUnlockIsKept(): void
    {
        $this->lock(['S01E01']);
        $this->plex->afterWrite = function (): void {
            $this->plex->afterWrite = null;
            $this->atForget = function (): void {
                $this->atForget = null;
                $this->lock(['S01E01'], jobId: 42);
            };
        };

        $this->unlock(['S01E01']);

        self::assertSame(['5101 summary', '5101 title'], $this->plex->locked());
        self::assertSame(['5101 episode title 42', '5101 episode summary 42'], $this->kept());
    }

    /** Plex shows two folders as one series, which the sync gives to one of their titles alone. */
    public function testATitlePlexMergedIntoAnotherSeriesIsUnlockedAndUndone(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (9, 'Other', '/tv/Other', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('UPDATE mediaserver_titles SET media_title_id = 9');

        $this->lock(['S01E01', 'S01E02']);
        self::assertSame(['/tv/Other', '/tv/Some Show'], $this->records()->titlePathsOfRun(41)->getValue());
        self::assertSame(2, $this->records()->ofTitle(1)->getValue()[0]->episodes);
        self::assertSame('The title and summary of 1 episode are unlocked', $this->unlock(['S01E01'])->summary);
        self::assertSame('The title and summary of 1 episode are unlocked', $this->unlock([], undoOf: 41)->summary);
        self::assertSame([], $this->plex->locked());
    }

    public function testEveryLockOfATitlePlexMergedIsUnlockedWhenAsked(): void
    {
        $this->exec('DELETE FROM mediaserver_titles');
        $this->plex->change('5101', locked: self::BOTH);

        self::assertSame('The title and summary of 1 episode are unlocked', $this->unlock(['S01E01'], keepOthers: false)->summary);
    }

    /** What the first server took is told with why the second ended the series. */
    public function testWhatOneServerTookIsToldWhenAnotherFails(): void
    {
        $this->second();
        $this->plex->beforeWrite = function (): void {
            $this->plex->readsLeft = 1;
        };

        $result = $this->lock(['S01E01']);

        self::assertSame(LockResultKind::Failed, $result->kind);
        self::assertStringContainsString('Done before that: the title and summary of 1 episode.', $result->failure?->getMessage() ?? '');
        self::assertNotSame([], $this->kept());
    }

    /** Each server's own reason is told, whichever the run read last, and a change on one of them is a change. */
    public function testEachServerGivesItsOwnReason(): void
    {
        $this->second();
        $this->second = $this->attic();
        $this->plex->change('5101', locked: self::BOTH);
        $this->exec("UPDATE mediaserver_entries SET shown_episode = 'unmatched' WHERE connection_id = 8");

        foreach ([false, true] as $dryRun) {
            $result = $this->lock(['S01E01'], dryRun: $dryRun);
            self::assertSame(LockResultKind::Refused, $result->kind);
            self::assertEqualsCanonicalizing([['Plex', LockRefusal::LockedAlready], ['Attic', LockRefusal::NothingToLock]], self::reasons($result));
        }

        $this->allowed = [];
        $this->second = $this->attic();
        $this->allowed = [ConnectionChange::MetadataLocks];
        $this->exec('UPDATE mediaserver_entries SET shown_episode = NULL WHERE connection_id = 8');
        $this->plex->change('5101', locked: [LockField::Title]);
        self::assertSame(LockResultKind::Done, $this->lock(['S01E01'])->kind, 'One server took the summary, so the series changed.');
        $unlocked = $this->unlock(['S01E02']);
        self::assertSame(LockResultKind::Refused, $unlocked->kind);
        self::assertSame([LockRefusal::NothingToUnlock], array_column($unlocked->refusals, 'refusal'));
    }

    /** The connection {@see second()} adds, with the permissions {@see $allowed} gives now. */
    private function attic(): Connection
    {
        $first = $this->connection();

        return new Connection('plex-2', 'Attic', 'plex', true, $first->address, $first->port, false, '', $first->apiKey, '', $first->pathMappings, allowedChanges: $this->allowed);
    }

    /** @return list<array{string, LockRefusal}> */
    private static function reasons(LockResult $result): array
    {
        return array_map(static fn(ServerRefusal $of): array => [$of->server, $of->refusal], $result->refusals);
    }

    public function testASeriesPlexDoesNotHoldIsLeft(): void
    {
        $this->exec('DELETE FROM mediaserver_entries');
        self::assertSame(LockRefusal::NotThere, $this->lock(['S01E01'])->refusal);
    }

    public function testASeriesInAnotherLibraryIsSaidAndItsLocksAreItsOwn(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Some Show', '/tv4k/Some Show', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, guid, created_at, updated_at) VALUES (2, 2, 'plex', '8', '901', 'plex://show/a', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_libraries (connection_id, service, remote_library_id, title, last_walked_at, created_at, updated_at) VALUES (2, 'plex', '8', 'TV 4K', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");

        self::assertContains('Plex also has the series in TV 4K, where its locks are its own.', $this->lock(['S01E01'])->details);
        self::assertSame(['5101 summary', '5101 title'], $this->plex->locked());
    }

    public function testASeasonThatIsNotTheEpisodesOwnOrHasNoMatchIsLeft(): void
    {
        $this->plex->held['91'] = new LockItem('91', LockItemKind::Season, '7', 'plex://season/1', 'Season 1', 'About it', [], '', '999');
        $this->plex->change('92', guid: 'local://92');

        $this->lock(['S01E01', 'S02E01'], parents: true);

        self::assertSame(['5101 summary', '5101 title', '5201 summary', '5201 title', '900 summary', '900 title'], $this->plex->locked());

        $this->lock(['S02E01'], parents: true, skipWrong: false);
        self::assertContains('92 title', $this->plex->locked());
    }

    public function testAPermissionTakenAwayEndsAnUnlockBeforeItsNextRequest(): void
    {
        $this->lock(['S01E01'], parents: true);
        $this->plex->beforeWrite = function (): void {
            $this->allowed = [];
        };
        $run = $this->newRun();

        $result = $run->unlock('/tv/Some Show', $this->paths(['S01E01']), new UnlockOptions(self::BOTH, true, false));

        self::assertSame('The title and summary of 1 episode are unlocked', $result->summary);
        self::assertNotSame('', $run->ended());
        self::assertSame(['900 summary', '900 title', '91 title'], $this->plex->locked());
        self::assertSame(['91 season title 41', '900 show title 41', '900 show summary 41'], $this->kept());
    }

    public function testAnItemOfAnotherFileIsNotUnlocked(): void
    {
        $this->plex->change('5101', locked: self::BOTH);
        $first = $this->plex->held['5101'];
        $this->plex->held['5101'] = new LockItem('5101', LockItemKind::Episode, '7', $first->guid, $first->title, $first->summary, self::BOTH, '91', '900', ['/data/Another Show/S01E01.mkv'], 1, 1);

        self::assertSame(LockRefusal::NothingToUnlock, $this->unlock(['S01E01'], keepOthers: false)->refusal);
        self::assertSame(['5101 summary', '5101 title'], $this->plex->locked());
    }

    public function testAFileTwoLibrariesShareIsLockedInBothOfThem(): void
    {
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, guid, created_at, updated_at) VALUES (1010, 2, 'plex', '8', '6101', 'plex://episode/5101', '" . self::NOW . "', '" . self::NOW . "')");
        $first = $this->plex->held['5101'];
        $this->plex->held['6101'] = new LockItem('6101', LockItemKind::Episode, '8', $first->guid, $first->title, $first->summary, [], '81', '800', $first->paths, 1, 1);

        self::assertSame('The titles and summaries of 2 episodes are locked', $this->lock(['S01E01'])->summary);
        self::assertSame(['lock 7 episode 5101 title,summary', 'lock 8 episode 6101 title,summary'], $this->plex->writes);
    }

    public function testUndoTakesAwayWhatOneRunLockedAndNothingMore(): void
    {
        $this->plex->change('5102', locked: [LockField::Title]);
        $this->lock(['S01E01', 'S01E02'], parents: true);
        $this->lock(['S02E01'], jobId: 42);

        self::assertEquals([41 => new LockedCounts(1, 0, 3, 3, ['show' => 1, 'season' => 1, 'episode' => 2]), 42 => new LockedCounts(1, 0, 1, 1, ['episode' => 1])], $this->records()->countsOfRuns([41, 42, 43])->getValue());
        self::assertSame(['/tv/Some Show'], $this->records()->titlePathsOfRun(41)->getValue());

        $shown = $this->unlock([], undoOf: 41, dryRun: true);
        self::assertSame('3 titles and 3 summaries of 1 series, 1 season, and 2 episodes would be unlocked', $shown->summary);
        $result = $this->unlock([], undoOf: 41);

        self::assertSame('3 titles and 3 summaries of 1 series, 1 season, and 2 episodes are unlocked', $result->summary);
        self::assertSame(['5102 title', '5201 summary', '5201 title'], $this->plex->locked());
        self::assertSame(['5201 episode title 42', '5201 episode summary 42'], $this->kept());
        self::assertSame(LockRefusal::NothingToUnlock, $this->unlock([], undoOf: 41)->refusal);
    }

    public function testATextChangedSinceIsAPersonsAndStaysLocked(): void
    {
        $this->lock(['S01E01']);
        $this->plex->change('5101', title: 'By hand');

        $result = $this->unlock([], undoOf: 41);

        self::assertSame('The summary of 1 episode is unlocked', $result->summary);
        self::assertContains('1 text was changed in Plex since and stays locked.', $result->details);
        self::assertSame(['5101 title'], $this->plex->locked());
        self::assertSame([], $this->kept(), 'The app forgets a lock that is another\'s now.');
    }

    public function testAnOrderChangeOrAnotherMatchLeavesTheLockTheApps(): void
    {
        $this->lock(['S01E01']);
        $this->plex->change('5101', guid: 'plex://episode/other');

        self::assertSame('The title and summary of 1 episode are unlocked', $this->unlock([], undoOf: 41)->summary);
    }

    public function testUnlockTakesTheAppsLocksOfTheChosenFilesAlone(): void
    {
        $this->lock(['S01E01', 'S01E02', 'S02E01'], parents: true);
        $this->plex->change('5202', locked: self::BOTH);
        $this->plex->change('5102', locked: [LockField::Title, LockField::Summary]);

        $result = $this->unlock(['S01E01', 'S02E02']);

        self::assertSame('The title and summary of 1 episode are unlocked', $result->summary);
        self::assertContains('2 locks were set in Plex or by another app and stay.', $result->details);
        self::assertContains('900 title', $this->plex->locked(), 'An episode of it keeps a lock.');

        $rest = $this->unlock(['S01E01', 'S01E02', 'S02E01', 'S02E02']);
        self::assertSame('5 titles and 3 summaries of 1 series, 2 seasons, and 2 episodes are unlocked', $rest->summary);
        self::assertSame(['5202 summary', '5202 title'], $this->plex->locked());
        self::assertSame([], $this->kept());
    }

    public function testUnlockOfOneFieldLeavesTheOther(): void
    {
        $this->lock(['S01E01'], parents: true);

        $this->unlock(['S01E01'], fields: [LockField::Summary]);

        self::assertSame(['5101 title', '900 title', '91 title'], $this->plex->locked());
    }

    public function testEveryLockIsTakenWhenAskedAndThoseOfTheSeriesOnlyWithAllOfIt(): void
    {
        foreach (['5101', '5102', '91', '900'] as $id) {
            $this->plex->change($id, locked: [LockField::Title]);
        }
        $this->lock(['S02E01']);

        self::assertSame('2 titles and 1 summary of 2 episodes are unlocked', $this->unlock(['S01E01', 'S02E01'], keepOthers: false)->summary);
        self::assertSame(['5102 title', '900 title', '91 title'], $this->plex->locked());
        self::assertSame([], $this->kept());

        self::assertSame('The titles of 1 series, 1 season, and 1 episode are unlocked', $this->unlock(['S01E01', 'S01E02', 'S02E01', 'S02E02', 'S03E01-E02'], keepOthers: false)->summary);
        self::assertSame([], $this->plex->locked());
    }

    public function testUnlockNeedsThePermissionAndADryRunDoesNot(): void
    {
        $this->lock(['S01E01']);
        $this->allowed = [];

        self::assertSame(LockResultKind::Would, $this->unlock(['S01E01'], dryRun: true)->kind);
        self::assertSame(LockRefusal::NotAllowed, $this->unlock(['S01E01'])->refusal);
        self::assertCount(1, $this->plex->writes);
        self::assertCount(2, $this->kept());
    }

    public function testAnotherServerAtTheAddressIsNotUnlockedAndSaysWhy(): void
    {
        $this->lock(['S01E01']);
        $this->plex->id = 'server-b';

        $result = $this->unlock([], undoOf: 41);

        self::assertSame([LockRefusal::AnotherServer, [LockText::elsewhere('Plex')]], [$result->refusal, $result->details]);
        self::assertCount(1, $this->plex->writes);
        self::assertCount(2, $this->kept());
    }

    /** A Plex installed anew at the address, or a connection pointed at another one, numbers its items from the same counter. */
    public function testAnotherServerWithItemsOfTheSameNumbersKeepsItsLocksApartUntilTheFirstIsBack(): void
    {
        $this->lock(['S01E01']);
        $first = $this->plex;
        $this->plex = clone $first;
        $this->plex->id = 'server-b';
        $this->plex->writes = [];
        $this->plex->change('5101', locked: []);

        self::assertSame('The title and summary of 1 episode are locked', $this->lock(['S01E01'], jobId: 42)->summary);
        self::assertSame(
            ['server-a 5101 title 41', 'server-a 5101 summary 41', 'server-b 5101 title 42', 'server-b 5101 summary 42'],
            array_map(static fn(array $row): string => implode(' ', array_map(RowCast::string(...), $row)), $this->rows('SELECT server_id, remote_id, field, job_id FROM mediaserver_field_locks ORDER BY server_id, id')),
        );

        $undo = $this->unlock([], undoOf: 41);
        self::assertSame([LockRefusal::AnotherServer, ['5101 summary', '5101 title']], [$undo->refusal, $this->plex->locked()], 'The locks of the second server stay.');
        self::assertSame('The title and summary of 1 episode are unlocked', $this->unlock(['S01E01'])->summary, 'An unlock takes the locks of the second server.');
        self::assertCount(2, $this->kept());
        $this->exec("UPDATE mediaserver_titles SET remote_id = '700'");
        $this->exec("UPDATE mediaserver_entries SET remote_id = '8' || substr(remote_id, 2)");
        self::assertSame(LockRefusal::AnotherServer, $this->unlock([], undoOf: 41)->refusal, 'Also once the sync read the series under the numbers of the second server.');

        $this->exec("UPDATE mediaserver_titles SET remote_id = '900'");
        $this->exec("UPDATE mediaserver_entries SET remote_id = '5' || substr(remote_id, 2)");
        $this->plex = $first;
        self::assertSame('The title and summary of 1 episode are unlocked', $this->unlock([], undoOf: 41)->summary);
        self::assertSame([[], []], [$first->locked(), $this->kept()]);
    }

    public function testALockForgottenAsItWasMadeLeavesTheRecordOfAnotherServer(): void
    {
        $lock = static fn(string $server, int $row = 0): FieldLock => new FieldLock(2, $server, '900', '5101', LockItemKind::Episode, LockField::Title, 'h', 41, $row);
        self::assertSame(2, $this->records()->keep([$lock('server-a'), $lock('server-b')])->getValue());

        self::assertSame(1, $this->records()->forget([$lock('server-b')])->getValue());

        self::assertSame([['server_id' => 'server-a']], $this->rows('SELECT server_id FROM mediaserver_field_locks'));
    }

    public function testALockThatIsGoneInPlexIsForgottenAndOneThatStaysIsKept(): void
    {
        $this->lock(['S01E01', 'S01E02', 'S02E01']);
        $this->plex->change('5101', locked: []);
        unset($this->plex->held['5102']);
        $this->plex->stubborn = ['5201'];

        self::assertSame(LockResultKind::Refused, $this->unlock([], undoOf: 41)->kind);
        self::assertSame(['5201 episode title 41', '5201 episode summary 41'], $this->kept());
    }

    public function testADryRunOfUnlockForgetsNothing(): void
    {
        $this->lock(['S01E01']);
        $this->plex->change('5101', locked: []);

        $this->unlock([], undoOf: 41, dryRun: true);

        self::assertCount(2, $this->kept());
    }

    public function testPlexThatStopsAnsweringEndsTheRunAfterAFewSeries(): void
    {
        $this->plex->silent = true;
        $run = $this->newRun();
        for ($series = 1; $series <= 3; $series++) {
            self::assertSame('', $run->ended());
            self::assertSame(LockResultKind::Failed, $run->lock('/tv/Some Show', $this->paths(['S01E01']), $this->options(), null)->kind);
        }
        self::assertStringContainsString('did not answer', $run->ended());
    }

    /**
     * A server that did not answer is asked once in a run, each series after that is refused
     * without a request, and the run names the connection and why, so the task can lead its
     * message with it.
     */
    public function testAServerThatDidNotAnswerIsAskedOnceAndNamedWithWhy(): void
    {
        $this->plex->silent = true;
        $this->plex->silentAs = \App\Connections\Registry\ConnectionFailure::Refused;
        $run = $this->newRun();

        $first = $run->lock('/tv/Some Show', $this->paths(['S01E01']), $this->options(), null);
        $second = $run->lock('/tv/Some Show', $this->paths(['S01E02']), $this->options(), null);

        self::assertSame(1, $this->plex->identified);
        self::assertSame('Plex did not answer.', $first->failure?->getMessage());
        // The series after the first was not asked about, so it is left as it was rather than
        // counted as a failure, and the run names the server once.
        self::assertSame(LockResultKind::Refused, $second->kind);
        self::assertSame(\App\MediaServer\MetadataLocks\LockRefusal::NotAsked, $second->refusal);
        self::assertSame('Plex', $second->server);
        self::assertSame(['Plex did not answer.'], $second->details);
        self::assertSame('', $run->ended(), 'Series left as they were do not end the run as failures in a row do.');
        self::assertSame(
            'Plex did not answer, so its series and movies were left as they were. Nothing is accepting connections at 127.0.0.1:32400.',
            $run->notRead()?->sentences('its series and movies were left as they were', 'their series and movies were left as they were'),
        );
    }

    /** A server the connection monitor holds unavailable is asked nothing, and each series says since when. */
    public function testAServerTheMonitorHoldsUnavailableIsAskedNothing(): void
    {
        $this->outages = ['plex-1' => new \App\Connections\Registry\ConnectionOutage('2026-12-10 09:00:00', '')];
        $run = $this->newRun();

        $locked = $run->lock('/tv/Some Show', $this->paths(['S01E01']), $this->options(), null);

        self::assertSame(0, $this->plex->identified);
        // Nothing was asked, so nothing failed: the series is left as it was, and its row says why.
        self::assertSame(LockResultKind::Refused, $locked->kind);
        self::assertSame(\App\MediaServer\MetadataLocks\LockRefusal::NotAsked, $locked->refusal);
        self::assertSame([UnbrokenTimes::in('Plex has been unavailable since 2026-12-10 09:00:00.')], $locked->details);
        self::assertTrue($run->notRead()?->wasLeftOut('plex-1'));
    }

    public function testTheLocksOfATitleAreCountedForEachServer(): void
    {
        $this->lock(['S01E01', 'S02E01'], parents: true);

        $locks = $this->records()->ofTitle(1)->getValue();

        self::assertCount(1, $locks);
        self::assertSame(['plex', 'Plex', 5, 3, 2, 2, true], [$locks[0]->type, $locks[0]->connection, $locks[0]->titles, $locks[0]->summaries, $locks[0]->episodes, $locks[0]->seasons, $locks[0]->show]);
        self::assertSame([], $this->records()->ofTitle(2)->getValue());
    }

    public function testALockOutlivesItsRun(): void
    {
        $this->lock(['S01E01']);
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec('DELETE FROM jobs WHERE id = 41');

        self::assertSame(['5101 episode title ', '5101 episode summary '], $this->kept());
        self::assertSame('The title and summary of 1 episode are unlocked', $this->unlock(['S01E01'])->summary);
    }

    /**
     * @param list<string> $names
     * @param list<LockField> $fields
     * @param array<string, string>|null $preview
     */
    private function lock(array $names, array $fields = self::BOTH, bool $parents = false, bool $skipWrong = true, bool $dryRun = false, ?int $jobId = 41, ?array $preview = null): LockResult
    {
        return $this->newRun()->lock('/tv/Some Show', $this->paths($names), $this->options($fields, $parents, $skipWrong, $dryRun, $jobId), $preview);
    }

    /** @param list<LockField> $fields */
    private function options(array $fields = self::BOTH, bool $parents = false, bool $skipWrong = true, bool $dryRun = false, ?int $jobId = 41): LockOptions
    {
        return new LockOptions($fields, $parents, $skipWrong, $dryRun, $jobId);
    }

    /**
     * @param list<string> $names
     * @param list<LockField> $fields
     */
    private function unlock(array $names, array $fields = self::BOTH, bool $keepOthers = true, bool $dryRun = false, ?int $undoOf = null, bool $parents = true): LockResult
    {
        return $this->newRun()->unlock('/tv/Some Show', $this->paths($names), new UnlockOptions($fields, $keepOthers, $dryRun, $undoOf, $parents));
    }

    /** The file of a movie, which Plex holds as one item of its own in library 8. */
    private const string FILM = '/tv/A Film (2020)/A Film.mkv';

    /** A movie whose one file Plex holds as item 700. */
    private function movie(string $guid = 'plex://movie/a'): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'A Film', '/tv/A Film (2020)', 'movie', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (90, 2, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (90, 90, '" . self::FILM . "', 'A Film.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, remote_id, guid, title, created_at, updated_at) VALUES (2, 2, 'plex', '8', '700', '{$guid}', 'A Film', '" . self::NOW . "', '" . self::NOW . "')");
        $this->plex->held['700'] = new LockItem('700', LockItemKind::Movie, '8', $guid, 'A Film', 'About the film', [], '', '700', ['/data/A Film (2020)/A Film.mkv'], known: str_starts_with($guid, 'plex://'));
    }

    /**
     * @param list<string> $names
     * @return list<string>
     */
    private function paths(array $names): array
    {
        return array_map(static fn(string $name): string => '/tv/Some Show/' . $name . '.mkv', $names);
    }

    private function newRun(): MetadataLockRun
    {
        $registry = new class (fn(?string $id): Connection => $id === 'plex-2' ? ($this->second ?? $this->connection()) : $this->connection()) extends ConnectionRegistry {
            /** @param \Closure(?string): Connection $now */
            public function __construct(private readonly \Closure $now) {}

            public function getConnection(?string $id): Connection
            {
                return ($this->now)($id);
            }
        };

        return new MetadataLockRunFactory(
            new MediaServerMetadataLocksRegistry(['plex' => $this->plex]),
            $registry,
            self::createStub(VersionedCache::class),
            new LockTargetRepository($this->main, $this->logger, $this->factory),
            $this->records(),
            new LockPlanner(),
            new UnlockPlanner($this->records()),
            new LockServerFactory(new ResultHandler($this->logger)),
            new ResultHandler($this->logger),
            $this->writers(),
            new \Tests\Support\StubMediaServerPause(fn(): string => $this->paused),
            $this->reach(),
        )->create();
    }

    private function writers(): SeriesWriters
    {
        $putBack = self::createStub(WatchPutBackService::class);
        $putBack->method('free')->willReturn(Result::success());

        return SeriesWritersFactory::in($this->writersFolder ??= $this->createTemporaryDirectory('lock-writers'), self::createStub(SeriesTwins::class), $putBack);
    }

    /** Another connection to the same Plex, which holds the first episode too. */
    private function second(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (8, 'plex-2', 'Second', 'plex')");
        $this->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, guid, title, volume_number, entry_number, created_at, updated_at)
            SELECT media_entry_id, 8, service, remote_library_id, remote_id, guid, title, volume_number, entry_number, created_at, updated_at FROM mediaserver_entries WHERE remote_id = '5101'");
    }

    private function records(): FieldLockRepository
    {
        return new class ($this->main, $this->logger, $this->factory, fn() => ($this->atForget ?? static fn() => null)()) extends FieldLockRepository {
            public function __construct(MainDatabase $main, LoggerInterface $logger, SqliteRunnerFactory $factory, private readonly \Closure $atForget)
            {
                parent::__construct($main, $logger, $factory);
            }

            #[\Override]
            public function forget(array $locks): Result
            {
                ($this->atForget)();

                return parent::forget($locks);
            }
        };
    }

    /** @return list<string> the kept locks, as "5101 episode title 41" */
    private function kept(): array
    {
        return array_map(
            static fn(array $row): string => implode(' ', array_map(static fn(mixed $value): string => RowCast::string($value), $row)),
            array_values($this->rows('SELECT remote_id, kind, field, job_id FROM mediaserver_field_locks ORDER BY id')),
        );
    }

    /** In the middle of a change of order half of the episodes show the text of before, and a lock would keep it. */
    public function testASeriesAnotherTaskChangesIsNotLocked(): void
    {
        $other = $this->writers()->claim(SeriesWriters::SET_EPISODE_ORDER, ['/tv/Some Show']);
        self::assertTrue($other->isSuccess(), $other->getMessage());

        $result = $this->lock(['S01E01']);

        self::assertSame([LockResultKind::Refused, LockRefusal::Busy], [$result->kind, $result->refusal]);
        self::assertSame(['Set Episode Order in Media Servers is working on it. Run this again when that has ended.'], $result->details);
        self::assertSame(LockResultKind::Would, $this->lock(['S01E01'], dryRun: true)->kind, 'A dry run locks nothing and waits for nobody.');
        $other->getValue()->release();
        self::assertSame(LockResultKind::Done, $this->lock(['S01E01'])->kind);
        self::assertTrue($this->writers()->claim(SeriesWriters::RENAME, ['/tv/Some Show'])->isSuccess(), 'It is given up after its turn.');
    }

    private ?string $writersFolder = null;
}
