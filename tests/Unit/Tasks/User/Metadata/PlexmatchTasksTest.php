<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Metadata;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use App\MediaManager\PlexmatchWarnings;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Plexmatch\PlexmatchCarry;
use App\MediaServer\Plexmatch\PlexmatchLeftovers;
use App\MediaServer\Plexmatch\PlexmatchNoLine;
use App\MediaServer\Plexmatch\PlexmatchRecord;
use App\MediaServer\Plexmatch\PlexmatchRefusal;
use App\MediaServer\Plexmatch\PlexmatchResult;
use App\MediaServer\Plexmatch\PlexmatchRun;
use App\MediaServer\Plexmatch\PlexmatchRunFactory;
use App\MediaServer\Plexmatch\PlexmatchRunOptions;
use App\MediaServer\Plexmatch\PlexmatchState;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ReportUnit;
use App\Tasks\Batch\Processors\ReportUnits;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\User\Metadata\AbstractPlexmatchTask;
use App\Tasks\User\Metadata\RemovePlexmatchFiles;
use App\Tasks\User\Metadata\WritePlexmatchFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** One row for each series, the run's options, and a reason a person can read for every series left alone. */
final class PlexmatchTasksTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    private ?PlexmatchRunOptions $asked = null;

    private PlexmatchResult $result;

    /** @var list<string> "write" or "remove" with the folder */
    private array $calls = [];

    private bool $broken = false;
    private SpyLogger $logger;

    private bool $stillLeft = true;

    /** @var array<string, mixed> */
    private array $runScope = [];

    /** @var list<array<mixed>|null> */
    private array $lookedAmong = [];

    protected function setUp(): void
    {
        $this->result = PlexmatchResult::done('Wrote 1 line for 2 files', ['More.'], 'the file');
    }

    public function testBothTasksWriteAndAreOfTheMetadataCategory(): void
    {
        foreach ([[WritePlexmatchFiles::class, 'written'], [RemovePlexmatchFiles::class, 'removed']] as [$class, $verb]) {
            $definition = (new TaskRegistry())->forClass($class);
            self::assertNotNull($definition);
            self::assertSame(['metadata', true, false, TaskResultProfile::Metadata], [$definition->getCategory(), $definition->writesFiles(), $definition->mutatesFiles(), $definition->getResultProfile()]);
            self::assertSame(['save_watch_history' => true, 'refresh_in_plex' => true], array_intersect_key($definition->getDefaultOptions(), ['save_watch_history' => 1, 'refresh_in_plex' => 1]));
            self::assertStringContainsString('posters and locks', $definition->getNotice()['message'] ?? '');
            self::assertSame($verb, $definition->toArray()['change_verb']);
        }
        self::assertSame(BatchMode::TITLE, $this->task()->getDefaultBatchMode());
    }

    /**
     * A run takes every file it found and knows every series before its first file, and asks each
     * series once, so every file of a series carries the series' outcome and each keeps the
     * written file in its history, which a changed file needs as its evidence.
     */
    public function testARunAsksOnceForEachSeriesAndKnowsThemAll(): void
    {
        $task = $this->task();

        self::assertSame(['/tv/A/S01E01.mkv', '/tv/A/S01E02.mkv', '/tv/B/S01E01.mkv', '/loose.mkv'], $task->narrowFoundFiles(['/tv/A/S01E01.mkv', '/tv/A/S01E02.mkv', '/tv/B/S01E01.mkv', '/loose.mkv']));
        $first = self::assertSucceeded($task->processItem(new TaskRunFile('/tv/A/S01E01.mkv')));
        $second = self::assertSucceeded($task->processItem(new TaskRunFile('/tv/A/S01E02.mkv')));
        self::assertSucceeded($task->processItem(new TaskRunFile('/tv/B/S01E01.mkv')));

        self::assertSame(['/tv/A', '/tv/B'], $this->asked?->titlePaths);
        self::assertSame([true, true], [$first->changed, $second->changed]);
        self::assertSame([1, 1], [count($first->metadataChanges), count($second->metadataChanges)]);
        self::assertSame(ReportUnit::Title, ReportUnits::of($task));
        self::assertSame([true, true, false, 'Write .plexmatch Files, before the change'], [$this->asked->saveWatchHistory, $this->asked->refresh, $this->asked->dryRun, $this->asked->reason]);
        self::assertSame(['write /tv/A', 'write /tv/B'], $this->calls);

        $task->narrowFoundFiles(['/tv/C/S01E01.mkv']);
        self::assertSucceeded($task->processItem(new TaskRunFile('/tv/C/S01E01.mkv')));
        self::assertSame(['/tv/C'], $this->asked->titlePaths, 'The next run is its own.');
    }

    /**
     * A run that narrows two buffers of its found files takes the files one call takes, knows every
     * series of both before its first file, and looks for the leftovers once, after the last buffer.
     */
    public function testTwoBuffersTakeTheFilesOfOneCallAndKnowEverySeries(): void
    {
        $found = ['/tv/A/S01E01.mkv', '/tv/A/S01E02.mkv', '/tv/B/S01E01.mkv', '/loose.mkv'];
        foreach ([WritePlexmatchFiles::class, RemovePlexmatchFiles::class] as $class) {
            $whole = $this->task($class)->narrowFoundFiles($found);
            $this->lookedAmong = [];
            $task = $this->task($class);
            $task->beginNarrowing();
            $first = $task->narrowBuffer(array_slice($found, 0, 2));
            self::assertSame([], $this->lookedAmong, 'The leftovers wait for the last buffer.');
            $buffers = [...$first, ...$task->narrowBuffer(array_slice($found, 2)), ...$task->filesAfterNarrowing()];

            self::assertSame($whole, $buffers, $class);
            self::assertSucceeded($task->processItem(new TaskRunFile('/tv/A/S01E01.mkv')));
            self::assertSame(['/tv/A', '/tv/B'], $this->asked?->titlePaths, $class);
            if ($class === RemovePlexmatchFiles::class) {
                self::assertSame(['/tv/A', '/tv/B'], $this->titlesLookedAmong());
            }
        }
    }

    /** @return array<mixed>|null The title folders the last look for leftovers was among. */
    private function titlesLookedAmong(): ?array
    {
        return $this->lookedAmong[1] ?? null;
    }

    public function testTheOptionsReachTheRun(): void
    {
        $task = $this->task(RemovePlexmatchFiles::class, ['save_watch_history' => false, 'refresh_in_plex' => false], true);
        $task->narrowFoundFiles(['/tv/A/S01E01.mkv']);
        self::assertSucceeded($task->processItem(new TaskRunFile('/tv/A/S01E01.mkv')));

        self::assertSame([false, false, true, 'Remove .plexmatch Files, before the change'], [$this->asked?->saveWatchHistory, $this->asked?->refresh, $this->asked?->dryRun, $this->asked?->reason]);
        self::assertSame(['remove /tv/A'], $this->calls);
    }

    public function testAChangeIsAWrittenSidecarWithTheFileAndTheWarningsInItsReport(): void
    {
        $outcome = $this->outcome();

        self::assertTrue($outcome->changed);
        self::assertSame(MetadataChangeKind::SidecarWritten, $outcome->metadataChanges[0]->kind);
        self::assertSame(['.plexmatch', '/tv/A/.plexmatch'], [$outcome->metadataChanges[0]->detail, $outcome->metadataChanges[0]->path], 'The task monitor opens the file by the path the run recorded.');
        $line = $outcome->report?->toLogLine() ?? '';
        foreach (['Wrote 1 line for 2 files', 'More.', 'Sonarr writes them too.'] as $part) {
            self::assertStringContainsString($part, $line);
        }
        self::assertStringContainsString('the file', $outcome->report?->toJson() ?? '');
    }

    public function testADryRunWouldChange(): void
    {
        $this->result = PlexmatchResult::would('Would write 1 line for 2 files', []);

        self::assertTrue($this->outcome()->wouldChange);
    }

    public function testAFailureNamesItsCause(): void
    {
        $this->result = PlexmatchResult::failed(Result::dependencyFailure('Plex did not answer.'));
        $task = $this->task();
        $failed = $task->processItem(new TaskRunFile('/tv/A/S01E01.mkv'));
        self::assertSame(['The .plexmatch could not be finished', 'Plex did not answer.'], [$failed->getMessage(), $failed->getCause()?->getMessage()]);

        $this->broken = true;
        self::assertSame('The .plexmatch could not be finished', $this->task()->processItem(new TaskRunFile('/tv/A/S01E01.mkv'))->getMessage());
    }

    /** @return iterable<string, array{PlexmatchRefusal, bool, string}> */
    public static function refusals(): iterable
    {
        $done = [PlexmatchRefusal::OrderFits, PlexmatchRefusal::Current, PlexmatchRefusal::NoneWritten];
        foreach (PlexmatchRefusal::cases() as $refusal) {
            yield $refusal->value => [$refusal, in_array($refusal, $done, true), match ($refusal) {
                PlexmatchRefusal::OrderFits => 'No .plexmatch file was written. Every file is at its own episode number in X, the order Plex uses',
                PlexmatchRefusal::NotKnown => 'No .plexmatch file was written. Tabularr cannot tell whether Plex shows every file as the right episode in X, the order Plex uses, because no match proves the episode of some files, or Plex does not show them by the episode a proving match names',
                PlexmatchRefusal::NotTmdbOrder => 'Plex shows the series in X',
                PlexmatchRefusal::WatchHistoryNotAllowed => "Allow Writing Watch History is off in Tabularr's X connection",
                PlexmatchRefusal::SomeoneElses => 'Its .plexmatch was written by someone else',
                default => '',
            }];
        }
    }

    #[DataProvider('refusals')]
    public function testEveryRefusalHasItsReason(PlexmatchRefusal $refusal, bool $done, string $text): void
    {
        $this->result = PlexmatchResult::refused($refusal, 'X')->withDetails(['Why.']);
        $outcome = $this->outcome();
        $line = $outcome->report?->toLogLine() ?? '';

        self::assertSame(!$done, $outcome->isSkipped());
        self::assertFalse($outcome->changed);
        self::assertStringContainsString($text, $line);
        self::assertStringContainsString('Why.', $line);
        self::assertStringNotContainsString('{', $line);
    }

    /** @return iterable<string, array{PlexmatchNoLine, string}> */
    public static function noLines(): iterable
    {
        // m519j item 4: both causes mean that each line would take a number another file has, so they share one sentence.
        yield 'taken' => [PlexmatchNoLine::Taken, 'No .plexmatch file was written, because each line would give a file an episode number that another file already has'];
        yield 'taken by a file Plex shows right' => [PlexmatchNoLine::TakenShownRight, 'No .plexmatch file was written, because each line would give a file an episode number that another file already has'];
        yield 'unsure' => [PlexmatchNoLine::Unsure, 'No .plexmatch file was written. Each file that is not right by its file name has no sure episode in TMDB Aired'];
        yield 'doubles' => [PlexmatchNoLine::Doubles, 'No .plexmatch file was written. Each file that would need a line holds several episodes, and a line names only one'];
        yield 'not listed' => [PlexmatchNoLine::NotListed, 'No .plexmatch file was written. Plex\'s list of TMDB Aired has the episode of each file it shows wrong at no number or at more than one'];
        yield 'all right' => [PlexmatchNoLine::AllRight, 'No .plexmatch file was written. Every file is right by its file name'];
    }

    /**
     * A run that writes no line says plainly why in the series' row, naming the cause the plan
     * found, where the row said only "No file gets a line" for 2 Broke Girls in the lab.
     */
    #[DataProvider('noLines')]
    public function testARunWithoutALineSaysWhy(PlexmatchNoLine $cause, string $text): void
    {
        $this->result = PlexmatchResult::refused(PlexmatchRefusal::NoLines, 'TMDB Aired')->withNoLine($cause)->withDetails(['20 files get no line, because another file has the number of the episode.']);
        $outcome = $this->outcome();

        $report = $outcome->report;
        self::assertTrue($outcome->isSkipped());
        self::assertNotNull($report);
        self::assertSame($text, $report->summary);
        self::assertStringContainsString('20 files get no line', $report->toLogLine());
    }

    /**
     * m507a item 6: a run from Run Task skipped a series with "Set that order on the series in Plex
     * instead" where Plex listed another order that has every file at its number. No refusal says
     * so any longer, so no series is skipped for it.
     */
    public function testNoSeriesIsSkippedBecausePlexListsAnotherOrderThatFits(): void
    {
        self::assertNull(PlexmatchRefusal::tryFrom('another_order_fits'));
        foreach (PlexmatchRefusal::cases() as $refusal) {
            $this->result = PlexmatchResult::refused($refusal, 'X');
            self::assertStringNotContainsString('Set that order on the series in Plex instead', $this->outcome()->report?->toLogLine() ?? '', $refusal->value);
        }
    }

    /** The advice names the heading the permission stands under, as every other refusal does. */
    public function testTheWatchHistoryRefusalSaysWhereToTurnItOn(): void
    {
        $this->result = PlexmatchResult::refused(PlexmatchRefusal::WatchHistoryNotAllowed, 'Attic');

        self::assertStringContainsString(NameMark::fromStars('on the Connections page of *Settings* and turn on Allow Writing Watch History under Plex Permissions, or turn *Keep Watch History* off.'), $this->outcome()->report?->toLogLine() ?? '');
    }

    public function testAFileOutsideEveryTitleFolderIsSkipped(): void
    {
        self::assertTrue(self::assertSucceeded($this->task()->processItem(new TaskRunFile('/loose.mkv')))->isSkipped());
        self::assertSame([], $this->calls);
    }

    public function testTheFilesARunNamesAreRegisteredBeforeTheLinesArePlanned(): void
    {
        $this->runScope = ['files' => ['/tv/A/S01E02.mkv', '/tv/A/S01E03.mkv']];
        $task = $this->task();
        self::assertSame(['/tv/A/S01E02.mkv', '/tv/A/S01E03.mkv'], $task->narrowFoundFiles(['/tv/A/S01E02.mkv', '/tv/A/S01E03.mkv']));
        self::assertSucceeded($task->processItem(new TaskRunFile('/tv/A/S01E02.mkv')));
        self::assertSame(['register /tv/A/S01E02.mkv', 'register /tv/A/S01E03.mkv', 'write /tv/A'], $this->calls);

        $this->calls = [];
        $task = $this->task(dryRun: true);
        $task->narrowFoundFiles(['/tv/A/S01E02.mkv']);
        self::assertSucceeded($task->processItem(new TaskRunFile('/tv/A/S01E02.mkv')));
        self::assertSame(['write /tv/A'], $this->calls);
    }

    public function testWhatWasLeftInAFolderWithNoVideoIsDeleted(): void
    {
        $task = $this->remove();
        self::assertSame(['/tv/A/S01E01.mkv', '/tv/A/S01E02.mkv', '/tv/Left/.plexmatch'], $task->narrowFoundFiles(['/tv/A/S01E01.mkv', '/tv/A/S01E02.mkv']));
        self::assertSame([null, ['/tv/A']], $this->lookedAmong, 'A run of everything looks everywhere.');

        self::assertNull($task->settlePath('/tv/A/S01E01.mkv'));
        $outcome = $task->settlePath('/tv/Left/.plexmatch');
        self::assertSame([true, MetadataChangeKind::SidecarWritten], [$outcome?->changed, $outcome?->metadataChanges[0]->kind]);
        self::assertStringContainsString('left in a folder with no video', $outcome->report?->toLogLine() ?? '');
        self::assertSame(['delete /tv/Left'], $this->calls);

        $this->broken = true;
        self::assertTrue($task->settlePath('/tv/Left/.plexmatch')?->isFailed());
    }

    public function testADryRunAndAFolderThatChangedDeleteNothing(): void
    {
        $task = $this->remove(true);
        $task->narrowFoundFiles([]);
        self::assertTrue($task->settlePath('/tv/Left/.plexmatch')?->wouldChange);

        $this->stillLeft = false;
        self::assertTrue($task->settlePath('/tv/Left/.plexmatch')->isSkipped());
        self::assertSame([], $this->calls);
    }

    public function testTheRunsScopeSaysWhereItLooks(): void
    {
        $this->runScope = ['directories' => ['/tv']];
        $this->remove()->narrowFoundFiles([]);
        self::assertSame([['/tv'], []], $this->lookedAmong);

        $this->runScope = ['files' => ['/tv/A/S01E01.mkv']];
        $this->remove()->narrowFoundFiles(['/tv/A/S01E01.mkv']);
        self::assertSame([[], ['/tv/A']], $this->lookedAmong, 'Named files are about their series alone.');
    }

    /** A run that names what it takes takes nothing beside it. */
    #[DataProvider('narrowing')]
    public function testARunNarrowedByAnOptionLooksAtItsOwnSeriesAlone(string $option): void
    {
        $this->runScope = ['directories' => ['/tv'], $option => ['x']];
        $this->remove()->narrowFoundFiles(['/tv/A/S01E01.mkv']);

        self::assertSame([[], ['/tv/A']], $this->lookedAmong);
    }

    /** @return array<string, array{string}> */
    public static function narrowing(): array
    {
        return array_combine(
            $options = ['include_paths', 'exclude_paths', 'include_filenames', 'exclude_filenames', 'required_title_tags', 'excluded_title_tags', 'filters'],
            array_map(static fn(string $option): array => [$option], $options),
        );
    }

    /**
     * Removing changes the `.plexmatch` beside the videos and no video, as writing does, so it claims
     * no file, a title-tag protection does not refuse it, and no file is reported as changed without
     * a claim, whatever batch mode the run has, here one batch that holds two series.
     */
    public function testRemovingClaimsNoFileAndWarnsOfNoneInAnyBatchMode(): void
    {
        $paths = [];
        foreach (['A', 'B'] as $series) {
            $dir = $this->createTemporaryDirectory('plexmatch-remove-claim') . '/tv/' . $series;
            mkdir($dir, 0o777, true);
            foreach (['S01E01.mkv', 'S01E02.mkv'] as $name) {
                file_put_contents($paths[] = $dir . '/' . $name, $name);
            }
        }
        $claims = [];
        $repo = self::createStub(TaskQueueRepository::class);
        $repo->method('tryClaimFileForProcessing')->willReturnCallback(static function (int $job, int $id, ?string $path, array $along = []) use (&$claims): Result {
            $claims[] = [$path, $along];

            return Result::successWithBool(true);
        });
        $repo->method('releaseFileClaim')->willReturn(Result::successWithInt(1));
        $files = [];
        foreach ($paths as $index => $path) {
            $file = self::createStub(TaskRunFile::class);
            $file->method('getMediaFileId')->willReturn(40 + $index);
            $file->method('getRealPath')->willReturn($path);
            $files[] = $file;
        }
        $outcomes = [];
        $batch = self::createStub(BatchContext::class);
        $batch->method('getTaskRunFiles')->willReturn($files);
        $batch->method('shouldContinueBatch')->willReturn(true);
        $batch->method('getFileMutationClaim')->willReturn(new FileMutationClaim($repo, self::createStub(LoggerInterface::class), 7, new TaskDeadline(new SettableMonotonicClock())));
        $batch->method('setOutcome')->willReturnCallback(static function (TaskRunFile $item, ProcessOutcome $outcome) use (&$outcomes): void {
            $outcomes[] = $outcome->changed;
        });

        $this->remove()->processBatch($batch);

        self::assertSame([true, true, true, true], $outcomes);
        self::assertSame(['remove ' . dirname($paths[0]), 'remove ' . dirname($paths[2])], array_map(static fn(string $call): string => str_replace('\\', '/', $call), $this->calls));
        self::assertSame([], $claims);
        self::assertSame([], array_values(array_filter(
            $this->logger->messagesAt(LogLevel::Warning),
            static fn(string $line): bool => str_contains($line, 'without claimFileForMutation'),
        )));
    }

    private function remove(bool $dryRun = false): RemovePlexmatchFiles
    {
        $task = $this->task(RemovePlexmatchFiles::class, [], $dryRun);
        self::assertInstanceOf(RemovePlexmatchFiles::class, $task);

        return $task;
    }

    private function outcome(): ProcessOutcome
    {
        return self::assertSucceeded($this->task()->processItem(new TaskRunFile('/tv/A/S01E01.mkv')));
    }

    /**
     * @param class-string<AbstractPlexmatchTask> $class
     * @param array<string, mixed> $options
     */
    private function task(string $class = WritePlexmatchFiles::class, array $options = [], bool $dryRun = false): AbstractPlexmatchTask
    {
        $logger = $this->logger = new SpyLogger();
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun] + $this->runScope));
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static fn(string $path): string => preg_match('#^(.*/tv/[^/]+)/#', $path, $found) === 1 ? $found[1] : '');
        $run = self::createStub(PlexmatchRun::class);
        foreach (['write', 'remove'] as $method) {
            $run->method($method)->willReturnCallback(function (string $titlePath) use ($method): PlexmatchResult {
                $this->calls[] = $method . ' ' . $titlePath;

                return $this->result;
            });
        }
        $runs = self::createStub(PlexmatchRunFactory::class);
        $runs->method('create')->willReturnCallback(function (PlexmatchRunOptions $asked) use ($run): Result {
            $this->asked = $asked;

            return $this->broken ? Result::databaseFailure('locked') : Result::successWithObject($run);
        });
        $warnings = self::createStub(PlexmatchWarnings::class);
        $warnings->method('all')->willReturn(['Sonarr writes them too.']);
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);

        $registrar = self::createStub(LiveFileRegistrar::class);
        $registrar->method('register')->willReturnCallback(function (string $file): array {
            $this->calls[] = 'register ' . $file;

            return [];
        });
        $leftovers = self::createStub(PlexmatchLeftovers::class);
        $leftovers->method('among')->willReturnCallback(function (?array $folders, array $titlePaths): Result {
            $this->lookedAmong = [$folders, $titlePaths];

            return Result::successWithArray([new PlexmatchRecord('/tv/Left', null, PlexmatchState::Written, 'h', [], 'tmdbAiring')]);
        });
        $leftovers->method('isLeft')->willReturnCallback(fn(): bool => $this->stillLeft);
        $carry = self::createStub(PlexmatchCarry::class);
        $carry->method('takeAway')->willReturnCallback(function (string $folder): Result {
            $this->calls[] = 'delete ' . $folder;

            return $this->broken ? Result::fileSystemFailure('read only') : Result::successWithInt(1);
        });

        return $class === RemovePlexmatchFiles::class
            ? new RemovePlexmatchFiles($config, $logger, new ResultHandler($logger), $titles, $runs, $warnings, $taskOptions, $leftovers, $carry)
            : new WritePlexmatchFiles($config, $logger, new ResultHandler($logger), $titles, $runs, $warnings, $taskOptions, $registrar);
    }
}
