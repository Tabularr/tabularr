<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Metadata;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\MetadataLocks\LockField;
use App\MediaServer\MetadataLocks\LockOptions;
use App\MediaServer\MetadataLocks\LockRefusal;
use App\MediaServer\MetadataLocks\LockResult;
use App\MediaServer\MetadataLocks\LockResultKind;
use App\MediaServer\MetadataLocks\MetadataLockRun;
use App\MediaServer\MetadataLocks\MetadataLockRunFactory;
use App\MediaServer\MetadataLocks\ServerRefusal;
use App\MediaServer\MetadataLocks\UnlockOptions;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Processors\ReportUnits;
use App\Tasks\Batch\Results\BlockedReasons;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Metadata\AbstractMetadataLockTask;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Metadata\UnlockMetadataInPlex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RunOptionsFactory;

/** One row for each series with its chosen files, the options as they reach the run, and a reason for every series left. */
final class MetadataLockTasksTest extends TestCase
{
    use AssertsResults;

    private LockResult $result;

    private string $ended = '';

    private SpyLogger $logger;

    private ?\App\Connections\Registry\ConnectionsNotRead $notRead = null;

    /** @var list<list<string>> the files of each series the run was given */
    private array $paths = [];

    private ?LockOptions $asked = null;

    private ?UnlockOptions $askedToUnlock = null;

    /** @var array<string, string>|null */
    private ?array $preview = null;

    /** @var array<string, mixed> what the dry run kept */
    private array $kept = [];

    /** @var list<int> the dry runs that were read */
    private array $readRuns = [];

    /** @var list<array<string, mixed>> what the run kept itself */
    private array $recorded = [];

    protected function setUp(): void
    {
        $this->result = new LockResult(LockResultKind::Done, '2 titles locked', ['More.'], ['No match' => [['text' => 'S01E03', 'title' => 'Episode 3']]], fields: '2 titles');
    }

    /** Plex, Jellyfin, and Emby all offer the locks, so neither task is one server's. */
    public function testBothChangeEveryMediaServerAndAreOfTheMetadataCategory(): void
    {
        foreach ([[LockMetadataInPlex::class, 'Lock Titles and Summaries in Media Servers', 'locked'], [UnlockMetadataInPlex::class, 'Unlock Titles and Summaries in Media Servers', 'unlocked']] as [$class, $label, $verb]) {
            $definition = (new TaskRegistry())->forClass($class);
            self::assertNotNull($definition);
            self::assertSame(
                [$label, 'metadata', false, false, TaskResultProfile::Metadata, null, $verb],
                [$definition->getLabel(), $definition->getCategory(), $definition->writesFiles(), $definition->mutatesFiles(), $definition->getResultProfile(), $definition->getMediaServerType(), $definition->toArray()['change_verb']],
            );
        }
        self::assertSame(BatchMode::TITLE, $this->task()->getDefaultBatchMode());
        self::assertSame('Get Latest from All Plex Libraries', (new TaskRegistry())->forMediaServerSync('plex')?->getLabel(), 'A task for one server is not its sync.');
    }

    public function testTitlesSummariesAndTheSafeChoicesAreTheDefaults(): void
    {
        self::assertSame(
            ['lock_titles' => true, 'lock_summaries' => true, 'lock_seasons_and_series' => false, 'skip_wrong_episodes' => true],
            array_slice((new TaskRegistry())->forClass(LockMetadataInPlex::class)?->getDefaultOptions() ?? [], -4),
        );
        self::assertSame(
            ['unlock_titles' => true, 'unlock_summaries' => true, 'unlock_seasons_and_series' => true, 'keep_other_locks' => true, 'undo_of_run' => 0],
            array_slice((new TaskRegistry())->forClass(UnlockMetadataInPlex::class)?->getDefaultOptions() ?? [], -5),
        );
    }

    /** Both tasks lock and unlock movies as well as series, and each says what its seasons option does. */
    public function testBothTasksTakeMoviesAndSayWhatTheSeasonsOptionDoes(): void
    {
        foreach ([[LockMetadataInPlex::class, 'lock_seasons_and_series', 'Lock Seasons and Series', 'Applies the lock to the seasons and the series as well as their episodes'], [UnlockMetadataInPlex::class, 'unlock_seasons_and_series', 'Unlock Seasons and Series', 'Applies the unlock to the seasons and the series as well as their episodes']] as [$class, $key, $label, $start]) {
            $definition = (new TaskRegistry())->forClass($class);
            self::assertNotNull($definition);
            self::assertSame(['movie', 'series'], $definition->toArray()['connection_kinds'] ?? null, $class);
            $option = Cast::toStringKeyedArray(array_column($definition->getOptionsSchema(), null, 'key')[$key] ?? []);
            self::assertSame($label, $option['label'] ?? null);
            self::assertStringStartsWith($start, Cast::toString($option['description'] ?? ''));
            self::assertStringNotContainsString('Episode', $definition->getLabel());
        }
    }

    public function testARunWithNothingToLockIsRefusedBeforeItStarts(): void
    {
        self::assertNull(LockMetadataInPlex::optionRefusal(['lock_titles' => true, 'lock_summaries' => false]));
        self::assertNull(UnlockMetadataInPlex::optionRefusal(['unlock_titles' => false, 'unlock_summaries' => true]));
        self::assertStringContainsString('nothing to do', LockMetadataInPlex::optionRefusal(['lock_titles' => false, 'lock_summaries' => false]) ?? '');
        self::assertStringContainsString('nothing to do', UnlockMetadataInPlex::optionRefusal(['unlock_titles' => false, 'unlock_summaries' => false, 'undo_of_run' => 4]) ?? '');
    }

    /**
     * A run reports by title, so a title's batch holds every chosen file of it: the series is asked
     * once with them all, each file carries the series' outcome, and each keeps the lock in its
     * history, which a changed file needs as its evidence.
     */
    public function testARunAsksOnceForEachSeriesWithItsChosenFiles(): void
    {
        $task = $this->task();

        $a = $this->inBatch($task, '/tv/A/1.mkv', '/tv/A/2.mkv');
        $b = $this->inBatch($task, '/tv/B/1.mkv');
        $loose = $this->inBatch($task, '/loose.mkv');

        self::assertSame([['/tv/A/1.mkv', '/tv/A/2.mkv'], ['/tv/B/1.mkv']], $this->paths);
        self::assertSame([true, true], array_map(static fn(ProcessOutcome $outcome): bool => $outcome->changed, $a));
        self::assertSame([1, 1], array_map(static fn(ProcessOutcome $outcome): int => count($outcome->metadataChanges), $a));
        self::assertSame($a[0]->report?->summary, $a[1]->report?->summary);
        self::assertCount(1, $b);
        self::assertTrue($loose[0]->isSkipped());
        self::assertSame(ReportUnit::Title, ReportUnits::of($task));
    }

    public function testTheOptionsReachTheRun(): void
    {
        $this->outcome();
        self::assertEquals(new LockOptions([LockField::Title, LockField::Summary], false, true, false, null), $this->asked);

        $this->outcome(LockMetadataInPlex::class, ['lock_titles' => false, 'lock_seasons_and_series' => true, 'skip_wrong_episodes' => false], true);
        self::assertEquals(new LockOptions([LockField::Summary], true, false, true, null), $this->asked);

        $this->outcome(UnlockMetadataInPlex::class);
        self::assertEquals(new UnlockOptions([LockField::Title, LockField::Summary], true, false, null), $this->askedToUnlock);

        $this->outcome(UnlockMetadataInPlex::class, ['unlock_summaries' => false, 'keep_other_locks' => false, 'undo_of_run' => 41], true);
        self::assertEquals(new UnlockOptions([LockField::Title], false, true, 41), $this->askedToUnlock);

        $this->outcome(UnlockMetadataInPlex::class, ['unlock_seasons_and_series' => false]);
        self::assertEquals(new UnlockOptions([LockField::Title, LockField::Summary], true, false, null, parents: false), $this->askedToUnlock);
    }

    public function testARunThatCarriesOutADryRunIsGivenWhatThatShowed(): void
    {
        $this->outcome();
        self::assertNull($this->preview);
        self::assertSame([], $this->readRuns);

        $this->kept = ['items' => ['plex:a:5101' => 'sig']];
        $this->outcome(realRunOf: 40);
        self::assertSame([['plex:a:5101' => 'sig'], [40]], [$this->preview, $this->readRuns]);

        $this->kept = ['reached' => true];
        $this->outcome(realRunOf: 40);
        self::assertSame([], $this->preview, 'A series the dry run reached and did not show has nothing to lock.');

        $this->kept = [];
        $this->outcome(realRunOf: 40);
        self::assertNull($this->preview, 'A series a stopped dry run never reached is locked as Plex shows it, as a run with no dry run locks it.');
    }

    /**
     * A dry run marks every series or movie it reaches, whatever it found there, so the run that
     * carries it out tells a series the dry run showed nothing of from one it never reached.
     */
    public function testADryRunMarksEverySeriesItReaches(): void
    {
        $this->result = new LockResult(LockResultKind::Refused, 'Every title is locked already', refusal: LockRefusal::LockedAlready);
        $this->inBatch($this->task(dryRun: true), '/tv/A/1.mkv');
        self::assertSame([['reached' => true]], $this->recorded);

        $this->recorded = [];
        $this->result = new LockResult(LockResultKind::Would, '2 titles would be locked', preview: ['plex:a:5101' => 'sig']);
        $this->inBatch($this->task(dryRun: true), '/tv/A/1.mkv');
        self::assertSame(['reached' => true, 'items' => ['plex:a:5101' => 'sig']], end($this->recorded), 'What the dry run showed is kept with the mark.');

        $this->recorded = [];
        $this->inBatch($this->task(), '/tv/A/1.mkv');
        self::assertSame([], $this->recorded, 'A run that changes Plex marks nothing.');
    }

    /** A row stands for the chosen files of its series, and a retry of failed rows is given the rows alone. */
    public function testARetryOfASeriesThatFailedTakesItsChosenFilesAndWhatItsDryRunShowed(): void
    {
        $this->result = LockResult::failed(Result::dependencyFailure('Plex did not answer.'));
        $this->kept = ['items' => ['plex:a:5101' => 'sig']];
        $task = $this->task(realRunOf: 40);
        $this->inBatch($task, '/tv/A/1.mkv', '/tv/A/2.mkv');
        self::assertSame([['files' => ['/tv/A/1.mkv', '/tv/A/2.mkv'], 'previewed' => true, 'items' => ['plex:a:5101' => 'sig']]], $this->recorded);

        $this->result = new LockResult(LockResultKind::Done, '2 titles locked', fields: '2 titles');
        $this->kept = $this->recorded[0];
        $retry = $this->task(retryOf: 41);
        $this->inBatch($retry, '/tv/A/1.mkv');

        self::assertSame([['/tv/A/1.mkv', '/tv/A/2.mkv'], ['/tv/A/1.mkv', '/tv/A/2.mkv']], $this->paths);
        self::assertSame(['plex:a:5101' => 'sig'], $this->preview);
        self::assertCount(1, $this->recorded, 'A series that was finished keeps nothing.');
    }

    public function testARetryTakesNoFileOfARunThatKeptNone(): void
    {
        $retry = $this->task(UnlockMetadataInPlex::class, retryOf: 41);
        self::assertSucceeded($retry->processItem(new TaskRunFile('/tv/A/1.mkv')));

        self::assertSame([['/tv/A/1.mkv']], $this->paths);

        $this->kept = ['files' => ['/tv/A/8.mkv', '/tv/A/9.mkv'], 'previewed' => false, 'items' => []];
        $this->outcome(retryOf: 41);
        self::assertNull($this->preview, 'The run had no dry run.');
        self::assertSame([['/tv/A/1.mkv'], ['/tv/A/1.mkv']], $this->paths, 'The files are of a row that is not this one.');
    }

    public function testALockIsAChangeInTheFilesHistoryWithItsDetails(): void
    {
        $outcome = $this->outcome();

        self::assertTrue($outcome->changed);
        self::assertSame(MetadataChangeKind::MediaServerFieldsLocked, $outcome->metadataChanges[0]->kind);
        self::assertSame('Locked on a media server: 2 titles', $outcome->metadataChanges[0]->describe());
        $json = $outcome->report?->toJson() ?? '';
        foreach (['2 titles locked', 'More.', 'No match', 'S01E03'] as $part) {
            self::assertStringContainsString($part, $json);
        }
        self::assertSame(MetadataChangeKind::MediaServerFieldsUnlocked, $this->outcome(UnlockMetadataInPlex::class)->metadataChanges[0]->kind);
    }

    public function testADryRunWouldChange(): void
    {
        $this->result = new LockResult(LockResultKind::Would, '2 titles would be locked');

        self::assertTrue($this->outcome(dryRun: true)->wouldChange);
    }

    public function testAFailureNamesItsCause(): void
    {
        $this->result = LockResult::failed(Result::dependencyFailure('Plex did not answer.'));

        $failed = $this->task()->processItem(new TaskRunFile('/tv/A/1.mkv'));

        self::assertTrue($failed->isFailure());
        self::assertSame(['The series or movie could not be finished', 'Plex did not answer.'], [$failed->getMessage(), $failed->getCause()?->getMessage()]);
    }

    /**
     * The run's message names the server once, so only the first series it could not finish is an
     * error row, and that row names the series. On develop 528e928e9 the Events row read "The
     * series or movie could not be finished." without saying which one. A row of the run names its
     * series already, so its failure keeps the words every such row shares.
     */
    public function testOnlyTheFirstSeriesTheRunCouldNotFinishIsAnErrorRowAndItNamesTheSeries(): void
    {
        $this->result = LockResult::failed(Result::dependencyFailure('Plex did not answer.'));
        $task = $this->task();

        $first = $task->processItem(new TaskRunFile('/tv/Breaking Bad (2008)/1.mkv'));
        $first->log(new ResultHandler($this->logger), __METHOD__);
        $second = $task->processItem(new TaskRunFile('/tv/B/1.mkv'));
        $second->log(new ResultHandler($this->logger), __METHOD__);

        self::assertTrue($first->isFailure() && $second->isFailure());
        self::assertSame('The series or movie could not be finished', $first->getMessage());
        self::assertSame(
            ["A series or movie could not be finished:\nBreaking Bad (2008) | cause: Plex did not answer."],
            $this->logger->messagesAt(\App\Core\Models\LogLevel::Error),
        );
    }

    /**
     * A run that could not read a server leads its closing line with the sentence that names it and
     * says why, and so ends Completed with errors, and a run that read every server leads with nothing.
     */
    public function testTheServersTheRunCouldNotReadLeadTheClosingLine(): void
    {
        $task = $this->task();
        self::assertSame('', $task->connectionsNotReadLead());
        $this->notRead = new \App\Connections\Registry\ConnectionsNotRead(new \App\Core\Utils\DateFormatter(\App\Core\Utils\DateFormatter::FORMAT_ISO, 'UTC'));
        $this->notRead->failed(new \App\Connections\Registry\Connection('plex-1', 'Lab Plex', 'plex', true, '192.168.1.200', 32400, false, '', 'k', ''), \App\Connections\Registry\ConnectionFailure::Refused);
        $this->result = LockResult::failed(Result::dependencyFailure('Lab Plex did not answer.'));

        $task = $this->task();
        self::assertTrue($task->processItem(new TaskRunFile('/tv/A/1.mkv'))->isFailure());

        self::assertSame('Lab Plex did not answer, so the run locked nothing more on it. Nothing is accepting connections at 192.168.1.200:32400.', $task->connectionsNotReadLead());
    }

    /**
     * On develop 528e928e9 a lock run that met Lab Jellyfin stopped said "Lab Jellyfin did not
     * answer, so its series and movies were left as they were." and then "1 of 4 series and
     * movies failed and 3 were left unchanged.", two wordings for one outcome, and the first said
     * every series was left while the count said one failed. The lead says what the run did about
     * the server in the verb the counts use, and the counts say "not locked" or "not unlocked".
     */
    public function testTheLeadAndTheCountsSayTheOutcomeInOneWording(): void
    {
        $dates = new \App\Core\Utils\DateFormatter(\App\Core\Utils\DateFormatter::FORMAT_ISO, 'UTC');
        $jellyfin = new \App\Connections\Registry\Connection('jf-1', 'Lab Jellyfin', 'jellyfin', true, '192.168.1.142', 8096, false, '', 'k', '');
        $this->notRead = new \App\Connections\Registry\ConnectionsNotRead($dates);
        $this->notRead->failed($jellyfin, \App\Connections\Registry\ConnectionFailure::Refused);
        $this->result = LockResult::failed(Result::dependencyFailure('Lab Jellyfin did not answer.'));
        $unlock = $this->task(UnlockMetadataInPlex::class);
        self::assertTrue($unlock->processItem(new TaskRunFile('/tv/A/1.mkv'))->isFailure());
        self::assertSame('Lab Jellyfin did not answer, so the run unlocked nothing more on it. Nothing is accepting connections at 192.168.1.142:8096.', $unlock->connectionsNotReadLead());

        $this->notRead = new \App\Connections\Registry\ConnectionsNotRead($dates);
        $this->notRead->leftOut($jellyfin, new \App\Connections\Registry\ConnectionOutage('2026-12-10 07:02:02', ''));
        $lock = $this->task();
        self::assertTrue($lock->processItem(new TaskRunFile('/tv/A/1.mkv'))->isFailure());
        self::assertStringStartsWith('Lab Jellyfin was left out, so the run locked nothing on it, because it has been unavailable since', $lock->connectionsNotReadLead());

        $words = [];
        foreach ([LockMetadataInPlex::class, UnlockMetadataInPlex::class] as $class) {
            $words[] = (new TaskRegistry())->get(\Tests\Support\Tasks\TaskKeys::of($class))?->getResultWording()->blockedWords();
        }
        self::assertSame(['not locked', 'not unlocked'], $words);
    }

    public function testEverySeriesAfterTheRunEndedIsLeftWithTheReason(): void
    {
        $this->ended = 'Allow Locking Metadata is off.';

        $outcome = $this->outcome();

        self::assertTrue($outcome->isSkipped());
        self::assertSame([], $this->paths);
        self::assertStringContainsString('Allow Locking Metadata is off.', $outcome->report?->toLogLine() ?? '');
    }

    /** @return iterable<string, array{LockRefusal, bool, string}> */
    public static function refusals(): iterable
    {
        foreach (LockRefusal::cases() as $refusal) {
            yield $refusal->name => [$refusal, in_array($refusal, [LockRefusal::LockedAlready, LockRefusal::NothingToUnlock], true), match ($refusal) {
                LockRefusal::NotThere        => 'It is not in Plex',
                LockRefusal::Busy            => 'Another task is working on the series',
                LockRefusal::AnotherWork     => 'A media server shows it as another series',
                LockRefusal::NotAllowed      => "Allow Locking Metadata is off in Tabularr's Attic connection",
                LockRefusal::NothingToLock   => 'Nothing in the series or movie can be locked',
                LockRefusal::LockedAlready   => 'It is locked already',
                LockRefusal::NothingToUnlock => 'The series or movie has nothing to unlock',
                LockRefusal::AnotherServer   => 'Its locks are on another media server',
                LockRefusal::NotAsked        => 'Attic was not asked',
            }];
        }
    }

    #[DataProvider('refusals')]
    public function testEveryRefusalHasItsReason(LockRefusal $refusal, bool $done, string $text): void
    {
        $this->result = LockResult::refused($refusal, ['Why.'], 'Attic');

        $outcome = $this->outcome();
        $line = $outcome->report?->toLogLine() ?? '';

        self::assertSame([!$done, false], [$outcome->isSkipped(), $outcome->changed]);
        self::assertStringContainsString($text, $line);
        self::assertStringContainsString('Why.', $line);
    }

    /** @return iterable<string, array{list<ServerRefusal>, list<string>, string, list<string>}> */
    public static function severalServers(): iterable
    {
        $off = "Allow Locking Metadata is off in Tabularr's Attic connection";
        yield 'one reason' => [
            [new ServerRefusal(LockRefusal::LockedAlready, 'Plex'), new ServerRefusal(LockRefusal::LockedAlready, 'Attic')],
            ['Why.'],
            'It is locked already',
            ['Why.'],
        ];
        yield 'a server for each reason' => [
            [new ServerRefusal(LockRefusal::LockedAlready, 'Plex'), new ServerRefusal(LockRefusal::NothingToLock, 'Attic')],
            ['Why.'],
            'Its 2 media servers stay as they are, for 2 reasons',
            ['Plex: It is locked already.', 'Attic: Nothing in the series or movie can be locked.', 'Why.'],
        ];
        yield 'two servers of one kind with one reason' => [
            [new ServerRefusal(LockRefusal::NotAllowed, 'Attic'), new ServerRefusal(LockRefusal::AnotherWork, 'Emby'), new ServerRefusal(LockRefusal::AnotherWork, 'Plex')],
            ['Emby: One more thing.', 'Emby: An Emby library shows it as another series or movie, and is skipped.', 'Attic: ' . $off . '. Turn it on.'],
            'Its 3 media servers stay as they are, for 2 reasons',
            ['Attic: ' . $off . '. Turn it on.', 'Emby and Plex: A media server shows it as another series or movie.', 'Emby: One more thing.'],
        ];
        yield 'the permission is off in both' => [
            [new ServerRefusal(LockRefusal::NotAllowed, 'Attic'), new ServerRefusal(LockRefusal::NotAllowed, 'Plex')],
            [],
            'Its 2 media servers stay as they are, for 2 reasons',
            ['Attic: ' . $off . '.', "Plex: Allow Locking Metadata is off in Tabularr's Plex connection."],
        ];
    }

    /**
     * @param non-empty-list<ServerRefusal> $refusals
     * @param list<string> $details
     * @param list<string> $lines
     */
    #[DataProvider('severalServers')]
    public function testTheRowNamesTheReasonOfEachServer(array $refusals, array $details, string $reason, array $lines): void
    {
        foreach ([LockMetadataInPlex::class, UnlockMetadataInPlex::class] as $class) {
            $this->result = LockResult::leftByServers($refusals, $details);

            $outcome = $this->outcome($class);

            self::assertSame($reason, $outcome->report?->summary);
            self::assertSame($lines, array_map(static fn(FileReportDetail $detail): string => $detail->text, $outcome->report->details));
            self::assertSame($reason !== 'It is locked already', $outcome->isSkipped());
            self::assertSame($reason !== 'It is locked already', BlockedReasons::contain($class, $reason), 'The row counts as blocked where a server has work left.');
        }
    }

    /** Runs one row of a task whose run keeps its results. */
    /** @return list<ProcessOutcome> each file's outcome, in the batch's order */
    private function inBatch(AbstractMetadataLockTask $task, string ...$files): array
    {
        $repository = self::createStub(TaskResultRepository::class);
        $repository->method('upsertGroup')->willReturnCallback(function (int $job, string $key, ?string $label, array $values): Result {
            $this->recorded[] = Cast::toStringKeyedArray($values);

            return Result::successWithInt(1);
        });
        $items = array_map(static fn(string $file): TaskRunFile => new TaskRunFile($file), array_values($files));
        $batch = new BatchContext($items);
        $batch->setResultRecorder(new TaskResultRecorder($repository, self::createStub(TaskJobLifecycleRepository::class), new SpyLogger(), 41));
        $task->processBatch($batch);

        return array_values(array_map(static fn(TaskRunFile $item): ProcessOutcome => $batch->getOutcome($item) ?? ProcessOutcome::evaluated(), $items));
    }

    /**
     * @param class-string<AbstractMetadataLockTask> $class
     * @param array<string, mixed> $options
     */
    private function outcome(string $class = LockMetadataInPlex::class, array $options = [], bool $dryRun = false, ?int $realRunOf = null, ?int $retryOf = null): ProcessOutcome
    {
        return self::assertSucceeded($this->task($class, $options, $dryRun, $realRunOf, $retryOf)->processItem(new TaskRunFile('/tv/A/1.mkv')));
    }

    /**
     * @param class-string<AbstractMetadataLockTask> $class
     * @param array<string, mixed> $options
     */
    private function task(string $class = LockMetadataInPlex::class, array $options = [], bool $dryRun = false, ?int $realRunOf = null, ?int $retryOf = null): AbstractMetadataLockTask
    {
        $logger = $this->logger = new SpyLogger();
        $runOptions = RunOptionsFactory::with(['dry_run' => $dryRun]);
        $runOptions->setRealRunOfJobId($realRunOf);
        $runOptions->setRetriedJobId($retryOf);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => preg_match('#^(/tv/[^/]+)/#', $path, $found) === 1 ? $found[1] : '');
        $run = self::createStub(MetadataLockRun::class);
        $run->method('ended')->willReturnCallback(fn(): string => $this->ended);
        $run->method('notRead')->willReturnCallback(fn(): ?\App\Connections\Registry\ConnectionsNotRead => $this->notRead);
        $run->method('lock')->willReturnCallback(function (string $titlePath, array $paths, LockOptions $asked, ?array $preview): LockResult {
            $this->paths[] = Cast::toNonEmptyStringList($paths);
            $this->asked = $asked;
            $this->preview = $preview === null ? null : array_map(Cast::toString(...), Cast::toStringKeyedArray($preview));

            return $this->result;
        });
        $run->method('unlock')->willReturnCallback(function (string $titlePath, array $paths, UnlockOptions $asked): LockResult {
            $this->paths[] = Cast::toNonEmptyStringList($paths);
            $this->askedToUnlock = $asked;

            return $this->result;
        });
        $runs = self::createStub(MetadataLockRunFactory::class);
        $runs->method('create')->willReturn($run);
        $results = self::createStub(TaskResultRepository::class);
        $results->method('findGroupValues')->willReturnCallback(function (int $jobId): Result {
            $this->readRuns[] = $jobId;

            return Result::successWithArray($this->kept);
        });
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);

        return new $class($config, $logger, new ResultHandler($logger), $titles, $runs, $results, $taskOptions);
    }
}
